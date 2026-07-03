#!/usr/bin/env php
<?php
/**
 * Generate a bcrypt hash for the admin password.
 *
 * Usage:  php bin/hash-password.php 'my-secret-password'
 *
 * Paste the output into config.php as `admin_password_hash`
 * (or set the ADMIN_PASSWORD_HASH environment variable).
 */
declare(strict_types=1);

if ($argc < 2 || $argv[1] === '') {
    fwrite(STDERR, "Usage: php bin/hash-password.php 'your-password'\n");
    exit(1);
}

echo password_hash($argv[1], PASSWORD_BCRYPT, ['cost' => 12]), PHP_EOL;
