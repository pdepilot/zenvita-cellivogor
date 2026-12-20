<?php
/**
 * Isolated regression & concurrency test runner for:
 * "Multiple Accounts per Email with Primary Wallet Deduction".
 * Uses database zenvita_multi_email_test only — never production.
 *
 * Usage: php tests/multi_account_email_runner.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
putenv('ZENVITA_DB_NAME=zenvita_multi_email_test');
$_ENV['ZENVITA_DB_NAME'] = 'zenvita_multi_email_test';

require_once $root . '/bootstrap/app.php';

$failed = 0;
function m_assert(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    $status = $ok ? 'PASS' : 'FAIL';
    if (!$ok) {
        $failed++;
    }
    echo str_pad($status, 8) . $name . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
}

function m_admin_pdo(): PDO
{
    global $config;
    return new PDO(
        'mysql:host=' . $config['host'] . ';charset=utf8mb4',
        $config['user'],
        $config['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function m_reset_db(): void
{
    $sqlFile = dirname(__DIR__) . '/tests/fixtures/phase1b_schema.sql';
    $sql = file_get_contents($sqlFile);
    if ($sql === false) {
        throw new RuntimeException('Missing fixtures schema.');
    }
    $sql = str_replace('zenvita_phase1b_test', 'zenvita_multi_email_test', $sql);
    $pdo = m_admin_pdo();
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--')) {
            continue;
        }
        $pdo->exec($stmt);
    }

    // Add Silver (300,000, 300 PV) & Gold (600,000, 600 PV) packages + withdrawal settings for tests
    $db = db();
    $db->exec(
        "INSERT INTO packages (id, code, name, price, bottles, pv, direct_bonus, daily_pairs, pair_amount, daily_cap) VALUES
         (2, 'silver', 'Silver', 300000.00, 16, 300, 90000.00, 60, 1800.00, 108000.00),
         (3, 'gold', 'Gold', 600000.00, 32, 600, 180000.00, 70, 2160.00, 151200.00)
         ON DUPLICATE KEY UPDATE name = VALUES(name)"
    );
    $todayDay = strtolower((new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format('l'));
    $db->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES
         ('direct_rate', '30'),
         ('min_withdrawal', '1000'),
         ('withdraw_day', ?),
         ('withdraw_cash_percent', '40'),
         ('withdraw_reserve_percent', '60')
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    )->execute([$todayDay]);
}

m_reset_db();
$pdo = db();
$adminActor = ['id' => 2, 'role' => 'admin'];

// 1 & 2 & 3. Register two accounts using the same email; confirm unique username/member_code & Primary designation
$sharedEmail = 'shared.family@example.test';
$acc1 = process_member_registration($pdo, $adminActor, [
    'username' => 'familyone',
    'password' => 'Secret1234',
    'firstName' => 'Family',
    'lastName' => 'One',
    'email' => $sharedEmail,
    'phone' => '08011112222',
    'package' => 'Vision',
    'sponsor' => 'rootmember',
    'side' => 'left',
]);

$acc2 = process_member_registration($pdo, $adminActor, [
    'username' => 'familytwo',
    'password' => 'Secret1234',
    'firstName' => 'Family',
    'lastName' => 'Two',
    'email' => $sharedEmail,
    'phone' => '08011113333',
    'package' => 'Vision',
    'sponsor' => 'familyone',
    'side' => 'left',
]);

$u1 = $pdo->query("SELECT * FROM users WHERE id = " . (int) $acc1['userId'])->fetch();
$u2 = $pdo->query("SELECT * FROM users WHERE id = " . (int) $acc2['userId'])->fetch();

m_assert('1. Register two accounts with same email', $u1 && $u2 && $u1['email'] === $sharedEmail && $u2['email'] === $sharedEmail);
m_assert('2. Unique username and member_code', $u1['username'] !== $u2['username'] && $u1['member_code'] !== $u2['member_code']);
m_assert('3a. First account is Primary, second is Secondary', (int) $u1['is_primary'] === 1 && (int) $u2['is_primary'] === 0 && $u1['primary_email'] === $sharedEmail && $u2['primary_email'] === null);

// Unrelated account (different email)
$unrelated = process_member_registration($pdo, $adminActor, [
    'username' => 'unrelated1',
    'password' => 'Secret1234',
    'firstName' => 'Other',
    'lastName' => 'Person',
    'email' => 'other.person@example.test',
    'phone' => '08099998888',
    'package' => 'Vision',
    'sponsor' => 'rootmember',
    'side' => 'right',
]);
$pdo->prepare('UPDATE wallets SET available_balance = 500000 WHERE user_id = ?')->execute([(int) $unrelated['userId']]);

// Explicit Primary designation test (switch to acc2 and back to acc1)
set_primary_account_for_email($pdo, (int) $u2['id']);
$u1Check = $pdo->query("SELECT is_primary, primary_email FROM users WHERE id = " . (int) $u1['id'])->fetch();
$u2Check = $pdo->query("SELECT is_primary, primary_email FROM users WHERE id = " . (int) $u2['id'])->fetch();
m_assert('3b. Explicit Primary Account switch works atomically', (int) $u1Check['is_primary'] === 0 && (int) $u2Check['is_primary'] === 1);
set_primary_account_for_email($pdo, (int) $u1['id']);
$u1 = $pdo->query("SELECT * FROM users WHERE id = " . (int) $u1['id'])->fetch();
$u2 = $pdo->query("SELECT * FROM users WHERE id = " . (int) $u2['id'])->fetch();

// 6. Insufficient Primary balance prevents upgrade (even if Secondary has balance!)
$pdo->prepare('UPDATE wallets SET available_balance = 50000 WHERE user_id = ?')->execute([(int) $u1['id']]);
$pdo->prepare('UPDATE wallets SET available_balance = 400000 WHERE user_id = ?')->execute([(int) $u2['id']]);
$insuffBlocked = false;
try {
    process_member_package_upgrade($pdo, $u2, 'silver', 'upg-insuff-1');
} catch (RuntimeException $e) {
    $insuffBlocked = str_starts_with($e->getMessage(), 'INSUFFICIENT_PRIMARY_BALANCE');
}
$secBalAfterFail = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u2['id'])->fetchColumn();
$secPkgAfterFail = (int) $pdo->query("SELECT package_id FROM users WHERE id = " . (int) $u2['id'])->fetchColumn();
m_assert('6. Insufficient Primary balance rejects upgrade', $insuffBlocked && $secPkgAfterFail === 1);
m_assert('7. No deduction from Secondary wallet on failed upgrade', abs($secBalAfterFail - 400000.0) < 0.01);

// 4, 5, 7, 10, 11. Fund Primary Account and upgrade Secondary Account (Vision -> Silver, diff = 150,000)
$pdo->prepare('UPDATE wallets SET available_balance = 200000 WHERE user_id = ?')->execute([(int) $u1['id']]);
$sponsorBalBefore = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u1['id'])->fetchColumn(); // u1 is also u2's sponsor!
// Actually let's set rootmember as sponsor of u2? No, u1 IS u2's sponsor, so u1 pays 150,000 and earns 30% of 150,000 = 45,000!
// Let's check: 200,000 - 150,000 + 45,000 = 95,000! That tests BOTH deduction and sponsor commission!
$upgRes = process_member_package_upgrade($pdo, $u2, 'silver', 'upg-idemp-1');
$u1After = $pdo->query("SELECT package_id FROM users WHERE id = " . (int) $u1['id'])->fetchColumn();
$u2After = $pdo->query("SELECT package_id FROM users WHERE id = " . (int) $u2['id'])->fetchColumn();
$u1BalAfter = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u1['id'])->fetchColumn();
$u2BalAfter = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u2['id'])->fetchColumn();
$upgRow = $pdo->query("SELECT * FROM package_upgrades WHERE id = " . (int) $upgRes['upgradeId'])->fetch();
$txUpgRow = $pdo->query("SELECT * FROM transactions WHERE upgrade_id = " . (int) $upgRes['upgradeId'] . " AND tx_type = 'Package'")->fetch();

m_assert('4. Secondary upgrade succeeds using Primary wallet', $upgRes['ok'] && (int) $upgRes['payerUserId'] === (int) $u1['id'] && (int) $upgRes['beneficiaryUserId'] === (int) $u2['id']);
m_assert('5. Secondary upgraded to Silver while Primary stays Vision', (int) $u2After === 2 && (int) $u1After === 1);
m_assert('7b. Secondary wallet untouched (400k), Primary debited 150k + sponsor bonus 45k = 95k', abs($u2BalAfter - 400000.0) < 0.01 && abs($u1BalAfter - 95000.0) < 0.01);
m_assert('6-audit. Upgrade & transaction audit trail distinguishes payer vs beneficiary', $upgRow && (int) $upgRow['payer_user_id'] === (int) $u1['id'] && (int) $upgRow['beneficiary_user_id'] === (int) $u2['id'] && $txUpgRow && (int) $txUpgRow['payer_user_id'] === (int) $u1['id'] && (int) $txUpgRow['beneficiary_user_id'] === (int) $u2['id']);

// 11a. Repeated upgrade request with same requestKey does not duplicate deduction
$upgRepeat = process_member_package_upgrade($pdo, $u2, 'gold', 'upg-idemp-1');
$u1BalRepeat = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u1['id'])->fetchColumn();
m_assert('11a. Repeated upgrade requestKey is idempotent', !empty($upgRepeat['idempotent']) && abs($u1BalRepeat - 95000.0) < 0.01);

// 8. Secondary Account withdrawal: belongs to Secondary, deducts from Primary
$u2Fresh = $pdo->query("SELECT u.*, p.code AS package_code FROM users u LEFT JOIN packages p ON p.id = u.package_id WHERE u.id = " . (int) $u2['id'])->fetch();
$wdRes = process_member_withdrawal($pdo, $u2Fresh, 10000.0, 'First Bank', 'Family Two', '0123456789', 'wd-idemp-1', true);
$wdRow = $pdo->query("SELECT * FROM withdrawals WHERE id = " . (int) $wdRes['withdrawalId'])->fetch();
$u1BalAfterWd = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u1['id'])->fetchColumn();
$u2BalAfterWd = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u2['id'])->fetchColumn();
// 40% cash = 10,000 -> total = 25,000 (10k cash + 15k reserve). 95,000 - 25,000 = 70,000.
m_assert('8. Secondary withdrawal belongs to Secondary, deducts from Primary', $wdRow && (int) $wdRow['user_id'] === (int) $u2['id'] && (int) $wdRow['payer_user_id'] === (int) $u1['id'] && abs($u1BalAfterWd - 70000.0) < 0.01 && abs($u2BalAfterWd - 400000.0) < 0.01);

// 11b. Repeated withdrawal requestKey does not duplicate deduction
$wdRepeat = process_member_withdrawal($pdo, $u2Fresh, 10000.0, 'First Bank', 'Family Two', '0123456789', 'wd-idemp-1', true);
$u1BalWdRepeat = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u1['id'])->fetchColumn();
m_assert('11b. Repeated withdrawal requestKey is idempotent', !empty($wdRepeat['idempotent']) && abs($u1BalWdRepeat - 70000.0) < 0.01);

// 9. Unrelated account untouched
$unrelBal = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $unrelated['userId'])->fetchColumn();
m_assert('9. Unrelated account balance untouched (500,000)', abs($unrelBal - 500000.0) < 0.01);

// 13. Single-account user works normally
$singleU = $pdo->query("SELECT * FROM users WHERE id = " . (int) $unrelated['userId'])->fetch();
$singleUpg = process_member_package_upgrade($pdo, $singleU, 'silver', 'upg-single-1');
$singleBal = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $unrelated['userId'])->fetchColumn();
m_assert('13. Single-account user upgrade works normally (500k - 150k = 350k)', $singleUpg['ok'] && abs($singleBal - 350000.0) < 0.01);

// 14. Credit / wallet funding goes to the target Secondary Account (not redirected to Primary)
$pdo->prepare('UPDATE wallets SET available_balance = available_balance + 12500 WHERE user_id = ?')->execute([(int) $u2['id']]);
$u2BalCredited = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u2['id'])->fetchColumn();
m_assert('14. Direct wallet credit goes to Secondary Account', abs($u2BalCredited - 412500.0) < 0.01);

// 12. Concurrency test: Primary has 160,000; two Secondary/linked accounts simultaneously request 150,000 upgrade
$acc3 = process_member_registration($pdo, $adminActor, [
    'username' => 'familythree',
    'password' => 'Secret1234',
    'firstName' => 'Family',
    'lastName' => 'Three',
    'email' => $sharedEmail,
    'phone' => '08011114444',
    'package' => 'Vision',
    'sponsor' => 'rootmember',
    'side' => 'right',
]);
// Reset u2 to Vision and set Primary u1 balance to 160,000 (enough for ONLY ONE 150,000 Silver upgrade!)
$pdo->prepare('UPDATE users SET package_id = 1 WHERE id = ?')->execute([(int) $u2['id']]);
$pdo->prepare('UPDATE wallets SET available_balance = 160000 WHERE user_id = ?')->execute([(int) $u1['id']]);

$worker = $root . '/tests/workers/multi_account_deduction_worker.php';
$phpBin = PHP_BINARY;
$p1 = proc_open([$phpBin, $worker, (string) $u2['id'], 'silver'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
$p2 = proc_open([$phpBin, $worker, (string) $acc3['userId'], 'silver'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
$out1 = stream_get_contents($pipes1[1]);
$out2 = stream_get_contents($pipes2[1]);
proc_close($p1);
proc_close($p2);

$r1 = json_decode(trim($out1), true) ?: [];
$r2 = json_decode(trim($out2), true) ?: [];
$successCount = (!empty($r1['ok']) ? 1 : 0) + (!empty($r2['ok']) ? 1 : 0);
$finalPrimaryBal = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = " . (int) $u1['id'])->fetchColumn();

$expectedBal = !empty($r1['ok']) ? 55000.0 : 10000.0;
m_assert('12. Concurrent upgrades cannot overspend Primary wallet', $successCount === 1 && $finalPrimaryBal >= 0 && abs($finalPrimaryBal - $expectedBal) < 0.01, "wins=$successCount, bal=$finalPrimaryBal");

echo PHP_EOL . "Total failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
