#!/usr/bin/env php
<?php
/**
 * Delete expired jobs (outputs + progress/metadata/state files) older than
 * RETENTION_HOURS. Source uploads are already removed by the worker right after
 * conversion, so this mostly reaps finished MP4s and abandoned jobs.
 *
 * Run from cron every ~15 minutes (see README for the exact crontab line).
 *
 * Safe to run by hand too:
 *   php bin/cleanup.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$removed = cleanup_old_jobs();
$cfg = load_config();
$stamp = date('Y-m-d H:i:s');
echo "[$stamp] cleanup: removed {$removed} expired job(s) (retention {$cfg['retention_hours']}h)\n";
