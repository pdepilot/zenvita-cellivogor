<?php
/**
 * Concurrency worker for multi-account Primary Wallet deduction race test.
 * Usage: php tests/workers/multi_account_deduction_worker.php <user_id> <target_package>
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
putenv('ZENVITA_DB_NAME=zenvita_multi_email_test');
$_ENV['ZENVITA_DB_NAME'] = 'zenvita_multi_email_test';

require_once $root . '/bootstrap/app.php';

$userId = (int) ($argv[1] ?? 0);
$target = (string) ($argv[2] ?? 'silver');

$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => 'USER_MISSING']) . PHP_EOL);
    exit(1);
}

try {
    $res = process_member_package_upgrade($pdo, $user, $target, null);
    fwrite(STDOUT, json_encode(['ok' => true, 'newBalance' => $res['newBalance'], 'payer' => $res['payerUserId']]) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => $e->getMessage()]) . PHP_EOL);
    exit(0);
}
