<?php

declare(strict_types=1);

const FRIDAY_WITHDRAWAL_FEE = 1500.00;

function has_friday_withdrawals_schema(PDO $pdo): bool
{
    static $cache = [];
    $oid = spl_object_id($pdo);
    if (array_key_exists($oid, $cache)) {
        return $cache[$oid];
    }

    try {
        foreach (['friday_withdrawal_batches', 'friday_withdrawal_items', 'withdrawals'] as $tbl) {
            $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$tbl]);
            if (!$stmt->fetchColumn()) {
                return $cache[$oid] = false;
            }
        }
        $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['source_type', 'batch_date', 'gross_amount', 'fee_amount', 'net_amount'] as $col) {
            if (!in_array($col, $wdCols, true)) {
                return $cache[$oid] = false;
            }
        }
        $idxStmt = $pdo->prepare("SHOW INDEX FROM friday_withdrawal_items WHERE Key_name = 'uq_friday_item_batch_user'");
        $idxStmt->execute();
        if (!$idxStmt->fetch()) {
            return $cache[$oid] = false;
        }
        return $cache[$oid] = true;
    } catch (Throwable $e) {
        return $cache[$oid] = false;
    }
}

/**
 * Execute (or dry-run) the automated Friday withdrawal qualification batch.
 *
 * Business rule:
 * - Every active member with an available withdrawable balance > 0 is evaluated.
 * - Flat ₦1,500 processing fee is deducted from gross withdrawal amount.
 * - Net = Gross - ₦1,500; existing 60% cash / 40% Eagle Lands split applies to Net.
 * - If Gross <= ₦1,500: no withdrawal, no fee, no wallet deduction; recorded as 'Insufficient Balance'.
 */
function run_friday_withdrawal_batch(PDO $pdo, ?string $batchDate = null, bool $dryRun = false, ?int $actorAdminId = null): array
{
    $tz = new DateTimeZone('Africa/Lagos');
    if ($batchDate === null || trim($batchDate) === '') {
        $batchDate = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    } else {
        $batchDate = trim($batchDate);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $batchDate)) {
        throw new RuntimeException('INVALID_BATCH_DATE');
    }
    if (!has_friday_withdrawals_schema($pdo)) {
        throw new RuntimeException('FRIDAY_WITHDRAWAL_SCHEMA_MISSING');
    }

    $fee = FRIDAY_WITHDRAWAL_FEE;
    $hasAuditCols = has_audit_trail_columns($pdo);
    $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
    $hasWdPayer = in_array('payer_user_id', $wdCols, true);
    $hasWdKey = in_array('request_key', $wdCols, true);

    $batchId = 0;
    if (!$dryRun) {
        $pdo->prepare(
            "INSERT INTO friday_withdrawal_batches (batch_date, status, started_at)
             VALUES (?, 'running', NOW())
             ON DUPLICATE KEY UPDATE status = 'running', started_at = COALESCE(started_at, NOW())"
        )->execute([$batchDate]);
        $bStmt = $pdo->prepare('SELECT id FROM friday_withdrawal_batches WHERE batch_date = ? LIMIT 1');
        $bStmt->execute([$batchDate]);
        $batchId = (int) $bStmt->fetchColumn();
        if ($actorAdminId !== null && $actorAdminId > 0) {
            // Audit batch initiation in its own short transaction so audit failure blocks batch run.
            $pdo->beginTransaction();
            record_admin_audit(
                $pdo,
                $actorAdminId,
                'friday_batch.started',
                null,
                'friday_withdrawal_batches',
                (string) $batchId,
                $batchDate,
                null,
                ['batch_date' => $batchDate],
                'Started automated Friday withdrawal batch'
            );
            $pdo->commit();
        }
    }

    $candidates = $pdo->query(
        "SELECT u.id, u.member_code, u.username, u.first_name, u.last_name, u.email, u.status,
                u.role, u.bank_name, u.account_name, u.account_number, u.package_id,
                p.code AS package_code,
                w.available_balance
         FROM users u
         INNER JOIN wallets w ON w.user_id = u.id
         LEFT JOIN packages p ON p.id = u.package_id
         WHERE u.role = 'member' AND u.status = 'active' AND w.available_balance > 0
         ORDER BY u.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $summary = [
        'ok' => true,
        'dryRun' => $dryRun,
        'batchId' => $batchId,
        'batchDate' => $batchDate,
        'totalCandidates' => count($candidates),
        'processedCount' => 0,
        'insufficientCount' => 0,
        'alreadyProcessedCount' => 0,
        'failedCount' => 0,
        'totalGross' => 0.0,
        'totalFee' => 0.0,
        'totalNet' => 0.0,
        'totalCash' => 0.0,
        'totalReserved' => 0.0,
        'items' => [],
    ];

    foreach ($candidates as $candidate) {
        $memberId = (int) $candidate['id'];
        $memberCode = trim((string) ($candidate['member_code'] ?: $candidate['username']));
        $memberName = trim(((string) ($candidate['first_name'] ?? '')) . ' ' . ((string) ($candidate['last_name'] ?? '')));
        if ($memberName === '') {
            $memberName = $memberCode;
        }

        if ($dryRun) {
            $existing = $pdo->prepare('SELECT id, status FROM friday_withdrawal_items WHERE batch_date = ? AND user_id = ? LIMIT 1');
            $existing->execute([$batchDate, $memberId]);
            $exRow = $existing->fetch(PDO::FETCH_ASSOC);
            if ($exRow && ($exRow['status'] ?? '') !== 'Failed') {
                $summary['alreadyProcessedCount']++;
                continue;
            }
            $gross = round((float) $candidate['available_balance'], 2);
            if ($gross <= $fee) {
                $summary['insufficientCount']++;
                $summary['items'][] = [
                    'userId' => $memberId,
                    'memberCode' => $memberCode,
                    'name' => $memberName,
                    'gross' => $gross,
                    'fee' => 0.0,
                    'net' => 0.0,
                    'cash' => 0.0,
                    'reserved' => 0.0,
                    'status' => 'Insufficient Balance',
                    'reason' => 'Available balance does not exceed ₦1,500 processing fee.',
                ];
                continue;
            }
            $net = round($gross - $fee, 2);
            $policy = withdrawal_policy($candidate);
            $cashPct = (float) ($policy['cashPercent'] ?? 60);
            $cashTarget = round($net * ($cashPct / 100), 2);
            $split = withdrawal_split($cashTarget, $candidate);
            $cash = (float) $split['cash'];
            $reserved = !empty($split['eagleLandsSplit']) ? round($net - $cash, 2) : 0.0;

            $summary['processedCount']++;
            $summary['totalGross'] = round($summary['totalGross'] + $gross, 2);
            $summary['totalFee'] = round($summary['totalFee'] + $fee, 2);
            $summary['totalNet'] = round($summary['totalNet'] + $net, 2);
            $summary['totalCash'] = round($summary['totalCash'] + $cash, 2);
            $summary['totalReserved'] = round($summary['totalReserved'] + $reserved, 2);
            $summary['items'][] = [
                'userId' => $memberId,
                'memberCode' => $memberCode,
                'name' => $memberName,
                'gross' => $gross,
                'fee' => $fee,
                'net' => $net,
                'cash' => $cash,
                'reserved' => $reserved,
                'status' => 'Completed',
            ];
            continue;
        }

        $pdo->beginTransaction();
        try {
            $itemStmt = $pdo->prepare(
                'SELECT id, status, withdrawal_id FROM friday_withdrawal_items WHERE batch_date = ? AND user_id = ? LIMIT 1 FOR UPDATE'
            );
            $itemStmt->execute([$batchDate, $memberId]);
            $existingItem = $itemStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingItem && ($existingItem['status'] ?? '') !== 'Failed') {
                $pdo->commit();
                $summary['alreadyProcessedCount']++;
                continue;
            }

            $payer = resolve_primary_account($pdo, $candidate, true);
            $payerId = (int) $payer['id'];

            $wStmt = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ? FOR UPDATE');
            $wStmt->execute([$payerId]);
            $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
            if (!$wRow) {
                throw new RuntimeException('WALLET_ROW_MISSING');
            }
            $gross = round((float) $wRow['available_balance'], 2);
            if ($gross <= 0.0) {
                $pdo->commit();
                continue;
            }

            if ($gross <= $fee) {
                $reason = 'Available balance (₦' . number_format($gross, 2) . ') does not exceed ₦1,500 processing fee.';
                if ($existingItem) {
                    $pdo->prepare(
                        "UPDATE friday_withdrawal_items
                         SET payer_user_id = ?, gross_amount = ?, fee_amount = 0.00, net_amount = 0.00,
                             cash_amount = 0.00, reserved_amount = 0.00, status = 'Insufficient Balance',
                             failure_reason = ?, updated_at = NOW()
                         WHERE id = ?"
                    )->execute([$payerId, $gross, $reason, (int) $existingItem['id']]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO friday_withdrawal_items
                            (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, status, failure_reason)
                         VALUES (?, ?, ?, ?, ?, 0.00, 0.00, 0.00, 0.00, 'Insufficient Balance', ?)"
                    )->execute([$batchId, $batchDate, $memberId, $payerId, $gross, $reason]);
                }
                record_admin_audit(
                    $pdo,
                    (int) ($actorAdminId ?? 0),
                    'friday_withdrawal.insufficient',
                    $memberId,
                    'friday_withdrawal_items',
                    $batchDate . ':' . $memberId,
                    $memberCode,
                    ['available_balance' => $gross],
                    ['status' => 'Insufficient Balance', 'fee' => 0.0],
                    $reason
                );
                $pdo->commit();
                $summary['insufficientCount']++;
                $summary['items'][] = [
                    'userId' => $memberId,
                    'memberCode' => $memberCode,
                    'name' => $memberName,
                    'gross' => $gross,
                    'fee' => 0.0,
                    'net' => 0.0,
                    'cash' => 0.0,
                    'reserved' => 0.0,
                    'status' => 'Insufficient Balance',
                    'reason' => $reason,
                ];
                continue;
            }

            $net = round($gross - $fee, 2);
            $policy = withdrawal_policy($candidate);
            $cashPct = (float) ($policy['cashPercent'] ?? 60);
            $cashTarget = round($net * ($cashPct / 100), 2);
            $split = withdrawal_split($cashTarget, $candidate);
            $cash = (float) $split['cash'];
            $reserved = !empty($split['eagleLandsSplit']) ? round($net - $cash, 2) : 0.0;
            $totalDebit = round($fee + $cash + $reserved, 2);

            $beforeWallet = [
                'available_balance' => $gross,
                'eagle_lands_balance' => round((float) $wRow['eagle_lands_balance'], 2),
            ];

            $pdo->prepare(
                'UPDATE wallets
                 SET available_balance = available_balance - ?,
                     eagle_lands_balance = eagle_lands_balance + ?
                 WHERE user_id = ?'
            )->execute([$totalDebit, $reserved, $payerId]);

            $bankName = trim((string) ($candidate['bank_name'] ?? '')) ?: 'Pending Bank Details';
            $accNumber = trim((string) ($candidate['account_number'] ?? '')) ?: '0000000000';
            $accName = trim((string) ($candidate['account_name'] ?? '')) ?: $memberName;
            $reqKey = 'FRI-' . $batchDate . '-' . $memberId;

            if ($hasWdPayer && $hasWdKey) {
                $pdo->prepare(
                    "INSERT INTO withdrawals
                        (user_id, payer_user_id, amount, reserved_amount, bank_name, account_number, account_name, status, source_type, batch_date, gross_amount, fee_amount, net_amount, request_key, requested_on)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', 'friday_auto', ?, ?, ?, ?, ?, ?)"
                )->execute([$memberId, $payerId, $cash, $reserved, $bankName, $accNumber, $accName, $batchDate, $gross, $fee, $net, $reqKey, $batchDate]);
            } else {
                $pdo->prepare(
                    "INSERT INTO withdrawals
                        (user_id, amount, reserved_amount, bank_name, account_number, account_name, status, source_type, batch_date, gross_amount, fee_amount, net_amount, requested_on)
                     VALUES (?, ?, ?, ?, ?, ?, 'Pending', 'friday_auto', ?, ?, ?, ?, ?)"
                )->execute([$memberId, $cash, $reserved, $bankName, $accNumber, $accName, $batchDate, $gross, $fee, $net, $batchDate]);
            }
            $withdrawalId = (int) $pdo->lastInsertId();

            $cashRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $feeRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $cashPctLabel = !empty($split['eagleLandsSplit'])
                ? (rtrim(rtrim(number_format((float) ($policy['cashPercent'] ?? 60), 2, '.', ''), '0'), '.') . '% of net')
                : '100% of net';
            $cashDesc = 'Automated Friday cash withdrawal (' . $cashPctLabel . ') [' . $batchDate . ']';
            $feeDesc = 'Automated Friday withdrawal processing fee (₦1,500) [' . $batchDate . ']';

            if ($hasAuditCols) {
                $txIns = $pdo->prepare(
                    'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, withdrawal_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $txIns->execute([$payerId, $payerId, $memberId, $withdrawalId, $cashRef, 'Withdrawal', $cashDesc, -$cash, 'Pending', $batchDate]);
                $txIns->execute([$payerId, $payerId, $memberId, $withdrawalId, $feeRef, 'Withdrawal Fee', $feeDesc, -$fee, 'Approved', $batchDate]);
                if ($reserved > 0) {
                    $eagleRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                    $resDesc = 'Automated Friday reserve for Eagle land and Homes LTD (40% of net) [' . $batchDate . ']';
                    $txIns->execute([$payerId, $payerId, $memberId, $withdrawalId, $eagleRef, 'Eagle land and Homes LTD', $resDesc, -$reserved, 'Approved', $batchDate]);
                }
            } else {
                $txIns = $pdo->prepare(
                    'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $txIns->execute([$payerId, $cashRef, 'Withdrawal', $cashDesc, -$cash, 'Pending', $batchDate]);
                $txIns->execute([$payerId, $feeRef, 'Withdrawal Fee', $feeDesc, -$fee, 'Approved', $batchDate]);
                if ($reserved > 0) {
                    $eagleRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                    $resDesc = 'Automated Friday reserve for Eagle land and Homes LTD (40% of net) [' . $batchDate . ']';
                    $txIns->execute([$payerId, $eagleRef, 'Eagle land and Homes LTD', $resDesc, -$reserved, 'Approved', $batchDate]);
                }
            }

            if ($existingItem) {
                $pdo->prepare(
                    "UPDATE friday_withdrawal_items
                     SET payer_user_id = ?, gross_amount = ?, fee_amount = ?, net_amount = ?,
                         cash_amount = ?, reserved_amount = ?, withdrawal_id = ?,
                         status = 'Completed', failure_reason = NULL, updated_at = NOW()
                     WHERE id = ?"
                )->execute([$payerId, $gross, $fee, $net, $cash, $reserved, $withdrawalId, (int) $existingItem['id']]);
            } else {
                $pdo->prepare(
                    "INSERT INTO friday_withdrawal_items
                        (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, withdrawal_id, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Completed')"
                )->execute([$batchId, $batchDate, $memberId, $payerId, $gross, $fee, $net, $cash, $reserved, $withdrawalId]);
            }

            record_admin_audit(
                $pdo,
                (int) ($actorAdminId ?? 0),
                'friday_withdrawal.created',
                $memberId,
                'withdrawals',
                (string) $withdrawalId,
                $memberCode,
                $beforeWallet,
                [
                    'batch_date' => $batchDate,
                    'withdrawal_id' => $withdrawalId,
                    'payer_user_id' => $payerId,
                    'gross_amount' => $gross,
                    'fee_amount' => $fee,
                    'net_amount' => $net,
                    'cash_amount' => $cash,
                    'reserved_amount' => $reserved,
                ],
                'Automated Friday withdrawal qualification for batch ' . $batchDate
            );

            $pdo->commit();

            $summary['processedCount']++;
            $summary['totalGross'] = round($summary['totalGross'] + $gross, 2);
            $summary['totalFee'] = round($summary['totalFee'] + $fee, 2);
            $summary['totalNet'] = round($summary['totalNet'] + $net, 2);
            $summary['totalCash'] = round($summary['totalCash'] + $cash, 2);
            $summary['totalReserved'] = round($summary['totalReserved'] + $reserved, 2);
            $summary['items'][] = [
                'userId' => $memberId,
                'memberCode' => $memberCode,
                'name' => $memberName,
                'withdrawalId' => $withdrawalId,
                'gross' => $gross,
                'fee' => $fee,
                'net' => $net,
                'cash' => $cash,
                'reserved' => $reserved,
                'status' => 'Completed',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $summary['failedCount']++;
            $errMsg = substr($e->getMessage(), 0, 240);
            try {
                $pdo->beginTransaction();
                $pdo->prepare(
                    "INSERT INTO friday_withdrawal_items
                        (batch_id, batch_date, user_id, payer_user_id, gross_amount, status, failure_reason)
                     VALUES (?, ?, ?, ?, ?, 'Failed', ?)
                     ON DUPLICATE KEY UPDATE status = IF(status = 'Completed', status, 'Failed'), failure_reason = VALUES(failure_reason)"
                )->execute([$batchId, $batchDate, $memberId, $memberId, (float) $candidate['available_balance'], $errMsg]);
                record_admin_audit(
                    $pdo,
                    (int) ($actorAdminId ?? 0),
                    'friday_withdrawal.failed',
                    $memberId,
                    'friday_withdrawal_items',
                    $batchDate . ':' . $memberId,
                    $memberCode,
                    null,
                    ['status' => 'Failed'],
                    $errMsg
                );
                $pdo->commit();
            } catch (Throwable $inner) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
            $summary['items'][] = [
                'userId' => $memberId,
                'memberCode' => $memberCode,
                'name' => $memberName,
                'status' => 'Failed',
                'reason' => $errMsg,
            ];
        }
    }

    if (!$dryRun && $batchId > 0) {
        $aggStmt = $pdo->prepare(
            "SELECT
                COUNT(*) AS total_items,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN 1 ELSE 0 END), 0) AS processed_items,
                COALESCE(SUM(CASE WHEN status = 'Insufficient Balance' THEN 1 ELSE 0 END), 0) AS skipped_items,
                COALESCE(SUM(CASE WHEN status = 'Failed' THEN 1 ELSE 0 END), 0) AS failed_items,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN gross_amount ELSE 0 END), 0) AS sum_gross,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN fee_amount ELSE 0 END), 0) AS sum_fee,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN net_amount ELSE 0 END), 0) AS sum_net,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN cash_amount ELSE 0 END), 0) AS sum_cash,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN reserved_amount ELSE 0 END), 0) AS sum_reserved
             FROM friday_withdrawal_items
             WHERE batch_id = ?"
        );
        $aggStmt->execute([$batchId]);
        $agg = $aggStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $aggFailed = (int) ($agg['failed_items'] ?? 0);
        $finalStatus = $aggFailed > 0 ? 'completed_with_errors' : 'completed';

        $pdo->prepare(
            "UPDATE friday_withdrawal_batches
             SET status = ?,
                 total_candidates = ?,
                 processed_count = ?,
                 skipped_count = ?,
                 failed_count = ?,
                 total_gross_amount = ?,
                 total_fee_amount = ?,
                 total_net_amount = ?,
                 total_cash_amount = ?,
                 total_reserved_amount = ?,
                 finished_at = NOW()
             WHERE id = ?"
        )->execute([
            $finalStatus,
            (int) ($agg['total_items'] ?? 0),
            (int) ($agg['processed_items'] ?? 0),
            (int) ($agg['skipped_items'] ?? 0),
            $aggFailed,
            round((float) ($agg['sum_gross'] ?? 0), 2),
            round((float) ($agg['sum_fee'] ?? 0), 2),
            round((float) ($agg['sum_net'] ?? 0), 2),
            round((float) ($agg['sum_cash'] ?? 0), 2),
            round((float) ($agg['sum_reserved'] ?? 0), 2),
            $batchId,
        ]);
    }

    return $summary;
}
