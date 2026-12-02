<?php
/**
 * PV awards schema + cumulative leg PV reconstruction (CLI only).
 *
 * This migration:
 *   - adds cumulative_left_pv / cumulative_right_pv
 *   - creates pv_awards / pv_award_grants
 *   - reconstructs cumulative PV from residual + Approved pairing PV
 *   - leaves cumulative_pv_backfilled_v1 = pending_awards
 *
 * It does NOT grant historical awards or credit wallets.
 * For that, use:
 *   php database/migrations/process_historical_pv_awards.php
 *   php database/migrations/process_historical_pv_awards.php --apply --i-understand-payouts --expect-db=DBNAME
 *
 * Default: dry-run (no DDL/DML). ZENVITA_MIGRATE_EXPECT_DB is optional for dry-run.
 * Apply:   php database/migrations/migrate_pv_awards.php --apply --i-understand-ddl
 *          (requires ZENVITA_MIGRATE_EXPECT_DB to exactly match SELECT DATABASE())
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$argvList = array_slice($argv ?? [], 1);
$apply = in_array('--apply', $argvList, true);
$confirm = in_array('--i-understand-ddl', $argvList, true);

require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

$pdo = db();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$expectRaw = getenv('ZENVITA_MIGRATE_EXPECT_DB');
$expectDb = $expectRaw !== false ? trim((string) $expectRaw) : '';

echo "=== migrate_pv_awards ===\n";
echo 'Mode: ' . ($apply ? 'apply' : 'dry-run') . "\n";
echo 'Database: ' . $dbName . "\n";

// Identity gate before any DDL/DML. Dry-run may omit the env var; apply requires it.
if ($apply) {
    if ($expectDb === '') {
        fwrite(STDERR, "REFUSED: apply requires ZENVITA_MIGRATE_EXPECT_DB to be set and non-empty.\n");
        exit(1);
    }
    if (!hash_equals($expectDb, $dbName)) {
        fwrite(STDERR, "REFUSED: database identity does not match ZENVITA_MIGRATE_EXPECT_DB.\n");
        exit(1);
    }
} elseif ($expectDb !== '' && !hash_equals($expectDb, $dbName)) {
    fwrite(STDERR, "REFUSED: database identity does not match ZENVITA_MIGRATE_EXPECT_DB.\n");
    exit(1);
}

$userCols = [];
if ((bool) $pdo->query("SHOW TABLES LIKE 'users'")->fetch()) {
    $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
}
$needLeft = !in_array('cumulative_left_pv', $userCols, true);
$needRight = !in_array('cumulative_right_pv', $userCols, true);
$awardsExist = (bool) $pdo->query("SHOW TABLES LIKE 'pv_awards'")->fetch();
$grantsExist = (bool) $pdo->query("SHOW TABLES LIKE 'pv_award_grants'")->fetch();
$flag = function_exists('cumulative_pv_backfill_flag') ? cumulative_pv_backfill_flag($pdo) : '0';

echo $needLeft ? "Stage A: users.cumulative_left_pv MISSING\n" : "Stage A: users.cumulative_left_pv present\n";
echo $needRight ? "Stage A: users.cumulative_right_pv MISSING\n" : "Stage A: users.cumulative_right_pv present\n";
echo $awardsExist ? "Stage A: pv_awards present\n" : "Stage A: pv_awards MISSING\n";
echo $grantsExist ? "Stage A: pv_award_grants present\n" : "Stage A: pv_award_grants MISSING\n";
echo "Stage B: backfill cumulative_left/right from residual PV + Approved pairing PV\n";
echo "Stage C: set cumulative_pv_backfilled_v1=pending_awards (no wallet credits)\n";
echo 'Current flag: ' . $flag . "\n";

if (!$apply) {
    echo "Dry-run complete. No DDL/DML executed. Re-run with --apply --i-understand-ddl to apply.\n";
    echo "Historical awards are NOT included. Use process_historical_pv_awards.php after review.\n";
    exit(0);
}
if (!$confirm) {
    fwrite(STDERR, "REFUSED: apply requires --i-understand-ddl.\n");
    exit(1);
}

if ($needLeft) {
    $pdo->exec('ALTER TABLE users ADD COLUMN cumulative_left_pv INT UNSIGNED NOT NULL DEFAULT 0 AFTER left_pv');
    fwrite(STDOUT, "Added users.cumulative_left_pv.\n");
}
if ($needRight) {
    $pdo->exec('ALTER TABLE users ADD COLUMN cumulative_right_pv INT UNSIGNED NOT NULL DEFAULT 0 AFTER right_pv');
    fwrite(STDOUT, "Added users.cumulative_right_pv.\n");
}
if (!$awardsExist) {
    $pdo->exec(
        "CREATE TABLE pv_awards (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(120) NOT NULL,
            description TEXT NOT NULL,
            left_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
            right_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
            cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            material_prize TEXT NOT NULL,
            image_path VARCHAR(255) NULL,
            sort_order INT NOT NULL DEFAULT 0,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_pv_awards_status_sort (status, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    fwrite(STDOUT, "Created pv_awards.\n");
}
if (!$grantsExist) {
    $pdo->exec(
        "CREATE TABLE pv_award_grants (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            award_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            material_prize TEXT NOT NULL,
            granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pv_award_grants_award_user (award_id, user_id),
            KEY idx_pv_award_grants_user (user_id),
            KEY idx_pv_award_grants_granted (granted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    fwrite(STDOUT, "Created pv_award_grants.\n");
}

// Stage B: seed cumulative from residual left/right + Approved pairing-consumed PV.
$before = $pdo->query(
    'SELECT COALESCE(SUM(cumulative_left_pv),0) AS cl, COALESCE(SUM(cumulative_right_pv),0) AS cr
     FROM users WHERE role = \'member\''
)->fetch(PDO::FETCH_ASSOC);
$seeded = backfill_cumulative_leg_pv($pdo);
$after = $pdo->query(
    'SELECT COALESCE(SUM(cumulative_left_pv),0) AS cl, COALESCE(SUM(cumulative_right_pv),0) AS cr
     FROM users WHERE role = \'member\''
)->fetch(PDO::FETCH_ASSOC);
fwrite(STDOUT, 'Stage B: cumulative backfill members_with_cum=' . $seeded
    . ' left ' . (int) ($before['cl'] ?? 0) . '->' . (int) ($after['cl'] ?? 0)
    . ' right ' . (int) ($before['cr'] ?? 0) . '->' . (int) ($after['cr'] ?? 0) . "\n");

// Stage C: pending only — never mark historical awards complete from this migration.
$currentFlag = cumulative_pv_backfill_flag($pdo);
if ($currentFlag !== '1') {
    set_cumulative_pv_backfill_flag('pending_awards', $pdo);
    fwrite(STDOUT, "Stage C: flag set to pending_awards (historical awards require separate CLI review).\n");
} else {
    fwrite(STDOUT, "Stage C: flag already 1; left unchanged.\n");
}

fwrite(STDOUT, "Migration complete. No historical award payouts were issued.\n");
fwrite(STDOUT, "Next: php database/migrations/process_historical_pv_awards.php\n");
