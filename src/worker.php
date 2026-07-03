<?php
/**
 * Background worker: runs FFmpeg for a single job.
 *
 * Invoked detached by the web front controller:
 *   php src/worker.php <jobId>
 *
 * It reads meta.json (written by the front controller), waits for a free
 * concurrency slot, runs ffmpeg (writing machine-readable progress to
 * progress.txt), then marks the job done or error in state.json.
 */
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$jobId = $argv[1] ?? '';
if (!is_valid_job_id($jobId) || !is_dir(job_dir($jobId))) {
    fwrite(STDERR, "Invalid or unknown job id\n");
    exit(1);
}

$cfg  = load_config();
$dir  = job_dir($jobId);
$meta = read_json($dir . '/meta.json');

if (!$meta) {
    set_state($jobId, ['state' => 'error', 'message' => 'Job metadata missing.']);
    exit(1);
}

$inputPath  = $dir . '/' . $meta['input_name'];
$outputPath = $dir . '/output.mp4';
$duration   = (float) ($meta['duration'] ?? 0);
$removeAudio = (bool) ($meta['remove_audio'] ?? false);

// ---------------------------------------------------------------------------
// Concurrency guard: wait for a free slot.
// ---------------------------------------------------------------------------
$maxConcurrent = max(1, (int) $cfg['max_concurrent']);

/** Count how many jobs are currently in the 'processing' state. */
$countProcessing = static function (): int {
    $n = 0;
    foreach (glob(storage_dir() . '/jobs/*', GLOB_ONLYDIR) ?: [] as $d) {
        $s = read_json($d . '/state.json');
        if (($s['state'] ?? '') === 'processing') {
            $n++;
        }
    }
    return $n;
};

// Wait (up to a generous cap) for a slot. Poll every 2s.
$waited = 0;
while ($countProcessing() >= $maxConcurrent) {
    set_state($jobId, ['state' => 'queued', 'message' => 'Waiting for a free conversion slot…']);
    sleep(2);
    $waited += 2;
    if ($waited > 3600) { // 1h ceiling — should never hit in practice
        set_state($jobId, ['state' => 'error', 'message' => 'Timed out waiting in the queue.']);
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// Build the ffmpeg command as an argument array (no shell interpolation).
// ---------------------------------------------------------------------------
set_state($jobId, ['state' => 'processing', 'message' => 'Converting…']);

$maxWidth = (int) $cfg['max_width'];
$scale    = "scale='min({$maxWidth},iw)':-2";
$audioKbps = $removeAudio ? 0 : (int) $cfg['audio_bitrate']; // '128k' -> 128

// Best-effort output size targeting: if the caller asked for a max output size
// (and we know the duration), switch from constant-quality (CRF) to a capped
// bitrate that aims to land under the target. Otherwise use CRF.
$maxOutputMb = (float) ($meta['max_output_mb'] ?? 0);
$rateArgs = ['-crf', (string) $cfg['video_crf']];
if ($maxOutputMb > 0 && $duration > 0) {
    // MB -> kilobits/sec (k = 1000), keep 8% headroom, reserve the audio budget.
    $totalKbps = ($maxOutputMb * 8388.608) / $duration;
    $videoKbps = (int) max(150, floor($totalKbps * 0.92) - $audioKbps);
    $rateArgs = [
        '-b:v', $videoKbps . 'k',
        '-maxrate', $videoKbps . 'k',
        '-bufsize', (2 * $videoKbps) . 'k',
    ];
}

$args = array_merge([
    $cfg['ffmpeg'],
    '-nostdin',
    '-y',
    '-i', $inputPath,
    '-vf', $scale,
    '-c:v', 'libx264',
    '-preset', (string) $cfg['video_preset'],
], $rateArgs, [
    '-pix_fmt', 'yuv420p',
    '-movflags', '+faststart',
]);

if ($removeAudio) {
    $args[] = '-an';
} else {
    array_push($args, '-c:a', 'aac', '-b:a', (string) $cfg['audio_bitrate']);
}

// Machine-readable progress for the /status endpoint.
$args[] = '-progress';
$args[] = $dir . '/progress.txt';
$args[] = $outputPath;

// ---------------------------------------------------------------------------
// Run it. Capture stderr for diagnostics (never shown raw to the user).
// ---------------------------------------------------------------------------
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $dir . '/ffmpeg.stdout.log', 'w'],
    2 => ['file', $dir . '/ffmpeg.stderr.log', 'w'],
];

$proc = proc_open($args, $descriptors, $pipes);
if (!is_resource($proc)) {
    set_state($jobId, ['state' => 'error', 'message' => 'Could not start the converter.']);
    exit(1);
}
fclose($pipes[0]);
$exit = proc_close($proc);

// ---------------------------------------------------------------------------
// Finalise.
// ---------------------------------------------------------------------------
if ($exit !== 0 || !is_file($outputPath) || filesize($outputPath) === 0) {
    set_state($jobId, [
        'state'   => 'error',
        'message' => 'Conversion failed. The file may be corrupt or in an unsupported format.',
    ]);
    @unlink($outputPath);
    delete_source($jobId); // never keep the source around after a failure
    exit(1);
}

// Success: drop the source upload immediately to save disk.
delete_source($jobId);

// Probe the output for the result panel (duration / resolution).
$outProbe   = probe_media($outputPath);
$outputSize = filesize($outputPath);

set_state($jobId, [
    'state'        => 'done',
    'message'      => 'Done.',
    'output_size'  => $outputSize,
    'output_width' => $outProbe['width'] ?? 0,
    'output_height'=> $outProbe['height'] ?? 0,
    'out_duration' => round($outProbe['duration'] ?? $duration, 2),
    'out_has_audio'=> $outProbe['has_audio'] ?? false,
]);

exit(0);
