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
    // Safe rollback: retain additive audit and deactivation schema/columns so real
    // administrative history (reasons, target_user_id, entity_type, entity_id, previous_status)
    // is never destroyed during an ordinary code rollback.
    fwrite(STDOUT, "Safe rollback complete: additive audit and deactivation schema retained to preserve administrative history.\n");
    exit(0);
}

// 1. Add deactivation metadata columns to users (reusing existing status ENUM)
$userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('previous_status', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN previous_status VARCHAR(20) NULL AFTER status');
    fwrite(STDOUT, "Added users.previous_status.\n");
}
if (!in_array('deactivated_at', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN deactivated_at DATETIME NULL AFTER previous_status');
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

// 3. Ensure independent monthly_pv_ledger table exists (without creating/altering monthly award tables)
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS monthly_pv_ledger (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      period_ym CHAR(7) NOT NULL,
      left_pv INT UNSIGNED NOT NULL DEFAULT 0,
      right_pv INT UNSIGNED NOT NULL DEFAULT 0,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_monthly_pv_user_period (user_id, period_ym),
      KEY idx_monthly_pv_period (period_ym)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
fwrite(STDOUT, "Ensured monthly_pv_ledger table.\n");

fwrite(STDOUT, "Admin member management migration complete.\n");
