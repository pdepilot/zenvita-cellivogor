<?php
/**
 * Isolated test suite for Monthly PV Ledger Readiness vs Monthly Award Readiness separation.
 * Uses database zenvita_readiness_test only — never production.
 *
 * Usage: php tests/monthly_readiness_separation_runner.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
putenv('ZENVITA_DB_NAME=zenvita_readiness_test');
$_ENV['ZENVITA_DB_NAME'] = 'zenvita_readiness_test';

require_once $root . '/bootstrap/app.php';

$failed = 0;
function r_assert(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    $status = $ok ? 'PASS' : 'FAIL';
    if (!$ok) {
        $failed++;
    }
    echo str_pad($status, 8) . $name . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
}

function r_admin_pdo(): PDO
{
    global $config;
    return new PDO(
        'mysql:host=' . $config['host'] . ';charset=utf8mb4',
        $config['user'],
        $config['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function r_reset_db(): void
{
    $sql = file_get_contents(dirname(__DIR__) . '/tests/fixtures/phase1b_schema.sql');
    if ($sql === false) {
        throw new RuntimeException('Missing fixtures schema.');
    }
    $sql = str_replace('zenvita_phase1b_test', 'zenvita_readiness_test', $sql);
    $pdo = r_admin_pdo();
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--')) {
            continue;
        }
        $pdo->exec($stmt);
    }
}

r_reset_db();
$pdo = db();

// 1 & 9. No monthly_pv_ledger: reads zero, recording is no-op, admin_adjust_monthly_pv fails safely
$pdo->exec('DROP TABLE IF EXISTS monthly_pv_ledger');
$noLedgerReady = has_monthly_pv_ledger_schema($pdo, true);
$noAwardReady = has_monthly_awards_schema($pdo, true);
record_monthly_leg_pv($pdo, 1, 'left', 500, '2026-12');
$zeroRead = get_monthly_leg_pv($pdo, 1, '2026-12');
$adminAdjBlocked = false;
try {
    admin_adjust_monthly_pv($pdo, 2, 1, '2026-12', 100, 100, 'Should fail without ledger');
} catch (RuntimeException $e) {
    $adminAdjBlocked = $e->getMessage() === 'MONTHLY_LEDGER_SCHEMA_MISSING';
}
r_assert('1. No monthly ledger: ready=false, read=0, record no-op', !$noLedgerReady && !$noAwardReady && $zeroRead['left'] === 0 && $zeroRead['lesser'] === 0);
r_assert('9. Admin monthly PV adjustment fails safely when ledger missing', $adminAdjBlocked);

// 2, 3, 8. Ledger available, award schema INCOMPLETE (legacy pv_awards/pv_award_grants without monthly columns)
$pdo->exec(
    'CREATE TABLE monthly_pv_ledger (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      period_ym CHAR(7) NOT NULL,
      left_pv INT UNSIGNED NOT NULL DEFAULT 0,
      right_pv INT UNSIGNED NOT NULL DEFAULT 0,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_monthly_pv_user_period (user_id, period_ym)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
// Downgrade pv_award_grants & pv_awards to legacy columns only
$pdo->exec('DROP TABLE IF EXISTS celebration_bonuses');
$pdo->exec('DROP TABLE IF EXISTS pv_award_grants');
$pdo->exec(
    "CREATE TABLE pv_award_grants (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      award_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL,
      cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
      material_prize TEXT NOT NULL,
      granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY uq_pv_award_grants_award_user (award_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$pdo->exec("ALTER TABLE pv_awards DROP COLUMN reward_type, DROP COLUMN reward_value, DROP COLUMN lesser_leg_pv_required");

$ledgerOnlyReady = has_monthly_pv_ledger_schema($pdo, true);
$awardStillFalse = has_monthly_awards_schema($pdo, true);
record_monthly_leg_pv($pdo, 1, 'left', 400, '2026-12');
record_monthly_leg_pv($pdo, 1, 'right', 250, '2026-12');
$mRead = get_monthly_leg_pv($pdo, 1, '2026-12');
r_assert('2. Ledger available + incomplete awards: ledger ready=true, awards=false, monthly PV records & reads', $ledgerOnlyReady && !$awardStillFalse && $mRead['left'] === 400 && $mRead['right'] === 250 && $mRead['lesser'] === 250);

// 8. Admin monthly PV adjustment works when ONLY ledger is ready
$adjRes = admin_adjust_monthly_pv($pdo, 2, 1, '2026-12', 800, 600, 'Adjust with ledger only');
$mRead2 = get_monthly_leg_pv($pdo, 1, '2026-12');
r_assert('8. Admin monthly PV adjustment works when only ledger is ready', $adjRes['ok'] && $mRead2['left'] === 800 && $mRead2['right'] === 600 && $mRead2['lesser'] === 600);

// 3. Legacy cumulative-PV awards remain operational when only ledger is ready
$pdo->exec("INSERT INTO pv_awards (id, title, description, left_pv_required, right_pv_required, cash_amount, material_prize, sort_order, status) VALUES (1, 'Legacy Award', 'Cum PV', 500, 500, 0, 'Legacy Gift', 1, 'active')");
$pdo->exec('UPDATE users SET cumulative_left_pv = 600, cumulative_right_pv = 600 WHERE id = 1');
$legacyGrants = evaluate_pv_awards($pdo, 1);
$legacyCount = (int) $pdo->query('SELECT COUNT(*) FROM pv_award_grants WHERE user_id = 1 AND award_id = 1')->fetchColumn();
r_assert('3. Legacy cumulative awards remain operational when monthly award schema incomplete', count($legacyGrants) === 1 && $legacyCount === 1);

// 4. Complete monthly award schema: monthly award evaluation selected
r_reset_db();
$pdo = db();
$fullLedger = has_monthly_pv_ledger_schema($pdo, true);
$fullAwards = has_monthly_awards_schema($pdo, true);
$pdo->exec("INSERT INTO pv_awards (id, title, description, left_pv_required, right_pv_required, lesser_leg_pv_required, cash_amount, reward_type, reward_value, material_prize, sort_order, status) VALUES (1, 'Monthly Award', 'Monthly', 500, 500, 500, 10000, 'cash', 10000, '', 1, 'active')");
record_monthly_leg_pv($pdo, 1, 'left', 700, '2026-12');
record_monthly_leg_pv($pdo, 1, 'right', 700, '2026-12');
$monthlyGrants = evaluate_pv_awards($pdo, 1);
r_assert('4. Complete monthly award schema: ready=true & monthly award evaluation selected', $fullLedger && $fullAwards && count($monthlyGrants) === 1 && !empty($monthlyGrants[0]['period_ym']));

// 5. Missing one required pv_award_grants column (delivered_at) -> false
$pdo->exec('ALTER TABLE pv_award_grants DROP COLUMN delivered_at');
$missingGrantCol = has_monthly_awards_schema($pdo, true);
$pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN delivered_at DATETIME NULL');
r_assert('5. Missing pv_award_grants.delivered_at makes award readiness false', !$missingGrantCol);

// 6. Missing one required celebration_bonuses column (percent) -> false
$pdo->exec('ALTER TABLE celebration_bonuses DROP COLUMN percent');
$missingCelebCol = has_monthly_awards_schema($pdo, true);
$pdo->exec('ALTER TABLE celebration_bonuses ADD COLUMN percent DECIMAL(5,2) NOT NULL DEFAULT 0');
r_assert('6. Missing celebration_bonuses.percent makes award readiness false', !$missingCelebCol);

// 7. Missing idempotency constraint -> false (for both grant unique & ledger unique)
$pdo->exec('ALTER TABLE pv_award_grants DROP INDEX uq_pv_award_grants_award_user_period');
$missingGrantIdx = has_monthly_awards_schema($pdo, true);
$pdo->exec('ALTER TABLE pv_award_grants ADD UNIQUE KEY uq_pv_award_grants_award_user_period (award_id, user_id, period_ym)');

$pdo->exec('ALTER TABLE monthly_pv_ledger DROP INDEX uq_monthly_pv_user_period');
$missingLedgerIdx = has_monthly_pv_ledger_schema($pdo, true);
$pdo->exec('ALTER TABLE monthly_pv_ledger ADD UNIQUE KEY uq_monthly_pv_user_period (user_id, period_ym)');
r_assert('7. Missing idempotency unique constraints return false', !$missingGrantIdx && !$missingLedgerIdx);

// 10. Structured audit records remain mandatory (empty reason or missing audit column fails)
$emptyReasonBlocked = false;
try {
    admin_adjust_monthly_pv($pdo, 2, 1, '2026-12', 900, 900, '   ');
} catch (RuntimeException $e) {
    $emptyReasonBlocked = $e->getMessage() === 'AUDIT_REASON_REQUIRED';
}
r_assert('10. Structured audit reason remains mandatory', $emptyReasonBlocked);

echo PHP_EOL . "Total failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
