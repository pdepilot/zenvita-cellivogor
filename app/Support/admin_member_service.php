<?php
/**
 * Transactional Admin Member Management Service:
 * - Personal PV adjustment (independent, no auto-awards)
 * - Network PV adjustment (current & cumulative left/right, no tree propagation)
 * - Monthly PV adjustment (monthly_pv_ledger YYYY-MM, MIN(left, right))
 * - Wallet & Eagle Lands adjustment (FOR UPDATE, no negative balance, matching transaction)
 * - Commission compensating adjustment (preserves paid history, no double credit)
 * - Pending withdrawal amount edit (60/40 split + payer wallet & tx reconciliation)
 * - Safe deactivation & reactivation (retains all financial & placement history)
 * Every adjustment writes a strict audit record in the same transaction.
 */

function admin_adjust_personal_pv(PDO $pdo, int $adminId, int $memberId, int $newPv, string $reason): array
{
    if ($newPv < 0) {
        throw new RuntimeException('INVALID_PV');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT id, member_code, personal_pv FROM users WHERE id = ? AND role = 'member' LIMIT 1 FOR UPDATE");
        $stmt->execute([$memberId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }
        $before = ['personal_pv' => (int) $row['personal_pv']];
        $after = ['personal_pv' => $newPv];

        $pdo->prepare('UPDATE users SET personal_pv = ? WHERE id = ?')->execute([$newPv, $memberId]);
        record_admin_audit($pdo, $adminId, 'member.adjust_personal_pv', $memberId, 'users', (string) $memberId, (string) $row['member_code'], $before, $after, $reason);

        $pdo->commit();
        return ['ok' => true, 'before' => $before, 'after' => $after];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function admin_adjust_network_pv(PDO $pdo, int $adminId, int $memberId, array $values, string $reason): array
{
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }
    $fields = ['left_pv', 'right_pv', 'cumulative_left_pv', 'cumulative_right_pv'];
    foreach ($fields as $f) {
        if (isset($values[$f]) && (int) $values[$f] < 0) {
            throw new RuntimeException('INVALID_PV');
        }
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT id, member_code, left_pv, right_pv, COALESCE(cumulative_left_pv, 0) AS cumulative_left_pv, COALESCE(cumulative_right_pv, 0) AS cumulative_right_pv
             FROM users WHERE id = ? AND role = 'member' LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$memberId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }

        $before = [
            'left_pv' => (int) $row['left_pv'],
            'right_pv' => (int) $row['right_pv'],
            'cumulative_left_pv' => (int) $row['cumulative_left_pv'],
            'cumulative_right_pv' => (int) $row['cumulative_right_pv'],
        ];
        $after = [
            'left_pv' => isset($values['left_pv']) ? (int) $values['left_pv'] : $before['left_pv'],
            'right_pv' => isset($values['right_pv']) ? (int) $values['right_pv'] : $before['right_pv'],
            'cumulative_left_pv' => isset($values['cumulative_left_pv']) ? (int) $values['cumulative_left_pv'] : $before['cumulative_left_pv'],
            'cumulative_right_pv' => isset($values['cumulative_right_pv']) ? (int) $values['cumulative_right_pv'] : $before['cumulative_right_pv'],
        ];

        $pdo->prepare(
            'UPDATE users
             SET left_pv = ?, right_pv = ?, cumulative_left_pv = ?, cumulative_right_pv = ?
             WHERE id = ?'
        )->execute([
            $after['left_pv'],
            $after['right_pv'],
            $after['cumulative_left_pv'],
            $after['cumulative_right_pv'],
            $memberId,
        ]);

        record_admin_audit($pdo, $adminId, 'member.adjust_network_pv', $memberId, 'users', (string) $memberId, (string) $row['member_code'], $before, $after, $reason);

        $pdo->commit();
        return ['ok' => true, 'before' => $before, 'after' => $after];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function admin_adjust_monthly_pv(PDO $pdo, int $adminId, int $memberId, string $periodYm, int $leftPv, int $rightPv, string $reason): array
{
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodYm)) {
        throw new RuntimeException('INVALID_PERIOD');
    }
    if ($leftPv < 0 || $rightPv < 0) {
        throw new RuntimeException('INVALID_PV');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }
    if (!has_monthly_pv_ledger_schema($pdo)) {
        throw new RuntimeException('MONTHLY_LEDGER_SCHEMA_MISSING');
    }

    $pdo->beginTransaction();
    try {
        $uStmt = $pdo->prepare("SELECT id, member_code FROM users WHERE id = ? AND role = 'member' LIMIT 1 FOR UPDATE");
        $uStmt->execute([$memberId]);
        $user = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }

        $mStmt = $pdo->prepare('SELECT id, left_pv, right_pv FROM monthly_pv_ledger WHERE user_id = ? AND period_ym = ? LIMIT 1 FOR UPDATE');
        $mStmt->execute([$memberId, $periodYm]);
        $mRow = $mStmt->fetch(PDO::FETCH_ASSOC);

        $before = [
            'period_ym' => $periodYm,
            'left_pv' => (int) ($mRow['left_pv'] ?? 0),
            'right_pv' => (int) ($mRow['right_pv'] ?? 0),
            'lesser_leg_pv' => min((int) ($mRow['left_pv'] ?? 0), (int) ($mRow['right_pv'] ?? 0)),
        ];
        $after = [
            'period_ym' => $periodYm,
            'left_pv' => $leftPv,
            'right_pv' => $rightPv,
            'lesser_leg_pv' => min($leftPv, $rightPv),
        ];

        $pdo->prepare(
            'INSERT INTO monthly_pv_ledger (user_id, period_ym, left_pv, right_pv)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE left_pv = VALUES(left_pv), right_pv = VALUES(right_pv)'
        )->execute([$memberId, $periodYm, $leftPv, $rightPv]);

        record_admin_audit($pdo, $adminId, 'member.adjust_monthly_pv', $memberId, 'monthly_pv_ledger', $memberId . ':' . $periodYm, (string) $user['member_code'], $before, $after, $reason);

        // Identify any existing grants in this period whose threshold exceeds the corrected lesser-leg PV (do not auto-revoke).
        $inconsistentAwards = [];
        if (has_monthly_awards_schema($pdo)) {
            $newLesser = min($leftPv, $rightPv);
            $gStmt = $pdo->prepare(
                'SELECT g.id AS grant_id, g.award_id, a.title, a.lesser_leg_pv_required, g.approval_status
                 FROM pv_award_grants g
                 JOIN pv_awards a ON a.id = g.award_id
                 WHERE g.user_id = ? AND g.period_ym = ? AND a.lesser_leg_pv_required > ?'
            );
            $gStmt->execute([$memberId, $periodYm, $newLesser]);
            $inconsistentAwards = $gStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $pdo->commit();
        return [
            'ok' => true,
            'before' => $before,
            'after' => $after,
            'inconsistentAwards' => $inconsistentAwards,
            'warning' => $inconsistentAwards !== [] ? 'Existing monthly award grant(s) exceed the corrected lesser-leg PV and require administrative review.' : null,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function admin_adjust_wallet(
    PDO $pdo,
    int $adminId,
    int $memberId,
    string $bucket,
    string $direction,
    float $amount,
    string $reason
): array {
    if (!in_array($bucket, ['available', 'eagle_lands'], true)) {
        throw new RuntimeException('INVALID_BUCKET');
    }
    if (!in_array($direction, ['credit', 'debit'], true)) {
        throw new RuntimeException('INVALID_DIRECTION');
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new RuntimeException('INVALID_AMOUNT');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }

    $hasAudit = has_audit_trail_columns($pdo);

    $pdo->beginTransaction();
    try {
        $uStmt = $pdo->prepare("SELECT id, member_code FROM users WHERE id = ? AND role = 'member' LIMIT 1");
        $uStmt->execute([$memberId]);
        $user = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }

        $wStmt = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ? LIMIT 1 FOR UPDATE');
        $wStmt->execute([$memberId]);
        $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wRow) {
            $pdo->prepare('INSERT INTO wallets (user_id, available_balance, eagle_lands_balance) VALUES (?, 0, 0)')->execute([$memberId]);
            $wRow = ['available_balance' => 0.0, 'eagle_lands_balance' => 0.0];
        }

        $before = [
            'available_balance' => round((float) $wRow['available_balance'], 2),
            'eagle_lands_balance' => round((float) $wRow['eagle_lands_balance'], 2),
        ];

        $signed = $direction === 'credit' ? $amount : -$amount;
        $after = $before;
        if ($bucket === 'available') {
            $after['available_balance'] = round($before['available_balance'] + $signed, 2);
            if ($after['available_balance'] < 0) {
                throw new RuntimeException('NEGATIVE_BALANCE_FORBIDDEN');
            }
            $pdo->prepare('UPDATE wallets SET available_balance = ? WHERE user_id = ?')
                ->execute([$after['available_balance'], $memberId]);
        } else {
            $after['eagle_lands_balance'] = round($before['eagle_lands_balance'] + $signed, 2);
            if ($after['eagle_lands_balance'] < 0) {
                throw new RuntimeException('NEGATIVE_BALANCE_FORBIDDEN');
            }
            $pdo->prepare('UPDATE wallets SET eagle_lands_balance = ? WHERE user_id = ?')
                ->execute([$after['eagle_lands_balance'], $memberId]);
        }

        $ref = 'TX-ADM-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $txType = $bucket === 'eagle_lands'
            ? 'Eagle land and Homes LTD'
            : ($direction === 'credit' ? 'Deposit' : 'Adjustment');
        $desc = ($bucket === 'eagle_lands' ? 'Admin Eagle Lands ' : 'Admin wallet ') . $direction . ': ' . mb_substr($reason, 0, 120);

        if ($hasAudit) {
            $pdo->prepare(
                'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'Approved\', CURDATE())'
            )->execute([
                $memberId,
                $direction === 'debit' ? $memberId : null,
                $memberId,
                $ref,
                $txType,
                $desc,
                $signed,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, ?, ?, ?, \'Approved\', CURDATE())'
            )->execute([$memberId, $ref, $txType, $desc, $signed]);
        }
        $txId = (int) $pdo->lastInsertId();

        record_admin_audit($pdo, $adminId, 'member.adjust_wallet', $memberId, 'wallets', (string) $txId, (string) $user['member_code'], $before, $after, $reason);

        $pdo->commit();
        return ['ok' => true, 'before' => $before, 'after' => $after, 'reference' => $ref];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function admin_adjust_commission(
    PDO $pdo,
    int $adminId,
    int $memberId,
    float $amountDelta,
    int $pvDelta,
    string $reason,
    ?int $commissionId = null
): array {
    $amountDelta = round($amountDelta, 2);
    if ($amountDelta === 0.0 && $pvDelta === 0) {
        throw new RuntimeException('NO_ADJUSTMENT_SPECIFIED');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }

    $hasAudit = has_audit_trail_columns($pdo);

    $pdo->beginTransaction();
    try {
        $uStmt = $pdo->prepare(
            "SELECT u.id, u.member_code, COALESCE(p.name, 'Adjustment') AS package_name
             FROM users u
             LEFT JOIN packages p ON p.id = u.package_id
             WHERE u.id = ? AND u.role = 'member' LIMIT 1"
        );
        $uStmt->execute([$memberId]);
        $user = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }

        $origRow = null;
        if ($commissionId !== null && $commissionId > 0) {
            $cStmt = $pdo->prepare('SELECT * FROM commissions WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE');
            $cStmt->execute([$commissionId, $memberId]);
            $origRow = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$origRow) {
                throw new RuntimeException('COMMISSION_NOT_FOUND');
            }
        }

        $wStmt = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ? LIMIT 1 FOR UPDATE');
        $wStmt->execute([$memberId]);
        $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wRow) {
            throw new RuntimeException('WALLET_NOT_FOUND');
        }
        $currBal = round((float) $wRow['available_balance'], 2);
        $newBal = round($currBal + $amountDelta, 2);
        if ($newBal < 0) {
            throw new RuntimeException('NEGATIVE_BALANCE_FORBIDDEN');
        }

        // Insert compensating commission record with status='Paid' so it can never be re-credited by any approval/payout workflow.
        $sourceLabel = $origRow
            ? ('Compensating adj #' . (int) $origRow['id'] . ': ' . mb_substr($reason, 0, 70))
            : ('Admin adjustment: ' . mb_substr($reason, 0, 90));
        $pkgName = (string) ($origRow['package_name'] ?? $user['package_name']);

        $pdo->prepare(
            'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
             VALUES (?, ?, \'Adjustment\', ?, ?, ?, \'Paid\', CURDATE())'
        )->execute([$memberId, $sourceLabel, $pkgName, $pvDelta, $amountDelta]);
        $adjCommId = (int) $pdo->lastInsertId();

        if ($amountDelta !== 0.0) {
            $wUpd = $pdo->prepare('UPDATE wallets SET available_balance = ? WHERE user_id = ?');
            $wUpd->execute([$newBal, $memberId]);
            if ($wUpd->rowCount() !== 1) {
                throw new RuntimeException('WALLET_UPDATE_FAILED');
            }
            $ref = 'TX-CADJ-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $desc = 'Commission adjustment: ' . mb_substr($reason, 0, 120);
            if ($hasAudit) {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, \'Commission\', ?, ?, \'Paid\', CURDATE())'
                )->execute([$memberId, $amountDelta < 0 ? $memberId : null, $memberId, $ref, $desc, $amountDelta]);
            } else {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, \'Commission\', ?, ?, \'Paid\', CURDATE())'
                )->execute([$memberId, $ref, $desc, $amountDelta]);
            }
        }

        $before = [
            'wallet_available' => $currBal,
            'reference_commission' => $origRow ? ['id' => (int) $origRow['id'], 'amount' => (float) $origRow['amount'], 'pv' => (int) $origRow['pv'], 'status' => $origRow['status']] : null,
        ];
        $after = [
            'wallet_available' => $newBal,
            'compensating_commission' => ['id' => $adjCommId, 'amount' => $amountDelta, 'pv' => $pvDelta, 'status' => 'Paid'],
        ];

        record_admin_audit($pdo, $adminId, 'member.adjust_commission', $memberId, 'commissions', (string) $adjCommId, (string) $user['member_code'], $before, $after, $reason);

        $pdo->commit();
        return ['ok' => true, 'adjustmentCommissionId' => $adjCommId, 'before' => $before, 'after' => $after];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function admin_edit_pending_withdrawal(PDO $pdo, int $adminId, int $withdrawalId, float $newCashAmount, string $reason): array
{
    $newCashAmount = round($newCashAmount, 2);
    if ($newCashAmount <= 0) {
        throw new RuntimeException('INVALID_AMOUNT');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }

    $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
    $hasWdPayer = in_array('payer_user_id', $wdCols, true);
    $hasWdSource = in_array('source_type', $wdCols, true);
    if (!has_audit_trail_columns($pdo)) {
        throw new RuntimeException('WITHDRAWAL_AUDIT_SCHEMA_MISSING');
    }

    $pdo->beginTransaction();
    try {
        $payerSel = $hasWdPayer ? ', payer_user_id' : '';
        $sourceSel = $hasWdSource ? ', source_type' : '';
        $wStmt = $pdo->prepare("SELECT id, user_id{$payerSel}{$sourceSel}, amount, reserved_amount, status, requested_on FROM withdrawals WHERE id = ? LIMIT 1 FOR UPDATE");
        $wStmt->execute([$withdrawalId]);
        $wd = $wStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wd) {
            throw new RuntimeException('WITHDRAWAL_NOT_FOUND');
        }
        if ($hasWdSource && ($wd['source_type'] ?? 'manual') === 'friday_auto') {
            throw new RuntimeException('FRIDAY_WITHDRAWAL_EDIT_BLOCKED');
        }
        if (($wd['status'] ?? '') !== 'Pending') {
            throw new RuntimeException('WITHDRAWAL_NOT_PENDING');
        }

        $beneficiaryId = (int) $wd['user_id'];
        $payerId = (int) (($hasWdPayer && !empty($wd['payer_user_id'])) ? $wd['payer_user_id'] : $beneficiaryId);

        // Lock and verify linked cash transaction exists uniquely
        $cashTxStmt = $pdo->prepare("SELECT id, amount FROM transactions WHERE withdrawal_id = ? AND tx_type = 'Withdrawal' AND status = 'Pending' FOR UPDATE");
        $cashTxStmt->execute([$withdrawalId]);
        $cashTxRows = $cashTxStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($cashTxRows) !== 1) {
            throw new RuntimeException('WITHDRAWAL_TX_MISSING_OR_AMBIGUOUS');
        }
        $cashTxId = (int) $cashTxRows[0]['id'];

        $oldCash = round((float) $wd['amount'], 2);
        $oldRes = round((float) ($wd['reserved_amount'] ?? 0), 2);
        $resTxId = null;
        if ($oldRes > 0) {
            $resTxStmt = $pdo->prepare("SELECT id, amount FROM transactions WHERE withdrawal_id = ? AND tx_type = 'Eagle land and Homes LTD' AND amount < 0 FOR UPDATE");
            $resTxStmt->execute([$withdrawalId]);
            $resTxRows = $resTxStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($resTxRows) !== 1) {
                throw new RuntimeException('RESERVE_TX_MISSING_OR_AMBIGUOUS');
            }
            $resTxId = (int) $resTxRows[0]['id'];
        }

        $bStmt = $pdo->prepare(
            "SELECT u.*, p.code AS package_code
             FROM users u
             LEFT JOIN packages p ON p.id = u.package_id
             WHERE u.id = ? LIMIT 1"
        );
        $bStmt->execute([$beneficiaryId]);
        $beneficiary = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$beneficiary) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }

        $newSplit = withdrawal_split($newCashAmount, $beneficiary);
        $oldTotal = round($oldCash + $oldRes, 2);
        $newCash = round((float) $newSplit['cash'], 2);
        $newRes = round((float) $newSplit['reserved'], 2);
        $newTotal = round($newCash + $newRes, 2);

        $deltaTotal = round($newTotal - $oldTotal, 2);
        $deltaRes = round($newRes - $oldRes, 2);

        $walStmt = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ? LIMIT 1 FOR UPDATE');
        $walStmt->execute([$payerId]);
        $wal = $walStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wal) {
            throw new RuntimeException('WALLET_NOT_FOUND');
        }
        $avail = round((float) $wal['available_balance'], 2);
        $eagle = round((float) $wal['eagle_lands_balance'], 2);

        $newAvail = round($avail - $deltaTotal, 2);
        $newEagle = round($eagle + $deltaRes, 2);
        if ($newAvail < 0 || $newEagle < 0) {
            throw new RuntimeException('NEGATIVE_BALANCE_FORBIDDEN');
        }

        $wUpd = $pdo->prepare('UPDATE wallets SET available_balance = ?, eagle_lands_balance = ? WHERE user_id = ?');
        $wUpd->execute([$newAvail, $newEagle, $payerId]);
        if ($wUpd->rowCount() !== 1) {
            throw new RuntimeException('WALLET_UPDATE_FAILED');
        }

        $pdo->prepare('UPDATE withdrawals SET amount = ?, reserved_amount = ? WHERE id = ?')
            ->execute([$newCash, $newRes, $withdrawalId]);

        $pdo->prepare('UPDATE transactions SET amount = ? WHERE id = ?')
            ->execute([-$newCash, $cashTxId]);

        if ($resTxId !== null) {
            $pdo->prepare('UPDATE transactions SET amount = ? WHERE id = ?')
                ->execute([-$newRes, $resTxId]);
        } elseif ($newRes > 0) {
            $eagleRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $reserveDesc = 'Reserved for Eagle land and Homes LTD (' . (int) ($newSplit['reservePercent'] ?? 40) . '%)';
            $pdo->prepare(
                'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, withdrawal_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, ?, ?, ?, \'Eagle land and Homes LTD\', ?, ?, \'Approved\', CURDATE())'
            )->execute([$payerId, $payerId, $beneficiaryId, $withdrawalId, $eagleRef, $reserveDesc, -$newRes]);
        }

        $before = ['amount' => $oldCash, 'reserved_amount' => $oldRes, 'payer_available' => $avail, 'payer_eagle_lands' => $eagle];
        $after = ['amount' => $newCash, 'reserved_amount' => $newRes, 'payer_available' => $newAvail, 'payer_eagle_lands' => $newEagle];
        record_admin_audit($pdo, $adminId, 'withdrawal.edit_pending', $beneficiaryId, 'withdrawals', (string) $withdrawalId, (string) ($beneficiary['member_code'] ?? ''), $before, $after, $reason);

        $pdo->commit();
        return ['ok' => true, 'before' => $before, 'after' => $after];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function admin_set_member_active_state(PDO $pdo, int $adminId, int $memberId, bool $active, string $reason): array
{
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }

    $pdo->beginTransaction();
    try {
        $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('previous_status', $userCols, true) || !in_array('deactivated_at', $userCols, true)) {
            throw new RuntimeException('DEACTIVATION_SCHEMA_MISSING');
        }
        $stmt = $pdo->prepare("SELECT id, member_code, status, previous_status, deactivated_at FROM users WHERE id = ? AND role = 'member' LIMIT 1 FOR UPDATE");
        $stmt->execute([$memberId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }

        $currStatus = (string) $row['status'];
        $before = [
            'status' => $currStatus,
            'previous_status' => $row['previous_status'] ?? null,
            'deactivated_at' => $row['deactivated_at'] ?? null,
        ];

        if ($active) {
            // Only restore accounts that were deactivated via this admin management feature.
            if ($currStatus !== 'suspended' || empty($row['deactivated_at']) || !in_array($row['previous_status'], ['active', 'inactive'], true)) {
                throw new RuntimeException('NOT_ADMIN_DEACTIVATED');
            }
            $restoredStatus = (string) $row['previous_status'];
            $pdo->prepare("UPDATE users SET status = ?, previous_status = NULL, deactivated_at = NULL, deactivated_by = NULL, deactivation_reason = NULL WHERE id = ?")
                ->execute([$restoredStatus, $memberId]);
            $after = ['status' => $restoredStatus, 'deactivated' => false];
            $actionType = 'member.reactivate';
        } else {
            if ($currStatus === 'suspended') {
                if (!empty($row['deactivated_at'])) {
                    throw new RuntimeException('ALREADY_DEACTIVATED');
                }
                throw new RuntimeException('ALREADY_SUSPENDED_INDEPENDENTLY');
            }
            $pdo->prepare("UPDATE users SET status = 'suspended', previous_status = ?, deactivated_at = NOW(), deactivated_by = ?, deactivation_reason = ? WHERE id = ?")
                ->execute([$currStatus, $adminId, mb_substr($reason, 0, 255), $memberId]);
            $after = ['status' => 'suspended', 'previous_status' => $currStatus, 'deactivated' => true];
            $actionType = 'member.deactivate';
        }

        record_admin_audit($pdo, $adminId, $actionType, $memberId, 'users', (string) $memberId, (string) $row['member_code'], $before, $after, $reason);

        $pdo->commit();
        return ['ok' => true, 'before' => $before, 'after' => $after];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
