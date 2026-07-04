<?php
/**
 * Shared bootstrap: loads config, defines helpers used by both the web
 * front controller and the background worker.
 */
declare(strict_types=1);

/** Load configuration (config.php, falling back to the example). */
function load_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $root = dirname(__DIR__);
    $file = is_file($root . '/config.php') ? $root . '/config.php' : $root . '/config.example.php';
    $config = require $file;
    return $config;
}

/** Absolute path to the storage directory, created if missing. */
function storage_dir(): string
{
    $cfg = load_config();
    $dir = $cfg['storage_dir'];
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $jobs = $dir . '/jobs';
    if (!is_dir($jobs)) {
        @mkdir($jobs, 0770, true);
    }
    return $dir;
}

/** Directory holding a single job's files. */
function job_dir(string $jobId): string
{
    return storage_dir() . '/jobs/' . $jobId;
}

/** Root directory holding in-progress chunked uploads, created if missing. */
function uploads_dir(): string
{
    $dir = storage_dir() . '/uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return $dir;
}

/** Directory holding a single in-progress upload's part file + meta. */
function upload_dir(string $upId): string
{
    return uploads_dir() . '/' . $upId;
}

/** Generate a random 32-char hex upload-session id (validated by is_valid_job_id). */
function new_upload_id(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Delete abandoned chunked-upload sessions older than the given age (default 2h).
 * Cheap enough to run opportunistically alongside cleanup_old_jobs().
 */
function prune_uploads(int $maxAgeSeconds = 7200): void
{
    $now = time();
    foreach (glob(uploads_dir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $marker = is_file($dir . '/meta.json') ? $dir . '/meta.json' : $dir;
        if ($now - filemtime($marker) > $maxAgeSeconds) {
            rrmdir($dir);
        }
    }
}

/** Validate that a job id looks like our 32-hex-char ids (prevents path traversal). */
function is_valid_job_id(string $id): bool
{
    return (bool) preg_match('/^[a-f0-9]{32}$/', $id);
}

/** Generate a random 32-char hex job id. */
function new_job_id(): string
{
    return bin2hex(random_bytes(16));
}

/** Generate a random 32-char hex per-job token (for status/download auth). */
function new_job_token(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Read a request header case-insensitively (works under php -S, FPM, Apache).
 */
function request_header(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return (string) $_SERVER[$key];
    }
    if (function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return (string) $v;
            }
        }
    }
    return '';
}

/**
 * Verify a short-lived HMAC convert ticket. Returns the decoded payload array
 * if valid (correct signature, scope=convert, not expired), or null otherwise.
 *
 * Ticket format:  base64url(json_payload) . "." . base64url(hmac_sha256(b64, secret))
 */
function verify_ticket(string $ticket, string $secret): ?array
{
    if ($secret === '' || $ticket === '') {
        return null;
    }
    $parts = explode('.', $ticket);
    if (count($parts) !== 2) {
        return null;
    }
    [$b64, $sig] = $parts;
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $json = base64_decode(strtr($b64, '-_', '+/'), true);
    if ($json === false) {
        return null;
    }
    $payload = json_decode($json, true);
    if (!is_array($payload) || ($payload['scope'] ?? '') !== 'convert') {
        return null;
    }
    if ((int) ($payload['exp'] ?? 0) < time()) {
        return null;
    }
    return $payload;
}

// ---------------------------------------------------------------------------
// Ticket nonce store (replay protection)
// ---------------------------------------------------------------------------

function nonce_dir(): string
{
    $dir = storage_dir() . '/nonces';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return $dir;
}

/** Has this ticket nonce already been used (within its validity window)? */
function nonce_seen(string $nonce): bool
{
    $f = nonce_dir() . '/' . hash('sha256', $nonce) . '.json';
    if (!is_file($f)) {
        return false;
    }
    $rec = read_json($f);
    if ((int) ($rec['exp'] ?? 0) < time()) {
        @unlink($f);
        return false;
    }
    return true;
}

/** Record a used nonce, remembered until its expiry. */
function nonce_record(string $nonce, int $exp): void
{
    write_json(nonce_dir() . '/' . hash('sha256', $nonce) . '.json', ['exp' => $exp]);
}

/** Delete nonce records whose expiry has passed. */
function prune_nonces(): void
{
    $now = time();
    foreach (glob(nonce_dir() . '/*.json') ?: [] as $f) {
        $rec = read_json($f);
        if ((int) ($rec['exp'] ?? 0) < $now) {
            @unlink($f);
        }
    }
}

/** Atomically write JSON to a file. */
function write_json(string $path, array $data): void
{
    $tmp = $path . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($tmp, $path);
}

/** Read a JSON file, or return $default if missing/invalid. */
function read_json(string $path, array $default = []): array
{
    if (!is_file($path)) {
        return $default;
    }
    $raw = file_get_contents($path);
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

/** Path to a job's state file. */
function state_path(string $jobId): string
{
    return job_dir($jobId) . '/state.json';
}

/** Update a job's state file (merges into the existing state). */
function set_state(string $jobId, array $patch): void
{
    $state = read_json(state_path($jobId));
    write_json(state_path($jobId), array_merge($state, $patch));
}

/**
 * Run a command safely (args passed as an array — never interpolated into a
 * shell string). Returns [exitCode, stdout, stderr].
 */
function run_command(array $args): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($args, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return [-1, '', 'Failed to start process'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $stdout ?: '', $stderr ?: ''];
}

/** Check that ffmpeg and ffprobe are runnable. Returns [ok, message]. */
function check_ffmpeg(): array
{
    $cfg = load_config();
    foreach (['ffmpeg' => $cfg['ffmpeg'], 'ffprobe' => $cfg['ffprobe']] as $name => $bin) {
        [$code] = run_command([$bin, '-version']);
        if ($code !== 0) {
            return [false, "Cannot run '$name' (configured as '$bin'). Is FFmpeg installed and on the PATH?"];
        }
    }
    return [true, 'ok'];
}

/**
 * Probe a media file with ffprobe. Returns an associative array with keys:
 * is_video (bool), duration (float seconds), width, height, has_audio (bool).
 * Returns null if ffprobe cannot parse it as media at all.
 */
function probe_media(string $path): ?array
{
    $cfg = load_config();
    [$code, $out] = run_command([
        $cfg['ffprobe'],
        '-v', 'error',
        '-print_format', 'json',
        '-show_format',
        '-show_streams',
        $path,
    ]);
    if ($code !== 0) {
        return null;
    }
    $data = json_decode($out, true);
    if (!is_array($data) || empty($data['streams'])) {
        return null;
    }
    $isVideo = false;
    $hasAudio = false;
    $width = 0;
    $height = 0;
    foreach ($data['streams'] as $stream) {
        $type = $stream['codec_type'] ?? '';
        if ($type === 'video') {
            // Ignore attached cover-art / thumbnail "video" streams.
            $disp = $stream['disposition']['attached_pic'] ?? 0;
            if ($disp) {
                continue;
            }
            $isVideo = true;
            $width = (int) ($stream['width'] ?? 0);
            $height = (int) ($stream['height'] ?? 0);
        } elseif ($type === 'audio') {
            $hasAudio = true;
        }
    }
    $duration = (float) ($data['format']['duration'] ?? 0);
    return [
        'is_video'  => $isVideo,
        'duration'  => $duration,
        'width'     => $width,
        'height'    => $height,
        'has_audio' => $hasAudio,
    ];
}

/** Human-readable byte size. */
function human_size(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $n = (float) $bytes;
    while ($n >= 1024 && $i < count($units) - 1) {
        $n /= 1024;
        $i++;
    }
    return ($i === 0 ? (string) $bytes : number_format($n, 1)) . ' ' . $units[$i];
}

/**
 * Delete jobs older than the configured retention window. Cheap enough to run
 * opportunistically on each request; also called by bin/cleanup.php from cron.
 * Returns the number of job directories removed.
 */
function cleanup_old_jobs(): int
{
    $cfg = load_config();
    $ttl = max(1, $cfg['retention_hours']) * 3600;
    $jobsRoot = storage_dir() . '/jobs';
    $now = time();
    $removed = 0;
    foreach (glob($jobsRoot . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        // Use the state file mtime, falling back to the directory mtime.
        $marker = is_file($dir . '/state.json') ? $dir . '/state.json' : $dir;
        if ($now - filemtime($marker) > $ttl) {
            rrmdir($dir);
            $removed++;
        }
    }
    // Also prune stale login rate-limit records, used-ticket nonces, and any
    // abandoned partial chunked uploads.
    prune_rate_limits();
    prune_nonces();
    prune_uploads();
    return $removed;
}

/**
 * Delete a job's source upload (the input.* file). Called by the worker as soon
 * as conversion finishes — success or failure — so sources never linger.
 */
function delete_source(string $jobId): void
{
    foreach (glob(job_dir($jobId) . '/input.*') ?: [] as $f) {
        @unlink($f);
    }
}

/** Recursively remove a directory. */
function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

/**
 * Compute live progress percent (0-100) for a processing job by reading the
 * ffmpeg -progress file and comparing against the known source duration.
 */
function compute_percent(string $jobId, float $duration): int
{
    if ($duration <= 0) {
        return 0;
    }
    $progressFile = job_dir($jobId) . '/progress.txt';
    if (!is_file($progressFile)) {
        return 0;
    }
    $raw = file_get_contents($progressFile);
    if ($raw === false || $raw === '') {
        return 0;
    }
    // Parse the last out_time_us / out_time_ms value ffmpeg wrote.
    $outUs = null;
    if (preg_match_all('/out_time_us=(\d+)/', $raw, $m)) {
        $outUs = (int) end($m[1]);
    } elseif (preg_match_all('/out_time_ms=(\d+)/', $raw, $m)) {
        // Older ffmpeg mislabels this as _ms but the value is microseconds.
        $outUs = (int) end($m[1]);
    }
    if ($outUs === null) {
        return 0;
    }
    $seconds = $outUs / 1_000_000;
    $pct = (int) floor(($seconds / $duration) * 100);
    // Cap at 99 until the worker marks the job done.
    return max(0, min(99, $pct));
}

// ---------------------------------------------------------------------------
// Runtime capability check (LiteSpeed / shared-host disable_functions guard)
// ---------------------------------------------------------------------------

/** Confirm the functions we need to launch the worker are not disabled. */
function check_exec_enabled(): array
{
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    foreach (['proc_open', 'exec'] as $fn) {
        if (!function_exists($fn) || in_array($fn, $disabled, true)) {
            return [false, "PHP function '$fn' is disabled. Enable it in php.ini (remove it from disable_functions) — the converter needs it to run FFmpeg."];
        }
    }
    return [true, 'ok'];
}

// ---------------------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------------------

/** Return the session CSRF token, creating one if needed. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

/** Constant-time CSRF check. */
function csrf_valid(?string $token): bool
{
    return !empty($_SESSION['csrf']) && is_string($token) && hash_equals($_SESSION['csrf'], $token);
}

// ---------------------------------------------------------------------------
// Login rate limiting (per client IP, file-backed)
// ---------------------------------------------------------------------------

function rate_limit_dir(): string
{
    $dir = storage_dir() . '/ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return $dir;
}

function rate_limit_file(string $ip): string
{
    return rate_limit_dir() . '/' . hash('sha256', $ip) . '.json';
}

/**
 * Is this IP allowed another login attempt? Returns [allowed, retryAfterSeconds].
 */
function login_allowed(string $ip): array
{
    $cfg = load_config();
    $rec = read_json(rate_limit_file($ip));
    $window = max(1, (int) $cfg['login_window_seconds']);
    $now = time();
    if (($rec['count'] ?? 0) >= (int) $cfg['login_max_attempts']
        && ($now - (int) ($rec['first'] ?? 0)) < $window) {
        return [false, $window - ($now - (int) $rec['first'])];
    }
    return [true, 0];
}

/** Record a failed login attempt for this IP. */
function login_fail(string $ip): void
{
    $cfg = load_config();
    $file = rate_limit_file($ip);
    $rec = read_json($file);
    $window = max(1, (int) $cfg['login_window_seconds']);
    $now = time();
    if (($now - (int) ($rec['first'] ?? 0)) >= $window) {
        $rec = ['first' => $now, 'count' => 0]; // window expired; reset
    }
    $rec['first'] = $rec['first'] ?? $now;
    $rec['count'] = ($rec['count'] ?? 0) + 1;
    write_json($file, $rec);
}

/** Clear an IP's failed-attempt record after a successful login. */
function login_reset(string $ip): void
{
    @unlink(rate_limit_file($ip));
}

/** Delete rate-limit records whose window has fully elapsed. */
function prune_rate_limits(): void
{
    $cfg = load_config();
    $window = max(1, (int) $cfg['login_window_seconds']);
    $now = time();
    foreach (glob(rate_limit_dir() . '/*.json') ?: [] as $f) {
        $rec = read_json($f);
        if (($now - (int) ($rec['first'] ?? 0)) >= $window) {
            @unlink($f);
        }
    }
}

/** Best-effort client IP. */
function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}
