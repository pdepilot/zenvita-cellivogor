<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

require_user('admin');
$body = request_body();
$id = (int) ($body['id'] ?? 0);
$status = trim((string) ($body['status'] ?? ''));
if ($id < 1 || !in_array($status, ['Approved', 'Rejected'], true)) {
    json_out(['ok' => false, 'error' => 'Choose approve or reject.'], 422);
}

$pdo = db();
$wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
$hasWdPayer = in_array('payer_user_id', $wdCols, true);
$hasAudit = has_audit_trail_columns($pdo);

$pdo->beginTransaction();
try {
    $payerSelect = $hasWdPayer ? ', payer_user_id' : '';
    $stmt = $pdo->prepare(
        "SELECT id, user_id{$payerSelect}, amount, reserved_amount, status, requested_on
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

    if ($status === 'Rejected') {
        // Return cash + reserved portion to the payer (Primary Account) wallet; reverse eagle reserve.
        $pdo->prepare(
            'UPDATE wallets
             SET available_balance = available_balance + ?,
                 eagle_lands_balance = GREATEST(0, eagle_lands_balance - ?)
             WHERE user_id = ?'
        )->execute([$cash + $reserved, $reserved, $payerId]);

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

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['ok' => false, 'error' => 'The withdrawal could not be updated.'], 500);
}

json_out(['ok' => true]);
