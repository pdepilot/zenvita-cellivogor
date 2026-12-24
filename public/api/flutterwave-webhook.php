<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$expectedHash = flutterwave_secret_hash();
$providedHash = (string) ($_SERVER['HTTP_VERIF_HASH'] ?? '');
if ($expectedHash === '' || $providedHash === '' || !hash_equals($expectedHash, $providedHash)) {
    payment_audit_log('flutterwave.webhook.invalid_signature', [
        'outcome' => 'rejected',
    ]);
    json_out(['ok' => false, 'error' => 'Invalid webhook signature.'], 401);
}

$payload = request_body();
$event = strtolower(trim((string) ($payload['event'] ?? '')));
$data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
$txRef = trim((string) ($data['tx_ref'] ?? ''));
$txId = trim((string) ($data['id'] ?? ''));

if ($txRef === '') {
    json_out(['ok' => true, 'ignored' => true, 'reason' => 'missing_tx_ref']);
}

if ($event !== '' && $event !== 'charge.completed') {
    json_out(['ok' => true, 'ignored' => true, 'event' => $event]);
}

$pdo = db();
ensure_registration_payments_table($pdo);
ensure_order_payment_schema($pdo);

$pdo->beginTransaction();
try {
    $regStmt = $pdo->prepare('SELECT * FROM registration_payments WHERE reference = ? LIMIT 1 FOR UPDATE');
    $regStmt->execute([$txRef]);
    $regPayment = $regStmt->fetch();

    if ($regPayment) {
        if (in_array($regPayment['status'], ['paid', 'registered', 'funded'], true)) {
            $pdo->commit();
            payment_audit_log('flutterwave.webhook.duplicate', [
                'outcome' => 'already_' . (string) $regPayment['status'],
                'reference' => $txRef,
                'related_id' => (int) ($regPayment['id'] ?? 0),
                'purpose' => 'registration',
            ]);
            json_out(['ok' => true, 'duplicate' => true]);
        }

        $verified = verify_flutterwave_transaction($txRef, $txId, [
            'reference' => $txRef,
            'amount_kobo' => naira_to_kobo($regPayment['amount']),
            'currency' => flutterwave_currency(),
            'purpose' => 'registration',
            'email' => (string) ($regPayment['email'] ?? ''),
        ]);
        if (empty($verified['ok'])) {
            $pdo->commit();
            payment_audit_log('flutterwave.webhook.rejected', [
                'outcome' => !empty($verified['pending']) ? 'pending' : 'verify_rejected',
                'reference' => $txRef,
                'related_id' => (int) ($regPayment['id'] ?? 0),
                'purpose' => 'registration',
                'reason' => (string) ($verified['error'] ?? 'Verification failed.'),
            ]);
            json_out(['ok' => true, 'verified' => false]);
        }

        $gatewayRef = (string) ($verified['flw_ref'] ?? $txRef);
        $upd = $pdo->prepare(
            "UPDATE registration_payments
             SET status = 'paid', paystack_reference = ?, updated_at = NOW()
             WHERE reference = ? AND status = 'pending'"
        );
        $upd->execute([$gatewayRef, $txRef]);
        $pdo->commit();
        payment_audit_log('flutterwave.webhook.paid', [
            'outcome' => 'paid',
            'reference' => $txRef,
            'related_id' => (int) ($regPayment['id'] ?? 0),
            'purpose' => 'registration',
        ]);
        json_out(['ok' => true, 'verified' => true, 'purpose' => 'registration']);
    }

    $ordStmt = $pdo->prepare('SELECT * FROM orders WHERE payment_reference = ? LIMIT 1 FOR UPDATE');
    $ordStmt->execute([$txRef]);
    $order = $ordStmt->fetch();

    if ($order) {
        if (($order['payment_status'] ?? '') === 'paid') {
            $pdo->commit();
            payment_audit_log('flutterwave.webhook.duplicate', [
                'outcome' => 'already_paid',
                'reference' => $txRef,
                'related_id' => (int) ($order['id'] ?? 0),
                'purpose' => 'product_order',
            ]);
            json_out(['ok' => true, 'duplicate' => true]);
        }

        $expectedKobo = naira_to_kobo(((float) $order['unit_price']) * (int) $order['quantity']);
        $verified = verify_flutterwave_transaction($txRef, $txId, [
            'reference' => (string) $order['payment_reference'],
            'amount_kobo' => $expectedKobo,
            'currency' => flutterwave_currency(),
            'purpose' => 'product_order',
            'email' => (string) ($order['email'] ?? ''),
        ]);
        if (empty($verified['ok'])) {
            $pdo->commit();
            payment_audit_log('flutterwave.webhook.rejected', [
                'outcome' => !empty($verified['pending']) ? 'pending' : 'verify_rejected',
                'reference' => $txRef,
                'related_id' => (int) ($order['id'] ?? 0),
                'purpose' => 'product_order',
                'reason' => (string) ($verified['error'] ?? 'Verification failed.'),
            ]);
            json_out(['ok' => true, 'verified' => false]);
        }

        $gatewayRef = (string) ($verified['flw_ref'] ?? $txRef);
        $paidAmount = round($expectedKobo / 100, 2);
        $upd = $pdo->prepare(
            "UPDATE orders
             SET payment_status = 'paid', paystack_reference = ?, paid_amount = ?, paid_at = NOW()
             WHERE id = ? AND payment_status <> 'paid'"
        );
        $upd->execute([$gatewayRef, $paidAmount, (int) $order['id']]);
        if ($upd->rowCount() === 1) {
            $pdo->prepare('INSERT IGNORE INTO order_notifications (store_id, order_id, is_read) VALUES (?, ?, 0)')
                ->execute([(int) $order['store_id'], (int) $order['id']]);
            $txRowRef = 'TX-ORD-' . date('ymdHis') . '-' . strtoupper(bin2hex(random_bytes(8)));
            $pdo->prepare(
                'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, \'Order\', ?, ?, \'Approved\', CURDATE())'
            )->execute([
                (int) $order['member_id'],
                $txRowRef,
                'Product order ' . (string) $order['reference'] . ' paid',
                -$paidAmount,
            ]);
        }
        $pdo->commit();
        payment_audit_log('flutterwave.webhook.paid', [
            'outcome' => 'paid',
            'reference' => $txRef,
            'related_id' => (int) ($order['id'] ?? 0),
            'purpose' => 'product_order',
        ]);
        json_out(['ok' => true, 'verified' => true, 'purpose' => 'product_order']);
    }

    $pdo->commit();
    json_out(['ok' => true, 'ignored' => true, 'reason' => 'unknown_reference']);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    payment_audit_log('payment.processing.failed', [
        'outcome' => 'webhook_db_failed',
        'reference' => $txRef,
    ]);
    json_out(['ok' => false, 'error' => 'Webhook processing failed.'], 500);
}
