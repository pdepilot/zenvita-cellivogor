<?php
/**
 * Comprehensive isolated test suite for CellVigor 2026 Compensation Plan,
 * 9 Distributor Packages, Binary 40 PV Matching, Monthly Lesser-Leg Wealth Awards,
 * Achievers Celebration Bonus, Unilevel 20/80 Engine, and Multi-Account Preservation.
 *
 * Uses database zenvita_comp2026_test only — never production.
 * Usage: php tests/compensation_plan_2026_runner.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
putenv('ZENVITA_DB_NAME=zenvita_comp2026_test');
$_ENV['ZENVITA_DB_NAME'] = 'zenvita_comp2026_test';

require_once $root . '/bootstrap/app.php';

$failed = 0;
function c_assert(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    $status = $ok ? 'PASS' : 'FAIL';
    if (!$ok) {
        $failed++;
    }
    echo str_pad($status, 8) . $name . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
}

function c_admin_pdo(): PDO
{
    global $config;
    return new PDO(
        'mysql:host=' . $config['host'] . ';charset=utf8mb4',
        $config['user'],
        $config['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function c_reset_db(): void
{
    $sql = file_get_contents(dirname(__DIR__) . '/tests/fixtures/phase1b_schema.sql');
    if ($sql === false) {
        throw new RuntimeException('Missing fixtures schema.');
    }
    $sql = str_replace('zenvita_phase1b_test', 'zenvita_comp2026_test', $sql);
    $pdo = c_admin_pdo();
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--')) {
            continue;
        }
        $pdo->exec($stmt);
    }

    // Seed the 9 official packages + 10 awards + settings directly via migration logic
    $db = db();
    $packagesData = [
        ['crystal', 'Crystal', '1 Big Bottle', 20000.00, 1, 15, 2700.00, 5.00, 10, 1200.00, 12000.00, 0, 5.00, 0.00, 3, 'confirmed', null],
        ['emerald', 'Emerald', '2 Big Bottles', 40000.00, 2, 30, 5400.00, 6.00, 20, 1440.00, 28800.00, 2, 6.00, 0.00, 4, 'confirmed', null],
        ['luxury', 'Luxury', '4 Big Bottles', 80000.00, 4, 60, 10800.00, 7.00, 40, 1680.00, 67200.00, 3, 7.00, 0.00, 5, 'confirmed', null],
        ['leadership', 'Leadership', '8 Big Bottles', 160000.00, 8, 120, 21600.00, 8.00, 50, 1920.00, 96000.00, 4, 8.00, 0.00, 6, 'confirmed', null],
        ['visionary', 'Visionary', '15 Big Bottles', 300000.00, 15, 225, 40500.00, 10.00, 70, 2400.00, 168000.00, 6, 9.00, 0.00, 7, 'confirmed', null],
        ['imperial', 'Imperial', '30 Big Bottles', 600000.00, 30, 459, 82620.00, 11.00, 85, 2640.00, 224400.00, 6, 10.00, 0.00, 8, 'confirmed', null],
        ['gold_growth', 'Gold/Growth', '45 Big Bottles', 900000.00, 45, 675, 121500.00, 12.00, 100, 2880.00, 288000.00, 6, 11.00, 0.00, 9, 'pending_confirmation', '[6,4,4,3,3,2,2,2,2]'],
        ['outstanding', 'Outstanding', '60 Big Bottles', 1200000.00, 60, 900, 162000.00, 13.00, 120, 3120.00, 374400.00, 6, 12.00, 0.00, 0, 'pending_confirmation', null],
        ['royal', 'Royal', '75 Big Bottles', 1500000.00, 75, 1125, 202500.00, 15.00, 140, 3600.00, 504000.00, 6, 30.00, 15.00, 10, 'confirmed', null],
    ];
    $db->exec("UPDATE packages SET is_active = 0");
    $insPkg = $db->prepare(
        'INSERT INTO packages (code, name, description, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap, indirect_max_generation, unilevel_rate, unilevel_personal_rate, unilevel_generations, unilevel_config_status, unilevel_generation_values, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
    );
    foreach ($packagesData as $r) {
        $insPkg->execute($r);
    }

    $db->exec(
        "INSERT INTO settings (setting_key, setting_value) VALUES
         ('pv_exchange_rate', '600'),
         ('direct_rate', '30'),
         ('pair_pv', '40'),
         ('binary_qualification', '0'),
         ('unilevel_binary_pv_percent', '20'),
         ('unilevel_pool_pv_percent', '80'),
         ('celebration_direct_percent', '10'),
         ('celebration_second_gen_percent', '5')
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );

    $awardsList = [
        ['Rising Star Award', 1500, 'cash', 80000.00, '', 1],
        ['Bronze Achiever Award', 5000, 'physical', 200000.00, 'Tablet worth ₦200,000', 2],
        ['Silver Excellence Award', 10000, 'physical', 300000.00, 'Laptop worth ₦300,000', 3],
        ['Gold Champion Award', 30000, 'cash', 1000000.00, '', 4],
        ['Platinum Elite Award', 70000, 'physical', 2000000.00, 'Trip worth ₦2,000,000', 5],
        ['Diamond Ambassador Award', 170000, 'physical', 7000000.00, 'Car worth ₦7,000,000', 6],
        ['Royal Executive Award', 380000, 'physical', 13000000.00, 'Car worth ₦13,000,000', 7],
        ['Grand Imperial Award', 1000000, 'physical', 30000000.00, 'Land worth ₦30,000,000', 8],
        ['Presidential Legacy Award', 1900000, 'physical', 50000000.00, 'House worth ₦50,000,000', 9],
        ['Ultimate Billionaire Legacy Award', 3500000, 'physical', 100000000.00, 'Mansion worth ₦100,000,000', 10],
    ];
    $insAwd = $db->prepare(
        "INSERT INTO pv_awards (title, description, left_pv_required, right_pv_required, lesser_leg_pv_required, cash_amount, reward_type, reward_value, material_prize, sort_order, status)
         VALUES (?, 'Monthly lesser-leg award', ?, ?, ?, ?, ?, ?, ?, ?, 'active')"
    );
    foreach ($awardsList as [$t, $pv, $rt, $rv, $mp, $so]) {
        $insAwd->execute([$t, $pv, $pv, $pv, $rt === 'cash' ? $rv : 0.0, $rt, $rv, $mp, $so]);
    }
}

c_reset_db();
$pdo = db();
$admin = ['id' => 2, 'role' => 'admin'];

// 1. Verify all 9 packages & PV values
$pkgs = $pdo->query('SELECT * FROM packages WHERE is_active = 1 ORDER BY price ASC')->fetchAll(PDO::FETCH_ASSOC);
$expectedPkgs = [
    'crystal' => [20000, 15, 1200, 10, 12000],
    'emerald' => [40000, 30, 1440, 20, 28800],
    'luxury' => [80000, 60, 1680, 40, 67200],
    'leadership' => [160000, 120, 1920, 50, 96000],
    'visionary' => [300000, 225, 2400, 70, 168000],
    'imperial' => [600000, 459, 2640, 85, 224400],
    'gold_growth' => [900000, 675, 2880, 100, 288000],
    'outstanding' => [1200000, 900, 3120, 120, 374400],
    'royal' => [1500000, 1125, 3600, 140, 504000],
];
$allPkgsOk = count($pkgs) === 9;
foreach ($pkgs as $p) {
    $e = $expectedPkgs[$p['code']] ?? null;
    if (!$e || (int) $p['price'] !== $e[0] || (int) $p['pv'] !== $e[1] || (int) $p['pair_amount'] !== $e[2] || (int) $p['daily_pairs'] !== $e[3] || (int) $p['daily_cap'] !== $e[4]) {
        $allPkgsOk = false;
    }
}
c_assert('1. All 9 packages, PV, pair rates, and daily limits match spec', $allPkgsOk);

// 2. Direct & 5-generation Indirect Referral Bonus (with Royal + package eligibility)
// Build a 6-gen sponsor chain above new Royal member:
// Gen 6 (root, Royal) -> Gen 5 (Visionary) -> Gen 4 (Leadership) -> Gen 3 (Luxury) -> Gen 2 (Emerald) -> Direct Sponsor (Crystal) -> New Royal Member
$royalId = (int) $pdo->query("SELECT id FROM packages WHERE code = 'royal'")->fetchColumn();
$pdo->prepare('UPDATE users SET package_id = ? WHERE id = 1')->execute([$royalId]); // root = Royal

$chainSpecs = [
    ['gen5vis', 'Visionary', 'rootmember', 'left', 'g5@test.local'],
    ['gen4lead', 'Leadership', 'gen5vis', 'left', 'g4@test.local'],
    ['gen3lux', 'Luxury', 'gen4lead', 'left', 'g3@test.local'],
    ['gen2em', 'Emerald', 'gen3lux', 'left', 'g2@test.local'],
    ['sponsor1', 'Crystal', 'gen2em', 'left', 's1@test.local'],
];
$chainIds = ['gen6' => 1];
foreach ($chainSpecs as $idx => [$uname, $pkgName, $sp, $side, $em]) {
    $r = process_member_registration($pdo, $admin, [
        'username' => $uname, 'password' => 'Secret1234', 'firstName' => $uname, 'lastName' => 'Test',
        'email' => $em, 'phone' => '0801000000' . $idx, 'package' => $pkgName, 'sponsor' => $sp, 'side' => $side,
    ]);
    $chainIds[$uname] = (int) $r['userId'];
}

// Clear wallets before registering the Royal member so we measure exact Royal registration payouts!
$pdo->exec('UPDATE wallets SET available_balance = 0');
$royalReg = process_member_registration($pdo, $admin, [
    'username' => 'newroyal', 'password' => 'Secret1234', 'firstName' => 'New', 'lastName' => 'Royal',
    'email' => 'newroyal@test.local', 'phone' => '08020000099', 'package' => 'Royal', 'sponsor' => 'sponsor1', 'side' => 'left',
]);

$bal = static function (int $uid) use ($pdo): float {
    return (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $uid")->fetchColumn();
};

// Direct Sponsor (sponsor1): 1,125 * 600 * 30% = 202,500
// Gen 2 (gen2em, Emerald, max_gen=2): 1,125 * 600 * 2% = 13,500
// Gen 3 (gen3lux, Luxury, max_gen=3): 1,125 * 600 * 1% = 6,750
// Gen 4 (gen4lead, Leadership, max_gen=4): 1,125 * 600 * 1% = 6,750
// Gen 5 (gen5vis, Visionary, max_gen=6): 1,125 * 600 * 0.5% = 3,375
// Gen 6 (root, Royal, max_gen=6): 1,125 * 600 * 0.5% = 3,375 (+ any pairing on root if triggered)
$dirGot = $bal($chainIds['sponsor1']);
$g2Got = $bal($chainIds['gen2em']);
$g3Got = $bal($chainIds['gen3lux']);
$g4Got = $bal($chainIds['gen4lead']);
$g5Got = $bal($chainIds['gen5vis']);
$g6Ind = (float) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM commissions WHERE user_id = 1 AND commission_type = 'Indirect Referral' AND package_name = 'Royal'")->fetchColumn();

c_assert('2. Direct referral bonus on Royal (1,125 * 600 * 30% = 202,500)', abs($dirGot - 202500.0) < 0.01, "got=$dirGot");
c_assert('3. Indirect 2nd-6th gen bonuses (13500, 6750, 6750, 3375, 3375)', abs($g2Got - 13500.0) < 0.01 && abs($g3Got - 6750.0) < 0.01 && abs($g4Got - 6750.0) < 0.01 && abs($g5Got - 3375.0) < 0.01 && abs($g6Ind - 3375.0) < 0.01);

// 4. Package-based indirect eligibility: Crystal at Gen 2 must NOT get paid and must NOT redistribute to Gen 3!
$pdo->prepare("UPDATE users SET package_id = (SELECT id FROM packages WHERE code = 'crystal') WHERE id = ?")->execute([$chainIds['gen2em']]);
$g2Before = $bal($chainIds['gen2em']);
$g3Before = $bal($chainIds['gen3lux']);
process_member_registration($pdo, $admin, [
    'username' => 'crystalchild', 'password' => 'Secret1234', 'firstName' => 'Cry', 'lastName' => 'Child',
    'email' => 'cc@test.local', 'phone' => '08030000011', 'package' => 'Emerald', 'sponsor' => 'sponsor1', 'side' => 'right',
]);
$g2After = $bal($chainIds['gen2em']);
$g3After = $bal($chainIds['gen3lux']);
// Emerald = 30 PV * 600 = 18,000. Gen 2 (Crystal, ineligible) gets 0. Gen 3 (Luxury, eligible) gets 1% = 180 (not 2%+1%).
c_assert('4. Ineligible Crystal skipped at Gen 2 without redistribution to Gen 3', abs($g2After - $g2Before) < 0.01 && abs(($g3After - $g3Before) - 180.0) < 0.01);

// 5. Upgrade commission uses qualifying PV diff (Crystal 15 PV -> Emerald 30 PV = 15 PV diff * 600 * 30% = 2,700)
$pdo->exec('UPDATE wallets SET available_balance = 50000 WHERE user_id = ' . $chainIds['sponsor1']);
$s1U = $pdo->query('SELECT * FROM users WHERE id = ' . $chainIds['sponsor1'])->fetch();
$upg = process_member_package_upgrade($pdo, $s1U, 'emerald', 'comp-upg-1');
// sponsor1's sponsor is gen2em -> receives 15 * 600 * 30% = 2,700!
$g2AfterUpg = $bal($chainIds['gen2em']);
c_assert('5. Upgrade bonus calculated from qualifying PV diff (15 * 600 * 30% = 2,700)', abs(($g2AfterUpg - $g2After) - 2700.0) < 0.01);

// 6. Binary matching 40 PV for all 9 packages + daily limits + carry-forward
$binOk = true;
foreach ($pkgs as $p) {
    $pdo->exec("DELETE FROM commissions WHERE user_id = 1 AND commission_type = 'Pairing'");
    $pdo->exec("UPDATE wallets SET available_balance = 0 WHERE user_id = 1");
    $excessPairs = (int) $p['daily_pairs'] + 2;
    $pvLeft = ($excessPairs * 40) + 15; // +15 unmatched PV carry-forward
    $pvRight = ($excessPairs * 40) + 25;
    $pdo->prepare('UPDATE users SET package_id = ?, left_pv = ?, right_pv = ? WHERE id = 1')
        ->execute([(int) $p['id'], $pvLeft, $pvRight]);

    $pdo->beginTransaction();
    $res = settle_binary_pairing($pdo, 1);
    $pdo->commit();

    $u1Row = $pdo->query('SELECT left_pv, right_pv FROM users WHERE id = 1')->fetch();
    $expectedAmt = (float) $p['daily_cap'];
    $expectedLeftRem = $pvLeft - ((int) $p['daily_pairs'] * 40);
    $expectedRightRem = $pvRight - ((int) $p['daily_pairs'] * 40);

    if (!$res || (int) $res['pairs'] !== (int) $p['daily_pairs'] || abs((float) $res['amount'] - $expectedAmt) > 0.01 || (int) $u1Row['left_pv'] !== $expectedLeftRem || (int) $u1Row['right_pv'] !== $expectedRightRem) {
        $binOk = false;
    }
}
c_assert('6. Binary 40 PV matching, daily caps, and PV carry-forward across all 9 packages', $binOk);

// 7. Monthly lesser-leg award qualification + 10 awards + physical vs cash + calendar reset + celebration bonus
$awardsCount = (int) $pdo->query("SELECT COUNT(*) FROM pv_awards WHERE status = 'active'")->fetchColumn();
c_assert('7a. All 10 Wealth & Excellence Awards active', $awardsCount === 10);

// Member: sponsor1 (Direct upline = gen2em, 2nd Gen = gen3lux)
$pdo->exec('UPDATE wallets SET available_balance = 0 WHERE user_id IN (' . $chainIds['sponsor1'] . ',' . $chainIds['gen2em'] . ',' . $chainIds['gen3lux'] . ')');
record_monthly_leg_pv($pdo, $chainIds['sponsor1'], 'left', 6000, '2026-12');
record_monthly_leg_pv($pdo, $chainIds['sponsor1'], 'right', 5500, '2026-12'); // lesser = 5,500 -> qualifies for Rising Star (1,500 cash 80k) & Bronze Achiever (5,000 physical Tablet 200k)
$grantsDec = evaluate_monthly_wealth_awards($pdo, $chainIds['sponsor1'], '2026-12');
$grantsDecDup = evaluate_monthly_wealth_awards($pdo, $chainIds['sponsor1'], '2026-12'); // duplicate prevention!

// Celebration bonus for Rising Star (80k: 8k + 4k) + Bronze Achiever (200k: 20k + 10k) => Direct upline = 28k, 2nd Gen = 14k!
$upline1Celeb = $bal($chainIds['gen2em']);
$upline2Celeb = $bal($chainIds['gen3lux']);
$qualifierBalAfter = $bal($chainIds['sponsor1']); // Physical reward must NOT auto-pay cash!

// Next calendar month (2027-01): lesser leg resets to 0 unless new PV arrives!
$mJan = get_monthly_leg_pv($pdo, $chainIds['sponsor1'], '2027-01');
record_monthly_leg_pv($pdo, $chainIds['sponsor1'], 'left', 1600, '2027-01');
record_monthly_leg_pv($pdo, $chainIds['sponsor1'], 'right', 1600, '2027-01');
$grantsJan = evaluate_monthly_wealth_awards($pdo, $chainIds['sponsor1'], '2027-01');

c_assert('7b. Monthly lesser-leg awards & duplicate prevention', count($grantsDec) === 2 && count($grantsDecDup) === 0);
c_assert('7c. Physical reward NOT auto-paid as cash to qualifier', abs($qualifierBalAfter - 0.0) < 0.01);
c_assert('7d. Calendar month reset allows new month qualification', $mJan['lesser'] === 0 && count($grantsJan) === 1);
c_assert('7e. Achievers Celebration Bonus (10% Direct = 28k, 5% 2nd Gen = 14k)', abs($upline1Celeb - 28000.0) < 0.01 && abs($upline2Celeb - 14000.0) < 0.01);

// 8. Unilevel 20% binary / 80% unilevel + Personal Repurchase (Royal 15%) + unconfirmed config flagging
// Set newroyal's sponsor (sponsor1) to Royal, and gen2em to Outstanding (pending_confirmation)
$pdo->prepare('UPDATE users SET package_id = ? WHERE id = ?')->execute([$royalId, $chainIds['sponsor1']]);
$outId = (int) $pdo->query("SELECT id FROM packages WHERE code = 'outstanding'")->fetchColumn();
$pdo->prepare('UPDATE users SET package_id = ? WHERE id = ?')->execute([$outId, $chainIds['gen2em']]);
$newRoyalU = $pdo->query('SELECT * FROM users WHERE id = ' . (int) $royalReg['userId'])->fetch();
$s1BeforeUni = $bal($chainIds['sponsor1']);
$nrBeforeUni = $bal((int) $royalReg['userId']);
$uniRes = process_unilevel_repurchase($pdo, $newRoyalU, 100, 0.0, 'repurchase', 'uni-test-1', false);
// 100 PV -> 20 binary PV, 80 unilevel PV.
// Royal PRB = 80 * 600 * 15% = 7,200.
// Gen 1 (sponsor1, Royal, 30%) = 80 * 600 * 30% = 14,400.
// Gen 2 (gen2em, Outstanding, pending_confirmation) -> flagged in unconfirmedFlagged!
$nrAfterUni = $bal((int) $royalReg['userId']);
$s1AfterUni = $bal($chainIds['sponsor1']);
c_assert('8. Unilevel 20/80 split, Royal 15% PRB (7,200), 30% Team (14,400), unconfirmed flagged', $uniRes['binaryPv'] === 20 && $uniRes['unilevelPv'] === 80 && abs(($nrAfterUni - $nrBeforeUni) - 7200.0) < 0.01 && abs(($s1AfterUni - $s1BeforeUni) - 14400.0) < 0.01 && count($uniRes['unconfirmedFlagged']) >= 1);

// 9. Multi-account email + Primary Account deduction preserved on upgrade & unilevel wallet repurchase
$secReg = process_member_registration($pdo, $admin, [
    'username' => 'royal_sec', 'password' => 'Secret1234', 'firstName' => 'Royal', 'lastName' => 'Sec',
    'email' => 'newroyal@test.local', 'phone' => '08055556666', 'package' => 'Crystal', 'sponsor' => 'newroyal', 'side' => 'right',
]);
$pdo->prepare('UPDATE wallets SET available_balance = 30000 WHERE user_id = ?')->execute([(int) $royalReg['userId']]); // Primary wallet
$pdo->prepare('UPDATE wallets SET available_balance = 100000 WHERE user_id = ?')->execute([(int) $secReg['userId']]); // Secondary wallet
$secU = $pdo->query('SELECT * FROM users WHERE id = ' . (int) $secReg['userId'])->fetch();
$secUpg = process_member_package_upgrade($pdo, $secU, 'emerald', 'multi-preserve-1'); // 20,000 deducted from Primary
$priAfter = $bal((int) $royalReg['userId']);
$secAfter = $bal((int) $secReg['userId']);
c_assert('9. Secondary upgrade deducts from Primary wallet (multi-account preserved)', $secUpg['ok'] && (int) $secUpg['payerUserId'] === (int) $royalReg['userId'] && abs($secAfter - 100000.0) < 0.01 && $priAfter < 30000.0);

echo PHP_EOL . "Total failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
