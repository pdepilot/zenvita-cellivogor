<?php
/**
 * Enables multiple member accounts per email with Primary Account designation,
 * centralized payer tracking on withdrawals/upgrades/transactions, and audit trail columns.
 *
 * Usage:
 *   php database/migrations/migrate_multi_account_email.php
 *   php database/migrations/migrate_multi_account_email.php --rollback
 */
require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pdo = db();
$rollback = in_array('--rollback', $argv ?? [], true);

if ($rollback) {
    fwrite(STDOUT, "Rolling back multi-account email migration...\n");

    $txCols = $pdo->query('SHOW COLUMNS FROM transactions')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['upgrade_id', 'withdrawal_id', 'beneficiary_user_id', 'payer_user_id', 'created_at'] as $col) {
        if (in_array($col, $txCols, true)) {
            $pdo->exec("ALTER TABLE transactions DROP COLUMN `$col`");
            fwrite(STDOUT, "Dropped transactions.$col.\n");
        }
    }

    $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('request_key', $wdCols, true)) {
        $pdo->exec('ALTER TABLE withdrawals DROP COLUMN request_key');
        fwrite(STDOUT, "Dropped withdrawals.request_key.\n");
    }
    if (in_array('payer_user_id', $wdCols, true)) {
        $pdo->exec('ALTER TABLE withdrawals DROP COLUMN payer_user_id');
        fwrite(STDOUT, "Dropped withdrawals.payer_user_id.\n");
    }

    $pdo->exec('DROP TABLE IF EXISTS package_upgrades');
    fwrite(STDOUT, "Dropped package_upgrades (if existed).\n");

    $userIdx = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'uq_users_primary_email'")->fetchAll();
    if ($userIdx) {
        $pdo->exec('ALTER TABLE users DROP INDEX uq_users_primary_email');
    }
    $userEmailIdx = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_email'")->fetchAll();
    if ($userEmailIdx) {
        $pdo->exec('ALTER TABLE users DROP INDEX idx_users_email');
    }

    $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('primary_email', $userCols, true)) {
        $pdo->exec('ALTER TABLE users DROP COLUMN primary_email');
        fwrite(STDOUT, "Dropped users.primary_email.\n");
    }
    if (in_array('is_primary', $userCols, true)) {
        $pdo->exec('ALTER TABLE users DROP COLUMN is_primary');
        fwrite(STDOUT, "Dropped users.is_primary.\n");
    }

    $dupCheck = $pdo->query(
        "SELECT LOWER(TRIM(email)) AS e, COUNT(*) AS c
         FROM users
         WHERE email IS NOT NULL AND TRIM(email) <> ''
         GROUP BY LOWER(TRIM(email))
         HAVING c > 1
         LIMIT 1"
    )->fetch();
    if ($dupCheck) {
        fwrite(STDERR, "WARNING: Duplicate emails exist; skipped re-adding UNIQUE index on users.email.\n");
    } else {
        $pdo->exec('ALTER TABLE users ADD UNIQUE KEY email (email)');
        fwrite(STDOUT, "Restored UNIQUE index on users.email.\n");
    }

    fwrite(STDOUT, "Rollback complete.\n");
    exit(0);
}

// 1. Drop UNIQUE index(es) on users.email and add non-unique idx_users_email
$uniqueEmailIndexes = $pdo->query(
    "SELECT INDEX_NAME
     FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'users'
       AND COLUMN_NAME = 'email'
       AND NON_UNIQUE = 0
     GROUP BY INDEX_NAME
     HAVING COUNT(*) = 1"
)->fetchAll(PDO::FETCH_COLUMN);

foreach ($uniqueEmailIndexes as $idxName) {
    if ($idxName === 'PRIMARY' || $idxName === 'uq_users_primary_email') {
        continue;
    }
    $safeIdx = str_replace('`', '', (string) $idxName);
    $pdo->exec("ALTER TABLE users DROP INDEX `$safeIdx`");
    fwrite(STDOUT, "Dropped unique index users.$safeIdx.\n");
}

$hasEmailIdx = (bool) $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_email'")->fetchAll();
if (!$hasEmailIdx) {
    $pdo->exec('ALTER TABLE users ADD INDEX idx_users_email (email)');
    fwrite(STDOUT, "Added non-unique index idx_users_email on users.email.\n");
}

// 2. Add is_primary and primary_email to users
$userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('is_primary', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN is_primary TINYINT(1) NOT NULL DEFAULT 0 AFTER email');
    fwrite(STDOUT, "Added users.is_primary.\n");
}
if (!in_array('primary_email', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN primary_email VARCHAR(120) NULL AFTER is_primary');
    fwrite(STDOUT, "Added users.primary_email.\n");
}
$hasPrimaryUnique = (bool) $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'uq_users_primary_email'")->fetchAll();
if (!$hasPrimaryUnique) {
    $pdo->exec('ALTER TABLE users ADD UNIQUE KEY uq_users_primary_email (primary_email)');
    fwrite(STDOUT, "Added unique index uq_users_primary_email.\n");
}

// 3. Backfill Primary Account for existing member email groups without a primary
$pdo->beginTransaction();
try {
    $groups = $pdo->query(
        "SELECT LOWER(TRIM(email)) AS norm_email,
                MIN(id) AS first_id,
                SUM(CASE WHEN is_primary = 1 THEN 1 ELSE 0 END) AS primary_count
         FROM users
         WHERE role = 'member' AND email IS NOT NULL AND TRIM(email) <> ''
         GROUP BY LOWER(TRIM(email))"
    )->fetchAll();

    $setPrimary = $pdo->prepare('UPDATE users SET is_primary = 1, primary_email = ? WHERE id = ?');
    $fixPrimaryEmail = $pdo->prepare('UPDATE users SET primary_email = ? WHERE id = ? AND (primary_email IS NULL OR primary_email <> ?)');
    foreach ($groups as $g) {
        $norm = (string) $g['norm_email'];
        $count = (int) $g['primary_count'];
        if ($count === 0) {
            $setPrimary->execute([$norm, (int) $g['first_id']]);
        } else {
            $existing = $pdo->prepare("SELECT id FROM users WHERE role = 'member' AND LOWER(TRIM(email)) = ? AND is_primary = 1 ORDER BY id ASC LIMIT 1");
            $existing->execute([$norm]);
            $pId = (int) $existing->fetchColumn();
            if ($pId > 0) {
                $fixPrimaryEmail->execute([$norm, $pId, $norm]);
            }
        }
    }
    $pdo->commit();
    fwrite(STDOUT, "Backfilled Primary Account designation for existing email groups.\n");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

// 4. Create package_upgrades table
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS package_upgrades (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      beneficiary_user_id INT UNSIGNED NOT NULL,
      payer_user_id INT UNSIGNED NOT NULL,
      from_package_id INT UNSIGNED NULL,
      to_package_id INT UNSIGNED NOT NULL,
      amount DECIMAL(12,2) NOT NULL,
      pv_added INT UNSIGNED NOT NULL DEFAULT 0,
      request_key VARCHAR(80) NULL UNIQUE,
      status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Approved',
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      CONSTRAINT fk_upgrades_beneficiary FOREIGN KEY (beneficiary_user_id) REFERENCES users(id),
      CONSTRAINT fk_upgrades_payer FOREIGN KEY (payer_user_id) REFERENCES users(id)
    )"
);
fwrite(STDOUT, "Ensured package_upgrades table exists.\n");

// 5. Add payer_user_id and request_key to withdrawals
$wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('payer_user_id', $wdCols, true)) {
    $pdo->exec('ALTER TABLE withdrawals ADD COLUMN payer_user_id INT UNSIGNED NULL AFTER user_id');
    $pdo->exec('UPDATE withdrawals SET payer_user_id = user_id WHERE payer_user_id IS NULL');
    fwrite(STDOUT, "Added and backfilled withdrawals.payer_user_id.\n");
}
if (!in_array('request_key', $wdCols, true)) {
    $pdo->exec('ALTER TABLE withdrawals ADD COLUMN request_key VARCHAR(80) NULL UNIQUE AFTER status');
    fwrite(STDOUT, "Added withdrawals.request_key.\n");
}

// 6. Add audit trail columns to transactions
$txCols = $pdo->query('SHOW COLUMNS FROM transactions')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('payer_user_id', $txCols, true)) {
    $pdo->exec('ALTER TABLE transactions ADD COLUMN payer_user_id INT UNSIGNED NULL AFTER user_id');
    $pdo->exec('UPDATE transactions SET payer_user_id = user_id WHERE amount < 0 AND payer_user_id IS NULL');
    fwrite(STDOUT, "Added and backfilled transactions.payer_user_id.\n");
}
if (!in_array('beneficiary_user_id', $txCols, true)) {
    $pdo->exec('ALTER TABLE transactions ADD COLUMN beneficiary_user_id INT UNSIGNED NULL AFTER payer_user_id');
    $pdo->exec('UPDATE transactions SET beneficiary_user_id = user_id WHERE beneficiary_user_id IS NULL');
    fwrite(STDOUT, "Added and backfilled transactions.beneficiary_user_id.\n");
}
if (!in_array('withdrawal_id', $txCols, true)) {
    $pdo->exec('ALTER TABLE transactions ADD COLUMN withdrawal_id INT UNSIGNED NULL AFTER beneficiary_user_id');
    fwrite(STDOUT, "Added transactions.withdrawal_id.\n");
}
if (!in_array('upgrade_id', $txCols, true)) {
    $pdo->exec('ALTER TABLE transactions ADD COLUMN upgrade_id INT UNSIGNED NULL AFTER withdrawal_id');
    fwrite(STDOUT, "Added transactions.upgrade_id.\n");
}
if (!in_array('created_at', $txCols, true)) {
    $pdo->exec('ALTER TABLE transactions ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER tx_date');
    fwrite(STDOUT, "Added transactions.created_at.\n");
}

fwrite(STDOUT, "Multi-account email migration complete.\n");
