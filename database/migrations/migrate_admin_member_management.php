<?php
/**
 * Adds Admin Member Management audit columns and safe deactivation metadata.
 * Idempotent & non-destructive: preserves all historical users, wallets, commissions,
 * transactions, withdrawals, and compensation_audit_log records.
 *
 * Usage:
 *   php database/migrations/migrate_admin_member_management.php
 *   php database/migrations/migrate_admin_member_management.php --rollback
 */
require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pdo = db();
$rollback = in_array('--rollback', $argv ?? [], true);

if ($rollback) {
    fwrite(STDOUT, "Rolling back admin member management migration (preserving all historical rows)...\n");
    $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['deactivation_reason', 'deactivated_by', 'deactivated_at'] as $col) {
        if (in_array($col, $userCols, true)) {
            $pdo->exec("ALTER TABLE users DROP COLUMN `$col`");
            fwrite(STDOUT, "Dropped users.$col.\n");
        }
    }

    $hasAudit = (bool) $pdo->query("SHOW TABLES LIKE 'compensation_audit_log'")->fetchColumn();
    if ($hasAudit) {
        $hasIdx = (bool) $pdo->query("SHOW INDEX FROM compensation_audit_log WHERE Key_name = 'idx_comp_audit_target'")->fetchAll();
        if ($hasIdx) {
            $pdo->exec('ALTER TABLE compensation_audit_log DROP INDEX idx_comp_audit_target');
        }
        $auditCols = $pdo->query('SHOW COLUMNS FROM compensation_audit_log')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['reason', 'entity_id', 'entity_type', 'target_user_id'] as $col) {
            if (in_array($col, $auditCols, true)) {
                $pdo->exec("ALTER TABLE compensation_audit_log DROP COLUMN `$col`");
                fwrite(STDOUT, "Dropped compensation_audit_log.$col.\n");
            }
        }
    }

    fwrite(STDOUT, "Rollback complete.\n");
    exit(0);
}

// 1. Add deactivation metadata columns to users (reusing existing status ENUM)
$userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('deactivated_at', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN deactivated_at DATETIME NULL AFTER status');
    fwrite(STDOUT, "Added users.deactivated_at.\n");
}
if (!in_array('deactivated_by', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN deactivated_by INT UNSIGNED NULL AFTER deactivated_at');
    fwrite(STDOUT, "Added users.deactivated_by.\n");
}
if (!in_array('deactivation_reason', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN deactivation_reason VARCHAR(255) NULL AFTER deactivated_by');
    fwrite(STDOUT, "Added users.deactivation_reason.\n");
}

// 2. Ensure compensation_audit_log exists and add structured admin audit columns
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS compensation_audit_log (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      admin_user_id INT UNSIGNED NOT NULL,
      action_type VARCHAR(60) NOT NULL,
      target_key VARCHAR(80) NOT NULL,
      before_json TEXT NULL,
      after_json TEXT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_comp_audit_admin (admin_user_id),
      KEY idx_comp_audit_action (action_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$auditCols = $pdo->query('SHOW COLUMNS FROM compensation_audit_log')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('target_user_id', $auditCols, true)) {
    $pdo->exec('ALTER TABLE compensation_audit_log ADD COLUMN target_user_id INT UNSIGNED NULL AFTER admin_user_id');
    fwrite(STDOUT, "Added compensation_audit_log.target_user_id.\n");
}
if (!in_array('entity_type', $auditCols, true)) {
    $pdo->exec("ALTER TABLE compensation_audit_log ADD COLUMN entity_type VARCHAR(40) NOT NULL DEFAULT '' AFTER action_type");
    fwrite(STDOUT, "Added compensation_audit_log.entity_type.\n");
}
if (!in_array('entity_id', $auditCols, true)) {
    $pdo->exec("ALTER TABLE compensation_audit_log ADD COLUMN entity_id VARCHAR(60) NOT NULL DEFAULT '' AFTER entity_type");
    fwrite(STDOUT, "Added compensation_audit_log.entity_id.\n");
}
if (!in_array('reason', $auditCols, true)) {
    $pdo->exec("ALTER TABLE compensation_audit_log ADD COLUMN reason VARCHAR(255) NOT NULL DEFAULT '' AFTER after_json");
    fwrite(STDOUT, "Added compensation_audit_log.reason.\n");
}
$hasTargetIdx = (bool) $pdo->query("SHOW INDEX FROM compensation_audit_log WHERE Key_name = 'idx_comp_audit_target'")->fetchAll();
if (!$hasTargetIdx) {
    $pdo->exec('ALTER TABLE compensation_audit_log ADD KEY idx_comp_audit_target (target_user_id)');
    fwrite(STDOUT, "Added idx_comp_audit_target.\n");
}

fwrite(STDOUT, "Admin member management migration complete.\n");
