# MOV → MP4 Converter

A small, self-contained PHP web app + JSON API that converts uploaded videos
(primarily Apple `.mov` / QuickTime) into web-optimised `.mp4` (H.264 + AAC),
with an option to strip the audio track.

It exists so a main app running on locked-down shared hosting **without FFmpeg**
can offload transcoding to a box where FFmpeg **is** available (a VPS / your own
server / Docker). Two jobs:

1. A **private** drag-and-drop web UI (login required) to convert a file by hand.
2. A **machine API** (bearer token) so another app can `POST` a `.mov` and pull
   back the `.mp4` — i.e. this app is a conversion microservice.

This deployment is **private, single-user**: the UI is behind a login and the API
is behind a separate token. Nothing is reachable unauthenticated.

---

## What it produces

- **Video:** `libx264`, `-preset medium`, `-crf 23`, `-pix_fmt yuv420p`
- **Faststart:** `-movflags +faststart` (plays before fully downloaded)
- **Resolution cap:** downscaled to ≤ 1080p wide, aspect ratio preserved, dims
  kept even: `-vf "scale='min(1920,iw)':-2"`
- **Audio:** AAC `-b:a 128k`, or **removed entirely** (`-an`) when you tick
  "Remove audio" / send `remove_audio=1`.

Inputs are validated with **ffprobe** (not just by extension), so a `.txt`
renamed to `.mov` is rejected.

---

## Requirements

- **PHP 8.1+** with `proc_open` / `exec` enabled (they must NOT be in
  `disable_functions`).
- **FFmpeg + ffprobe** on the server.

### Install FFmpeg

**Ubuntu / Debian**
```bash
sudo apt update && sudo apt install -y ffmpeg
ffmpeg -version   # confirm
```

**macOS (Homebrew)**
```bash
brew install ffmpeg
```

**Docker** — bundled automatically (see [Docker](#docker)).

---

## File layout

```
mov-mp4/
├── public/              ← webroot (point your vhost here)
│   ├── index.php        ← front controller / router
│   └── .user.ini        ← PHP upload limits for FPM/CGI
├── src/
│   ├── bootstrap.php    ← config loader + helpers
│   ├── worker.php       ← detached FFmpeg runner (one job)
│   └── view.php         ← single-page UI (inline CSS/JS, no CDNs)
├── bin/
│   ├── cleanup.php      ← cron cleanup of expired outputs
│   └── hash-password.php← generate the admin bcrypt hash
├── storage/             ← uploads/outputs/metadata (NOT web-accessible)
├── config.example.php   ← every setting, documented
├── config.php           ← your local copy (git-ignored)
├── Dockerfile
└── README.md
```

Only `public/` is ever served by the web server. `storage/` sits **outside** the
webroot and downloads are streamed only through the authenticated PHP endpoint.

---

## Configure

```bash
cp config.example.php config.php
```

Then edit `config.php`. Key settings:

| Setting | Default | Meaning |
|---|---|---|
| `admin_user` | `admin` | Web UI username |
| `admin_password_hash` | *(hash of `changeme`)* | **Change this.** bcrypt hash — see below |
| `api_token` | `''` | Static bearer token (server-to-server) |
| `convert_shared_secret` | `''` | HMAC secret for browser convert tickets — set identically in the calling app |
| `allowed_origins` | `https://webbriefai.co.uk` | CORS allow-list (comma-separate `ALLOWED_ORIGINS`); exact-match, never `*` |
| `storage_dir` | `./storage` | Where jobs live (outside webroot) |
| `retention_hours` | `12` | How long converted MP4s survive |
| `delete_on_download` | `true` | Delete an output the moment it's downloaded |
| `max_upload_bytes` | 1 GiB | App-level size cap |
| `max_concurrent` | `2` | Simultaneous conversions (rest queue) |
| `max_width` | `1920` | Resolution cap (width, px) |
| `video_crf` / `video_preset` | `23` / `medium` | Quality/speed |
| `audio_bitrate` | `128k` | AAC bitrate |
| `login_max_attempts` / `login_window_seconds` | `8` / `900` | Login rate limit |

Every setting also reads from an environment variable of the same UPPERCASE name
(handy for Docker), e.g. `API_TOKEN`, `RETENTION_HOURS`, `ADMIN_PASSWORD_HASH`.

### Set the admin password

```bash
php bin/hash-password.php 'my-strong-password'
# -> $2y$12$....  paste into config.php as admin_password_hash
```

The default hash is for the password `changeme` — **replace it before deploying.**

---

## Run locally

```bash
php -d upload_max_filesize=1024M -d post_max_size=1024M -S 127.0.0.1:8000 -t public
```

Open <http://127.0.0.1:8000>, sign in, drag a `.mov` in.

> The built-in `php -S` server does **not** read `.user.ini`, so pass the upload
> limits with `-d` as shown (or use a `php.ini`). Under real PHP-FPM/Apache the
> `.user.ini` in `public/` applies automatically.

---

## Machine / browser API

Three routes. `POST /api/convert` accepts **either** of two credentials; the
per-job routes are guarded by a **per-job token** handed back by convert.

| Route | Method | Auth | Result |
|---|---|---|---|
| `/api/convert` | POST | **ticket** `X-Convert-Ticket` **or** `Authorization: Bearer <api_token>` | `200 {job_id, job_token}` · `401` bad/expired · `413` too big · `415` not a video |
| `/api/status/<job_id>` | GET | **job token** `X-Job-Token` or `?token=` | `200 {state, percent, …}` · `401` |
| `/api/download/<job_id>` | GET | **job token** `X-Job-Token` or `?token=` | MP4 bytes, then deleted per `delete_on_download` · `401` |

Two ways to authorise a conversion:

- **Static bearer token** (`api_token`) — for trusted **server-to-server** use.
- **Short-lived HMAC ticket** (`X-Convert-Ticket`) — for a **browser** in another
  app (cross-origin). The calling app mints it from `convert_shared_secret`; the
  secret never reaches the browser.

Once a job exists, polling and downloading need **only** the `job_token` returned
by convert — not the ticket or the bearer token.

### `POST /api/convert`
multipart form: `file` (required), `remove_audio=1` (optional),
`max_output_mb=<number>` (optional, best-effort size target).

**Server-to-server (bearer):**
```bash
curl -H "Authorization: Bearer $TOKEN" \
     -F file=@clip.mov -F remove_audio=1 \
     https://converter.example.com/api/convert
# -> {"job_id":"3f9a…c2","job_token":"7be1…9d"}
```

**Browser (ticket)** — the calling app sends its frontend a ticket, which POSTs:
```js
const res = await fetch("https://converter.example.com/api/convert", {
  method: "POST",
  headers: { "X-Convert-Ticket": ticket },   // no bearer in the browser
  body: formData,                            // file [, remove_audio, max_output_mb]
});
const { job_id, job_token } = await res.json();
```

#### Ticket format (what the calling app mints)
`base64url(json_payload) . "." . base64url(hmac_sha256(base64url_payload, secret))`

Payload (JSON), signed with `CONVERT_SHARED_SECRET`:
```json
{ "scope": "convert", "exp": 1783030000, "max_bytes": 1073741824, "nonce": "…" }
```
- `scope` must be `"convert"`, `exp` is a Unix timestamp (keep it short, e.g.
  now + 5 min), `max_bytes` caps this upload, `nonce` is optional but recommended
  (a used nonce is rejected as a replay until it expires).

PHP minting example (in the calling app):
```php
$payload = ['scope'=>'convert','exp'=>time()+300,'max_bytes'=>1073741824,'nonce'=>bin2hex(random_bytes(8))];
$b64 = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
$sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, $secret, true)), '+/', '-_'), '=');
$ticket = "$b64.$sig";
```

### `GET /api/status/<job_id>`
Auth via `X-Job-Token: <job_token>` header or `?token=<job_token>`.
```bash
curl -H "X-Job-Token: $JOB_TOKEN" \
     https://converter.example.com/api/status/3f9a…c2
```
```json
{
  "state": "processing",          // queued | processing | done | error | not_found
  "percent": 65,
  "message": "Converting…",
  "input_size": 64343318,
  "output_size": 0
}
```
When `state` is `done` it also includes `download_url`, `output_width`,
`output_height`, `out_duration`, `out_has_audio`, and human-readable sizes. When
`state` is `error` it includes an `error` message.

### `GET /api/download/<job_id>`
Auth via `X-Job-Token` header or `?token=`. Streams the MP4
(`Content-Type: video/mp4`, sensible filename). With `delete_on_download` on, the
job is removed right after the download completes.
```bash
curl -H "X-Job-Token: $JOB_TOKEN" -o out.mp4 \
     https://converter.example.com/api/download/3f9a…c2
```

### CORS (browser path)
When the request `Origin` is in `allowed_origins`, every `/api/*` response carries:
```
Access-Control-Allow-Origin: <that exact origin>   (never "*")
Access-Control-Allow-Methods: GET, POST, OPTIONS
Access-Control-Allow-Headers: X-Convert-Ticket, X-Job-Token, Authorization, Content-Type
Access-Control-Max-Age: 600
```
Preflight `OPTIONS` requests are answered with these headers. Credentials
(cookies) are **not** used or allowed — auth is entirely header-based.

### End-to-end (poll pattern, server-to-server)
```bash
R=$(curl -s -H "Authorization: Bearer $TOKEN" -F file=@clip.mov \
       https://converter.example.com/api/convert)
JOB=$(echo "$R" | jq -r .job_id); JT=$(echo "$R" | jq -r .job_token)

until curl -s -H "X-Job-Token: $JT" \
        https://converter.example.com/api/status/$JOB | jq -e '.state=="done"'; do
  sleep 2
done

curl -s -H "X-Job-Token: $JT" -o clip.mp4 \
     https://converter.example.com/api/download/$JOB
```

---

## How conversion works (why it doesn't time out)

Transcoding is slow, so FFmpeg is **never** run inside the upload request:

1. `POST /convert` (or `/api/convert`) validates + stores the upload under a
   random 32-hex job id, launches `src/worker.php` **detached**, and returns the
   `job_id` immediately.
2. The worker waits for a free concurrency slot, then runs FFmpeg, writing
   machine-readable progress to `progress.txt`.
3. `GET /status` reads `progress.txt` against the source duration (from ffprobe)
   to compute a percentage.
4. The frontend polls `/status` every 1.5 s and updates the progress bar.

So the web request returns in milliseconds regardless of how long the encode
takes.

---

## Storage & cleanup (disk-friendly)

- The **source upload is deleted immediately** after conversion — on success
  **and** on failure. Sources never linger.
- Converted MP4s live for `retention_hours` (default 12), or are deleted the
  instant they're downloaded (`delete_on_download`, default on).
- **Opportunistic cleanup** runs on every request as a backstop.
- **Cron** is the primary sweep. Add this to `crontab -e` (every 15 minutes):

```cron
*/15 * * * * /usr/bin/php /path/to/mov-mp4/bin/cleanup.php >> /var/log/mov-mp4-cleanup.log 2>&1
```

The `storage/` directory must be **writable** by the PHP/web user
(e.g. `chown -R www-data:www-data storage && chmod -R 0770 storage`).

---

## Deploying on a LiteSpeed VPS

1. Put the repo somewhere outside the webroot, e.g. `/var/www/mov-mp4`.
2. Point the site's document root at `/var/www/mov-mp4/public`.
3. `cp config.example.php config.php`, set `admin_password_hash` + `api_token`.
4. Ensure `storage/` is writable by the web user (see above).
5. **Confirm `exec`/`proc_open` are enabled** (LiteSpeed/cPanel often disable
   them):
   ```bash
   php -i | grep disable_functions
   ```
   Neither `exec` nor `proc_open` may appear there. If they do, remove them from
   `disable_functions` in `php.ini` (or via the cPanel "PHP Options" /
   "Selectors" UI) and restart PHP. The app also surfaces a clear error in the UI
   if they're disabled.
6. Set the upload limits — `public/.user.ini` is included and LiteSpeed honours
   it (LSAPI reads `.user.ini`). Confirm the values are ≥ your `max_upload_bytes`:
   ```ini
   upload_max_filesize = 1024M
   post_max_size = 1024M
   max_execution_time = 120
   memory_limit = 256M
   ```
7. Add the cron line above.

---

## Docker

FFmpeg is baked into the image, so this is the painless option.

```bash
docker build -t mov-mp4 .
docker run -d -p 8080:8080 \
  -e ADMIN_USER=admin \
  -e ADMIN_PASSWORD_HASH="$(php bin/hash-password.php 'my-password')" \
  -e API_TOKEN='a-long-random-token' \
  -e MAX_UPLOAD_BYTES=1073741824 \
  -e RETENTION_HOURS=12 \
  -v mov_mp4_storage:/app/storage \
  mov-mp4
```

Open <http://localhost:8080>. Run the cleanup cron on the host against the
container, or add a cron sidecar:
```bash
docker exec <container> php /app/bin/cleanup.php
```

---

## Security notes

- **Auth on everything.** UI = session login (single admin, bcrypt hash, CSRF on
  the login form and the upload, login rate-limiting). API convert = static
  bearer token **or** a short-lived HMAC ticket; per-job status/download = a
  random per-job token. All three are independent of the human session, and
  nothing is reachable unauthenticated.
- **Tickets are short-lived and single-use.** Signed with `convert_shared_secret`
  (never exposed to the browser), scoped to `convert`, expiry-checked, and
  nonce-replay-protected. The secret is only ever on the two servers.
- **CORS is origin-locked.** Only exact origins in `allowed_origins` are echoed
  back; never `*`, and credentials are never allowed (auth is header-based).
- **No shell string interpolation.** Every FFmpeg/ffprobe invocation passes its
  arguments as an array to `proc_open` — user input is never concatenated into a
  shell command. Paths in the detached-launch path use `escapeshellarg()`.
- **Random job ids** (32 hex chars), validated against `^[a-f0-9]{32}$` on every
  request to prevent path traversal.
- **Storage outside the webroot**; downloads only via the authenticated PHP
  endpoint (never a direct file URL).
- **ffprobe validation** rejects anything that isn't genuinely a video, with a
  friendly message.
- **FFmpeg failures** capture stderr to a per-job log (`ffmpeg.stderr.log`); the
  user only ever sees a human message, never a raw command line.
- **Concurrency cap** (`max_concurrent`) keeps the box from being overwhelmed;
  excess jobs queue.
- Put it behind **HTTPS** in production (the session cookie and bearer token are
  sensitive).

---

## Acceptance checks (all verified)

- ✅ A real 2560×1440 ProRes `.mov` converts to a playable H.264/AAC MP4,
  downscaled to 1920×1080, `yuv420p`, faststart (moov before mdat).
- ✅ "Remove audio" produces an MP4 with **no** audio stream (confirmed by
  ffprobe).
- ✅ Large file converts without the request timing out — the POST returns a
  `job_id` in milliseconds and the progress bar advances 0 → 100 %.
- ✅ Non-video uploads, disallowed extensions, and oversized files are rejected
  with clear messages (`400` / `413`).
- ✅ Missing FFmpeg and disabled `exec`/`proc_open` produce a clear `503` message
  instead of a cryptic failure.
- ✅ The API works end-to-end via curl with the bearer token; wrong/absent tokens
  get `401`.
- ✅ Browser path: a valid HMAC ticket authorises convert; expired, tampered,
  wrong-secret, and replayed-nonce tickets all get `401`; the ticket's
  `max_bytes` caps the upload (`413`).
- ✅ `job_token` is required for status/download (`401` without it; works via
  `X-Job-Token` header and `?token=`).
- ✅ CORS preflight returns the exact allow-listed origin (never `*`); a
  disallowed origin gets no allow-origin header.
- ✅ `max_output_mb` best-effort targeting produces a valid MP4 under the target.
- ✅ Source deleted immediately post-conversion; output deleted on download;
  cron cleanup reaps expired outputs.

---

## Non-goals

No accounts beyond the single admin, no database, no history UI, no
trimming/filters/watermarks. Just format conversion + optional audio strip.
Jobs are ephemeral. This app assumes FFmpeg is present — it does not try to run
without it.
