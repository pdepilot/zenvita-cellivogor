<?php
require __DIR__ . '/bootstrap.php';

$user = require_user('member');
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $hasUni = (bool) $pdo->query("SHOW TABLES LIKE 'unilevel_purchases'")->fetchColumn();
    $purchases = [];
    if ($hasUni) {
        $stmt = $pdo->prepare(
            'SELECT id, payer_user_id, total_pv, binary_pv, unilevel_pv, amount, purchase_type, status, created_at
             FROM unilevel_purchases
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT 30'
        );
        $stmt->execute([(int) $user['id']]);
        $purchases = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    json_out([
        'ok' => true,
        'allocation' => [
            'binaryPercent' => (float) setting('unilevel_binary_pv_percent', '20'),
            'unilevelPercent' => (float) setting('unilevel_pool_pv_percent', '80'),
        ],
        'purchases' => $purchases,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use GET or POST.'], 405);
}

$body = request_body();
$totalPv = (int) ($body['pv'] ?? 0);
$amount = round((float) ($body['amount'] ?? 0), 2);
$type = strtolower(trim((string) ($body['purchaseType'] ?? 'repurchase')));
if (!in_array($type, ['repurchase', 'reorder', 'autoship', 'reactivation'], true)) {
    $type = 'repurchase';
}
$requestKey = trim((string) ($body['requestKey'] ?? ''));

try {
    $res = process_unilevel_repurchase(
        $pdo,
        $user,
        $totalPv,
        $amount,
        $type,
        $requestKey !== '' ? $requestKey : null,
        $amount > 0
    );
    json_out($res);
} catch (RuntimeException $e) {
    $map = [
        'UNILEVEL_PV_REQUIRED' => ['Enter a positive PV amount.', 422],
        'UNILEVEL_SCHEMA_MISSING' => ['Unilevel schema is not migrated yet.', 503],
        'INSUFFICIENT_PRIMARY_BALANCE' => ['Insufficient Primary Account wallet balance.', 422],
        'PRIMARY_ACCOUNT_MISSING' => ['No Primary Account is designated for your email group.', 422],
        'PRIMARY_ACCOUNT_SUSPENDED' => ['Your Primary Account is suspended.', 403],
    ];
    $err = $map[$e->getMessage()] ?? ['Could not process unilevel repurchase.', 422];
    json_out(['ok' => false, 'error' => $err[0]], $err[1]);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Could not process unilevel repurchase.'], 500);
}
