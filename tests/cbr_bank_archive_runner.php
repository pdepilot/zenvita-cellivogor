<?php
/**
 * Isolated MariaDB regression suite for:
 * 1. CBR membership ID prefix generation, sponsor/placement lookup, and ZGV->CBR migration
 * 2. Bank details validation and persistence across both INSERT INTO users branches
 * 3. Safe admin member archive and hard-delete safeguards
 */
require_once dirname(__DIR__) . '/bootstrap/app.php';
require_once dirname(__DIR__) . '/app/Support/admin_member_service.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$passed = 0;
$failed = 0;
$assert = function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        fwrite(STDOUT, "  [PASS] {$label}\n");
    } else {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
};

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
$testDb = 'zenvita_cbr_bank_archive_test';

$rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$schemaSql = file_get_contents(dirname(__DIR__) . '/tests/fixtures/phase1b_schema.sql');
$schemaSql = preg_replace('/^DROP DATABASE IF EXISTS .*?;\s*/mi', '', $schemaSql);
$schemaSql = preg_replace('/^CREATE DATABASE .*?;\s*/mi', '', $schemaSql);
$schemaSql = preg_replace('/^USE .*?;\s*/mi', '', $schemaSql);

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$testDb};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec($schemaSql);
ensure_registration_payments_table($pdo);

// Run member archive migration columns on isolated DB
$pdo->exec("ALTER TABLE users
    ADD COLUMN archived_at DATETIME NULL AFTER deactivation_reason,
    ADD COLUMN archived_by INT UNSIGNED NULL AFTER archived_at,
    ADD COLUMN archive_reason VARCHAR(255) NULL AFTER archived_by");

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS compensation_audit_log (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      admin_user_id INT UNSIGNED NULL,
      actor_type ENUM('admin','system','cron') NOT NULL DEFAULT 'admin',
      action_type VARCHAR(60) NOT NULL,
      target_user_id INT UNSIGNED NULL,
      entity_type VARCHAR(40) NULL,
      entity_id VARCHAR(60) NULL,
      target_key VARCHAR(80) NOT NULL,
      before_json TEXT NULL,
      after_json TEXT NULL,
      reason VARCHAR(255) NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// Seed admin + existing root member from phase1b_schema.sql
$adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
$adminActor = ['id' => $adminId, 'role' => 'admin', 'username' => 'admin', 'email' => 'admin@example.com'];
$seedRoot = $pdo->query("SELECT id, member_code FROM users WHERE role = 'member' AND parent_id IS NULL LIMIT 1")->fetch();

fwrite(STDOUT, "\n=== 1. CBR MEMBERSHIP ID & SPONSOR/PLACEMENT LOOKUP ===\n");
$rootRes = process_member_registration($pdo, $adminActor, [
    'username' => 'cbr_root',
    'password' => 'Secret123!',
    'firstName' => 'Root',
    'lastName' => 'Leader',
    'email' => 'root@example.com',
    'phone' => '08011111111',
    'package' => 'Vision',
    'sponsor' => $seedRoot['member_code'],
    'side' => 'left',
]);
$assert(str_starts_with($rootRes['memberCode'], 'CBR') && strlen($rootRes['memberCode']) === 8, 'New member receives CBR0000x code (' . $rootRes['memberCode'] . ')');

$childRes = process_member_registration($pdo, $adminActor, [
    'username' => 'cbr_child',
    'password' => 'Secret123!',
    'firstName' => 'Child',
    'lastName' => 'One',
    'email' => 'child1@example.com',
    'phone' => '08022222222',
    'package' => 'Vision',
    'sponsor' => $rootRes['memberCode'],
    'placementId' => $rootRes['memberCode'],
    'side' => 'left',
]);
$assert(str_starts_with($childRes['memberCode'], 'CBR'), 'Child member receives CBR code (' . $childRes['memberCode'] . ')');
$placed = resolve_placement_member($pdo, $childRes['memberCode'], 'next_user');
$assert($placed['member_code'] === $childRes['memberCode'], 'resolve_placement_member() resolves CBR code');

fwrite(STDOUT, "\n=== 2. PUBLIC REGISTRATION BANK DETAILS & BOTH INSERT PATHS ===\n");
$pdo->prepare(
    "INSERT INTO registration_payments (reference, email, amount, package_id, package_name, sponsor_code, placement_code, placement_side, payment_method, status)
     VALUES ('ZGV-REG-BANK-1', 'bankuser@example.com', 150000.00, 1, 'Vision', ?, ?, 'right', 'paystack', 'paid')"
)->execute([$rootRes['memberCode'], $rootRes['memberCode']]);

$errBankEmpty = '';
try {
    process_member_registration($pdo, null, [
        'username' => 'bank_user_1',
        'password' => 'Secret123!',
        'firstName' => 'Bank',
        'lastName' => 'User',
        'email' => 'bankuser@example.com',
        'phone' => '08033333333',
        'package' => 'Vision',
        'sponsor' => $rootRes['memberCode'],
        'placementId' => $rootRes['memberCode'],
        'side' => 'right',
        'paymentReference' => 'ZGV-REG-BANK-1',
        'bankName' => '   ',
        'accountName' => 'Bank User',
        'accountNumber' => '0123456789',
    ]);
} catch (RuntimeException $e) {
    $errBankEmpty = $e->getMessage();
}
$assert($errBankEmpty === 'BANK_NAME_REQUIRED', 'Public registration rejects empty bankName');

$errAcctNum = '';
try {
    process_member_registration($pdo, null, [
        'username' => 'bank_user_1',
        'password' => 'Secret123!',
        'firstName' => 'Bank',
        'lastName' => 'User',
        'email' => 'bankuser@example.com',
        'phone' => '08033333333',
        'package' => 'Vision',
        'sponsor' => $rootRes['memberCode'],
        'placementId' => $rootRes['memberCode'],
        'side' => 'right',
        'paymentReference' => 'ZGV-REG-BANK-1',
        'bankName' => 'Access Bank',
        'accountName' => 'Bank User',
        'accountNumber' => '12345',
    ]);
} catch (RuntimeException $e) {
    $errAcctNum = $e->getMessage();
}
$assert($errAcctNum === 'ACCOUNT_NUMBER_INVALID', 'Public registration rejects non-10-digit accountNumber');

$bankReg = process_member_registration($pdo, null, [
    'username' => 'bank_user_1',
    'password' => 'Secret123!',
    'firstName' => 'Bank',
    'lastName' => 'User',
    'email' => 'bankuser@example.com',
    'phone' => '08033333333',
    'package' => 'Vision',
    'sponsor' => $rootRes['memberCode'],
    'placementId' => $rootRes['memberCode'],
    'side' => 'right',
    'paymentReference' => 'ZGV-REG-BANK-1',
    'bankName' => '  Access Bank  ',
    'accountName' => '  Bank User  ',
    'accountNumber' => ' 0123456789 ',
]);
$savedBank = $pdo->prepare('SELECT member_code, bank_name, account_name, account_number FROM users WHERE id = ?');
$savedBank->execute([$bankReg['userId']]);
$bankRow = $savedBank->fetch();
$assert(
    str_starts_with((string) $bankRow['member_code'], 'CBR')
    && $bankRow['bank_name'] === 'Access Bank'
    && $bankRow['account_name'] === 'Bank User'
    && $bankRow['account_number'] === '0123456789',
    'Public registration (multi-account path) saves trimmed bank details and CBR code'
);

// Test non-multi-account INSERT path on a separate isolated DB
$legacyDb = 'zenvita_cbr_legacy_insert_test';
$rootPdo->exec("DROP DATABASE IF EXISTS `{$legacyDb}`");
$rootPdo->exec("CREATE DATABASE `{$legacyDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$legacyPdo = new PDO("mysql:host={$host};port={$port};dbname={$legacyDb};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$legacyPdo->exec($schemaSql);
$legacyPdo->exec('ALTER TABLE users DROP INDEX uq_users_primary_email, DROP COLUMN is_primary, DROP COLUMN primary_email');
$assert(has_multi_account_schema($legacyPdo) === false, 'Legacy DB has multi-account schema disabled');
$legacyAdmin = ['id' => 1, 'role' => 'admin', 'username' => 'admin', 'email' => 'admin@example.com'];
$legRootCode = (string) $legacyPdo->query("SELECT member_code FROM users WHERE role = 'member' AND parent_id IS NULL LIMIT 1")->fetchColumn();
$legRes = process_member_registration($legacyPdo, $legacyAdmin, [
    'username' => 'legacy_bank',
    'password' => 'Secret123!',
    'firstName' => 'Legacy',
    'lastName' => 'Bank',
    'email' => 'legacy@example.com',
    'phone' => '08044444444',
    'package' => 'Vision',
    'sponsor' => $legRootCode,
    'side' => 'left',
    'bankName' => 'Zenith Bank',
    'accountName' => 'Legacy Bank',
    'accountNumber' => '9876543210',
]);
$legRow = $legacyPdo->query('SELECT member_code, bank_name, account_name, account_number FROM users WHERE id = ' . (int) $legRes['userId'])->fetch();
$assert(
    str_starts_with((string) $legRow['member_code'], 'CBR')
    && $legRow['bank_name'] === 'Zenith Bank'
    && $legRow['account_name'] === 'Legacy Bank'
    && $legRow['account_number'] === '9876543210',
    'Non-multi-account INSERT path also saves bank details and CBR code'
);
$rootPdo->exec("DROP DATABASE IF EXISTS `{$legacyDb}`");

fwrite(STDOUT, "\n=== 3. SAFE ADMIN MEMBER ARCHIVE & DELETION ===\n");
$errRootArch = '';
try {
    admin_archive_member($pdo, $adminId, (int) $seedRoot['id'], 'Attempt root archive');
} catch (RuntimeException $e) {
    $errRootArch = $e->getMessage();
}
$assert($errRootArch === 'PROTECTED_ROOT_ACCOUNT', 'Root binary member is protected from archiving');

$errAdminDel = '';
try {
    admin_delete_member($pdo, $adminId, $adminId, 'Attempt admin delete');
} catch (RuntimeException $e) {
    $errAdminDel = $e->getMessage();
}
$assert($errAdminDel === 'PROTECTED_ACCOUNT', 'Admin account is protected from deletion');

// Member with financial history (bankReg got direct bonus or let's add a commission/wallet)
$pdo->prepare('UPDATE wallets SET available_balance = 5000.00 WHERE user_id = ?')->execute([$bankReg['userId']]);
$errFinDel = '';
try {
    admin_delete_member($pdo, $adminId, (int) $bankReg['userId'], 'Attempt delete with balance');
} catch (RuntimeException $e) {
    $errFinDel = $e->getMessage();
}
$assert($errFinDel === 'DELETE_BLOCKED_FINANCIAL_HISTORY', 'Hard delete blocked when member has wallet balance / financial history');

// Member with downline cannot be hard-deleted
$downRes = process_member_registration($pdo, $adminActor, [
    'username' => 'cbr_grandchild',
    'password' => 'Secret123!',
    'firstName' => 'Grand',
    'lastName' => 'Child',
    'email' => 'grandchild@example.com',
    'phone' => '08055555555',
    'package' => 'Vision',
    'sponsor' => $childRes['memberCode'],
    'placementId' => $childRes['memberCode'],
    'side' => 'left',
]);
$errDownDel = '';
try {
    admin_delete_member($pdo, $adminId, (int) $childRes['userId'], 'Attempt delete with downline');
} catch (RuntimeException $e) {
    $errDownDel = $e->getMessage();
}
$assert($errDownDel === 'DELETE_BLOCKED_DOWNLINES', 'Hard delete blocked when member has downlines');

// Archive member with financial history succeeds & preserves balance
$archRes = admin_archive_member($pdo, $adminId, (int) $bankReg['userId'], 'Member requested account closure');
$archRow = $pdo->query('SELECT status, archived_at, archived_by, archive_reason FROM users WHERE id = ' . (int) $bankReg['userId'])->fetch();
$archBal = (float) $pdo->query('SELECT available_balance FROM wallets WHERE user_id = ' . (int) $bankReg['userId'])->fetchColumn();
$assert(
    !empty($archRes['ok'])
    && $archRow['status'] === 'suspended'
    && !empty($archRow['archived_at'])
    && (int) $archRow['archived_by'] === $adminId
    && $archBal === 5000.00,
    'Archive sets suspended + archived_at while preserving wallet balance'
);

$errReactArch = '';
try {
    admin_set_member_active_state($pdo, $adminId, (int) $bankReg['userId'], true, 'Try reactivate');
} catch (RuntimeException $e) {
    $errReactArch = $e->getMessage();
}
$assert($errReactArch === 'MEMBER_ARCHIVED', 'Archived member cannot be reactivated via deactivate toggle');

// Hard-delete eligible member with zero downlines and zero financial history
$pdo->exec('DELETE FROM commissions WHERE user_id = ' . (int) $downRes['userId']);
$pdo->exec('DELETE FROM transactions WHERE user_id = ' . (int) $downRes['userId']);
$delRes = admin_delete_member($pdo, $adminId, (int) $downRes['userId'], 'Mistaken duplicate registration');
$stillExists = $pdo->query('SELECT COUNT(*) FROM users WHERE id = ' . (int) $downRes['userId'])->fetchColumn();
$delAudit = $pdo->query("SELECT COUNT(*) FROM compensation_audit_log WHERE action_type = 'member.delete' AND target_user_id = " . (int) $downRes['userId'])->fetchColumn();
$assert(!empty($delRes['ok']) && (int) $stillExists === 0 && (int) $delAudit === 1, 'Eligible zero-history member hard-deleted with audit log preserved');

// Static check for admin authorization & CSRF in admin-member-manage.php
$apiSrc = file_get_contents(dirname(__DIR__) . '/public/api/admin-member-manage.php');
$assert(str_contains($apiSrc, "require_user('admin')") && str_contains($apiSrc, 'verify_csrf_token()'), 'admin-member-manage.php enforces admin auth and CSRF token');

$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
fwrite(STDOUT, "\nSUMMARY: {$passed} passed, {$failed} failed\n");
exit($failed > 0 ? 1 : 0);
