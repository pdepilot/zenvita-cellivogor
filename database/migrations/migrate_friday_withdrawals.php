<?php
/**
 * Idempotent, hardened migration for:
 * 1. registration_payments.placement_code (Placement ID binding)
 * 2. friday_withdrawal_batches + friday_withdrawal_items + friday_withdrawal_payer_plans + friday_withdrawal_payer_plan_items
 * 3. withdrawals additive columns (source_type, batch_date, gross_amount, fee_amount, net_amount)
 * 4. compensation_audit_log nullable admin_user_id + actor_type
 *
 * CLI-only. Safe to run repeatedly.
 * Rollback (--rollback) preserves all financial, withdrawal, and batch history.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

/**
 * Execute the Friday withdrawals migration idempotently and safely.
 *
 * @return string[] Log messages describing actions taken
 */
function run_friday_withdrawals_migration(PDO $pdo, bool $rollback = false): array
{
    $log = [];

    if ($rollback) {
        $log[] = 'Rollback requested: additive Friday withdrawal tables/columns and placement_code are preserved to protect financial & audit history.';
        return $log;
    }

    $hasTable = static function (PDO $pdo, string $table): bool {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    };

    $getColumns = static function (PDO $pdo, string $table): array {
        $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $row) {
            $map[$row['Field']] = $row;
        }
        return $map;
    };

    $getIndexColumns = static function (PDO $pdo, string $table, string $indexName): ?array {
        $stmt = $pdo->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = ?");
        $stmt->execute([$indexName]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return null;
        }
        usort($rows, static fn (array $a, array $b): int => ((int) ($a['Seq_in_index'] ?? 0)) <=> ((int) ($b['Seq_in_index'] ?? 0)));
        return [
            'unique' => ((int) ($rows[0]['Non_unique'] ?? 1)) === 0,
            'columns' => array_map(static fn (array $r): string => (string) $r['Column_name'], $rows),
        ];
    };

    $ensureUniqueIndex = static function (PDO $pdo, string $table, string $indexName, array $expectedCols) use ($getIndexColumns, &$log): void {
        $existing = $getIndexColumns($pdo, $table, $indexName);
        if ($existing !== null) {
            if (!$existing['unique'] || $existing['columns'] !== $expectedCols) {
                throw new RuntimeException(
                    "Incompatible index '{$indexName}' on '{$table}': expected UNIQUE(" . implode(', ', $expectedCols) . '), found '
                    . ($existing['unique'] ? 'UNIQUE(' : 'INDEX(') . implode(', ', $existing['columns']) . ').'
                );
            }
            return;
        }

        // Check for duplicate rows before adding unique constraint
        $colList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $expectedCols));
        $dupStmt = $pdo->query("SELECT {$colList}, COUNT(*) AS cnt FROM `{$table}` GROUP BY {$colList} HAVING cnt > 1 LIMIT 1");
        if ($dupStmt->fetch()) {
            throw new RuntimeException(
                "Cannot create unique index '{$indexName}' on '{$table}': duplicate values exist for (" . implode(', ', $expectedCols) . ').'
            );
        }

        $pdo->exec("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$indexName}` ({$colList})");
        $log[] = "Added unique index {$table}.{$indexName}.";
    };

    $ensureIndex = static function (PDO $pdo, string $table, string $indexName, array $expectedCols) use ($getIndexColumns, &$log): void {
        $existing = $getIndexColumns($pdo, $table, $indexName);
        if ($existing !== null) {
            if ($existing['unique'] || $existing['columns'] !== $expectedCols) {
                throw new RuntimeException(
                    "Incompatible index '{$indexName}' on '{$table}': expected INDEX(" . implode(', ', $expectedCols) . '), found '
                    . ($existing['unique'] ? 'UNIQUE(' : 'INDEX(') . implode(', ', $existing['columns']) . ').'
                );
            }
            return;
        }
        $colList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $expectedCols));
        $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$colList})");
        $log[] = "Added index {$table}.{$indexName}.";
    };

    $intRegex = '/^(?:int|bigint)(?:\(\d+\))?(?:\s+unsigned)?$/i';

    $assertColumnDef = static function (array $cols, string $table, string $col, string $typeRegex, ?bool $mustBeNullable = null): void {
        if (!isset($cols[$col])) {
            throw new RuntimeException("Incompatible schema in {$table}: missing required column '{$col}'.");
        }
        $type = (string) ($cols[$col]['Type'] ?? '');
        if (!preg_match($typeRegex, $type)) {
            throw new RuntimeException("Incompatible column type for {$table}.{$col}: found '{$type}'.");
        }
        if ($mustBeNullable !== null) {
            $isNullable = strtoupper((string) ($cols[$col]['Null'] ?? 'NO')) === 'YES';
            if ($isNullable !== $mustBeNullable) {
                $expected = $mustBeNullable ? 'NULL' : 'NOT NULL';
                $actual = $isNullable ? 'NULL' : 'NOT NULL';
                throw new RuntimeException("Incompatible nullability for {$table}.{$col}: expected {$expected}, found {$actual}.");
            }
        }
    };

    // 1. registration_payments.placement_code
    if ($hasTable($pdo, 'registration_payments')) {
        $regCols = $getColumns($pdo, 'registration_payments');
        if (!isset($regCols['placement_code'])) {
            $after = isset($regCols['sponsor_code']) ? ' AFTER sponsor_code' : '';
            $pdo->exec("ALTER TABLE registration_payments ADD COLUMN placement_code VARCHAR(80) NOT NULL DEFAULT ''{$after}");
            $log[] = 'Added registration_payments.placement_code.';
        }
    }

    // 2. friday_withdrawal_batches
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
        $log[] = 'Created friday_withdrawal_batches.';
    } else {
        $bCols = $getColumns($pdo, 'friday_withdrawal_batches');
        foreach (['id', 'batch_date', 'status', 'started_at'] as $req) {
            if (!isset($bCols[$req])) {
                throw new RuntimeException("Incompatible schema in friday_withdrawal_batches: missing required column '{$req}'.");
            }
        }
        $batchAdd = [
            'total_candidates' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'processed_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'skipped_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'failed_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'total_gross_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'total_fee_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'total_net_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'total_cash_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'total_reserved_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'finished_at' => 'DATETIME NULL',
            'notes' => 'VARCHAR(255) NULL',
        ];
        foreach ($batchAdd as $col => $def) {
            if (!isset($bCols[$col])) {
                $pdo->exec("ALTER TABLE friday_withdrawal_batches ADD COLUMN `{$col}` {$def}");
                $log[] = "Added friday_withdrawal_batches.{$col}.";
            }
        }
    }
    $bColsCheck = $getColumns($pdo, 'friday_withdrawal_batches');
    $assertColumnDef($bColsCheck, 'friday_withdrawal_batches', 'batch_date', '/^date$/i', false);
    $assertColumnDef($bColsCheck, 'friday_withdrawal_batches', 'status', '/^(enum|varchar)/i', false);
    $batchStatusType = (string) ($bColsCheck['status']['Type'] ?? '');
    $requiredBatchStatuses = ['running', 'completed', 'completed_with_errors', 'failed'];
    if (preg_match('/^enum\((.+)\)$/i', $batchStatusType, $m)) {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[1], $vals);
        $missingBatchStatuses = array_values(array_diff($requiredBatchStatuses, $vals[1] ?? []));
        if ($missingBatchStatuses !== []) {
            throw new RuntimeException(
                'Incompatible friday_withdrawal_batches.status enum: missing required status(es) ' . implode(', ', $missingBatchStatuses) . '.'
            );
        }
    } elseif (preg_match('/^varchar\((\d+)\)/i', $batchStatusType, $m)) {
        if ((int) $m[1] < 21) {
            throw new RuntimeException(
                "Incompatible friday_withdrawal_batches.status length '{$batchStatusType}': must hold at least 21 characters for completed_with_errors."
            );
        }
    }
    foreach (['total_gross_amount', 'total_fee_amount', 'total_net_amount', 'total_cash_amount', 'total_reserved_amount'] as $decCol) {
        $assertColumnDef($bColsCheck, 'friday_withdrawal_batches', $decCol, '/^decimal\(14,2\)$/i', false);
    }
    $ensureUniqueIndex($pdo, 'friday_withdrawal_batches', 'uq_friday_batch_date', ['batch_date']);

    // 3. friday_withdrawal_items
    $targetItemStatuses = ['Pending', 'Processing', 'Completed', 'Insufficient Balance', 'Ineligible', 'Failed', 'Rejected'];
    $targetItemEnumSql = "ENUM('Pending','Processing','Completed','Insufficient Balance','Ineligible','Failed','Rejected')";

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
                status {$targetItemEnumSql} NOT NULL DEFAULT 'Pending',
                failure_reason VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_friday_item_batch_user (batch_date, user_id),
                KEY idx_friday_item_batch_id (batch_id),
                KEY idx_friday_item_withdrawal (withdrawal_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $log[] = 'Created friday_withdrawal_items.';
    } else {
        $iCols = $getColumns($pdo, 'friday_withdrawal_items');
        foreach (['id', 'batch_id', 'batch_date', 'user_id', 'status'] as $req) {
            if (!isset($iCols[$req])) {
                throw new RuntimeException("Incompatible schema in friday_withdrawal_items: missing required column '{$req}'.");
            }
        }
        $itemAdd = [
            'payer_user_id' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'gross_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'fee_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'net_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'cash_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'reserved_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0.00',
            'withdrawal_id' => 'INT UNSIGNED NULL',
            'failure_reason' => 'VARCHAR(255) NULL',
            'created_at' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'updated_at' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        ];
        foreach ($itemAdd as $col => $def) {
            if (!isset($iCols[$col])) {
                $pdo->exec("ALTER TABLE friday_withdrawal_items ADD COLUMN `{$col}` {$def}");
                $log[] = "Added friday_withdrawal_items.{$col}.";
            }
        }

        // Inspect existing status values BEFORE modifying ENUM so no existing value is lost or converted
        $existingStatuses = $pdo->query('SELECT DISTINCT status FROM friday_withdrawal_items')->fetchAll(PDO::FETCH_COLUMN);
        $unexpected = array_values(array_filter(
            $existingStatuses,
            static fn ($s): bool => !in_array((string) $s, $targetItemStatuses, true)
        ));
        if ($unexpected !== []) {
            throw new RuntimeException(
                'Incompatible existing status values in friday_withdrawal_items: ' . implode(', ', $unexpected)
            );
        }
        $stType = (string) ($iCols['status']['Type'] ?? '');
        if (stripos($stType, "'Ineligible'") === false) {
            $pdo->exec("ALTER TABLE friday_withdrawal_items MODIFY COLUMN status {$targetItemEnumSql} NOT NULL DEFAULT 'Pending'");
            $log[] = 'Updated friday_withdrawal_items.status enum to include Ineligible.';
        }
    }
    $iColsCheck = $getColumns($pdo, 'friday_withdrawal_items');
    $assertColumnDef($iColsCheck, 'friday_withdrawal_items', 'batch_date', '/^date$/i', false);
    $assertColumnDef($iColsCheck, 'friday_withdrawal_items', 'user_id', $intRegex, false);
    $assertColumnDef($iColsCheck, 'friday_withdrawal_items', 'payer_user_id', $intRegex, false);
    $assertColumnDef($iColsCheck, 'friday_withdrawal_items', 'withdrawal_id', $intRegex, true);
    foreach (['gross_amount', 'fee_amount', 'net_amount', 'cash_amount', 'reserved_amount'] as $decCol) {
        $assertColumnDef($iColsCheck, 'friday_withdrawal_items', $decCol, '/^decimal\(14,2\)$/i', false);
    }
    $ensureUniqueIndex($pdo, 'friday_withdrawal_items', 'uq_friday_item_batch_user', ['batch_date', 'user_id']);
    $ensureIndex($pdo, 'friday_withdrawal_items', 'idx_friday_item_batch_id', ['batch_id']);
    $ensureIndex($pdo, 'friday_withdrawal_items', 'idx_friday_item_withdrawal', ['withdrawal_id']);

    // 4. friday_withdrawal_payer_plans
    if (!$hasTable($pdo, 'friday_withdrawal_payer_plans')) {
        $pdo->exec(
            "CREATE TABLE friday_withdrawal_payer_plans (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                batch_id INT UNSIGNED NOT NULL,
                batch_date DATE NOT NULL,
                payer_user_id INT UNSIGNED NOT NULL,
                initial_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                beneficiary_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_friday_payer_plan (batch_date, payer_user_id),
                KEY idx_friday_payer_plan_batch (batch_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $log[] = 'Created friday_withdrawal_payer_plans.';
    } else {
        $pCols = $getColumns($pdo, 'friday_withdrawal_payer_plans');
        foreach (['id', 'batch_id', 'batch_date', 'payer_user_id', 'initial_balance', 'beneficiary_count'] as $req) {
            if (!isset($pCols[$req])) {
                throw new RuntimeException("Incompatible schema in friday_withdrawal_payer_plans: missing required column '{$req}'.");
            }
        }
        if (!isset($pCols['created_at'])) {
            $pdo->exec('ALTER TABLE friday_withdrawal_payer_plans ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
            $log[] = 'Added friday_withdrawal_payer_plans.created_at.';
        }
    }
    $pColsCheck = $getColumns($pdo, 'friday_withdrawal_payer_plans');
    $assertColumnDef($pColsCheck, 'friday_withdrawal_payer_plans', 'batch_date', '/^date$/i', false);
    $assertColumnDef($pColsCheck, 'friday_withdrawal_payer_plans', 'payer_user_id', $intRegex, false);
    $assertColumnDef($pColsCheck, 'friday_withdrawal_payer_plans', 'initial_balance', '/^decimal\(14,2\)$/i', false);
    $assertColumnDef($pColsCheck, 'friday_withdrawal_payer_plans', 'beneficiary_count', $intRegex, false);
    $ensureUniqueIndex($pdo, 'friday_withdrawal_payer_plans', 'uq_friday_payer_plan', ['batch_date', 'payer_user_id']);
    $ensureIndex($pdo, 'friday_withdrawal_payer_plans', 'idx_friday_payer_plan_batch', ['batch_id']);

    // 5. friday_withdrawal_payer_plan_items
    if (!$hasTable($pdo, 'friday_withdrawal_payer_plan_items')) {
        $pdo->exec(
            "CREATE TABLE friday_withdrawal_payer_plan_items (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                plan_id INT UNSIGNED NOT NULL,
                batch_date DATE NOT NULL,
                payer_user_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                allocated_gross DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_friday_plan_item_batch_user (batch_date, user_id),
                UNIQUE KEY uq_friday_plan_item_plan_user (plan_id, user_id),
                KEY idx_friday_plan_item_payer (batch_date, payer_user_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $log[] = 'Created friday_withdrawal_payer_plan_items.';
    } else {
        $piCols = $getColumns($pdo, 'friday_withdrawal_payer_plan_items');
        foreach (['id', 'plan_id', 'batch_date', 'payer_user_id', 'user_id', 'sort_order', 'allocated_gross'] as $req) {
            if (!isset($piCols[$req])) {
                throw new RuntimeException("Incompatible schema in friday_withdrawal_payer_plan_items: missing required column '{$req}'.");
            }
        }
        if (!isset($piCols['created_at'])) {
            $pdo->exec('ALTER TABLE friday_withdrawal_payer_plan_items ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
            $log[] = 'Added friday_withdrawal_payer_plan_items.created_at.';
        }
    }
    $piColsCheck = $getColumns($pdo, 'friday_withdrawal_payer_plan_items');
    $assertColumnDef($piColsCheck, 'friday_withdrawal_payer_plan_items', 'plan_id', $intRegex, false);
    $assertColumnDef($piColsCheck, 'friday_withdrawal_payer_plan_items', 'batch_date', '/^date$/i', false);
    $assertColumnDef($piColsCheck, 'friday_withdrawal_payer_plan_items', 'payer_user_id', $intRegex, false);
    $assertColumnDef($piColsCheck, 'friday_withdrawal_payer_plan_items', 'user_id', $intRegex, false);
    $assertColumnDef($piColsCheck, 'friday_withdrawal_payer_plan_items', 'allocated_gross', '/^decimal\(14,2\)$/i', false);
    $ensureUniqueIndex($pdo, 'friday_withdrawal_payer_plan_items', 'uq_friday_plan_item_batch_user', ['batch_date', 'user_id']);
    $ensureUniqueIndex($pdo, 'friday_withdrawal_payer_plan_items', 'uq_friday_plan_item_plan_user', ['plan_id', 'user_id']);
    $ensureIndex($pdo, 'friday_withdrawal_payer_plan_items', 'idx_friday_plan_item_payer', ['batch_date', 'payer_user_id', 'sort_order']);

    // 6. withdrawals essential & additive columns
    if (!$hasTable($pdo, 'withdrawals')) {
        throw new RuntimeException("Incompatible database: required core table 'withdrawals' does not exist.");
    }
    $wdCols = $getColumns($pdo, 'withdrawals');
    $assertColumnDef($wdCols, 'withdrawals', 'id', $intRegex, false);
    $assertColumnDef($wdCols, 'withdrawals', 'user_id', $intRegex, false);
    $assertColumnDef($wdCols, 'withdrawals', 'amount', '/^decimal\((1[2-9]|[2-9]\d),2\)$/i', false);
    $assertColumnDef($wdCols, 'withdrawals', 'reserved_amount', '/^decimal\((1[2-9]|[2-9]\d),2\)$/i', false);
    $assertColumnDef($wdCols, 'withdrawals', 'status', '/^(enum|varchar)/i', false);
    $wdStatusType = (string) ($wdCols['status']['Type'] ?? '');
    $requiredWdStatuses = ['Pending', 'Approved', 'Rejected'];
    if (preg_match('/^enum\((.+)\)$/i', $wdStatusType, $m)) {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[1], $vals);
        $enumVals = $vals[1] ?? [];
        $missingWdStatuses = array_values(array_diff($requiredWdStatuses, $enumVals));
        if ($missingWdStatuses !== []) {
            throw new RuntimeException(
                'Incompatible withdrawals.status enum: missing required status(es) ' . implode(', ', $missingWdStatuses) . '.'
            );
        }
    } elseif (preg_match('/^varchar\((\d+)\)/i', $wdStatusType, $m)) {
        if ((int) $m[1] < 8) {
            throw new RuntimeException(
                "Incompatible withdrawals.status length '{$wdStatusType}': must hold at least 8 characters for Pending/Approved/Rejected."
            );
        }
    }
    if (!isset($wdCols['source_type'])) {
        $after = isset($wdCols['status']) ? ' AFTER status' : '';
        $pdo->exec("ALTER TABLE withdrawals ADD COLUMN source_type VARCHAR(30) NOT NULL DEFAULT 'manual'{$after}");
        $log[] = 'Added withdrawals.source_type.';
    }
    $wdCols = $getColumns($pdo, 'withdrawals');
    if (!isset($wdCols['batch_date'])) {
        $pdo->exec('ALTER TABLE withdrawals ADD COLUMN batch_date DATE NULL AFTER source_type');
        $log[] = 'Added withdrawals.batch_date.';
    }
    $wdCols = $getColumns($pdo, 'withdrawals');
    if (!isset($wdCols['gross_amount'])) {
        $pdo->exec('ALTER TABLE withdrawals ADD COLUMN gross_amount DECIMAL(14,2) NULL AFTER batch_date');
        $log[] = 'Added withdrawals.gross_amount.';
    }
    $wdCols = $getColumns($pdo, 'withdrawals');
    if (!isset($wdCols['fee_amount'])) {
        $pdo->exec('ALTER TABLE withdrawals ADD COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER gross_amount');
        $log[] = 'Added withdrawals.fee_amount.';
    }
    $wdCols = $getColumns($pdo, 'withdrawals');
    if (!isset($wdCols['net_amount'])) {
        $pdo->exec('ALTER TABLE withdrawals ADD COLUMN net_amount DECIMAL(14,2) NULL AFTER fee_amount');
        $log[] = 'Added withdrawals.net_amount.';
    }
    $wdColsCheck = $getColumns($pdo, 'withdrawals');
    $assertColumnDef($wdColsCheck, 'withdrawals', 'source_type', '/^varchar/i', false);
    $assertColumnDef($wdColsCheck, 'withdrawals', 'batch_date', '/^date$/i', true);
    $assertColumnDef($wdColsCheck, 'withdrawals', 'gross_amount', '/^decimal\(14,2\)$/i', true);
    $assertColumnDef($wdColsCheck, 'withdrawals', 'fee_amount', '/^decimal\(14,2\)$/i', false);
    $assertColumnDef($wdColsCheck, 'withdrawals', 'net_amount', '/^decimal\(14,2\)$/i', true);
    $ensureIndex($pdo, 'withdrawals', 'idx_withdrawals_source_batch', ['source_type', 'batch_date']);

    // 7. compensation_audit_log system-actor compatibility
    if (!$hasTable($pdo, 'compensation_audit_log')) {
        throw new RuntimeException("Incompatible database: required table 'compensation_audit_log' does not exist. Run migrate_admin_member_management.php first.");
    }
    $auditCols = $getColumns($pdo, 'compensation_audit_log');
    if (!isset($auditCols['admin_user_id'])) {
        throw new RuntimeException("Incompatible schema in compensation_audit_log: missing 'admin_user_id' column.");
    }
    if (strtoupper((string) ($auditCols['admin_user_id']['Null'] ?? 'NO')) !== 'YES') {
        $pdo->exec('ALTER TABLE compensation_audit_log MODIFY COLUMN admin_user_id INT UNSIGNED NULL');
        $log[] = 'Updated compensation_audit_log.admin_user_id to allow NULL for system actor.';
    }
    if (!isset($auditCols['actor_type'])) {
        $pdo->exec("ALTER TABLE compensation_audit_log ADD COLUMN actor_type VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER admin_user_id");
        $log[] = 'Added compensation_audit_log.actor_type.';
    }

    $log[] = 'Friday withdrawal migration completed.';
    return $log;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $rollback = in_array('--rollback', $argv ?? [], true);
    try {
        $messages = run_friday_withdrawals_migration(db(), $rollback);
        foreach ($messages as $msg) {
            echo $msg . "\n";
        }
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
