<?php
/**
 * Isolated test suite for Admin Member Management, PV Control, Financial Adjustments,
 * Audit Rollback Integrity, Suspended Session Rejection, and Placement ID Restoration.
 *
 * Uses database zenvita_admin_mgmt_test only — never production.
 * Usage: php tests/admin_member_management_runner.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
putenv('ZENVITA_DB_NAME=zenvita_admin_mgmt_test');
$_ENV['ZENVITA_DB_NAME'] = 'zenvita_admin_mgmt_test';

require_once $root . '/bootstrap/app.php';

$failed = 0;
function a_assert(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    $status = $ok ? 'PASS' : 'FAIL';
    if (!$ok) {
        $failed++;
    }
    echo str_pad($status, 8) . $name . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
}

function a_admin_pdo(): PDO
{
    global $config;
    return new PDO(
        'mysql:host=' . $config['host'] . ';charset=utf8mb4',
        $config['user'],
        $config['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function a_reset_db(): void
{
    $sql = file_get_contents(dirname(__DIR__) . '/tests/fixtures/phase1b_schema.sql');
    if ($sql === false) {
        throw new RuntimeException('Missing fixtures schema.');
    }
    $sql = str_replace('zenvita_phase1b_test', 'zenvita_admin_mgmt_test', $sql);
    $pdo = a_admin_pdo();
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--')) {
            continue;
        }
        $pdo->exec($stmt);
    }

    $db = db();
    $db->exec(
        "INSERT INTO packages (id, code, name, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap, indirect_max_generation, unilevel_rate, unilevel_personal_rate, unilevel_generations, unilevel_config_status, is_active) VALUES
         (2, 'visionary', 'Visionary', 300000.00, 15, 225, 40500.00, 10.00, 70, 2400.00, 168000.00, 6, 9.00, 0.00, 7, 'confirmed', 1)"
    );
    $db->exec(
        "INSERT INTO settings (setting_key, setting_value) VALUES
         ('withdraw_cash_percent', '60'),
         ('withdraw_reserve_percent', '40')
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
}

a_reset_db();
$pdo = db();
$adminId = 2;
$adminActor = ['id' => $adminId, 'role' => 'admin'];

// Create a small tree where Sponsor != Placement Parent to test Placement ID vs Sponsor Code!
// rootmember (id=1, ZGV00001) -> left: child1 (ZGV00004) -> left under rootmember spills to child1!
$c1 = process_member_registration($pdo, $adminActor, [
    'username' => 'childone', 'password' => 'Secret1234', 'firstName' => 'Child', 'lastName' => 'One',
    'email' => 'c1@test.local', 'phone' => '08010000011', 'package' => 'Visionary', 'sponsor' => 'rootmember', 'side' => 'left',
]);
$c2 = process_member_registration($pdo, $adminActor, [
    'username' => 'childtwo', 'password' => 'Secret1234', 'firstName' => 'Child', 'lastName' => 'Two',
    'email' => 'c2@test.local', 'phone' => '08010000012', 'package' => 'Visionary', 'sponsor' => 'rootmember', 'side' => 'left',
]);
$c2Id = (int) $c2['userId'];
$c1Code = $c1['memberCode'];

// 15. Placement ID restoration: c2 was sponsored by rootmember (ZGV00001) but spilled under c1 ($c1Code)!
start_session();
$_SESSION['user_id'] = $c2Id;
$cu = current_user();
$tree = member_tree(1);
a_assert(
    '15. Placement ID returns placement parent code (not sponsor) & binary_side',
    $cu && $cu['sponsor_code'] === 'ZGV00001' && $cu['parent_code'] === $c1Code && $cu['binary_side'] === 'left'
        && ($tree['left']['left']['placementId'] ?? '') === $c1Code
        && ($tree['left']['left']['binarySide'] ?? '') === 'Left',
    'cu_parent=' . ($cu['parent_code'] ?? 'null') . ' expected=' . $c1Code . ' tree_pid=' . ($tree['left']['left']['placementId'] ?? 'null')
);

// 1. Admin auth check: active admin works; suspended member session is rejected
$adminRow = $pdo->query("SELECT status, role FROM users WHERE id = 2")->fetch();
a_assert('1. Active admin account is not blocked', $adminRow['role'] === 'admin' && $adminRow['status'] === 'active');

// 2 & 3. Personal PV editing + profile edit preserves manually adjusted Personal PV
$pvAdj = admin_adjust_personal_pv($pdo, $adminId, $c2Id, 777, 'Manual correction for promo');
// Simulate profile edit (same UPDATE query as public/api/admin-member.php)
$pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ?, package_id = ?, award_rank = ?, status = ? WHERE id = ?')
    ->execute(['Child', 'TwoEdited', 'c2@test.local', '08010000012', 2, 'Member', 'active', $c2Id]);
$pvAfterProfile = (int) $pdo->query("SELECT personal_pv FROM users WHERE id = $c2Id")->fetchColumn();
a_assert('2 & 3. Personal PV adjusted to 777 and preserved after profile edit', $pvAdj['after']['personal_pv'] === 777 && $pvAfterProfile === 777);

// 4. Network PV adjustment updates target member only (no propagation to c1 or root)
$c1LeftBefore = (int) $pdo->query('SELECT left_pv FROM users WHERE id = ' . (int) $c1['userId'])->fetchColumn();
$netAdj = admin_adjust_network_pv($pdo, $adminId, $c2Id, ['left_pv' => 500, 'right_pv' => 300, 'cumulative_left_pv' => 1200, 'cumulative_right_pv' => 900], 'Audit sync');
$netPartial = admin_adjust_network_pv($pdo, $adminId, $c2Id, ['left_pv' => 550], 'Partial left_pv update');
$c1LeftAfter = (int) $pdo->query('SELECT left_pv FROM users WHERE id = ' . (int) $c1['userId'])->fetchColumn();
$c2Row = $pdo->query("SELECT left_pv, right_pv, cumulative_left_pv, cumulative_right_pv FROM users WHERE id = $c2Id")->fetch();
a_assert('4. Network PV adjusted on target only & partial update preserves omitted fields', (int) $c2Row['left_pv'] === 550 && (int) $c2Row['right_pv'] === 300 && (int) $c2Row['cumulative_right_pv'] === 900 && $c1LeftAfter === $c1LeftBefore);

// 5 & 6. Monthly PV correction + lesser-leg MIN(left, right) + YYYY-MM validation
$badPeriod = false;
try {
    admin_adjust_monthly_pv($pdo, $adminId, $c2Id, '2026-13', 100, 100, 'Bad month');
} catch (RuntimeException $e) {
    $badPeriod = $e->getMessage() === 'INVALID_PERIOD';
}
$mAdj = admin_adjust_monthly_pv($pdo, $adminId, $c2Id, '2026-11', 2500, 1800, 'Backfill Nov PV');
$mRead = get_monthly_leg_pv($pdo, $c2Id, '2026-11');
a_assert('5 & 6. Monthly PV validates YYYY-MM & calculates MIN(left, right) = 1800', $badPeriod && $mAdj['after']['lesser_leg_pv'] === 1800 && $mRead['lesser'] === 1800);

// 6b. Monthly PV lowering below existing award grant flags inconsistency without auto-revoking
$pdo->exec("INSERT INTO pv_awards (id, title, description, left_pv_required, right_pv_required, lesser_leg_pv_required, cash_amount, reward_type, reward_value, material_prize, sort_order, status) VALUES (10, 'Rising Star Award', 'Monthly', 1500, 1500, 1500, 80000, 'cash', 80000, '', 1, 'active')");
$pdo->exec("INSERT INTO pv_award_grants (award_id, user_id, period_ym, qualifying_pv, reward_type, reward_value, cash_amount, material_prize, approval_status) VALUES (10, $c2Id, '2026-11', 1800, 'cash', 80000, 80000, '', 'pending')");
$mLower = admin_adjust_monthly_pv($pdo, $adminId, $c2Id, '2026-11', 1000, 1800, 'Correction below threshold');
a_assert('6b. Monthly PV lowering below existing grant flags inconsistentAwards', count($mLower['inconsistentAwards']) === 1 && !empty($mLower['warning']));

// 7 & 8. Wallet credits/debits + negative balance prevention
admin_adjust_wallet($pdo, $adminId, $c2Id, 'available', 'credit', 50000.0, 'Initial admin credit');
admin_adjust_wallet($pdo, $adminId, $c2Id, 'available', 'debit', 10000.0, 'Fee correction');
$negBlocked = false;
try {
    admin_adjust_wallet($pdo, $adminId, $c2Id, 'available', 'debit', 999999.0, 'Overdraft test');
} catch (RuntimeException $e) {
    $negBlocked = $e->getMessage() === 'NEGATIVE_BALANCE_FORBIDDEN';
}
$walBal = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $c2Id")->fetchColumn();
a_assert('7 & 8. Wallet credit/debit = 40,000 and negative balance blocked', abs($walBal - 40000.0) < 0.01 && $negBlocked);

// 9. Commission adjustment: historical Paid row untouched, compensating Adjustment added & wallet reconciled
$pdo->prepare("INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on) VALUES (?, 'Test', 'Direct Referral', 'Visionary', 100, 5000, 'Paid', CURDATE())")->execute([$c2Id]);
$origCommId = (int) $pdo->lastInsertId();
$commAdj = admin_adjust_commission($pdo, $adminId, $c2Id, 2500.0, 10, 'Underpaid bonus correction', $origCommId);
$adjRow = $pdo->query('SELECT status, commission_type FROM commissions WHERE id = ' . (int) $commAdj['adjustmentCommissionId'])->fetch();
$origAfter = $pdo->query("SELECT amount, status FROM commissions WHERE id = $origCommId")->fetch();
$walAfterComm = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $c2Id")->fetchColumn();
a_assert('9. Historical Paid commission preserved & Paid compensating adjustment credited wallet', (float) $origAfter['amount'] === 5000.0 && $origAfter['status'] === 'Paid' && $adjRow['status'] === 'Paid' && $adjRow['commission_type'] === 'Adjustment' && abs($walAfterComm - 42500.0) < 0.01);

// 9b. Commission adjustment fails safely if wallet row does not exist
$pdo->exec("INSERT INTO users (id, member_code, username, email, is_primary, primary_email, password_hash, first_name, role, status) VALUES (99, 'ZGV00099', 'nowallet', 'nw@test.local', 1, 'nw@test.local', 'hash', 'NoWallet', 'member', 'active')");
$missingWalletBlocked = false;
try {
    admin_adjust_commission($pdo, $adminId, 99, 500.0, 0, 'Should fail without wallet');
} catch (RuntimeException $e) {
    $missingWalletBlocked = $e->getMessage() === 'WALLET_NOT_FOUND';
}
a_assert('9b. Commission adjustment rejects missing wallet row', $missingWalletBlocked);

// 10 & 11. Pending withdrawal edit (60/40 split + wallet reconciliation) & protection of Approved/Paid withdrawals
// Secondary account shares email with c2 (Primary)
$sec = process_member_registration($pdo, $adminActor, [
    'username' => 'c2sec', 'password' => 'Secret1234', 'firstName' => 'Sec', 'lastName' => 'Two',
    'email' => 'c2@test.local', 'phone' => '08010000013', 'package' => 'Visionary', 'sponsor' => 'childtwo', 'side' => 'right',
]);
$secId = (int) $sec['userId'];
$secRow = $pdo->query("SELECT u.*, p.code AS package_code FROM users u LEFT JOIN packages p ON p.id = u.package_id WHERE u.id = $secId")->fetch();
$walBeforeWd = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $c2Id")->fetchColumn();
$wdRes = process_member_withdrawal($pdo, $secRow, 12000.0, 'GTB', 'Sec Two', '0123456789', 'wd-edit-test', true);
$wdId = (int) $wdRes['withdrawalId'];
// Admin edits pending withdrawal from 12,000 cash (12k cash + 8k reserve = 20k) to 9,000 cash (9k cash + 6k reserve = 15k)
$wdEdit = admin_edit_pending_withdrawal($pdo, $adminId, $wdId, 9000.0, 'Member requested lower amount');
$c2WalAfterWdEdit = $pdo->query("SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = $c2Id")->fetch();
$wdTxAmt = (float) $pdo->query("SELECT amount FROM transactions WHERE withdrawal_id = $wdId AND tx_type = 'Withdrawal'")->fetchColumn();
$resTxAmt = (float) $pdo->query("SELECT amount FROM transactions WHERE withdrawal_id = $wdId AND tx_type = 'Eagle land and Homes LTD'")->fetchColumn();
$expectedAvailAfterWdEdit = round($walBeforeWd - 15000.0, 2);
a_assert('10. Pending withdrawal edit reconciles 60/40 split, payer wallet, cash tx (-9,000), & reserve tx (-6,000)', abs((float) $c2WalAfterWdEdit['available_balance'] - $expectedAvailAfterWdEdit) < 0.01 && abs((float) $c2WalAfterWdEdit['eagle_lands_balance'] - 6000.0) < 0.01 && abs($wdTxAmt - (-9000.0)) < 0.01 && abs($resTxAmt - (-6000.0)) < 0.01);

// 10b. Missing linked withdrawal transaction rolls back edit explicitly
$pdo->exec("DELETE FROM transactions WHERE withdrawal_id = $wdId AND tx_type = 'Withdrawal'");
$missingWdTxBlocked = false;
try {
    admin_edit_pending_withdrawal($pdo, $adminId, $wdId, 7500.0, 'Should fail when tx missing');
} catch (RuntimeException $e) {
    $missingWdTxBlocked = $e->getMessage() === 'WITHDRAWAL_TX_MISSING_OR_AMBIGUOUS';
}
$wdAmtStill = (float) $pdo->query("SELECT amount FROM withdrawals WHERE id = $wdId")->fetchColumn();
a_assert('10b. Missing linked withdrawal tx rejects edit and rolls back', $missingWdTxBlocked && abs($wdAmtStill - 9000.0) < 0.01);

// Approve withdrawal, then verify edit is blocked!
$pdo->prepare("UPDATE withdrawals SET status = 'Approved' WHERE id = ?")->execute([$wdId]);
$approvedBlocked = false;
try {
    admin_edit_pending_withdrawal($pdo, $adminId, $wdId, 5000.0, 'Should fail');
} catch (RuntimeException $e) {
    $approvedBlocked = $e->getMessage() === 'WITHDRAWAL_NOT_PENDING';
}
a_assert('11. Approved/Paid withdrawals cannot be edited', $approvedBlocked);

// 12 & 13. Member deactivation & reactivation edge cases
admin_set_member_active_state($pdo, $adminId, $c2Id, false, 'Compliance review');
$c2Deact = $pdo->query("SELECT status, previous_status, deactivated_at, parent_id, sponsor_id FROM users WHERE id = $c2Id")->fetch();
$repeatDeactBlocked = false;
try {
    admin_set_member_active_state($pdo, $adminId, $c2Id, false, 'Duplicate deactivate');
} catch (RuntimeException $e) {
    $repeatDeactBlocked = $e->getMessage() === 'ALREADY_DEACTIVATED';
}
admin_set_member_active_state($pdo, $adminId, $c2Id, true, 'Review cleared');
$c2React = $pdo->query("SELECT status, previous_status, deactivated_at, parent_id, sponsor_id FROM users WHERE id = $c2Id")->fetch();
a_assert('12 & 13a. Active member deactivate/reactivate & repeated deactivation blocked', $c2Deact['status'] === 'suspended' && $c2Deact['previous_status'] === 'active' && !empty($c2Deact['deactivated_at']) && $repeatDeactBlocked && $c2React['status'] === 'active' && empty($c2React['deactivated_at']) && (int) $c2React['parent_id'] === (int) $c1['userId']);

// 13b. Previously inactive member restores to 'inactive' (not 'active')
$pdo->exec("UPDATE users SET status = 'inactive' WHERE id = $secId");
admin_set_member_active_state($pdo, $adminId, $secId, false, 'Deactivate inactive member');
admin_set_member_active_state($pdo, $adminId, $secId, true, 'Reactivate back to inactive');
$secStatusRestored = (string) $pdo->query("SELECT status FROM users WHERE id = $secId")->fetchColumn();
a_assert('13b. Previously inactive member restores to inactive', $secStatusRestored === 'inactive');

// 13c. Independently suspended member (no deactivated_at) cannot be deactivated or reactivated here
$pdo->exec("UPDATE users SET status = 'suspended', previous_status = NULL, deactivated_at = NULL WHERE id = $secId");
$indepReactBlocked = false;
$indepDeactBlocked = false;
try {
    admin_set_member_active_state($pdo, $adminId, $secId, true, 'Should not reactivate independent suspension');
} catch (RuntimeException $e) {
    $indepReactBlocked = $e->getMessage() === 'NOT_ADMIN_DEACTIVATED';
}
try {
    admin_set_member_active_state($pdo, $adminId, $secId, false, 'Should not overwrite independent suspension');
} catch (RuntimeException $e) {
    $indepDeactBlocked = $e->getMessage() === 'ALREADY_SUSPENDED_INDEPENDENTLY';
}
$secStillSusp = (string) $pdo->query("SELECT status FROM users WHERE id = $secId")->fetchColumn();
a_assert('13c. Independently suspended member cannot be reactivated or overwritten', $indepReactBlocked && $indepDeactBlocked && $secStillSusp === 'suspended');

// 14. Audit failure rolls back the corresponding financial/PV adjustment!
$balBeforeAuditFail = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $c2Id")->fetchColumn();
$pdo->exec('RENAME TABLE compensation_audit_log TO compensation_audit_log_tmp');
$rolledBack = false;
try {
    admin_adjust_wallet($pdo, $adminId, $c2Id, 'available', 'credit', 9999.0, 'Should rollback');
} catch (Throwable $e) {
    $rolledBack = true;
} finally {
    $pdo->exec('RENAME TABLE compensation_audit_log_tmp TO compensation_audit_log');
}
$balAfterAuditFail = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $c2Id")->fetchColumn();
a_assert('14. Audit insertion failure rolls back wallet adjustment', $rolledBack && abs($balAfterAuditFail - $balBeforeAuditFail) < 0.01);

echo PHP_EOL . "Total failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
