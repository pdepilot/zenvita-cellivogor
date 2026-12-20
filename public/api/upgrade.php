<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$user = require_user('member');
$body = request_body();
$targetKey = strtolower(trim((string) ($body['packageKey'] ?? $body['package'] ?? '')));
$requestKey = trim((string) ($body['requestKey'] ?? ''));

if ($targetKey === '') {
    json_out(['ok' => false, 'error' => 'Please select an upgrade package.'], 422);
}

$pdo = db();

try {
    $res = process_member_package_upgrade($pdo, $user, $targetKey, $requestKey !== '' ? $requestKey : null);
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'INSUFFICIENT_PRIMARY_BALANCE|')) {
        [, $need, $avail] = explode('|', $msg);
        json_out([
            'ok' => false,
            'error' => "Insufficient Primary Account wallet balance. You need ₦{$need} to upgrade, but available balance is ₦{$avail}.",
        ], 422);
    }
    $map = [
        'TARGET_PACKAGE_REQUIRED' => ['Please select an upgrade package.', 422],
        'TARGET_PACKAGE_NOT_FOUND' => ['Target package not found.', 404],
        'INVALID_UPGRADE_TIER' => ['You can only upgrade to a higher-tier package.', 422],
        'PRIMARY_ACCOUNT_MISSING' => ['No Primary Account is designated for your email group. Contact support or designate a Primary Account first.', 422],
        'PRIMARY_ACCOUNT_SUSPENDED' => ['The Primary Account for your email group is suspended.', 403],
        'MEMBER_NOT_FOUND' => ['Account not found.', 404],
    ];
    if (isset($map[$msg])) {
        json_out(['ok' => false, 'error' => $map[$msg][0]], $map[$msg][1]);
    }
    json_out(['ok' => false, 'error' => 'Upgrade could not be completed: ' . $msg], 500);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Upgrade could not be completed: ' . $e->getMessage()], 500);
}

json_out([
    'ok' => true,
    'message' => "Successfully upgraded to {$res['package']}!",
    'package' => $res['package'],
    'pvAdded' => $res['pvAdded'],
    'pricePaid' => $res['pricePaid'],
    'newBalance' => $res['newBalance'],
    'upgradeId' => $res['upgradeId'],
    'payerUserId' => $res['payerUserId'],
    'beneficiaryUserId' => $res['beneficiaryUserId'],
    'idempotent' => !empty($res['idempotent']),
]);

