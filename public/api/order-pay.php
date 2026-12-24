<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$user = require_user('member');
$body = request_body();
$pdo = db();
ensure_order_payment_schema($pdo);

$orderRef = trim((string) ($body['reference'] ?? ''));
if ($orderRef === '') {
    json_out(['ok' => false, 'error' => 'Missing order reference.'], 422);
}
if (flutterwave_secret_key() === '' || flutterwave_public_key() === '') {
    json_out(['ok' => false, 'error' => 'Flutterwave keys are not configured. Ask an admin to configure them in Settings -> Payment.'], 503);
}

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare(
        'SELECT o.*, p.name AS product_name
         FROM orders o
         JOIN products p ON p.id = o.product_id
         WHERE o.reference = ? AND o.member_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    $stmt->execute([$orderRef, (int) $user['id']]);
    $order = $stmt->fetch();
    if (!$order) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => 'Order not found.'], 404);
    }
    if (($order['payment_status'] ?? '') === 'paid') {
        $pdo->commit();
        json_out(['ok' => true, 'alreadyPaid' => true, 'order' => ['reference' => $order['reference'], 'paymentStatus' => 'paid']]);
    }

    $email = trim((string) ($order['email'] ?: ($user['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => 'Add a valid email on the order or your profile before paying.'], 422);
    }

    $totalAmount = round(((float) $order['unit_price']) * (int) $order['quantity'], 2);
    $amountKobo = naira_to_kobo($totalAmount);
    if ($amountKobo < 10000) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => 'Order amount is too low for Flutterwave.'], 422);
    }

    $paymentReference = 'ZGV-ORD-' . date('ymdHis') . '-' . strtoupper(bin2hex(random_bytes(6)));
    $callback = app_root_url() . '/api/flutterwave-order-callback';

    $pdo->prepare(
        "UPDATE orders
         SET payment_status = 'pending', payment_reference = ?, paystack_reference = NULL
         WHERE id = ? AND payment_status <> 'paid'"
    )->execute([$paymentReference, (int) $order['id']]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['ok' => false, 'error' => 'Could not prepare order payment.'], 500);
}

$init = flutterwave_request('POST', '/payments', [
    'tx_ref' => $paymentReference,
    'amount' => $totalAmount,
    'currency' => flutterwave_currency(),
    'redirect_url' => $callback,
    'customer' => [
        'email' => $email,
        'name' => (string) ($order['full_name'] ?: $email),
        'phonenumber' => (string) ($order['phone'] ?? ''),
    ],
    'customizations' => [
        'title' => 'Cellvigor Biorevive LTD',
        'description' => 'Order ' . $order['reference'] . ' (' . $order['product_name'] . ')',
    ],
    'meta' => [
        'purpose' => 'product_order',
        'order_id' => (int) $order['id'],
        'order_reference' => $order['reference'],
        'product' => $order['product_name'],
        'quantity' => (int) $order['quantity'],
        'member_id' => (int) $user['id'],
    ],
]);

if (empty($init['ok']) || empty($init['data']['link'])) {
    $pdo->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ? AND payment_status <> 'paid'")
        ->execute([(int) $order['id']]);
    payment_audit_log('flutterwave.init.failed', [
        'outcome' => 'init_failed',
        'reference' => $paymentReference,
        'related_id' => (int) $order['id'],
        'purpose' => 'product_order',
    ]);
    json_out([
        'ok' => false,
        'error' => (string) ($init['message'] ?? $init['error'] ?? 'Could not start Flutterwave payment.'),
    ], 502);
}

payment_audit_log('flutterwave.init', [
    'outcome' => 'initialized',
    'reference' => $paymentReference,
    'related_id' => (int) $order['id'],
    'purpose' => 'product_order',
    'amount_kobo' => $amountKobo,
]);

json_out([
    'ok' => true,
    'pay' => true,
    'authorizationUrl' => $init['data']['link'],
    'paymentReference' => $paymentReference,
    'amount' => $totalAmount,
    'order' => [
        'reference' => $order['reference'],
        'paymentStatus' => 'pending',
    ],
]);
