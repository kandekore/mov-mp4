<?php
/**
 * MOV -> MP4 converter — configuration.
 *
 * Copy this file to `config.php` and edit the values below.
 * `config.php` is git-ignored so your secrets never get committed.
 *
 * Every setting can also be overridden with an environment variable of the
 * same name (handy for Docker) — see the getenv() fallbacks below.
 *
 * This tool is PRIVATE / single-user: the web UI is behind a login and the
 * machine API is behind a separate bearer token. Nothing is reachable
 * unauthenticated, so set BOTH the admin credentials and the api_token.
 */

return [
    // ---------------------------------------------------------------------
    // FFmpeg binaries
    // ---------------------------------------------------------------------
    // Paths to the ffmpeg / ffprobe executables. Defaults assume they are on
    // the system PATH. On macOS/Homebrew this is often /opt/homebrew/bin/ffmpeg.
    'ffmpeg'  => getenv('FFMPEG_BIN')  ?: 'ffmpeg',
    'ffprobe' => getenv('FFPROBE_BIN') ?: 'ffprobe',

    // ---------------------------------------------------------------------
    // Web UI login (human, single admin user)
    // ---------------------------------------------------------------------
    // Username for the web UI.
    'admin_user' => getenv('ADMIN_USER') ?: 'admin',
    // BCRYPT hash of the admin password. NEVER store the plaintext here.
    // Generate one with:  php bin/hash-password.php 'your-password'
    // (The default hash below is for the password "changeme" — REPLACE IT.)
    'admin_password_hash' => getenv('ADMIN_PASSWORD_HASH')
        ?: '$2y$12$7tQzAOf5GE.m4/6zwMyReOJKbLl.RpU1Jd.I34WhQhmUQQi1qtwPa',

    // ---------------------------------------------------------------------
    // Machine API (separate from the human login)
    // ---------------------------------------------------------------------
    // Shared secret for the JSON API. Clients send `Authorization: Bearer <token>`.
    // Leave empty ('') to DISABLE the static-bearer path (tickets still work).
    'api_token' => getenv('API_TOKEN') ?: '',

    // ---------------------------------------------------------------------
    // Browser path: short-lived HMAC tickets (for another app's frontend)
    // ---------------------------------------------------------------------
    // Shared secret used to sign/verify convert tickets. Set the SAME random
    // string here and in the calling app (e.g. Brief Builder). Leave '' to
    // disable the ticket path entirely.
    'convert_shared_secret' => getenv('CONVERT_SHARED_SECRET') ?: '',

    // Origins allowed to call the API from a browser (CORS). Comma-separate the
    // ALLOWED_ORIGINS env var, or edit the array. Exact-match, never "*".
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', getenv('ALLOWED_ORIGINS') ?: 'https://webbriefai.co.uk')
    ))),

    // ---------------------------------------------------------------------
    // Storage
    // ---------------------------------------------------------------------
    // Where uploads, outputs and job metadata live. MUST NOT be web-accessible.
    // Defaults to ./storage next to this file (i.e. outside the public/ webroot).
    'storage_dir' => getenv('STORAGE_DIR') ?: __DIR__ . '/storage',

    // ---------------------------------------------------------------------
    // Storage cleanup (tight on disk — be aggressive)
    // ---------------------------------------------------------------------
    // Source uploads are ALWAYS deleted immediately after conversion (success
    // or failure) regardless of these settings.
    //
    // How long converted MP4s survive before the cleanup sweep removes them.
    'retention_hours' => (int) (getenv('RETENTION_HOURS') ?: 12),
    // Delete an output the moment it is downloaded (single-user; no need to keep).
    // (Uses !== false so DELETE_ON_DOWNLOAD=0/false is respected, not coerced.)
    'delete_on_download' => filter_var(
        (getenv('DELETE_ON_DOWNLOAD') !== false ? getenv('DELETE_ON_DOWNLOAD') : 'true'),
        FILTER_VALIDATE_BOOL
    ),

    // ---------------------------------------------------------------------
    // Limits
    // ---------------------------------------------------------------------
    // Max upload size in bytes. Also enforce this in .user.ini / php.ini
    // (upload_max_filesize, post_max_size) — this is the app-level guard.
    'max_upload_bytes' => (int) (getenv('MAX_UPLOAD_BYTES') ?: 1024 * 1024 * 1024), // 1 GiB

    // How many FFmpeg conversions may run at the same time. Extra jobs queue.
    'max_concurrent' => (int) (getenv('MAX_CONCURRENT') ?: 2),

    // Login rate limiting: max failed attempts per IP within the window, and
    // the window length in seconds.
    'login_max_attempts' => (int) (getenv('LOGIN_MAX_ATTEMPTS') ?: 8),
    'login_window_seconds' => (int) (getenv('LOGIN_WINDOW_SECONDS') ?: 900), // 15 min

    // ---------------------------------------------------------------------
    // Input formats
    // ---------------------------------------------------------------------
    // Allowed input extensions. The real validation is done by ffprobe; this is
    // a first-pass filter only.
    'allowed_extensions' => ['mov', 'mp4', 'm4v', 'webm', 'avi', 'mkv', 'mpeg', 'mpg', 'qt'],

    // ---------------------------------------------------------------------
    // Encoding
    // ---------------------------------------------------------------------
    'video_crf'    => (string) (getenv('VIDEO_CRF') ?: '23'),
    'video_preset' => getenv('VIDEO_PRESET') ?: 'medium',
    'audio_bitrate'=> getenv('AUDIO_BITRATE') ?: '128k',
    // Cap the width to this many pixels, preserving aspect ratio. 1920 = 1080p.
    'max_width'    => (int) (getenv('MAX_WIDTH') ?: 1920),
];
