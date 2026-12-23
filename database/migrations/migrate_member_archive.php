<?php
/**
 * Adds safe member archive metadata columns to users.
 * Idempotent & non-destructive: preserves all historical users, financial,
 * commission, withdrawal, and audit records.
 *
 * Usage:
 *   php database/migrations/migrate_member_archive.php
 *   php database/migrations/migrate_member_archive.php --rollback
 */
require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pdo = db();
$rollback = in_array('--rollback', $argv ?? [], true);

if ($rollback) {
    fwrite(STDOUT, "Safe rollback complete: additive archive metadata columns retained to preserve administrative history.\n");
    exit(0);
}

$userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('archived_at', $userCols, true)) {
    $after = in_array('deactivation_reason', $userCols, true) ? ' AFTER deactivation_reason' : ' AFTER status';
    $pdo->exec('ALTER TABLE users ADD COLUMN archived_at DATETIME NULL' . $after);
    fwrite(STDOUT, "Added users.archived_at.\n");
}
if (!in_array('archived_by', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN archived_by INT UNSIGNED NULL AFTER archived_at');
    fwrite(STDOUT, "Added users.archived_by.\n");
}
if (!in_array('archive_reason', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN archive_reason VARCHAR(255) NULL AFTER archived_by');
    fwrite(STDOUT, "Added users.archive_reason.\n");
}

fwrite(STDOUT, "Member archive migration complete.\n");
