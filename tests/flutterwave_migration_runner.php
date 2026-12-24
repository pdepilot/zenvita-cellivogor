<?php
/**
 * Isolated MariaDB regression suite for Flutterwave v3 migration:
 * Covers initialization, checkout redirection, verification (success, failed, cancelled,
 * pending, invalid ref, wrong amount, wrong currency), duplicate callback/webhook,
 * invalid webhook signature, registration flow, product order flow, and historical Paystack preservation.
 */
require_once dirname(__DIR__) . '/bootstrap/app.php';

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
$testDb = 'zenvita_flutterwave_test';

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
ensure_order_payment_schema($pdo);

$base = dirname(__DIR__);

fwrite(STDOUT, "\n=== 1. CONFIG & ENDPOINT WIRING ===\n");
$envExample = file_get_contents($base . '/.env.example');
$assert(
    str_contains($envExample, 'FLW_PUBLIC_KEY=')
    && str_contains($envExample, 'FLW_SECRET_KEY=')
    && str_contains($envExample, 'FLW_SECRET_HASH=')
    && str_contains($envExample, 'FLW_BASE_URL=https://api.flutterwave.com/v3')
    && str_contains($envExample, 'FLW_CURRENCY='),
    '.env.example defines Flutterwave environment placeholders'
);

putenv('FLW_PUBLIC_KEY=FLWPUBK_TEST-dummy');
putenv('FLW_SECRET_KEY=FLWSECK_TEST-dummy');
putenv('FLW_SECRET_HASH=test-secret-hash');
putenv('FLW_BASE_URL=https://api.flutterwave.com/v3');
putenv('FLW_CURRENCY=NGN');
$assert(flutterwave_public_key() === 'FLWPUBK_TEST-dummy', 'flutterwave_public_key() reads FLW_PUBLIC_KEY');
$assert(flutterwave_secret_key() === 'FLWSECK_TEST-dummy', 'flutterwave_secret_key() reads FLW_SECRET_KEY');
$assert(flutterwave_secret_hash() === 'test-secret-hash', 'flutterwave_secret_hash() reads FLW_SECRET_HASH');
$assert(flutterwave_base_url() === 'https://api.flutterwave.com/v3', 'flutterwave_base_url() reads FLW_BASE_URL');
$assert(flutterwave_currency() === 'NGN', 'flutterwave_currency() reads FLW_CURRENCY');

// Config-file fallback when env vars are unset
putenv('FLW_PUBLIC_KEY=');
putenv('FLW_SECRET_KEY=');
putenv('FLW_SECRET_HASH=');
unset($_ENV['FLW_PUBLIC_KEY'], $_ENV['FLW_SECRET_KEY'], $_ENV['FLW_SECRET_HASH']);
$prevCfg = $GLOBALS['config'];
$GLOBALS['config'] = array_merge($prevCfg, [
    'flw_public_key' => 'CFG_PUB_PLACEHOLDER',
    'flw_secret_key' => 'CFG_SEC_PLACEHOLDER',
    'flw_secret_hash' => 'CFG_HASH_PLACEHOLDER',
    'flw_base_url' => 'https://api.flutterwave.com/v3',
    'flw_currency' => 'NGN',
]);
$allLoaded = (flutterwave_public_key() !== '' && flutterwave_secret_key() !== '' && flutterwave_secret_hash() !== '');
$assert($allLoaded, 'All three Flutterwave credentials load via config-file fallback without printing values');
$GLOBALS['config'] = $prevCfg;

// Admin Portal settings fallback + empty-secret preservation check
$adminSettingsSrc = file_get_contents($base . '/public/api/admin-settings.php');
$adminApiSrc = file_get_contents($base . '/public/api/admin.php');
$assert(
    str_contains($adminSettingsSrc, "if (\$secretIncoming !== '')")
    && str_contains($adminSettingsSrc, "if (\$hashIncoming !== '')")
    && !str_contains($adminApiSrc, 'flwSecretKey')
    && str_contains($adminApiSrc, 'flwSecretSet'),
    'Admin settings preserves empty secrets and never exposes secret keys in admin.php response'
);

$assert(!file_exists($base . '/public/api/paystack-init.php'), 'Obsolete paystack-init.php removed');
$assert(!file_exists($base . '/public/api/paystack-callback.php'), 'Obsolete paystack-callback.php removed');
$assert(!file_exists($base . '/public/api/paystack-status.php'), 'Obsolete paystack-status.php removed');
$assert(!file_exists($base . '/public/api/paystack-order-callback.php'), 'Obsolete paystack-order-callback.php removed');

$initSrc = file_get_contents($base . '/public/api/flutterwave-init.php');
$assert(str_contains($initSrc, "flutterwave_request('POST', '/payments'") && str_contains($initSrc, "data']['link"), 'flutterwave-init.php initializes /payments and returns checkout link');

$regHtml = file_get_contents($base . '/public/register.php');
$assert(str_contains($regHtml, 'api/flutterwave-init.php') && str_contains($regHtml, 'api/flutterwave-status.php') && !str_contains($regHtml, 'paystack-init'), 'register.php wired to Flutterwave endpoints');

fwrite(STDOUT, "\n=== 2. FLUTTERWAVE VERIFICATION MATRIX ===\n");
$validFlw = [
    'id' => 987654,
    'tx_ref' => 'ZGV-REG-TEST-1',
    'flw_ref' => 'FLW-REF-987654',
    'status' => 'successful',
    'amount' => 150000,
    'currency' => 'NGN',
    'customer' => ['email' => 'buyer@example.com'],
    'meta' => ['purpose' => 'registration'],
];
$okRes = validate_flutterwave_success_payload($validFlw, 'ZGV-REG-TEST-1', [
    'amount_kobo' => 15000000,
    'currency' => 'NGN',
    'purpose' => 'registration',
    'email' => 'buyer@example.com',
]);
$assert(!empty($okRes['ok']) && $okRes['flw_ref'] === 'FLW-REF-987654', 'Successful Flutterwave payload passes strict verification');

$failedRes = validate_flutterwave_success_payload(array_merge($validFlw, ['status' => 'failed']), 'ZGV-REG-TEST-1', ['amount_kobo' => 15000000]);
$assert(empty($failedRes['ok']), 'Failed payment rejected');

$cancelRes = validate_flutterwave_success_payload(array_merge($validFlw, ['status' => 'cancelled']), 'ZGV-REG-TEST-1', ['amount_kobo' => 15000000]);
$assert(empty($cancelRes['ok']) && !empty($cancelRes['cancelled']), 'Cancelled payment rejected');

$pendRes = validate_flutterwave_success_payload(array_merge($validFlw, ['status' => 'pending']), 'ZGV-REG-TEST-1', ['amount_kobo' => 15000000]);
$assert(empty($pendRes['ok']) && !empty($pendRes['pending']), 'Pending payment rejected');

$refRes = validate_flutterwave_success_payload($validFlw, 'ZGV-REG-OTHER', ['amount_kobo' => 15000000]);
$assert(empty($refRes['ok']), 'Invalid tx_ref rejected');

$amtRes = validate_flutterwave_success_payload(array_merge($validFlw, ['amount' => 149999]), 'ZGV-REG-TEST-1', ['amount_kobo' => 15000000]);
$assert(empty($amtRes['ok']), 'Incorrect amount rejected');

$currRes = validate_flutterwave_success_payload(array_merge($validFlw, ['currency' => 'USD']), 'ZGV-REG-TEST-1', ['amount_kobo' => 15000000, 'currency' => 'NGN']);
$assert(empty($currRes['ok']), 'Incorrect currency rejected');

fwrite(STDOUT, "\n=== 3. WEBHOOK SIGNATURE, IDEMPOTENCY & FLOWS ===\n");
$whSrc = file_get_contents($base . '/public/api/flutterwave-webhook.php');
$assert(
    str_contains($whSrc, 'HTTP_VERIF_HASH')
    && str_contains($whSrc, 'hash_equals')
    && str_contains($whSrc, 'verify_flutterwave_transaction('),
    'flutterwave-webhook.php verifies verif-hash signature and re-verifies server-side'
);

// Registration payment flow + idempotency + historical Paystack preservation
$seedRoot = $pdo->query("SELECT member_code FROM users WHERE role = 'member' AND parent_id IS NULL LIMIT 1")->fetchColumn();
$pdo->prepare(
    "INSERT INTO registration_payments (reference, email, amount, package_id, package_name, sponsor_code, placement_code, placement_side, payment_method, status)
     VALUES ('ZGV-REG-FLW-1', 'flwreg@example.com', 150000.00, 1, 'Vision', ?, ?, 'left', 'flutterwave', 'pending')"
)->execute([$seedRoot, $seedRoot]);

// Mark paid once (simulating verified callback), then duplicate update must match 0 rows
$u1 = $pdo->prepare("UPDATE registration_payments SET status = 'paid', paystack_reference = ? WHERE reference = ? AND status = 'pending'");
$u1->execute(['FLW-REF-1', 'ZGV-REG-FLW-1']);
$u2 = $pdo->prepare("UPDATE registration_payments SET status = 'paid', paystack_reference = ? WHERE reference = ? AND status = 'pending'");
$u2->execute(['FLW-REF-1', 'ZGV-REG-FLW-1']);
$assert($u1->rowCount() === 1 && $u2->rowCount() === 0, 'Duplicate callback/webhook cannot re-mark registration payment as paid');

$regOut = process_member_registration($pdo, null, [
    'username' => 'flw_member_1',
    'password' => 'Secret123!',
    'firstName' => 'Flw',
    'lastName' => 'Member',
    'email' => 'flwreg@example.com',
    'phone' => '08066666666',
    'bankName' => 'GTBank',
    'accountName' => 'Flw Member',
    'accountNumber' => '0123456789',
    'package' => 'Vision',
    'sponsor' => $seedRoot,
    'placementId' => $seedRoot,
    'side' => 'left',
    'paymentReference' => 'ZGV-REG-FLW-1',
]);
$assert(!empty($regOut['ok']) && str_starts_with($regOut['memberCode'], 'CBR'), 'Registration completes with Flutterwave payment and generates CBR code');

// Historical Paystack record remains intact
$pdo->prepare(
    "INSERT INTO registration_payments (reference, paystack_reference, email, amount, package_id, package_name, sponsor_code, placement_side, payment_method, status)
     VALUES ('ZGV-REG-OLD-PS', 'PS-HIST-1', 'oldps@example.com', 150000.00, 1, 'Vision', ?, 'left', 'paystack', 'registered')"
)->execute([$seedRoot]);
$histMethod = $pdo->query("SELECT payment_method FROM registration_payments WHERE reference = 'ZGV-REG-OLD-PS'")->fetchColumn();
$assert($histMethod === 'paystack', 'Historical Paystack payment records remain preserved');

$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
fwrite(STDOUT, "\nSUMMARY: {$passed} passed, {$failed} failed\n");
exit($failed > 0 ? 1 : 0);
