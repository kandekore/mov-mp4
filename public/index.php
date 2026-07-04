<?php
/**
 * Front controller / router for the MOV -> MP4 converter.
 *
 * Web UI routes:
 *   GET  /                 drag-and-drop page (optional password gate)
 *   POST /login            (only when ui_password is set)
 *   GET  /logout
 *   POST /convert          multipart upload  -> { job_id }
 *   GET  /status?job=<id>  -> job status JSON
 *   GET  /download?job=<id> stream the finished MP4
 *
 * JSON API routes (require Authorization: Bearer <api_token>):
 *   POST /api/convert            multipart: file, remove_audio -> { job_id }
 *   GET  /api/status/<job_id>    -> job status JSON
 *   GET  /api/download/<job_id>  -> MP4 bytes
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

session_start();

$cfg = load_config();

// Opportunistic cleanup of expired jobs (cheap; skips work if nothing is old).
cleanup_old_jobs();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// Normalise (strip trailing slash except root).
$path = rtrim($uri, '/') ?: '/';

// ---------------------------------------------------------------------------
// Small response helpers.
// ---------------------------------------------------------------------------
function json_out($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(string $message, int $status): never
{
    json_out(['error' => $message], $status);
}

// ===========================================================================
// API routes
// ===========================================================================
if (str_starts_with($path, '/api/')) {
    handle_api($path, $method, $cfg);
    exit;
}

// ===========================================================================
// Web UI login gate (single admin user, session + CSRF + rate limiting)
// ===========================================================================
$loggedIn = !empty($_SESSION['authed']);

if ($path === '/logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: /');
    exit;
}

if ($path === '/login' && $method === 'POST') {
    $ip = client_ip();
    [$allowed, $retryAfter] = login_allowed($ip);
    if (!$allowed) {
        render_login('Too many attempts. Try again in ' . ceil($retryAfter / 60) . ' min.');
        exit;
    }
    if (!csrf_valid($_POST['csrf'] ?? null)) {
        render_login('Session expired. Please try again.');
        exit;
    }
    $user = (string) ($_POST['username'] ?? '');
    $pass = (string) ($_POST['password'] ?? '');
    $userOk = hash_equals((string) $cfg['admin_user'], $user);
    $passOk = password_verify($pass, (string) $cfg['admin_password_hash']);
    if ($userOk && $passOk) {
        login_reset($ip);
        session_regenerate_id(true);
        $_SESSION['authed'] = true;
        header('Location: /');
        exit;
    }
    login_fail($ip);
    render_login('Incorrect username or password.');
    exit;
}

if (!$loggedIn) {
    render_login();
    exit;
}

// ===========================================================================
// Web UI routes
// ===========================================================================
switch (true) {
    case $path === '/' && $method === 'GET':
        render_page($cfg);
        exit;

    case $path === '/convert' && $method === 'POST':
        if (!csrf_valid($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
            json_out(['error' => 'Invalid or expired session token. Reload the page.'], 419);
        }
        $result = create_job_from_upload($_FILES['file'] ?? null, !empty($_POST['remove_audio']), $cfg);
        if (isset($result['error'])) {
            json_out(['error' => $result['error']], $result['status']);
        }
        json_out(['job_id' => $result['job_id']]);
        // no break — json_out exits

    // --- Chunked / resumable upload (web UI) -------------------------------
    // CSRF for all three arrives via the X-CSRF-Token header (the chunk body is
    // raw bytes, so there is no form field to carry it).
    case $path === '/upload/init' && $method === 'POST':
        require_web_csrf();
        finish_or_error(upload_init($_POST, $cfg));

    case $path === '/upload/chunk' && $method === 'POST':
        require_web_csrf();
        finish_or_error(upload_chunk($_GET, $cfg));

    case $path === '/upload/finish' && $method === 'POST':
        require_web_csrf();
        finish_or_error(upload_finish($_GET, $cfg));

    case $path === '/status' && $method === 'GET':
        $job = (string) ($_GET['job'] ?? '');
        json_out(job_status_payload($job, false));

    case $path === '/download' && $method === 'GET':
        stream_download((string) ($_GET['job'] ?? ''), false);
        exit;

    default:
        http_response_code(404);
        header('Content-Type: text/plain');
        echo "Not found";
        exit;
}

// ===========================================================================
// Handlers
// ===========================================================================

function handle_api(string $path, string $method, array $cfg): void
{
    // CORS on every API response (only echoes an allow-listed Origin, never "*").
    send_cors_headers($cfg);

    // Preflight.
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    // POST /api/convert — auth: valid ticket OR static bearer token.
    if ($path === '/api/convert' && $method === 'POST') {
        api_convert($cfg);
    }

    // GET /api/status/<job_id> — auth: per-job token.
    if (preg_match('#^/api/status/([a-f0-9]{32})$#', $path, $m) && $method === 'GET') {
        require_job_token($m[1], $cfg);
        json_out(job_status_payload($m[1], true));
    }

    // GET /api/download/<job_id> — auth: per-job token.
    if (preg_match('#^/api/download/([a-f0-9]{32})$#', $path, $m) && $method === 'GET') {
        require_job_token($m[1], $cfg);
        stream_download($m[1], true);
        return;
    }

    api_error('Unknown API endpoint.', 404);
}

/** Emit CORS headers when the request Origin is allow-listed. */
function send_cors_headers(array $cfg): void
{
    $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = $cfg['allowed_origins'] ?? [];
    header('Vary: Origin');
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: X-Convert-Ticket, X-Job-Token, Authorization, Content-Type');
        header('Access-Control-Max-Age: 600');
    }
}

/** Return the Bearer token supplied on the request, or '' if none. */
function bearer_token(): string
{
    $auth = request_header('Authorization');
    if (preg_match('/Bearer\s+(.+)/i', $auth, $m)) {
        return trim($m[1]);
    }
    return '';
}

/** True if a valid static bearer token was supplied. */
function bearer_valid(array $cfg): bool
{
    $token = (string) $cfg['api_token'];
    return $token !== '' && hash_equals($token, bearer_token());
}

/**
 * Handle POST /api/convert: authorise via ticket or bearer, enforce the
 * ticket's size cap, launch the job, and return { job_id, job_token }.
 */
function api_convert(array $cfg): void
{
    $ticketMaxBytes = null;

    // 1) Try a short-lived HMAC ticket.
    $ticket  = request_header('X-Convert-Ticket');
    $payload = $ticket !== '' ? verify_ticket($ticket, (string) $cfg['convert_shared_secret']) : null;

    if ($payload !== null) {
        // Replay protection: reject a nonce we've already seen within its window.
        $nonce = (string) ($payload['nonce'] ?? '');
        if ($nonce !== '') {
            if (nonce_seen($nonce)) {
                api_error('Ticket already used.', 401);
            }
            nonce_record($nonce, (int) ($payload['exp'] ?? (time() + 3600)));
        }
        if (isset($payload['max_bytes'])) {
            $ticketMaxBytes = (int) $payload['max_bytes'];
        }
    }

    // 2) Fall back to the static bearer token (server-to-server).
    if ($payload === null && !bearer_valid($cfg)) {
        api_error('Unauthorized. Provide a valid X-Convert-Ticket or Bearer token.', 401);
    }

    $maxOutputMb = (isset($_POST['max_output_mb']) && $_POST['max_output_mb'] !== '')
        ? (float) $_POST['max_output_mb']
        : null;

    $result = create_job_from_upload(
        $_FILES['file'] ?? null,
        !empty($_POST['remove_audio']),
        $cfg,
        $ticketMaxBytes,
        $maxOutputMb
    );
    if (isset($result['error'])) {
        api_error($result['error'], $result['status']);
    }
    json_out(['job_id' => $result['job_id'], 'job_token' => $result['job_token']]);
}

/**
 * Require a valid per-job token for status/download. Accepts the token via the
 * X-Job-Token header or ?token=<...>. The static bearer token is also accepted
 * (server-to-server convenience). Sends 401 and exits otherwise.
 */
function require_job_token(string $jobId, array $cfg): void
{
    $provided = request_header('X-Job-Token');
    if ($provided === '') {
        $provided = (string) ($_GET['token'] ?? '');
    }
    $meta   = read_json(job_dir($jobId) . '/meta.json');
    $stored = (string) ($meta['job_token'] ?? '');

    if ($stored !== '' && $provided !== '' && hash_equals($stored, $provided)) {
        return;
    }
    if (bearer_valid($cfg)) {
        return;
    }
    api_error('Unauthorized. Provide the job token via X-Job-Token or ?token=.', 401);
}

/**
 * Validate an uploaded file, store it, write meta.json, and launch the worker.
 * Returns ['job_id' => ..., 'job_token' => ...] on success, or
 * ['error' => ..., 'status' => ...] on failure.
 *
 * @param int|null   $maxBytes     Override the upload size cap (e.g. from a ticket).
 * @param float|null $maxOutputMb  Best-effort target output size in MB.
 */
function create_job_from_upload(
    ?array $file,
    bool $removeAudio,
    array $cfg,
    ?int $maxBytes = null,
    ?float $maxOutputMb = null
): array {
    $sizeCap = $maxBytes ?? (int) $cfg['max_upload_bytes'];
    // Can we launch background processes at all? (LiteSpeed / disable_functions)
    [$execOk, $execMsg] = check_exec_enabled();
    if (!$execOk) {
        return ['error' => $execMsg, 'status' => 503];
    }

    // FFmpeg present?
    [$ok, $msg] = check_ffmpeg();
    if (!$ok) {
        return ['error' => $msg, 'status' => 503];
    }

    if (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => upload_error_message($file['error'] ?? UPLOAD_ERR_NO_FILE, $cfg), 'status' => 400];
    }

    $size = (int) $file['size'];
    if ($size <= 0) {
        return ['error' => 'The uploaded file is empty.', 'status' => 400];
    }
    if ($size > $sizeCap) {
        return [
            'error'  => 'File is too large. Maximum is ' . human_size($sizeCap) . '.',
            'status' => 413,
        ];
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        return ['error' => 'Invalid upload.', 'status' => 400];
    }

    return start_job_for_file(
        $file['tmp_name'],
        (string) $file['name'],
        $size,
        $removeAudio,
        $cfg,
        $maxOutputMb,
        'move_uploaded_file'
    );
}

/**
 * Given a local source file that has already passed the pre-flight checks
 * (exec/ffmpeg available, size within cap), validate its extension, create the
 * job directory, move the file in, probe it, write meta.json, and launch the
 * worker. Shared by the direct-upload and chunked-upload paths.
 *
 * @param callable $moveFn  fn(string $src, string $dst): bool — how to move the
 *                          source into the job dir (move_uploaded_file for PHP
 *                          uploads, rename for an assembled chunk file).
 * @return array ['job_id'=>..,'job_token'=>..] or ['error'=>..,'status'=>..].
 */
function start_job_for_file(
    string $srcPath,
    string $originalName,
    int $size,
    bool $removeAudio,
    array $cfg,
    ?float $maxOutputMb,
    callable $moveFn
): array {
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $cfg['allowed_extensions'], true)) {
        return [
            'error'  => 'Unsupported file type. Allowed: ' . implode(', ', $cfg['allowed_extensions']) . '.',
            'status' => 415,
        ];
    }

    // Create the job.
    $jobId = new_job_id();
    $dir   = job_dir($jobId);
    if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
        return ['error' => 'Could not create job storage.', 'status' => 500];
    }

    $inputName = 'input.' . $ext;
    $inputPath = $dir . '/' . $inputName;
    if (!$moveFn($srcPath, $inputPath)) {
        rrmdir($dir);
        return ['error' => 'Could not store the upload.', 'status' => 500];
    }

    // Validate it is genuinely a video via ffprobe.
    $probe = probe_media($inputPath);
    if ($probe === null || !$probe['is_video']) {
        rrmdir($dir);
        return ['error' => 'That file does not look like a video we can convert.', 'status' => 415];
    }

    // Derive a friendly download name (original base + .mp4).
    $base = pathinfo($originalName, PATHINFO_FILENAME);
    $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?: 'video';

    $jobToken = new_job_token();

    $meta = [
        'job_id'        => $jobId,
        'job_token'     => $jobToken,
        'original_name' => $originalName,
        'download_name' => $base . '.mp4',
        'input_name'    => $inputName,
        'input_size'    => $size,
        'duration'      => $probe['duration'],
        'src_width'     => $probe['width'],
        'src_height'    => $probe['height'],
        'src_has_audio' => $probe['has_audio'],
        'remove_audio'  => $removeAudio,
        'max_output_mb' => $maxOutputMb,
        'created'       => time(),
    ];
    write_json($dir . '/meta.json', $meta);
    set_state($jobId, ['state' => 'queued', 'message' => 'Queued…']);

    launch_worker($jobId);

    return ['job_id' => $jobId, 'job_token' => $jobToken];
}

// ===========================================================================
// Chunked / resumable upload handlers (web UI, behind the login gate)
// ===========================================================================

/** Reject the request unless a valid CSRF token was supplied in X-CSRF-Token. */
function require_web_csrf(): void
{
    if (!csrf_valid(request_header('X-CSRF-Token'))) {
        json_out(['error' => 'Invalid or expired session token. Reload the page.'], 419);
    }
}

/** Emit a handler result: {job_id/up_id/offset...} on success, {error} otherwise. */
function finish_or_error(array $result): never
{
    if (isset($result['error'])) {
        $status = (int) ($result['status'] ?? 400);
        unset($result['status']);
        json_out($result, $status); // may include extra fields (e.g. offset on 409)
    }
    json_out($result);
}

/**
 * POST /upload/init — start a chunked upload session.
 * Body (form): name, size, remove_audio. Returns { up_id, offset:0 }.
 */
function upload_init(array $post, array $cfg): array
{
    [$execOk, $execMsg] = check_exec_enabled();
    if (!$execOk) {
        return ['error' => $execMsg, 'status' => 503];
    }
    [$ok, $msg] = check_ffmpeg();
    if (!$ok) {
        return ['error' => $msg, 'status' => 503];
    }

    $name = (string) ($post['name'] ?? '');
    $size = (int) ($post['size'] ?? 0);
    if ($name === '' || $size <= 0) {
        return ['error' => 'Missing file information.', 'status' => 400];
    }
    $cap = (int) $cfg['max_upload_bytes'];
    if ($size > $cap) {
        return ['error' => 'File is too large. Maximum is ' . human_size($cap) . '.', 'status' => 413];
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $cfg['allowed_extensions'], true)) {
        return [
            'error'  => 'Unsupported file type. Allowed: ' . implode(', ', $cfg['allowed_extensions']) . '.',
            'status' => 415,
        ];
    }

    $upId = new_upload_id();
    $dir  = upload_dir($upId);
    if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
        return ['error' => 'Could not create upload storage.', 'status' => 500];
    }
    file_put_contents($dir . '/data.part', '');
    write_json($dir . '/meta.json', [
        'name'         => $name,
        'size'         => $size,
        'remove_audio' => !empty($post['remove_audio']),
        'created'      => time(),
    ]);

    return ['up_id' => $upId, 'offset' => 0];
}

/**
 * POST /upload/chunk?up=<id>&offset=<n> — append one chunk (raw request body).
 * Returns { offset } = the new confirmed byte count. On an offset mismatch the
 * client is out of sync; returns 409 with the server's current offset so it can
 * resume from there (this is what makes the upload resumable).
 */
function upload_chunk(array $q, array $cfg): array
{
    $upId   = (string) ($q['up'] ?? '');
    $offset = (int) ($q['offset'] ?? -1);
    if (!is_valid_job_id($upId) || !is_dir(upload_dir($upId))) {
        return ['error' => 'Upload session not found (it may have expired).', 'status' => 404];
    }
    $dir  = upload_dir($upId);
    $meta = read_json($dir . '/meta.json');
    $part = $dir . '/data.part';

    clearstatcache(true, $part);
    $current = is_file($part) ? (int) filesize($part) : 0;
    if ($offset !== $current) {
        // Out of sync — tell the client where we actually are so it can resume.
        return ['error' => 'offset_mismatch', 'offset' => $current, 'status' => 409];
    }

    $body = file_get_contents('php://input');
    if ($body === false || $body === '') {
        return ['error' => 'Empty chunk.', 'status' => 400];
    }
    $len      = strlen($body);
    $declared = (int) ($meta['size'] ?? 0);
    $cap      = (int) $cfg['max_upload_bytes'];
    if ($current + $len > $declared || $current + $len > $cap) {
        rrmdir($dir);
        return ['error' => 'Upload exceeds the declared file size.', 'status' => 413];
    }

    $fh = @fopen($part, 'ab');
    if ($fh === false) {
        return ['error' => 'Could not write chunk to storage.', 'status' => 500];
    }
    flock($fh, LOCK_EX);
    $written = fwrite($fh, $body);
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($written === false) {
        return ['error' => 'Could not write chunk to storage.', 'status' => 500];
    }
    @touch($dir . '/meta.json'); // keep the session fresh for prune_uploads()

    clearstatcache(true, $part);
    return ['offset' => (int) filesize($part)];
}

/**
 * POST /upload/finish?up=<id> — assemble the completed upload into a job.
 * Verifies the received size matches what was declared, then reuses the normal
 * job-launch path. Returns { job_id }.
 */
function upload_finish(array $q, array $cfg): array
{
    $upId = (string) ($q['up'] ?? '');
    if (!is_valid_job_id($upId) || !is_dir(upload_dir($upId))) {
        return ['error' => 'Upload session not found (it may have expired).', 'status' => 404];
    }
    [$execOk, $execMsg] = check_exec_enabled();
    if (!$execOk) {
        return ['error' => $execMsg, 'status' => 503];
    }
    [$ok, $msg] = check_ffmpeg();
    if (!$ok) {
        return ['error' => $msg, 'status' => 503];
    }

    $dir  = upload_dir($upId);
    $meta = read_json($dir . '/meta.json');
    $part = $dir . '/data.part';

    clearstatcache(true, $part);
    $size     = is_file($part) ? (int) filesize($part) : 0;
    $declared = (int) ($meta['size'] ?? 0);
    if ($size <= 0) {
        rrmdir($dir);
        return ['error' => 'The uploaded file is empty.', 'status' => 400];
    }
    if ($declared > 0 && $size !== $declared) {
        rrmdir($dir);
        return ['error' => 'Upload incomplete — please try again.', 'status' => 400];
    }
    if ($size > (int) $cfg['max_upload_bytes']) {
        rrmdir($dir);
        return ['error' => 'File is too large.', 'status' => 413];
    }

    $result = start_job_for_file(
        $part,
        (string) ($meta['name'] ?? 'video'),
        $size,
        !empty($meta['remove_audio']),
        $cfg,
        null,
        static fn (string $src, string $dst): bool => @rename($src, $dst)
    );

    // start_job_for_file renamed data.part into the job dir on success; on
    // failure it removed the job dir (taking the file with it). Either way the
    // session dir only holds meta.json now — clean it up.
    rrmdir($dir);

    // Web UI only needs the job id (status/download are session-gated).
    if (isset($result['error'])) {
        return $result;
    }
    return ['job_id' => $result['job_id']];
}

/** Launch the background worker, detached so the request returns immediately. */
function launch_worker(string $jobId): void
{
    $php    = PHP_BINARY;
    $worker = dirname(__DIR__) . '/src/worker.php';
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($jobId);

    if (stripos(PHP_OS, 'WIN') === 0) {
        // Windows: start detached.
        pclose(popen('start /B ' . $cmd . ' > NUL 2>&1', 'r'));
    } else {
        // Unix: background and fully detach from this request.
        exec($cmd . ' > /dev/null 2>&1 &');
    }
}

/** Build the status JSON payload for a job. */
function job_status_payload(string $jobId, bool $api): array
{
    if (!is_valid_job_id($jobId) || !is_dir(job_dir($jobId))) {
        return ['state' => 'not_found', 'message' => 'Job not found (it may have expired).'];
    }

    $meta  = read_json(job_dir($jobId) . '/meta.json');
    $state = read_json(state_path($jobId), ['state' => 'queued', 'message' => 'Queued…']);
    $s     = $state['state'] ?? 'queued';

    $percent = 0;
    if ($s === 'processing') {
        $percent = compute_percent($jobId, (float) ($meta['duration'] ?? 0));
    } elseif ($s === 'done') {
        $percent = 100;
    }

    $payload = [
        'state'       => $s,
        'percent'     => $percent,
        'message'     => $state['message'] ?? '',
        'input_size'  => (int) ($meta['input_size'] ?? 0),
        'output_size' => (int) ($state['output_size'] ?? 0),
    ];

    if ($s === 'error') {
        $payload['error'] = $state['message'] ?? 'Conversion failed.';
    }

    if ($s === 'done') {
        $prefix = $api ? '/api/download/' . $jobId : '/download?job=' . $jobId;
        $payload['download_url']   = $prefix;
        $payload['output_width']   = (int) ($state['output_width'] ?? 0);
        $payload['output_height']  = (int) ($state['output_height'] ?? 0);
        $payload['out_duration']   = (float) ($state['out_duration'] ?? 0);
        $payload['out_has_audio']  = (bool) ($state['out_has_audio'] ?? false);
        $payload['input_size_h']   = human_size($payload['input_size']);
        $payload['output_size_h']  = human_size($payload['output_size']);
    }

    return $payload;
}

/** Stream a finished MP4 to the client. */
function stream_download(string $jobId, bool $api): void
{
    if (!is_valid_job_id($jobId) || !is_dir(job_dir($jobId))) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'Not found';
        return;
    }
    $output = job_dir($jobId) . '/output.mp4';
    $state  = read_json(state_path($jobId));
    if (($state['state'] ?? '') !== 'done' || !is_file($output)) {
        http_response_code(409);
        header('Content-Type: text/plain');
        echo 'Not ready';
        return;
    }
    $meta = read_json(job_dir($jobId) . '/meta.json');
    $name = $meta['download_name'] ?? 'converted.mp4';

    header('Content-Type: video/mp4');
    header('Content-Length: ' . filesize($output));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');

    // Flush the file to the client before we (optionally) delete it.
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    readfile($output);
    flush();

    // Single-user tool: once the output has been downloaded there's no reason to
    // keep it. Remove the whole job directory to reclaim disk immediately.
    $cfg = load_config();
    if (!empty($cfg['delete_on_download'])) {
        rrmdir(job_dir($jobId));
    }
}

/** Map PHP upload error codes to friendly messages. */
function upload_error_message(int $code, array $cfg): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'File is too large for the server limits (see upload_max_filesize / post_max_size).';
        case UPLOAD_ERR_PARTIAL:
            return 'The upload was interrupted. Please try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'No file was uploaded.';
        case UPLOAD_ERR_NO_TMP_DIR:
        case UPLOAD_ERR_CANT_WRITE:
            return 'Server storage error while receiving the upload.';
        default:
            return 'Upload failed.';
    }
}

// ===========================================================================
// Views
// ===========================================================================

function render_login(string $error = ''): void
{
    header('Content-Type: text/html; charset=utf-8');
    $err = $error ? '<p class="err">' . htmlspecialchars($error) . '</p>' : '';
    $csrf = htmlspecialchars(csrf_token());
    echo <<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in — Video Converter</title>
<style>
  body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0}
  form{background:#1e293b;padding:2rem;border-radius:14px;width:min(90vw,340px);box-shadow:0 10px 40px rgba(0,0,0,.4)}
  h1{font-size:1.1rem;margin:0 0 1rem}
  input{width:100%;padding:.7rem;border-radius:8px;border:1px solid #334155;background:#0f172a;color:#e2e8f0;box-sizing:border-box;margin-top:.6rem}
  button{margin-top:1rem;width:100%;padding:.7rem;border:0;border-radius:8px;background:#6366f1;color:#fff;font-weight:600;cursor:pointer}
  .err{color:#f87171;font-size:.85rem}
</style></head><body>
<form method="post" action="/login">
  <h1>🔒 This converter is private</h1>
  $err
  <input type="hidden" name="csrf" value="$csrf">
  <input type="text" name="username" placeholder="Username" autocomplete="username" autofocus>
  <input type="password" name="password" placeholder="Password" autocomplete="current-password">
  <button type="submit">Sign in</button>
</form>
</body></html>
HTML;
}

function render_page(array $cfg): void
{
    header('Content-Type: text/html; charset=utf-8');
    $maxSize   = human_size((int) $cfg['max_upload_bytes']);
    $formats   = implode(', ', array_map('strtoupper', $cfg['allowed_extensions']));
    $logout    = '<a class="logout" href="/logout">Sign out</a>';
    $csrf      = csrf_token();
    require dirname(__DIR__) . '/src/view.php';
}
