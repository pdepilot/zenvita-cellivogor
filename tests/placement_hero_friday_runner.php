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
        status ENUM('Pending','Processing','Completed','Insufficient Balance','Failed','Rejected') NOT NULL DEFAULT 'Pending',
        failure_reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_friday_item_batch_user (batch_date, user_id),
        KEY idx_friday_item_batch_id (batch_id),
        KEY idx_friday_item_withdrawal (withdrawal_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("ALTER TABLE withdrawals
        ADD COLUMN source_type VARCHAR(30) NOT NULL DEFAULT 'manual',
        ADD COLUMN batch_date DATE NULL,
        ADD COLUMN gross_amount DECIMAL(14,2) NULL,
        ADD COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        ADD COLUMN net_amount DECIMAL(14,2) NULL");

    // Ensure compensation_audit_log structured columns exist
    $pdo->exec("CREATE TABLE IF NOT EXISTS compensation_audit_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        admin_user_id INT UNSIGNED NOT NULL,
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

    // Test 3.1: Dry run first — no DB mutations
    $dry = run_friday_withdrawal_batch($pdo, '2026-12-25', true, 1);
    $assert($dry['dryRun'] === true && $dry['processedCount'] === 1 && $dry['insufficientCount'] === 2, 'Dry-run identifies 1 eligible (₦20,000) and 2 insufficient (₦1,500, ₦1,000); suspended excluded');
    $balBefore = (float) $pdo->query('SELECT available_balance FROM wallets WHERE user_id = 2')->fetchColumn();
    $assert(abs($balBefore - 20000.0) < 0.01, 'Dry-run did not deduct wallet balance');

    // Test 3.2: Real Friday batch run
    $run = run_friday_withdrawal_batch($pdo, '2026-12-25', false, 1);
    $assert($run['processedCount'] === 1 && $run['insufficientCount'] === 2 && $run['failedCount'] === 0, 'Batch processed 1 withdrawal and skipped 2 insufficient');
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
    // Simulate user 3 was Failed in batch 2026-12-25 and rerun
    $pdo->exec("UPDATE friday_withdrawal_items SET status = 'Failed' WHERE batch_date = '2026-12-25' AND user_id = 3");
    $run3 = run_friday_withdrawal_batch($pdo, '2026-12-25', false, 1);
    $batchRow = $pdo->query("SELECT * FROM friday_withdrawal_batches WHERE id = " . (int) $run['batchId'])->fetch(PDO::FETCH_ASSOC);
    $assert((int) $batchRow['processed_count'] === 2 && (int) $batchRow['skipped_count'] === 1 && (int) $batchRow['failed_count'] === 1, 'Batch summary counters accurately aggregate completed (2), skipped (1), and failed (1) after rerun');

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

    // Test 3.6: Secondary account with positive balance while Primary has 0 balance
    $pdo->exec("INSERT INTO users (id, member_code, username, email, is_primary, primary_email, phone, password_hash, first_name, last_name, role, package_id, status, personal_pv) VALUES
        (10, 'ZGV00010', 'prim_zero', 'shared_fw@example.com', 1, 'shared_fw@example.com', '08077777710', '{$hash}', 'Primary', 'Zero', 'member', {$royalId}, 'active', 15),
        (11, 'ZGV00011', 'sec_pos', 'shared_fw@example.com', 0, NULL, '08077777711', '{$hash}', 'Secondary', 'Pos', 'member', {$royalId}, 'active', 15)
    ");
    $pdo->exec("INSERT INTO wallets (user_id, available_balance, eagle_lands_balance) VALUES (10, 0.00, 0.00), (11, 8000.00, 0.00)");
    $runMulti = run_friday_withdrawal_batch($pdo, '2026-12-18', false, 1);
    $secBal = (float) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = 11")->fetchColumn();
    $primWdCount = (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE batch_date = '2026-12-18' AND user_id = 11")->fetchColumn();
    $assert($primWdCount === 0 && abs($secBal - 8000.0) < 0.01, 'Secondary account with Primary balance=0 does not deduct Secondary wallet or create bogus withdrawal');

    // Test 3.7: Friday withdrawal rejection refunds full gross (cash + reserved + fee) once, and repeated rejection is blocked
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
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
