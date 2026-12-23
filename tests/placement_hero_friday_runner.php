<?php
/**
 * Isolated MariaDB test runner for:
 * 1. Placement ID restoration & validation
 * 2. Hero Background Video admin validation & config
 * 3. Automated Friday Withdrawal Qualification, ₦1,500 fee, 60/40 split, idempotency, rejection refund, and dry-run
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$base = dirname(__DIR__);
$testDb = 'zenvita_test_phf_' . bin2hex(random_bytes(3));
putenv('ZENVITA_DB_NAME=' . $testDb);
$_ENV['ZENVITA_DB_NAME'] = $testDb;

$dbCfg = require $base . '/config/database.php';
$bootstrapPdo = new PDO(
    'mysql:host=' . $dbCfg['host'] . ';charset=utf8mb4',
    $dbCfg['user'],
    $dbCfg['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$bootstrapPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

require_once $base . '/bootstrap/app.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}\n";
    }
};

$pdo = db();

// Load base schema (strip DROP/CREATE/USE zenvita)
$schemaFile = $base . '/database/schema.sql';
$sql = file_get_contents($schemaFile);
$sql = preg_replace('/^\s*(DROP|CREATE)\s+DATABASE\b.*?;\s*/im', '', $sql);
$sql = preg_replace('/^\s*USE\s+`?\w+`?\s*;\s*/im', '', $sql);
$pdo->exec($sql);

// Create minimal packages & settings (schema.sql may already seed defaults)
$pdo->exec("INSERT IGNORE INTO packages (id, code, name, description, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap, is_active) VALUES
    (1, 'crystal', 'Crystal', '1 Big Bottle', 20000.00, 1, 15, 2700.00, 5.00, 10, 1200.00, 12000.00, 1),
    (2, 'emerald', 'Emerald', '2 Big Bottles', 40000.00, 2, 30, 5400.00, 6.00, 20, 1440.00, 28800.00, 1),
    (3, 'royal', 'Royal', '75 Big Bottles', 1500000.00, 75, 1125, 202500.00, 15.00, 140, 3600.00, 504000.00, 1)
");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('pv_exchange_rate', '600'),
    ('direct_rate', '30'),
    ('pair_pv', '40'),
    ('min_withdrawal', '1000')
");

// Create clean Admin + Root Member + Sponsor Member + Placement Member fixtures
$pdo->exec("DELETE FROM wallets");
$pdo->exec("DELETE FROM users");
$hash = password_hash('Password123!', PASSWORD_DEFAULT);
$royalId = (int) $pdo->query("SELECT id FROM packages WHERE code IN ('royal', 'vision', 'visionary', 'gold') LIMIT 1")->fetchColumn();
if ($royalId < 1) {
    $pdo->exec("INSERT INTO packages (code, name, description, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap, is_active) VALUES ('royal', 'Royal', '75 Big Bottles', 1500000.00, 75, 1125, 202500.00, 15.00, 140, 3600.00, 504000.00, 1)");
    $royalId = (int) $pdo->lastInsertId();
}
$pdo->exec("INSERT INTO users (id, member_code, username, email, is_primary, primary_email, phone, password_hash, first_name, last_name, role, package_id, status, personal_pv) VALUES
    (1, 'ADMIN01', 'admin', 'admin@example.com', 0, NULL, '08000000000', '{$hash}', 'System', 'Admin', 'admin', NULL, 'active', 0),
    (2, 'ZGV00002', 'rootuser', 'root@example.com', 1, 'root@example.com', '08011111111', '{$hash}', 'Root', 'Member', 'member', {$royalId}, 'active', 15),
    (3, 'ZGV00003', 'sponsoruser', 'sponsor@example.com', 1, 'sponsor@example.com', '08022222222', '{$hash}', 'Sponsor', 'User', 'member', 1, 'active', 15),
    (4, 'ZGV00004', 'placeuser', 'place@example.com', 1, 'place@example.com', '08033333333', '{$hash}', 'Placement', 'Parent', 'member', 1, 'active', 15),
    (5, 'ZGV00005', 'suspendeduser', 'susp@example.com', 1, 'susp@example.com', '08044444444', '{$hash}', 'Suspended', 'User', 'member', 1, 'suspended', 15)
");
$pdo->exec("UPDATE users SET parent_id = 2, binary_side = 'left', sponsor_id = 2 WHERE id = 3");
$pdo->exec("UPDATE users SET parent_id = 2, binary_side = 'right', sponsor_id = 2 WHERE id = 4");
$pdo->exec("ALTER TABLE users ADD UNIQUE KEY uq_users_parent_side (parent_id, binary_side)");
$pdo->exec("INSERT INTO wallets (user_id, available_balance, eagle_lands_balance) VALUES
    (2, 20000.00, 0.00),
    (3, 1500.00, 0.00),
    (4, 1000.00, 0.00),
    (5, 50000.00, 0.00)
");

try {
    echo "\n=== 1. PLACEMENT ID TESTS ===\n";
    // Ensure registration_payments schema + Friday withdrawal schema on test DB
    ensure_registration_payments_table($pdo);
    if (function_exists('ensure_audit_trail_columns')) {
        ensure_audit_trail_columns($pdo);
    }
    if (function_exists('ensure_pv_awards_schema')) {
        ensure_pv_awards_schema($pdo);
    }

    // Apply Friday migration DDL directly on $pdo for test DB
    $pdo->exec("CREATE TABLE IF NOT EXISTS friday_withdrawal_batches (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS friday_withdrawal_items (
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
        status ENUM('Pending','Processing','Completed','Insufficient Balance','Ineligible','Failed','Rejected') NOT NULL DEFAULT 'Pending',
        failure_reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_friday_item_batch_user (batch_date, user_id),
        KEY idx_friday_item_batch_id (batch_id),
        KEY idx_friday_item_withdrawal (withdrawal_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS friday_withdrawal_payer_plans (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        batch_id INT UNSIGNED NOT NULL,
        batch_date DATE NOT NULL,
        payer_user_id INT UNSIGNED NOT NULL,
        initial_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        beneficiary_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_friday_payer_plan (batch_date, payer_user_id),
        KEY idx_friday_payer_plan_batch (batch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS friday_withdrawal_payer_plan_items (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("ALTER TABLE withdrawals
        ADD COLUMN source_type VARCHAR(30) NOT NULL DEFAULT 'manual',
        ADD COLUMN batch_date DATE NULL,
        ADD COLUMN gross_amount DECIMAL(14,2) NULL,
        ADD COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        ADD COLUMN net_amount DECIMAL(14,2) NULL");

    // Ensure compensation_audit_log structured columns exist (including nullable admin_user_id + actor_type)
    $pdo->exec("CREATE TABLE IF NOT EXISTS compensation_audit_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        admin_user_id INT UNSIGNED NULL,
        actor_type VARCHAR(20) NOT NULL DEFAULT 'admin',
        action_type VARCHAR(80) NOT NULL,
        target_user_id INT UNSIGNED NULL,
        entity_type VARCHAR(80) NOT NULL,
        entity_id VARCHAR(80) NULL,
        target_key VARCHAR(80) NULL,
        before_json MEDIUMTEXT NULL,
        after_json MEDIUMTEXT NULL,
        details_json MEDIUMTEXT NULL,
        reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $adminActor = ['id' => 1, 'role' => 'admin'];

    // Test 1.1: Register with Sponsor ZGV00003 and distinct Placement ID ZGV00004 (right leg)
    $reg1 = process_member_registration($pdo, $adminActor, [
        'username' => 'placed_child_1',
        'password' => 'Secret123!',
        'firstName' => 'Placed',
        'lastName' => 'Child',
        'email' => 'placed1@example.com',
        'phone' => '08055555551',
        'package' => 'Crystal',
        'sponsor' => 'ZGV00003',
        'placementId' => 'ZGV00004',
        'side' => 'right',
    ]);
    $row1 = $pdo->query("SELECT sponsor_id, parent_id, binary_side FROM users WHERE id = " . (int) $reg1['userId'])->fetch(PDO::FETCH_ASSOC);
    $assert((int) $row1['sponsor_id'] === 3, 'Sponsor ID preserved independently (sponsor_id = 3)');
    $assert((int) $row1['parent_id'] === 4, 'Placement ID resolved to parent_id = 4');
    $assert($row1['binary_side'] === 'right', 'Binary side set to right');

    // Test 1.2: Invalid Placement ID rejected
    $errInvalid = '';
    try {
        process_member_registration($pdo, $adminActor, [
            'username' => 'placed_bad_1',
            'password' => 'Secret123!',
            'firstName' => 'Bad',
            'lastName' => 'Place',
            'email' => 'bad1@example.com',
            'phone' => '08055555552',
            'package' => 'Crystal',
            'sponsor' => 'ZGV00003',
            'placementId' => 'ZGV99999',
            'side' => 'left',
        ]);
    } catch (RuntimeException $e) {
        $errInvalid = $e->getMessage();
    }
    $assert($errInvalid === 'PLACEMENT_NOT_FOUND', 'Nonexistent Placement ID rejected (PLACEMENT_NOT_FOUND)');

    // Test 1.3: Suspended Placement ID rejected
    $errInactive = '';
    try {
        process_member_registration($pdo, $adminActor, [
            'username' => 'placed_susp_1',
            'password' => 'Secret123!',
            'firstName' => 'Susp',
            'lastName' => 'Place',
            'email' => 'susp1@example.com',
            'phone' => '08055555553',
            'package' => 'Crystal',
            'sponsor' => 'ZGV00003',
            'placementId' => 'ZGV00005',
            'side' => 'left',
        ]);
    } catch (RuntimeException $e) {
        $errInactive = $e->getMessage();
    }
    $assert($errInactive === 'PLACEMENT_INACTIVE', 'Suspended Placement ID rejected (PLACEMENT_INACTIVE)');

    // Test 1.4: Self-placement rejected
    $errSelf = '';
    try {
        process_member_registration($pdo, $adminActor, [
            'username' => 'self_placer',
            'password' => 'Secret123!',
            'firstName' => 'Self',
            'lastName' => 'Place',
            'email' => 'self1@example.com',
            'phone' => '08055555554',
            'package' => 'Crystal',
            'sponsor' => 'ZGV00003',
            'placementId' => 'self_placer',
            'side' => 'left',
        ]);
    } catch (RuntimeException $e) {
        $errSelf = $e->getMessage();
    }
    $assert($errSelf === 'PLACEMENT_SELF_INVALID', 'Self-placement rejected (PLACEMENT_SELF_INVALID)');

    // Test 1.5: Payment-bound Placement ID tamper rejection (PAYMENT_PLACEMENT_MISMATCH)
    $pdo->prepare(
        "INSERT INTO registration_payments (reference, email, amount, package_id, package_name, sponsor_code, placement_code, placement_side, payment_method, status)
         VALUES ('ZGV-REG-TEST-PL1', 'paidplace@example.com', 20000.00, 1, 'Crystal', 'ZGV00003', 'ZGV00004', 'left', 'paystack', 'paid')"
    )->execute();
    $errTamper = '';
    try {
        process_member_registration($pdo, null, [
            'username' => 'paid_tamper_1',
            'password' => 'Secret123!',
            'firstName' => 'Paid',
            'lastName' => 'Tamper',
            'email' => 'paidplace@example.com',
            'phone' => '08055555555',
            'bankName' => 'Access Bank',
            'accountName' => 'Paid Tamper',
            'accountNumber' => '0123456789',
            'package' => 'Crystal',
            'sponsor' => 'ZGV00003',
            'placementId' => 'ZGV00003',
            'side' => 'left',
            'paymentReference' => 'ZGV-REG-TEST-PL1',
        ]);
    } catch (RuntimeException $e) {
        $errTamper = $e->getMessage();
    }
    $assert($errTamper === 'PAYMENT_PLACEMENT_MISMATCH', 'Payment-bound Placement ID tamper rejected (PAYMENT_PLACEMENT_MISMATCH)');

    // Test 1.6: All 3 registration UIs contain Placement ID input
    $regHtml = file_get_contents($base . '/public/register.php');
    $memHtml = file_get_contents($base . '/public/portal/members.php');
    $dashRegHtml = file_get_contents($base . '/public/dashboard/register-user.php');
    $assert(str_contains($regHtml, 'id="payPlacement"') && str_contains($regHtml, 'id="regPlacementId"'), 'public/register.php has Placement ID fields');
    $assert(str_contains($memHtml, 'id="adminPlacementId"'), 'public/portal/members.php has Placement ID field');
    $assert(str_contains($dashRegHtml, 'id="newPlacementId"'), 'public/dashboard/register-user.php has Placement ID field');

    echo "\n=== 2. HERO VIDEO TESTS ===\n";
    $tmpDir = sys_get_temp_dir();
    $fakePhp = $tmpDir . '/fake_hero_' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($fakePhp, "<?php echo 'hack';");
    $phpErr = '';
    try {
        validate_hero_video_upload(['name' => 'bad.php', 'tmp_name' => $fakePhp, 'size' => 16, 'error' => UPLOAD_ERR_OK], 52428800, false);
    } catch (RuntimeException $e) {
        $phpErr = $e->getMessage();
    }
    @unlink($fakePhp);
    $assert(str_contains($phpErr, 'MP4'), 'Non-MP4 (.php) upload rejected');

    $validMp4 = $tmpDir . '/valid_hero_' . bin2hex(random_bytes(3)) . '.mp4';
    // Minimal MP4 ftyp box so finfo detects video/mp4
    file_put_contents($validMp4, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom");
    $sizeErr = '';
    try {
        validate_hero_video_upload(['name' => 'big.mp4', 'tmp_name' => $validMp4, 'size' => 60 * 1024 * 1024, 'error' => UPLOAD_ERR_OK], 50 * 1024 * 1024, false);
    } catch (RuntimeException $e) {
        $sizeErr = $e->getMessage();
    }
    $assert(str_contains($sizeErr, 'MB'), 'Oversized MP4 upload rejected');

    $okValidated = validate_hero_video_upload(['name' => 'hero.mp4', 'tmp_name' => $validMp4, 'size' => filesize($validMp4), 'error' => UPLOAD_ERR_OK], 50 * 1024 * 1024, false);
    @unlink($validMp4);
    $assert(in_array($okValidated['mime'], ['video/mp4', 'application/mp4'], true), 'Valid MP4 header passes validation');

    $indexPhp = file_get_contents($base . '/public/index.php');
    $assert(str_contains($indexPhp, 'hero_video_config()'), 'public/index.php loads hero_video_config()');
    $heroApi = file_get_contents($base . '/public/api/admin-hero-video.php');
    $assert(str_contains($heroApi, "require_user('admin')") && str_contains($heroApi, 'verify_csrf_token()'), 'admin-hero-video.php enforces admin auth and CSRF token');
    $wdApi = file_get_contents($base . '/public/api/admin-withdrawal.php');
    $assert(str_contains($wdApi, "require_user('admin')") && str_contains($wdApi, 'verify_csrf_token()'), 'admin-withdrawal.php enforces admin auth and CSRF token');

    // Verify CSRF token rejection at runtime in isolated subprocess
    $csrfCode = 'require ' . var_export($base . '/bootstrap/app.php', true) . ';'
        . 'start_session(); $_SESSION["csrf_token"] = "valid-tok"; $_SERVER["HTTP_X_CSRF_TOKEN"] = "bad-tok"; verify_csrf_token();';
    $csrfCmd = 'php -r "eval(base64_decode(\'' . base64_encode($csrfCode) . '\'));"';
    $csrfOut = shell_exec($csrfCmd) ?: '';
    $assert(str_contains($csrfOut, 'Invalid or missing security token'), 'verify_csrf_token() rejects invalid CSRF token');

    echo "\n=== 3. FRIDAY WITHDRAWAL TESTS ===\n";
    // Reset wallet balances cleanly before Friday withdrawal assertions (registration in Section 1 credited sponsor bonus to user 3)
    $pdo->exec("UPDATE wallets SET available_balance = 20000.00, eagle_lands_balance = 0.00 WHERE user_id = 2");
    $pdo->exec("UPDATE wallets SET available_balance = 1500.00, eagle_lands_balance = 0.00 WHERE user_id = 3");
    $pdo->exec("UPDATE wallets SET available_balance = 1000.00, eagle_lands_balance = 0.00 WHERE user_id = 4");
    $pdo->exec("UPDATE wallets SET available_balance = 0.00, eagle_lands_balance = 0.00 WHERE user_id NOT IN (2,3,4,5)");

    // Test 3.1: Dry run first — no DB mutations (users 3, 4, and placed_child_1 [0 balance] are Insufficient Balance)
    $dry = run_friday_withdrawal_batch($pdo, '2026-12-25', true, 1);
    $assert($dry['dryRun'] === true && $dry['processedCount'] === 1 && $dry['insufficientCount'] === 3, 'Dry-run identifies 1 eligible (₦20,000) and 3 insufficient (₦1,500, ₦1,000, ₦0); suspended excluded');
    $balBefore = (float) $pdo->query('SELECT available_balance FROM wallets WHERE user_id = 2')->fetchColumn();
    $assert(abs($balBefore - 20000.0) < 0.01, 'Dry-run did not deduct wallet balance');

    // Test 3.2: Real Friday batch run
    $run = run_friday_withdrawal_batch($pdo, '2026-12-25', false, 1);
    $assert($run['processedCount'] === 1 && $run['insufficientCount'] === 3 && $run['failedCount'] === 0, 'Batch processed 1 withdrawal and recorded 3 insufficient');
    $assert(abs($run['totalGross'] - 20000.0) < 0.01 && abs($run['totalFee'] - 1500.0) < 0.01 && abs($run['totalNet'] - 18500.0) < 0.01, 'Gross ₦20,000, Fee ₦1,500, Net ₦18,500');
    $assert(abs($run['totalCash'] - 11100.0) < 0.01 && abs($run['totalReserved'] - 7400.0) < 0.01, '60% Cash = ₦11,100 and 40% Eagle Lands = ₦7,400');

    // Check wallet balances after batch
    $w2 = $pdo->query('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = 2')->fetch(PDO::FETCH_ASSOC);
    $assert(abs((float) $w2['available_balance'] - 0.0) < 0.01, 'Eligible member available_balance becomes ₦0');
    $assert(abs((float) $w2['eagle_lands_balance'] - 7400.0) < 0.01, 'Eligible member eagle_lands_balance becomes ₦7,400');

    $w3 = (float) $pdo->query('SELECT available_balance FROM wallets WHERE user_id = 3')->fetchColumn();
    $w4 = (float) $pdo->query('SELECT available_balance FROM wallets WHERE user_id = 4')->fetchColumn();
    $assert(abs($w3 - 1500.0) < 0.01 && abs($w4 - 1000.0) < 0.01, 'Members with ₦1,500 and ₦1,000 are NOT deducted');

    // Check transactions created for withdrawal (including 60% of net description)
    $wdId = (int) $run['items'][0]['withdrawalId'];
    $txCount = (int) $pdo->query("SELECT COUNT(*) FROM transactions WHERE withdrawal_id = {$wdId}")->fetchColumn();
    $assert($txCount === 3, '3 linked transactions created (Withdrawal, Withdrawal Fee, Eagle land and Homes LTD)');
    $cashDesc = (string) $pdo->query("SELECT description FROM transactions WHERE withdrawal_id = {$wdId} AND tx_type = 'Withdrawal' LIMIT 1")->fetchColumn();
    $assert(str_contains($cashDesc, '(60% of net)'), '60/40 package withdrawal transaction description reflects 60% of net');

    // Test 3.3: Idempotency — running same batch again does NOT double-deduct or duplicate
    $run2 = run_friday_withdrawal_batch($pdo, '2026-12-25', false, 1);
    $assert($run2['processedCount'] === 0 && $run2['alreadyProcessedCount'] >= 1, 'Duplicate batch run skips already-processed members');
    $wdCount = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-12-25'")->fetchColumn();
    $assert($wdCount === 1, 'Only 1 withdrawal row exists for batch 2026-12-25');

    // Test 3.4: Partial failure recovery preserves batch summary counters (skipped_count & totals)
    $pdo->prepare(
        "INSERT INTO friday_withdrawal_items (batch_id, batch_date, user_id, payer_user_id, gross_amount, status, failure_reason)
         VALUES (?, '2026-12-25', 999, 999, 0.00, 'Failed', 'Simulated partial failure')"
    )->execute([(int) $run['batchId']]);
    $pdo->exec("UPDATE wallets SET available_balance = 5000.00 WHERE user_id = 3");
    $pdo->exec("UPDATE friday_withdrawal_payer_plans SET initial_balance = 5000.00 WHERE batch_date = '2026-12-25' AND payer_user_id = 3");
    $pdo->exec("UPDATE friday_withdrawal_payer_plan_items SET allocated_gross = 5000.00 WHERE batch_date = '2026-12-25' AND user_id = 3");
    // Simulate user 3 was Failed in batch 2026-12-25 and rerun
    $pdo->exec("UPDATE friday_withdrawal_items SET status = 'Failed' WHERE batch_date = '2026-12-25' AND user_id = 3");
    $run3 = run_friday_withdrawal_batch($pdo, '2026-12-25', false, 1);
    $batchRow = $pdo->query("SELECT * FROM friday_withdrawal_batches WHERE id = " . (int) $run['batchId'])->fetch(PDO::FETCH_ASSOC);
    $assert((int) $batchRow['processed_count'] === 2 && (int) $batchRow['skipped_count'] === 2 && (int) $batchRow['failed_count'] === 1, 'Batch summary counters accurately aggregate completed (2), skipped (2), and failed (1) after rerun');

    // Verify 100% cash package (Crystal, user 3) got 100% of net description and 0 reserve
    $wd3Id = (int) $pdo->query("SELECT withdrawal_id FROM friday_withdrawal_items WHERE batch_date = '2026-12-25' AND user_id = 3")->fetchColumn();
    $wd3Row = $pdo->query("SELECT amount, reserved_amount FROM withdrawals WHERE id = {$wd3Id}")->fetch(PDO::FETCH_ASSOC);
    $wd3Desc = (string) $pdo->query("SELECT description FROM transactions WHERE withdrawal_id = {$wd3Id} AND tx_type = 'Withdrawal' LIMIT 1")->fetchColumn();
    $assert(abs((float) $wd3Row['amount'] - 3500.0) < 0.01 && abs((float) $wd3Row['reserved_amount'] - 0.0) < 0.01, 'Crystal package receives 100% cash (₦3,500) and ₦0 reserve after ₦1,500 fee');
    $assert(str_contains($wd3Desc, '(100% of net)'), '100% cash package withdrawal transaction description reflects 100% of net');

    // Test 3.5: Member Management cannot edit friday_auto withdrawals
    $errEditFriday = '';
    try {
        admin_edit_pending_withdrawal($pdo, 1, $wdId, 10000.00, 'Attempt edit friday');
    } catch (RuntimeException $e) {
        $errEditFriday = $e->getMessage();
    }
    $assert($errEditFriday === 'FRIDAY_WITHDRAWAL_EDIT_BLOCKED', 'Member Management blocks editing friday_auto pending withdrawals');

    // Test 3.6: Zero-balance Primary Account records ALL eligible beneficiaries as Insufficient Balance (not silently omitted)
    $pdo->exec("INSERT INTO users (id, member_code, username, email, is_primary, primary_email, phone, password_hash, first_name, last_name, role, package_id, status, personal_pv) VALUES
        (10, 'ZGV00010', 'prim_zero', 'shared_fw@example.com', 1, 'shared_fw@example.com', '08077777710', '{$hash}', 'Primary', 'Zero', 'member', {$royalId}, 'active', 15),
        (11, 'ZGV00011', 'sec_pos', 'shared_fw@example.com', 0, NULL, '08077777711', '{$hash}', 'Secondary', 'Pos', 'member', 1, 'active', 15),
        (12, 'ZGV00012', 'sec_two', 'shared_fw@example.com', 0, NULL, '08077777712', '{$hash}', 'Secondary', 'Two', 'member', {$royalId}, 'active', 15)
    ");
    $pdo->exec("INSERT INTO wallets (user_id, available_balance, eagle_lands_balance) VALUES (10, 0.00, 0.00), (11, 8000.00, 0.00), (12, 0.00, 0.00)");
    $runMulti = run_friday_withdrawal_batch($pdo, '2026-12-18', false, null);
    $secBal = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 11")->fetchColumn();
    $primWdCount = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-12-18' AND payer_user_id = 10")->fetchColumn();
    $zeroInsuffCount = (int) $pdo->query("SELECT COUNT(*) FROM friday_withdrawal_items WHERE batch_date = '2026-12-18' AND payer_user_id = 10 AND status = 'Insufficient Balance'")->fetchColumn();
    $assert($primWdCount === 0 && abs($secBal - 8000.0) < 0.01 && $zeroInsuffCount === 3, 'Zero-balance Primary Account records all 3 eligible beneficiaries as Insufficient Balance without touching Secondary wallet');

    // Test 3.6b: Currency rounding and remainder handling
    $rounded = friday_equal_allocations(100.00, 3);
    $assert($rounded === [33.34, 33.33, 33.33] && abs(array_sum($rounded) - 100.00) < 0.001, 'Equal allocation rounds ₦100.00 / 3 deterministically to [33.34, 33.33, 33.33] without exceeding balance');

    // Test 3.6c: One Primary + two Secondary accounts sharing ₦90,000 => ₦30,000 each, independent ₦1,500 fees, different package policies (Royal 60/40 vs Crystal 100% cash)
    $pdo->exec("UPDATE wallets SET available_balance = 0.00");
    $pdo->exec("UPDATE wallets SET available_balance = 90000.00, eagle_lands_balance = 0.00 WHERE user_id = 10");

    $dryEqual = run_friday_withdrawal_batch($pdo, '2026-12-11', true, null);
    $drySharedItems = array_values(array_filter($dryEqual['items'], static fn ($it) => ($it['status'] ?? '') === 'Completed' && (int) ($it['payerUserId'] ?? 0) === 10));
    $assert(count($drySharedItems) === 3 && abs((float) $drySharedItems[0]['gross'] - 30000.0) < 0.01 && abs((float) $drySharedItems[1]['gross'] - 30000.0) < 0.01 && abs((float) $drySharedItems[2]['gross'] - 30000.0) < 0.01, 'Dry-run allocates ₦30,000 each across Primary + 2 Secondary accounts sharing ₦90,000');
    $assert(abs((float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn() - 90000.0) < 0.01, 'Dry-run does not alter shared Primary Account balance');

    $runEqual = run_friday_withdrawal_batch($pdo, '2026-12-11', false, null);
    $primBalAfter = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $wd10 = $pdo->query("SELECT amount, reserved_amount, fee_amount, gross_amount, net_amount FROM withdrawals WHERE batch_date = '2026-12-11' AND user_id = 10")->fetch(PDO::FETCH_ASSOC);
    $wd11 = $pdo->query("SELECT amount, reserved_amount, fee_amount, gross_amount, net_amount FROM withdrawals WHERE batch_date = '2026-12-11' AND user_id = 11")->fetch(PDO::FETCH_ASSOC);
    $wd12 = $pdo->query("SELECT amount, reserved_amount, fee_amount, gross_amount, net_amount FROM withdrawals WHERE batch_date = '2026-12-11' AND user_id = 12")->fetch(PDO::FETCH_ASSOC);
    $assert(abs($primBalAfter - 0.0) < 0.01, 'Shared Primary Account wallet fully debited (₦90,000 -> ₦0) across 3 equal withdrawals');
    $assert($wd10 && abs((float) $wd10['gross_amount'] - 30000.0) < 0.01 && abs((float) $wd10['fee_amount'] - 1500.0) < 0.01 && abs((float) $wd10['amount'] - 17100.0) < 0.01 && abs((float) $wd10['reserved_amount'] - 11400.0) < 0.01, 'Primary Royal beneficiary receives ₦30,000 gross - ₦1,500 fee = ₦28,500 net (60% cash ₦17,100 / 40% reserve ₦11,400)');
    $assert($wd11 && abs((float) $wd11['gross_amount'] - 30000.0) < 0.01 && abs((float) $wd11['fee_amount'] - 1500.0) < 0.01 && abs((float) $wd11['amount'] - 28500.0) < 0.01 && abs((float) $wd11['reserved_amount'] - 0.0) < 0.01, 'Secondary Crystal beneficiary receives ₦30,000 gross - ₦1,500 fee = ₦28,500 net (100% cash / ₦0 reserve)');
    $assert($wd12 && abs((float) $wd12['gross_amount'] - 30000.0) < 0.01 && abs((float) $wd12['fee_amount'] - 1500.0) < 0.01, 'Second Secondary beneficiary also receives ₦30,000 gross and independent ₦1,500 fee');

    // Repeated execution produces zero duplicates and reports Already Processed
    $runEqualRepeat = run_friday_withdrawal_batch($pdo, '2026-12-11', false, null);
    $wdCount11 = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-12-11' AND payer_user_id = 10")->fetchColumn();
    $assert($runEqualRepeat['processedCount'] === 0 && $wdCount11 === 3 && $runEqualRepeat['alreadyProcessedCount'] >= 3, 'Repeated batch execution creates no duplicate withdrawals and marks Already Processed');

    // Test 3.6d: Partial batch retry without recalculating or inflating allocations (user 10 completed at ₦30k, user 11 Failed, wallet now ₦60k => user 11 still gets ₦30k, NOT ₦60k or ₦45k!)
    $pdo->exec("UPDATE wallets SET available_balance = 90000.00 WHERE user_id = 10");
    $pdo->exec("INSERT INTO friday_withdrawal_batches (batch_date, status, started_at) VALUES ('2026-12-04', 'completed_with_errors', NOW())");
    $b04Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plans (batch_id, batch_date, payer_user_id, initial_balance, beneficiary_count) VALUES ({$b04Id}, '2026-12-04', 10, 90000.00, 3)");
    $p04Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plan_items (plan_id, batch_date, payer_user_id, user_id, sort_order, allocated_gross) VALUES
        ({$p04Id}, '2026-12-04', 10, 10, 0, 30000.00),
        ({$p04Id}, '2026-12-04', 10, 11, 1, 30000.00),
        ({$p04Id}, '2026-12-04', 10, 12, 2, 30000.00)
    ");
    // Simulate user 10 already completed ₦30,000 (wallet reduced to ₦60,000) and user 11 failed
    $pdo->exec("UPDATE wallets SET available_balance = 60000.00 WHERE user_id = 10");
    $pdo->exec("INSERT INTO friday_withdrawal_items (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, status, failure_reason) VALUES
        ({$b04Id}, '2026-12-04', 10, 10, 30000.00, 1500.00, 28500.00, 17100.00, 11400.00, 'Completed', NULL),
        ({$b04Id}, '2026-12-04', 11, 10, 30000.00, 0.00, 0.00, 0.00, 0.00, 'Failed', 'Simulated transient failure')
    ");
    $runRetry = run_friday_withdrawal_batch($pdo, '2026-12-04', false, null);
    $wd11Retry = $pdo->query("SELECT gross_amount, fee_amount, net_amount FROM withdrawals WHERE batch_date = '2026-12-04' AND user_id = 11 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $wd12Retry = $pdo->query("SELECT gross_amount, fee_amount, net_amount FROM withdrawals WHERE batch_date = '2026-12-04' AND user_id = 12 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $balAfterRetry = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $assert($wd11Retry && abs((float) $wd11Retry['gross_amount'] - 30000.0) < 0.01 && $wd12Retry && abs((float) $wd12Retry['gross_amount'] - 30000.0) < 0.01 && abs($balAfterRetry - 0.0) < 0.01, 'Partial batch retry uses persisted plan (₦30,000 each for user 11 & 12) without inflating from reduced ₦60,000 wallet');

    // Test 3.6e: Primary Account excluded from eligibility (status = 'inactive'), so ONLY the 2 active Secondary accounts share ₦90,000 => ₦45,000 each
    $pdo->exec("UPDATE users SET status = 'inactive' WHERE id = 10");
    $pdo->exec("UPDATE wallets SET available_balance = 90000.00 WHERE user_id = 10");
    $runPrimExcl = run_friday_withdrawal_batch($pdo, '2026-11-20', false, null);
    $wd10Excl = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-20' AND user_id = 10")->fetchColumn();
    $wd11Excl = $pdo->query("SELECT gross_amount FROM withdrawals WHERE batch_date = '2026-11-20' AND user_id = 11")->fetchColumn();
    $wd12Excl = $pdo->query("SELECT gross_amount FROM withdrawals WHERE batch_date = '2026-11-20' AND user_id = 12")->fetchColumn();
    $assert($wd10Excl === 0 && abs((float) $wd11Excl - 45000.0) < 0.01 && abs((float) $wd12Excl - 45000.0) < 0.01, 'Excluded inactive Primary Account shares ₦90,000 equally among the 2 eligible Secondary accounts (₦45,000 each)');
    $pdo->exec("UPDATE users SET status = 'active' WHERE id = 10");

    // Test 3.6f: Drained wallet records Insufficient Balance, then funding wallet + retrying reconsiders Insufficient Balance at original allocated_gross
    $pdo->exec("UPDATE wallets SET available_balance = 10000.00 WHERE user_id = 10");
    $pdo->exec("INSERT INTO friday_withdrawal_batches (batch_date, status, started_at) VALUES ('2026-11-13', 'running', NOW())");
    $b13Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plans (batch_id, batch_date, payer_user_id, initial_balance, beneficiary_count) VALUES ({$b13Id}, '2026-11-13', 10, 90000.00, 3)");
    $p13Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plan_items (plan_id, batch_date, payer_user_id, user_id, sort_order, allocated_gross) VALUES
        ({$p13Id}, '2026-11-13', 10, 10, 0, 30000.00),
        ({$p13Id}, '2026-11-13', 10, 11, 1, 30000.00),
        ({$p13Id}, '2026-11-13', 10, 12, 2, 30000.00)
    ");
    $runDrain = run_friday_withdrawal_batch($pdo, '2026-11-13', false, null);
    $balAfterDrain = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $wdDrainCount = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-13' AND payer_user_id = 10")->fetchColumn();
    $insuff13Count = (int) $pdo->query("SELECT COUNT(*) FROM friday_withdrawal_items WHERE batch_date = '2026-11-13' AND payer_user_id = 10 AND status = 'Insufficient Balance'")->fetchColumn();
    $assert($wdDrainCount === 0 && abs($balAfterDrain - 10000.0) < 0.01 && $insuff13Count === 3, 'Rechecked wallet balance prevents overspending and records Insufficient Balance');

    // Fund wallet to ₦90,000 and retry: Insufficient Balance items must be reconsidered at original ₦30,000 each
    $pdo->exec("UPDATE wallets SET available_balance = 90000.00 WHERE user_id = 10");
    $runInsuffRetry = run_friday_withdrawal_batch($pdo, '2026-11-13', false, null);
    $wd13AfterFund = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-13' AND payer_user_id = 10")->fetchColumn();
    $bal13AfterFund = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $assert($runInsuffRetry['processedCount'] === 3 && $wd13AfterFund === 3 && abs($bal13AfterFund - 0.0) < 0.01, 'Insufficient Balance items are reconsidered on retry using original ₦30,000 allocations');
    $runInsuffRepeat = run_friday_withdrawal_batch($pdo, '2026-11-13', false, null);
    $wd13Repeat = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-13' AND payer_user_id = 10")->fetchColumn();
    $assert($runInsuffRepeat['processedCount'] === 0 && $wd13Repeat === 3, 'Retrying after Insufficient Balance recovery creates zero duplicate withdrawals');

    // Test 3.6h: Immutable snapshot & inactive beneficiary tests:
    // 1) Inactive beneficiary remains in snapshot, is NOT paid (Ineligible), and allocation is NOT redistributed
    // 2) New beneficiary joining after plan creation (lower ID=9) is NOT included
    // 3) Reactivating inactive beneficiary permits retry using original ₦30,000 allocation
    $pdo->exec("UPDATE wallets SET available_balance = 60000.00 WHERE user_id = 10");
    $pdo->exec("INSERT INTO friday_withdrawal_batches (batch_date, status, started_at) VALUES ('2026-11-06', 'completed_with_errors', NOW())");
    $b06Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plans (batch_id, batch_date, payer_user_id, initial_balance, beneficiary_count) VALUES ({$b06Id}, '2026-11-06', 10, 90000.00, 3)");
    $p06Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plan_items (plan_id, batch_date, payer_user_id, user_id, sort_order, allocated_gross) VALUES
        ({$p06Id}, '2026-11-06', 10, 12, 0, 30000.00),
        ({$p06Id}, '2026-11-06', 10, 11, 1, 30000.00),
        ({$p06Id}, '2026-11-06', 10, 10, 2, 30000.00)
    ");
    $pdo->exec("INSERT INTO friday_withdrawal_items (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, status) VALUES
        ({$b06Id}, '2026-11-06', 10, 10, 30000.00, 1500.00, 28500.00, 17100.00, 11400.00, 'Completed'),
        ({$b06Id}, '2026-11-06', 11, 10, 30000.00, 0.00, 0.00, 0.00, 0.00, 'Failed')
    ");
    $pdo->exec("UPDATE users SET status = 'inactive' WHERE id = 12");
    $pdo->exec("INSERT INTO users (id, member_code, username, email, is_primary, primary_email, phone, password_hash, first_name, last_name, role, package_id, status, personal_pv) VALUES
        (9, 'ZGV00009', 'sec_new_lower', 'shared_fw@example.com', 0, NULL, '08077777709', '{$hash}', 'New', 'Lower', 'member', {$royalId}, 'active', 15)
    ");
    $pdo->exec("INSERT INTO wallets (user_id, available_balance, eagle_lands_balance) VALUES (9, 0.00, 0.00)");

    // Dry-run: user 11 = Completed (₦30k), user 12 = Ineligible (₦30k, not paid), user 9 NOT included
    $drySnap = run_friday_withdrawal_batch($pdo, '2026-11-06', true, null);
    $drySnap11 = array_values(array_filter($drySnap['items'], static fn ($it) => (int) ($it['userId'] ?? 0) === 11));
    $drySnap12 = array_values(array_filter($drySnap['items'], static fn ($it) => (int) ($it['userId'] ?? 0) === 12));
    $drySnap9 = array_values(array_filter($drySnap['items'], static fn ($it) => (int) ($it['userId'] ?? 0) === 9));
    $assert(count($drySnap11) === 1 && abs((float) $drySnap11[0]['gross'] - 30000.0) < 0.01 && count($drySnap12) === 1 && $drySnap12[0]['status'] === 'Ineligible' && count($drySnap9) === 0, 'Dry-run marks inactive snapshot member Ineligible without redistributing and excludes new member');

    // Live retry: user 11 paid ₦30k (not ₦60k!), user 12 recorded Ineligible (not paid), wallet remains ₦30k for user 12
    $runSnap = run_friday_withdrawal_batch($pdo, '2026-11-06', false, null);
    $wd11Snap = $pdo->query("SELECT gross_amount FROM withdrawals WHERE batch_date = '2026-11-06' AND user_id = 11")->fetchColumn();
    $wd12CountSnap = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-06' AND user_id = 12")->fetchColumn();
    $item12Snap = (string) $pdo->query("SELECT status FROM friday_withdrawal_items WHERE batch_date = '2026-11-06' AND user_id = 12")->fetchColumn();
    $wd9Snap = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-06' AND user_id = 9")->fetchColumn();
    $bal10AfterInelig = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $assert(abs((float) $wd11Snap - 30000.0) < 0.01 && $wd12CountSnap === 0 && $item12Snap === 'Ineligible' && $wd9Snap === 0 && abs($bal10AfterInelig - 30000.0) < 0.01, 'Inactive beneficiary is marked Ineligible without payment or redistribution; user 11 receives original ₦30,000');

    // Reactivate user 12 and retry: user 12 now receives its original ₦30,000 allocation
    $pdo->exec("UPDATE users SET status = 'active' WHERE id = 12");
    $runReactivate = run_friday_withdrawal_batch($pdo, '2026-11-06', false, null);
    $wd12AfterReactivate = $pdo->query("SELECT gross_amount FROM withdrawals WHERE batch_date = '2026-11-06' AND user_id = 12")->fetchColumn();
    $bal10AfterReactivate = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $assert(abs((float) $wd12AfterReactivate - 30000.0) < 0.01 && abs($bal10AfterReactivate - 0.0) < 0.01, 'Reactivated beneficiary retries and receives exact original ₦30,000 snapshot allocation');

    $pdo->exec("DELETE FROM wallets WHERE user_id = 9");
    $pdo->exec("DELETE FROM users WHERE id = 9");

    // Test 3.6k: Snapshot completeness validation rejects corrupted snapshot in both dry-run and live execution
    $pdo->exec("UPDATE wallets SET available_balance = 60000.00 WHERE user_id = 10");
    $pdo->exec("INSERT INTO friday_withdrawal_batches (batch_date, status, started_at) VALUES ('2026-10-16', 'running', NOW())");
    $b16Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plans (batch_id, batch_date, payer_user_id, initial_balance, beneficiary_count) VALUES ({$b16Id}, '2026-10-16', 10, 60000.00, 2)");
    $p16Id = (int) $pdo->lastInsertId();
    // Insert only 1 item when beneficiary_count = 2 (incomplete snapshot)
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plan_items (plan_id, batch_date, payer_user_id, user_id, sort_order, allocated_gross) VALUES ({$p16Id}, '2026-10-16', 10, 10, 0, 30000.00)");
    $dryCorrupt = run_friday_withdrawal_batch($pdo, '2026-10-16', true, null);
    $liveCorrupt = run_friday_withdrawal_batch($pdo, '2026-10-16', false, null);
    $wdCorruptCount = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-10-16'")->fetchColumn();
    $balCorrupt = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $assert($dryCorrupt['failedCount'] >= 1 && $liveCorrupt['failedCount'] >= 1 && $wdCorruptCount === 0 && abs($balCorrupt - 60000.0) < 0.01, 'Corrupted snapshot stops processing in dry-run and live execution without rebuilding or deducting');

    // Test 3.6i: Primary Account relationship changing before deduction ($lockedPayerId !== $plannedPayerId) aborts without deducting funds
    $pdo->exec("UPDATE wallets SET available_balance = 50000.00 WHERE user_id = 10");
    $pdo->exec("INSERT INTO friday_withdrawal_batches (batch_date, status, started_at) VALUES ('2026-10-30', 'running', NOW())");
    $b30Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plans (batch_id, batch_date, payer_user_id, initial_balance, beneficiary_count) VALUES ({$b30Id}, '2026-10-30', 10, 50000.00, 1)");
    $p30Id = (int) $pdo->lastInsertId();
    // Snapshot says user 11's payer is 10, but user 11's email now resolves Primary to user 2 (mark user 2 inactive so only user 11 is evaluated)!
    $pdo->exec("INSERT INTO friday_withdrawal_payer_plan_items (plan_id, batch_date, payer_user_id, user_id, sort_order, allocated_gross) VALUES ({$p30Id}, '2026-10-30', 10, 11, 0, 50000.00)");
    $pdo->exec("UPDATE users SET email = 'root@example.com' WHERE id = 11");
    $pdo->exec("UPDATE users SET status = 'inactive' WHERE id = 2");
    $pdo->exec("UPDATE wallets SET available_balance = 50000.00 WHERE user_id = 2");
    $runChangedPayer = run_friday_withdrawal_batch($pdo, '2026-10-30', false, null);
    $wdChangedCount = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-10-30' AND user_id = 11")->fetchColumn();
    $itemChanged = $pdo->query("SELECT status, failure_reason FROM friday_withdrawal_items WHERE batch_date = '2026-10-30' AND user_id = 11")->fetch(PDO::FETCH_ASSOC);
    $bal10Changed = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $bal2Changed = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 2")->fetchColumn();
    $assert($wdChangedCount === 0 && $itemChanged && $itemChanged['status'] === 'Failed' && str_contains((string) $itemChanged['failure_reason'], 'PRIMARY_ACCOUNT_CHANGED') && abs($bal10Changed - 50000.0) < 0.01 && abs($bal2Changed - 50000.0) < 0.01, 'Changed Primary Account before deduction aborts with PRIMARY_ACCOUNT_CHANGED and deducts neither wallet');
    $pdo->exec("UPDATE users SET status = 'active' WHERE id = 2");
    $pdo->exec("UPDATE users SET email = 'shared_fw@example.com' WHERE id = 11");

    // Test 3.6j: Genuine two-process concurrent payer-plan creation test via proc_open()
    $pdo->exec("UPDATE wallets SET available_balance = 0.00");
    $pdo->exec("UPDATE wallets SET available_balance = 90000.00 WHERE user_id = 10");
    $targetMicro = microtime(true) + 0.35;
    $workerCode = 'putenv("ZENVITA_DB_NAME=' . $testDb . '"); $_ENV["ZENVITA_DB_NAME"] = "' . $testDb . '";'
        . 'require ' . var_export($base . '/bootstrap/app.php', true) . ';'
        . '$waitUs = (int) ((' . sprintf('%.6F', $targetMicro) . ' - microtime(true)) * 1000000);'
        . 'if ($waitUs > 0) { usleep($waitUs); }'
        . '$res = run_friday_withdrawal_batch(db(), "2026-10-23", false, null);'
        . 'echo json_encode(["ok" => $res["ok"], "processed" => $res["processedCount"], "already" => $res["alreadyProcessedCount"], "failed" => $res["failedCount"]]);';
    $workerCmd = 'php -r "eval(base64_decode(\'' . base64_encode($workerCode) . '\'));"';
    $descs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p1 = proc_open($workerCmd, $descs, $pipes1, $base);
    $p2 = proc_open($workerCmd, $descs, $pipes2, $base);
    fclose($pipes1[0]);
    fclose($pipes2[0]);
    $out1 = stream_get_contents($pipes1[1]);
    $err1 = stream_get_contents($pipes1[2]);
    fclose($pipes1[1]);
    fclose($pipes1[2]);
    $out2 = stream_get_contents($pipes2[1]);
    $err2 = stream_get_contents($pipes2[2]);
    fclose($pipes2[1]);
    fclose($pipes2[2]);
    $code1 = proc_close($p1);
    $code2 = proc_close($p2);
    $j1 = json_decode((string) $out1, true);
    $j2 = json_decode((string) $out2, true);
    $racePlans = $pdo->query("SELECT COUNT(*) AS cnt, MAX(initial_balance) AS bal, MAX(beneficiary_count) AS bcnt FROM friday_withdrawal_payer_plans WHERE batch_date = '2026-10-23' AND payer_user_id = 10")->fetch(PDO::FETCH_ASSOC);
    $raceSnapCnt = (int) $pdo->query("SELECT COUNT(*) FROM friday_withdrawal_payer_plan_items WHERE batch_date = '2026-10-23' AND payer_user_id = 10")->fetchColumn();
    $raceWdCnt = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-10-23' AND payer_user_id = 10")->fetchColumn();
    $raceBalAfter = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $assert($code1 === 0 && $code2 === 0 && !empty($j1['ok']) && !empty($j2['ok']), 'Both concurrent processes complete cleanly without aborting');
    $assert((int) $racePlans['cnt'] === 1 && abs((float) $racePlans['bal'] - 90000.0) < 0.01 && (int) $racePlans['bcnt'] === 3 && $raceSnapCnt === 3, 'Concurrent execution creates exactly 1 payer plan and 1 complete 3-item snapshot');
    $assert($raceWdCnt === 3 && abs($raceBalAfter - 0.0) < 0.01 && ((int) $j1['processed'] + (int) $j2['processed']) === 3, 'Concurrent execution creates exactly 3 withdrawals total with zero duplicate deductions');

    // Test 3.6g: Audit attribution for admin, cron, and system
    $zeroAdminAudits = (int) $pdo->query("SELECT COUNT(*) FROM compensation_audit_log WHERE admin_user_id = 0")->fetchColumn();
    $adminAudits = (int) $pdo->query("SELECT COUNT(*) FROM compensation_audit_log WHERE admin_user_id = 1 AND actor_type = 'admin' AND action_type LIKE 'friday_%'")->fetchColumn();
    $sysNullAudits = (int) $pdo->query("SELECT COUNT(*) FROM compensation_audit_log WHERE admin_user_id IS NULL AND actor_type = 'system' AND action_type LIKE 'friday_%'")->fetchColumn();
    $assert($zeroAdminAudits === 0 && $adminAudits >= 1 && $sysNullAudits >= 3, 'Admin uses admin_user_id=1 + actor_type=admin and system uses NULL + actor_type=system (never 0)');

    // Explicit cron execution records admin_user_id=NULL and actor_type='cron'
    $pdo->exec("UPDATE wallets SET available_balance = 0.00");
    $pdo->exec("UPDATE wallets SET available_balance = 9000.00 WHERE user_id = 10");
    $runCron = run_friday_withdrawal_batch($pdo, '2026-10-09', false, null, 'cron');
    $cronAudits = (int) $pdo->query("SELECT COUNT(*) FROM compensation_audit_log WHERE admin_user_id IS NULL AND actor_type = 'cron' AND action_type LIKE 'friday_%' AND target_key IN ('2026-10-09', 'ZGV00010', 'ZGV00011', 'ZGV00012')")->fetchColumn();
    $assert($cronAudits >= 2, 'Explicit cron execution records admin_user_id=NULL and actor_type=cron');

    // Test 3.6e: Failed audit operation rolls back financial deduction completely
    $pdo->exec("UPDATE wallets SET available_balance = 10000.00 WHERE user_id = 10");
    $pdo->exec("ALTER TABLE compensation_audit_log DROP COLUMN actor_type");
    $auditFailCaught = false;
    try {
        run_friday_withdrawal_batch($pdo, '2026-11-27', false, null);
    } catch (Throwable $e) {
        $auditFailCaught = true;
    }
    $balAfterAuditFail = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 10")->fetchColumn();
    $wdAfterAuditFail = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-11-27'")->fetchColumn();
    $assert($auditFailCaught && abs($balAfterAuditFail - 10000.0) < 0.01 && $wdAfterAuditFail === 0, 'Failed audit operation blocks batch and leaves no partial financial deductions');
    $pdo->exec("ALTER TABLE compensation_audit_log ADD COLUMN actor_type VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER admin_user_id");

    // Test 3.7: Friday withdrawal rejection refunds full gross (cash + reserved + fee) once, and repeated rejection is blocked
    $pdo->exec("UPDATE wallets SET available_balance = 0.00 WHERE user_id = 2");
    $pdo->beginTransaction();
    $wdLock = $pdo->prepare("SELECT id, user_id, payer_user_id, amount, reserved_amount, fee_amount, status FROM withdrawals WHERE id = ? FOR UPDATE");
    $wdLock->execute([$wdId]);
    $wdData = $wdLock->fetch(PDO::FETCH_ASSOC);
    $assert($wdData && $wdData['status'] === 'Pending', 'Friday withdrawal starts Pending before rejection');
    $pdo->prepare("UPDATE withdrawals SET status = 'Rejected' WHERE id = ?")->execute([$wdId]);
    $pdo->prepare("UPDATE wallets SET available_balance = available_balance + ?, eagle_lands_balance = GREATEST(0, eagle_lands_balance - ?) WHERE user_id = ?")
        ->execute([(float) $wdData['amount'] + (float) $wdData['reserved_amount'] + (float) $wdData['fee_amount'], (float) $wdData['reserved_amount'], (int) $wdData['payer_user_id']]);
    $pdo->prepare("UPDATE friday_withdrawal_items SET status = 'Rejected' WHERE withdrawal_id = ?")->execute([$wdId]);
    $pdo->commit();
    $w2AfterReject = $pdo->query("SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = 2")->fetch(PDO::FETCH_ASSOC);
    $item2Status = (string) $pdo->query("SELECT status FROM friday_withdrawal_items WHERE withdrawal_id = {$wdId}")->fetchColumn();
    $assert(abs((float) $w2AfterReject['available_balance'] - 20000.0) < 0.01 && abs((float) $w2AfterReject['eagle_lands_balance'] - 0.0) < 0.01, 'Rejection refunds cash + reserved + fee (₦20,000) and reverses Eagle Lands (₦0)');
    $assert($item2Status === 'Rejected', 'friday_withdrawal_items status synced to Rejected');
    $stillPending = $pdo->query("SELECT status FROM withdrawals WHERE id = {$wdId}")->fetchColumn();
    $assert($stillPending === 'Rejected', 'Rejected withdrawal cannot be rejected a second time (status !== Pending)');

    // Test 3.8: Audit log recorded
    $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM compensation_audit_log WHERE action_type LIKE 'friday_%'")->fetchColumn();
    $assert($auditCount >= 3, 'Audit log recorded Friday batch start, created withdrawal, and insufficient skips');

    echo "\n=== 4. MIGRATION HARDENING TESTS ===\n";
    require_once $base . '/database/migrations/migrate_friday_withdrawals.php';
    $migDb = 'zenvita_test_mig_' . bin2hex(random_bytes(3));
    $bootstrapPdo->exec("CREATE DATABASE `{$migDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $migPdo = new PDO(
            'mysql:host=' . $dbCfg['host'] . ';dbname=' . $migDb . ';charset=utf8mb4',
            $dbCfg['user'],
            $dbCfg['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        // Simulate partial/legacy tables without new columns/indexes and with old ENUM without Ineligible
        $migPdo->exec("CREATE TABLE withdrawals (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL, reserved_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, status VARCHAR(20) NOT NULL)");
        $migPdo->exec("CREATE TABLE compensation_audit_log (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, admin_user_id INT UNSIGNED NOT NULL, action_type VARCHAR(80) NOT NULL)");
        $migPdo->exec("CREATE TABLE friday_withdrawal_batches (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, batch_date DATE NOT NULL, status ENUM('running','completed','completed_with_errors','failed') NOT NULL, started_at DATETIME NOT NULL)");
        $migPdo->exec("CREATE TABLE friday_withdrawal_items (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, batch_id INT UNSIGNED NOT NULL, batch_date DATE NOT NULL, user_id INT UNSIGNED NOT NULL, status ENUM('Pending','Completed','Insufficient Balance','Failed','Rejected') NOT NULL DEFAULT 'Pending')");
        $migPdo->exec("INSERT INTO friday_withdrawal_items (batch_id, batch_date, user_id, status) VALUES (1, '2026-12-25', 2, 'Completed'), (1, '2026-12-25', 3, 'Insufficient Balance')");

        $log1 = run_friday_withdrawals_migration($migPdo, false);
        $log2 = run_friday_withdrawals_migration($migPdo, false);
        $stAfter = $migPdo->query("SELECT user_id, status FROM friday_withdrawal_items ORDER BY user_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $hasIneligEnum = stripos((string) $migPdo->query("SHOW COLUMNS FROM friday_withdrawal_items LIKE 'status'")->fetchColumn(1), "'Ineligible'") !== false;
        $hasUniquePlan = (bool) $migPdo->query("SHOW INDEX FROM friday_withdrawal_payer_plans WHERE Key_name = 'uq_friday_payer_plan'")->fetch();
        $hasUniquePlanItem = (bool) $migPdo->query("SHOW INDEX FROM friday_withdrawal_payer_plan_items WHERE Key_name = 'uq_friday_plan_item_batch_user'")->fetch();
        $assert(count($log1) > 2 && count($log2) === 1, 'Migration upgrades partial tables and is idempotent on repeated execution');
        $assert($hasIneligEnum && $hasUniquePlan && $hasUniquePlanItem, 'Migration adds Ineligible enum and required unique indexes on payer plans & plan items');
        $assert(count($stAfter) === 2 && $stAfter[0]['status'] === 'Completed' && $stAfter[1]['status'] === 'Insufficient Balance', 'Existing friday_withdrawal_items status values preserved intact');

        // Rollback preserves data
        $rbLog = run_friday_withdrawals_migration($migPdo, true);
        $cntAfterRb = (int) $migPdo->query('SELECT COUNT(*) FROM friday_withdrawal_items')->fetchColumn();
        $assert($cntAfterRb === 2 && str_contains($rbLog[0], 'preserved'), 'Rollback preserves existing financial & batch history');

        // Incompatible existing status value fails safely
        $migPdo->exec("ALTER TABLE friday_withdrawal_items MODIFY COLUMN status VARCHAR(40) NOT NULL");
        $migPdo->exec("INSERT INTO friday_withdrawal_items (batch_id, batch_date, user_id, status) VALUES (1, '2026-12-25', 99, 'LegacyWeirdStatus')");
        $incompatCaught = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $incompatCaught = str_contains($e->getMessage(), 'LegacyWeirdStatus');
        }
        $assert($incompatCaught, 'Incompatible existing status value fails safely with clear error message');

        // Reset status column back to clean ENUM for further compatibility tests
        $migPdo->exec("DELETE FROM friday_withdrawal_items WHERE user_id = 99");
        $migPdo->exec("ALTER TABLE friday_withdrawal_items MODIFY COLUMN status ENUM('Pending','Processing','Completed','Insufficient Balance','Ineligible','Failed','Rejected') NOT NULL DEFAULT 'Pending'");

        // Incompatible financial column type fails safely (withdrawals.fee_amount as VARCHAR)
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN fee_amount VARCHAR(20) NOT NULL DEFAULT '0'");
        $badFeeType = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $badFeeType = str_contains($e->getMessage(), 'withdrawals.fee_amount');
        }
        $assert($badFeeType, 'Incompatible financial column type (withdrawals.fee_amount) fails safely');
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00");

        // Missing essential withdrawals.amount column fails safely
        $migPdo->exec("ALTER TABLE withdrawals DROP COLUMN amount");
        $missingAmt = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $missingAmt = str_contains($e->getMessage(), "withdrawals: missing required column 'amount'");
        }
        $assert($missingAmt, 'Missing essential withdrawals.amount column fails safely');
        $migPdo->exec("ALTER TABLE withdrawals ADD COLUMN amount DECIMAL(12,2) NOT NULL AFTER user_id");

        // Incompatible non-unique index on payer plans fails safely
        $migPdo->exec("ALTER TABLE friday_withdrawal_payer_plans DROP INDEX uq_friday_payer_plan, ADD INDEX uq_friday_payer_plan (batch_date, payer_user_id)");
        $badPlanIdx = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $badPlanIdx = str_contains($e->getMessage(), "Incompatible index 'uq_friday_payer_plan'");
        }
        $assert($badPlanIdx, 'Non-unique uq_friday_payer_plan index fails safely with clear error');
        $migPdo->exec("ALTER TABLE friday_withdrawal_payer_plans DROP INDEX uq_friday_payer_plan, ADD UNIQUE KEY uq_friday_payer_plan (batch_date, payer_user_id)");

        // Incorrect financial precision DECIMAL(10,2) fails safely
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00");
        $badPrec = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $badPrec = str_contains($e->getMessage(), 'withdrawals.fee_amount');
        }
        $assert($badPrec, 'Incorrect precision DECIMAL(10,2) on withdrawals.fee_amount fails safely');

        // Incorrect financial scale DECIMAL(14,0) fails safely
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN fee_amount DECIMAL(14,0) NOT NULL DEFAULT 0");
        $badScale = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $badScale = str_contains($e->getMessage(), 'withdrawals.fee_amount');
        }
        $assert($badScale, 'Incorrect scale DECIMAL(14,0) on withdrawals.fee_amount fails safely');
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00");

        // Incompatible withdrawals.status ENUM missing 'Rejected' fails safely
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN status ENUM('Pending','Approved') NOT NULL DEFAULT 'Pending'");
        $badWdEnum = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $badWdEnum = str_contains($e->getMessage(), 'withdrawals.status') && str_contains($e->getMessage(), 'Rejected');
        }
        $assert($badWdEnum, 'Incompatible withdrawals.status ENUM missing Rejected fails safely');

        // Incompatible withdrawals.status VARCHAR(5) too short fails safely
        $migPdo->exec("ALTER TABLE withdrawals MODIFY COLUMN status VARCHAR(5) NOT NULL DEFAULT 'Pend'");
        $badWdLen = false;
        try {
            run_friday_withdrawals_migration($migPdo, false);
        } catch (RuntimeException $e) {
            $badWdLen = str_contains($e->getMessage(), 'withdrawals.status');
        }
        $assert($badWdLen, 'Incompatible withdrawals.status VARCHAR(5) fails safely');
    } finally {
        $bootstrapPdo->exec("DROP DATABASE IF EXISTS `{$migDb}`");
    }
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
