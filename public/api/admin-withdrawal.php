<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$admin = require_user('admin');
verify_csrf_token();
$body = request_body();
$id = (int) ($body['id'] ?? 0);
$status = trim((string) ($body['status'] ?? ''));
if ($id < 1 || !in_array($status, ['Approved', 'Rejected'], true)) {
    json_out(['ok' => false, 'error' => 'Choose approve or reject.'], 422);
}

$pdo = db();
$wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
$hasWdPayer = in_array('payer_user_id', $wdCols, true);
$hasWdFee = in_array('fee_amount', $wdCols, true);
$hasWdSource = in_array('source_type', $wdCols, true);
$hasAudit = has_audit_trail_columns($pdo);

$pdo->beginTransaction();
try {
    $payerSelect = $hasWdPayer ? ', payer_user_id' : '';
    $feeSelect = $hasWdFee ? ', fee_amount, source_type' : '';
    $stmt = $pdo->prepare(
        "SELECT id, user_id{$payerSelect}{$feeSelect}, amount, reserved_amount, status, requested_on
         FROM withdrawals WHERE id = ? FOR UPDATE"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => 'That withdrawal was not found.'], 404);
    }
    if ($row['status'] !== 'Pending') {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => 'Only a pending request can be updated.'], 422);
    }

    $pdo->prepare('UPDATE withdrawals SET status = ? WHERE id = ?')->execute([$status, $id]);

    $beneficiaryId = (int) $row['user_id'];
    $payerId = (int) (($hasWdPayer && !empty($row['payer_user_id'])) ? $row['payer_user_id'] : $beneficiaryId);
    $cash = (float) $row['amount'];
    $reserved = (float) ($row['reserved_amount'] ?? 0);
    $fee = ($hasWdFee && isset($row['fee_amount'])) ? (float) $row['fee_amount'] : 0.0;
    $sourceType = ($hasWdSource && isset($row['source_type'])) ? (string) $row['source_type'] : 'manual';

    if ($status === 'Rejected') {
        // Return cash + reserved + fee portion to the payer (Primary Account) wallet; reverse eagle reserve.
        $pdo->prepare(
            'UPDATE wallets
             SET available_balance = available_balance + ?,
                 eagle_lands_balance = GREATEST(0, eagle_lands_balance - ?)
             WHERE user_id = ?'
        )->execute([$cash + $reserved + $fee, $reserved, $payerId]);

        if ($fee > 0) {
            $feeRefundRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            if ($hasAudit) {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, withdrawal_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, ?, \'Withdrawal Fee\', ?, ?, \'Approved\', CURDATE())'
                )->execute([
                    $payerId,
                    $payerId,
                    $beneficiaryId,
                    $id,
                    $feeRefundRef,
                    'Friday withdrawal processing fee returned after rejection',
                    $fee,
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, \'Withdrawal Fee\', ?, ?, \'Approved\', CURDATE())'
                )->execute([
                    $payerId,
                    $feeRefundRef,
                    'Friday withdrawal processing fee returned after rejection',
                    $fee,
                ]);
            }
        }

        if ($reserved > 0) {
            $refundRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            if ($hasAudit) {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, withdrawal_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, ?, \'Eagle land and Homes LTD\', ?, ?, \'Approved\', CURDATE())'
                )->execute([
                    $payerId,
                    $payerId,
                    $beneficiaryId,
                    $id,
                    $refundRef,
                    'Eagle land and Homes LTD reserve returned after withdrawal rejection',
                    $reserved,
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, \'Eagle land and Homes LTD\', ?, ?, \'Approved\', CURDATE())'
                )->execute([
                    $payerId,
                    $refundRef,
                    'Eagle land and Homes LTD reserve returned after withdrawal rejection',
                    $reserved,
                ]);
            }
        }
    }

    if ($hasAudit) {
        $updTx = $pdo->prepare(
            'UPDATE transactions
             SET status = ?
             WHERE withdrawal_id = ? AND tx_type = \'Withdrawal\' AND status = \'Pending\''
        );
        $updTx->execute([$status, $id]);
        if ($updTx->rowCount() === 0) {
            $pdo->prepare(
                'UPDATE transactions
                 SET status = ?
                 WHERE user_id = ? AND tx_type = \'Withdrawal\' AND amount = ? AND status = \'Pending\' AND tx_date = ?
                 LIMIT 1'
            )->execute([$status, $payerId, -1 * $cash, $row['requested_on']]);
        }
    } else {
        $pdo->prepare(
            'UPDATE transactions
             SET status = ?
             WHERE user_id = ? AND tx_type = \'Withdrawal\' AND amount = ? AND status = \'Pending\' AND tx_date = ?
             LIMIT 1'
        )->execute([$status, $payerId, -1 * $cash, $row['requested_on']]);
    }

    if ($sourceType === 'friday_auto' && has_friday_withdrawals_schema($pdo)) {
        $batchItemStatus = $status === 'Rejected' ? 'Rejected' : 'Completed';
        $pdo->prepare('UPDATE friday_withdrawal_items SET status = ?, updated_at = NOW() WHERE withdrawal_id = ?')
            ->execute([$batchItemStatus, $id]);
    }

    record_admin_audit(
        $pdo,
        (int) $admin['id'],
        'withdrawal.' . strtolower($status),
        $beneficiaryId,
        'withdrawals',
        (string) $id,
        'WD-' . $id,
        ['status' => 'Pending', 'amount' => $cash, 'reserved_amount' => $reserved, 'fee_amount' => $fee],
        ['status' => $status],
        'Admin marked withdrawal ' . $status
    );

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['ok' => false, 'error' => 'The withdrawal could not be updated.'], 500);
}

json_out(['ok' => true]);
