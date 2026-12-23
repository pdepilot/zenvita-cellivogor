<?php
/**
 * Idempotent migration for:
 * 1. registration_payments.placement_code (Placement ID binding)
 * 2. friday_withdrawal_batches + friday_withdrawal_items (Automated Friday withdrawals)
 * 3. withdrawals additive columns (source_type, batch_date, gross_amount, fee_amount, net_amount)
 *
 * CLI-only. Safe to run repeatedly.
 * Rollback (--rollback) preserves all financial, withdrawal, and batch history.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

$rollback = in_array('--rollback', $argv ?? [], true);
$pdo = db();

$hasTable = static function (PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
};

$hasColumn = static function (PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
    $stmt->execute([$column]);
    return (bool) $stmt->fetch();
};

$hasIndex = static function (PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = ?");
    $stmt->execute([$index]);
    return (bool) $stmt->fetch();
};

if ($rollback) {
    echo "Rollback requested: additive Friday withdrawal tables/columns and placement_code are preserved to protect financial & audit history.\n";
    exit(0);
}

if ($hasTable($pdo, 'registration_payments') && !$hasColumn($pdo, 'registration_payments', 'placement_code')) {
    $pdo->exec("ALTER TABLE registration_payments ADD COLUMN placement_code VARCHAR(80) NOT NULL DEFAULT '' AFTER sponsor_code");
    echo "Added registration_payments.placement_code.\n";
}

if (!$hasTable($pdo, 'friday_withdrawal_batches')) {
    $pdo->exec(
        "CREATE TABLE friday_withdrawal_batches (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            batch_date DATE NOT NULL,
            status ENUM('running','completed','completed_with_errors','failed') NOT NULL DEFAULT 'running',
            total_candidates INT UNSIGNED NOT NULL DEFAULT 0,
            processed_count INT UNSIGNED NOT NULL DEFAULT 0,
            skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
            failed_count INT UNSIGNED NOT NULL DEFAULT 0,
            total_gross_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            total_fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            total_net_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            total_cash_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            total_reserved_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            started_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            notes VARCHAR(255) NULL,
            UNIQUE KEY uq_friday_batch_date (batch_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    echo "Created friday_withdrawal_batches.\n";
}

if (!$hasTable($pdo, 'friday_withdrawal_items')) {
    $pdo->exec(
        "CREATE TABLE friday_withdrawal_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            batch_id INT UNSIGNED NOT NULL,
            batch_date DATE NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            payer_user_id INT UNSIGNED NOT NULL,
            gross_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            net_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            cash_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            reserved_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            withdrawal_id INT UNSIGNED NULL,
            status ENUM('Pending','Processing','Completed','Insufficient Balance','Failed','Rejected') NOT NULL DEFAULT 'Pending',
            failure_reason VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_friday_item_batch_user (batch_date, user_id),
            KEY idx_friday_item_batch_id (batch_id),
            KEY idx_friday_item_withdrawal (withdrawal_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    echo "Created friday_withdrawal_items.\n";
}

if ($hasTable($pdo, 'withdrawals')) {
    if (!$hasColumn($pdo, 'withdrawals', 'source_type')) {
        $pdo->exec("ALTER TABLE withdrawals ADD COLUMN source_type VARCHAR(30) NOT NULL DEFAULT 'manual' AFTER status");
        echo "Added withdrawals.source_type.\n";
    }
    if (!$hasColumn($pdo, 'withdrawals', 'batch_date')) {
        $pdo->exec("ALTER TABLE withdrawals ADD COLUMN batch_date DATE NULL AFTER source_type");
        echo "Added withdrawals.batch_date.\n";
    }
    if (!$hasColumn($pdo, 'withdrawals', 'gross_amount')) {
        $pdo->exec("ALTER TABLE withdrawals ADD COLUMN gross_amount DECIMAL(14,2) NULL AFTER batch_date");
        echo "Added withdrawals.gross_amount.\n";
    }
    if (!$hasColumn($pdo, 'withdrawals', 'fee_amount')) {
        $pdo->exec("ALTER TABLE withdrawals ADD COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER gross_amount");
        echo "Added withdrawals.fee_amount.\n";
    }
    if (!$hasColumn($pdo, 'withdrawals', 'net_amount')) {
        $pdo->exec("ALTER TABLE withdrawals ADD COLUMN net_amount DECIMAL(14,2) NULL AFTER fee_amount");
        echo "Added withdrawals.net_amount.\n";
    }
    if (!$hasIndex($pdo, 'withdrawals', 'idx_withdrawals_source_batch')) {
        $pdo->exec("ALTER TABLE withdrawals ADD INDEX idx_withdrawals_source_batch (source_type, batch_date)");
        echo "Added idx_withdrawals_source_batch.\n";
    }
}

echo "Friday withdrawal migration completed.\n";
