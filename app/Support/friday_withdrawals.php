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
        foreach (['friday_withdrawal_batches', 'friday_withdrawal_items', 'friday_withdrawal_payer_plans', 'friday_withdrawal_payer_plan_items', 'withdrawals'] as $tbl) {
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
        $planIdxStmt = $pdo->prepare("SHOW INDEX FROM friday_withdrawal_payer_plans WHERE Key_name = 'uq_friday_payer_plan'");
        $planIdxStmt->execute();
        if (!$planIdxStmt->fetch()) {
            return $cache[$oid] = false;
        }
        $planItemIdxStmt = $pdo->prepare("SHOW INDEX FROM friday_withdrawal_payer_plan_items WHERE Key_name = 'uq_friday_plan_item_batch_user'");
        $planItemIdxStmt->execute();
        if (!$planItemIdxStmt->fetch()) {
            return $cache[$oid] = false;
        }
        return $cache[$oid] = true;
    } catch (Throwable $e) {
        return $cache[$oid] = false;
    }
}

/**
 * Divide a shared Primary Account balance equally in kobo across N beneficiaries.
 * Remainder kobo (0..N-1) are assigned 1 kobo each to the first beneficiaries in deterministic order.
 *
 * @return float[] Indexed 0..$count-1
 */
function friday_equal_allocations(float $totalBalance, int $count): array
{
    if ($count <= 0) {
        return [];
    }
    $totalKobo = max(0, (int) round($totalBalance * 100));
    $baseKobo = intdiv($totalKobo, $count);
    $remKobo = $totalKobo % $count;
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $kobo = $baseKobo + ($i < $remKobo ? 1 : 0);
        $out[] = round($kobo / 100, 2);
    }
    return $out;
}

/**
 * Validate that a persisted payer plan's beneficiary snapshot is complete and consistent.
 * Returns null if valid, or a descriptive error message if invalid.
 */
function validate_friday_payer_plan_snapshot(array $planRow, array $snapshotRows, int $payerId): ?string
{
    $planId = (int) ($planRow['id'] ?? 0);
    $expectedCount = (int) ($planRow['beneficiary_count'] ?? 0);
    $expectedKobo = (int) round((float) ($planRow['initial_balance'] ?? 0) * 100);

    if ($expectedCount <= 0) {
        return 'SNAPSHOT_INVALID_BENEFICIARY_COUNT';
    }
    if (count($snapshotRows) !== $expectedCount) {
        return 'SNAPSHOT_COUNT_MISMATCH: expected ' . $expectedCount . ', got ' . count($snapshotRows);
    }

    $seenUsers = [];
    $sumKobo = 0;
    foreach ($snapshotRows as $row) {
        if ((int) ($row['plan_id'] ?? 0) !== $planId || (int) ($row['payer_user_id'] ?? 0) !== $payerId) {
            return 'SNAPSHOT_OWNER_MISMATCH';
        }
        $uid = (int) ($row['user_id'] ?? 0);
        if ($uid <= 0 || isset($seenUsers[$uid])) {
            return 'SNAPSHOT_DUPLICATE_OR_INVALID_USER';
        }
        $seenUsers[$uid] = true;
        $sumKobo += (int) round((float) ($row['allocated_gross'] ?? 0) * 100);
    }

    if ($sumKobo !== $expectedKobo) {
        return 'SNAPSHOT_TOTAL_MISMATCH: expected ' . number_format($expectedKobo / 100, 2, '.', '') . ', got ' . number_format($sumKobo / 100, 2, '.', '');
    }

    return null;
}

/**
 * Execute (or dry-run) the automated Friday withdrawal qualification batch.
 *
 * Business rule:
 * - Every active member account is evaluated and grouped by its resolved Primary Account.
 * - Each Primary Account's available balance is divided equally among all eligible beneficiaries in that group.
 * - The original allocation plan per (batch_date, payer_user_id) is persisted so retries never inflate allocations.
 * - Flat ₦1,500 processing fee is deducted independently from each beneficiary's gross allocation.
 * - Net = GrossAllocation - ₦1,500; package-specific withdrawal policy applies to Net.
 * - If GrossAllocation <= ₦1,500 (including ₦0): recorded as 'Insufficient Balance' without deduction.
 */
function run_friday_withdrawal_batch(PDO $pdo, ?string $batchDate = null, bool $dryRun = false, ?int $actorAdminId = null, string $actorType = 'system'): array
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
    $auditAdminId = ($actorAdminId !== null && $actorAdminId > 0) ? $actorAdminId : null;
    $normalizedActorType = strtolower(trim($actorType));
    if ($auditAdminId !== null) {
        $auditActorType = 'admin';
    } else {
        $auditActorType = in_array($normalizedActorType, ['cron', 'system'], true) ? $normalizedActorType : 'system';
    }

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

        $pdo->beginTransaction();
        try {
            record_admin_audit(
                $pdo,
                $auditAdminId,
                'friday_batch.started',
                null,
                'friday_withdrawal_batches',
                (string) $batchId,
                $batchDate,
                null,
                ['batch_date' => $batchDate, 'actor_type' => $auditActorType],
                'Started automated Friday withdrawal batch',
                $auditActorType
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    $candidates = $pdo->query(
        "SELECT u.id, u.member_code, u.username, u.first_name, u.last_name, u.email,
                u.is_primary, u.primary_email, u.status, u.role,
                u.bank_name, u.account_name, u.account_number, u.package_id,
                p.code AS package_code
         FROM users u
         LEFT JOIN packages p ON p.id = u.package_id
         WHERE u.role = 'member' AND u.status = 'active'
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

    // Group eligible active members by resolved Primary Account, excluding members already snapshotted in this batch
    $existingSnapUsersStmt = $pdo->prepare('SELECT user_id FROM friday_withdrawal_payer_plan_items WHERE batch_date = ?');
    $existingSnapUsersStmt->execute([$batchDate]);
    $alreadySnapshottedUsers = array_flip(array_map('intval', $existingSnapUsersStmt->fetchAll(PDO::FETCH_COLUMN)));

    $groups = [];
    $unresolvedCandidates = [];
    foreach ($candidates as $candidate) {
        if (isset($alreadySnapshottedUsers[(int) $candidate['id']])) {
            continue;
        }
        try {
            $payer = resolve_primary_account($pdo, $candidate, false);
            $payerId = (int) $payer['id'];
            $groups[$payerId][] = $candidate;
        } catch (Throwable $e) {
            $unresolvedCandidates[] = ['candidate' => $candidate, 'error' => $e->getMessage()];
        }
    }

    foreach ($unresolvedCandidates as $uItem) {
        $cand = $uItem['candidate'];
        $memberId = (int) $cand['id'];
        $memberCode = trim((string) ($cand['member_code'] ?: $cand['username']));
        $memberName = trim(((string) ($cand['first_name'] ?? '')) . ' ' . ((string) ($cand['last_name'] ?? ''))) ?: $memberCode;
        $errMsg = substr($uItem['error'], 0, 240);
        if (!$dryRun) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare(
                    "INSERT INTO friday_withdrawal_items
                        (batch_id, batch_date, user_id, payer_user_id, gross_amount, status, failure_reason)
                     VALUES (?, ?, ?, ?, 0.00, 'Failed', ?)
                     ON DUPLICATE KEY UPDATE status = IF(status = 'Completed', status, 'Failed'), failure_reason = VALUES(failure_reason)"
                )->execute([$batchId, $batchDate, $memberId, $memberId, $errMsg]);
                record_admin_audit(
                    $pdo,
                    $auditAdminId,
                    'friday_withdrawal.failed',
                    $memberId,
                    'friday_withdrawal_items',
                    $batchDate . ':' . $memberId,
                    $memberCode,
                    null,
                    ['status' => 'Failed'],
                    $errMsg,
                    $auditActorType
                );
                $pdo->commit();
            } catch (Throwable $inner) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }
        $summary['failedCount']++;
        $summary['items'][] = [
            'userId' => $memberId,
            'memberCode' => $memberCode,
            'name' => $memberName,
            'status' => 'Failed',
            'reason' => $errMsg,
        ];
    }

    // Include any payer_user_id that already has a persisted plan for this batch_date even if all members later became inactive
    $existingPlanPayersStmt = $pdo->prepare('SELECT payer_user_id FROM friday_withdrawal_payer_plans WHERE batch_date = ?');
    $existingPlanPayersStmt->execute([$batchDate]);
    foreach ($existingPlanPayersStmt->fetchAll(PDO::FETCH_COLUMN) as $existingPayerId) {
        $existingPayerId = (int) $existingPayerId;
        if (!array_key_exists($existingPayerId, $groups)) {
            $groups[$existingPayerId] = [];
        }
    }

    // Process each Primary Account group deterministically (ordered by payer_user_id ASC, then member_id ASC)
    ksort($groups, SORT_NUMERIC);

    $loadSnapshotItems = static function (PDO $pdo, string $batchDate, int $payerId): array {
        $stmt = $pdo->prepare(
            "SELECT pi.plan_id, pi.user_id, pi.payer_user_id, pi.allocated_gross, pi.sort_order,
                    u.id, u.member_code, u.username, u.first_name, u.last_name, u.email,
                    u.is_primary, u.primary_email, u.status, u.role,
                    u.bank_name, u.account_name, u.account_number, u.package_id,
                    p.code AS package_code
             FROM friday_withdrawal_payer_plan_items pi
             INNER JOIN users u ON u.id = pi.user_id
             LEFT JOIN packages p ON p.id = u.package_id
             WHERE pi.batch_date = ? AND pi.payer_user_id = ?
             ORDER BY pi.sort_order ASC, pi.user_id ASC"
        );
        $stmt->execute([$batchDate, $payerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    $retryableStatuses = ['Failed', 'Insufficient Balance', 'Ineligible'];

    foreach ($groups as $payerId => $groupMembers) {
        $beneficiaryCount = count($groupMembers);

        if ($dryRun) {
            $planStmt = $pdo->prepare('SELECT id, initial_balance, beneficiary_count FROM friday_withdrawal_payer_plans WHERE batch_date = ? AND payer_user_id = ? LIMIT 1');
            $planStmt->execute([$batchDate, $payerId]);
            $planRow = $planStmt->fetch(PDO::FETCH_ASSOC);

            if ($planRow) {
                $snapshotRows = $loadSnapshotItems($pdo, $batchDate, $payerId);
                $snapErr = validate_friday_payer_plan_snapshot($planRow, $snapshotRows, $payerId);
                if ($snapErr !== null) {
                    $summary['failedCount']++;
                    $summary['items'][] = [
                        'payerUserId' => $payerId,
                        'status' => 'Failed',
                        'reason' => $snapErr,
                    ];
                    continue;
                }
                $planEntries = array_map(static function (array $row): array {
                    return [
                        'candidate' => $row,
                        'plannedGross' => round((float) $row['allocated_gross'], 2),
                    ];
                }, $snapshotRows);
            } else {
                $wBalStmt = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ? LIMIT 1');
                $wBalStmt->execute([$payerId]);
                $balVal = $wBalStmt->fetchColumn();
                $plannedTotal = $balVal !== false ? round((float) $balVal, 2) : 0.0;
                $allocations = friday_equal_allocations($plannedTotal, $beneficiaryCount);
                $planEntries = [];
                foreach ($groupMembers as $idx => $candidate) {
                    $planEntries[] = [
                        'candidate' => $candidate,
                        'plannedGross' => (float) ($allocations[$idx] ?? 0.0),
                    ];
                }
            }

            foreach ($planEntries as $entry) {
                $candidate = $entry['candidate'];
                $memberId = (int) $candidate['id'];
                $memberCode = trim((string) ($candidate['member_code'] ?: $candidate['username']));
                $memberName = trim(((string) ($candidate['first_name'] ?? '')) . ' ' . ((string) ($candidate['last_name'] ?? ''))) ?: $memberCode;

                $existing = $pdo->prepare('SELECT id, status, withdrawal_id FROM friday_withdrawal_items WHERE batch_date = ? AND user_id = ? LIMIT 1');
                $existing->execute([$batchDate, $memberId]);
                $exRow = $existing->fetch(PDO::FETCH_ASSOC);
                if ($exRow && (!in_array((string) ($exRow['status'] ?? ''), $retryableStatuses, true) || !empty($exRow['withdrawal_id']))) {
                    $summary['alreadyProcessedCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $payerId,
                        'status' => 'Already Processed',
                        'previousStatus' => (string) $exRow['status'],
                    ];
                    continue;
                }

                $gross = (float) $entry['plannedGross'];
                if (($candidate['status'] ?? '') !== 'active') {
                    $summary['insufficientCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $payerId,
                        'gross' => $gross,
                        'fee' => 0.0,
                        'net' => 0.0,
                        'cash' => 0.0,
                        'reserved' => 0.0,
                        'status' => 'Ineligible',
                        'reason' => 'Beneficiary account is ' . ($candidate['status'] ?? 'inactive') . '; allocation preserved without redistribution.',
                    ];
                    continue;
                }

                if ($gross <= $fee) {
                    $summary['insufficientCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $payerId,
                        'gross' => $gross,
                        'fee' => 0.0,
                        'net' => 0.0,
                        'cash' => 0.0,
                        'reserved' => 0.0,
                        'status' => 'Insufficient Balance',
                        'reason' => $gross <= 0.0
                            ? 'Primary Account available balance is ₦0.00.'
                            : 'Allocated amount (₦' . number_format($gross, 2) . ') does not exceed ₦1,500 processing fee.',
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
                    'payerUserId' => $payerId,
                    'gross' => $gross,
                    'fee' => $fee,
                    'net' => $net,
                    'cash' => $cash,
                    'reserved' => $reserved,
                    'status' => 'Completed',
                ];
            }
            continue;
        }

        // Concurrency-safe payer plan & immutable beneficiary snapshot creation:
        // Lock payer wallet first, then load or atomically create plan + all snapshot items.
        // Targeted duplicate-key (1062) handling reloads and locks the winning plan without INSERT IGNORE.
        $planRow = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $pdo->beginTransaction();
            try {
                $wLock = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ? FOR UPDATE');
                $wLock->execute([$payerId]);
                $balVal = $wLock->fetchColumn();
                $walletAvailable = $balVal !== false ? round((float) $balVal, 2) : 0.0;

                $planStmt = $pdo->prepare(
                    'SELECT id, initial_balance, beneficiary_count
                     FROM friday_withdrawal_payer_plans
                     WHERE batch_date = ? AND payer_user_id = ?
                     LIMIT 1 FOR UPDATE'
                );
                $planStmt->execute([$batchDate, $payerId]);
                $planRow = $planStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                if (!$planRow) {
                    if ($beneficiaryCount <= 0) {
                        $pdo->commit();
                        break;
                    }
                    $insPlan = $pdo->prepare(
                        'INSERT INTO friday_withdrawal_payer_plans (batch_id, batch_date, payer_user_id, initial_balance, beneficiary_count)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $insPlan->execute([$batchId, $batchDate, $payerId, $walletAvailable, $beneficiaryCount]);
                    $planId = (int) $pdo->lastInsertId();

                    $allocations = friday_equal_allocations($walletAvailable, $beneficiaryCount);
                    $insSnap = $pdo->prepare(
                        'INSERT INTO friday_withdrawal_payer_plan_items
                            (plan_id, batch_date, payer_user_id, user_id, sort_order, allocated_gross)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    foreach ($groupMembers as $idx => $candidate) {
                        $insSnap->execute([
                            $planId,
                            $batchDate,
                            $payerId,
                            (int) $candidate['id'],
                            $idx,
                            (float) ($allocations[$idx] ?? 0.0),
                        ]);
                    }
                    $planRow = [
                        'id' => $planId,
                        'initial_balance' => $walletAvailable,
                        'beneficiary_count' => $beneficiaryCount,
                    ];
                }
                $pdo->commit();
                break;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
                if (($e->getCode() === '23000' || $driverCode === 1062) && $attempt === 0) {
                    // Concurrent worker created the plan first; retry loop to load and lock it.
                    continue;
                }
                throw $e;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        if (!$planRow) {
            continue;
        }

        // Load and validate authoritative beneficiary snapshot (never rebuild or recalculate)
        $snapshotRows = $loadSnapshotItems($pdo, $batchDate, $payerId);
        $snapErr = validate_friday_payer_plan_snapshot($planRow, $snapshotRows, $payerId);
        if ($snapErr !== null) {
            $summary['failedCount']++;
            $summary['items'][] = [
                'payerUserId' => $payerId,
                'status' => 'Failed',
                'reason' => $snapErr,
            ];
            $pdo->beginTransaction();
            try {
                record_admin_audit(
                    $pdo,
                    $auditAdminId,
                    'friday_plan.invalid',
                    null,
                    'friday_withdrawal_payer_plans',
                    (string) $planRow['id'],
                    $batchDate . ':' . $payerId,
                    $planRow,
                    ['snapshot_count' => count($snapshotRows)],
                    $snapErr,
                    $auditActorType
                );
                $pdo->commit();
            } catch (Throwable $inner) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
            continue;
        }

        foreach ($snapshotRows as $snapRow) {
            $candidate = $snapRow;
            $memberId = (int) $candidate['id'];
            $memberCode = trim((string) ($candidate['member_code'] ?: $candidate['username']));
            $memberName = trim(((string) ($candidate['first_name'] ?? '')) . ' ' . ((string) ($candidate['last_name'] ?? ''))) ?: $memberCode;
            $plannedGross = round((float) $snapRow['allocated_gross'], 2);

            $pdo->beginTransaction();
            try {
                $itemStmt = $pdo->prepare(
                    'SELECT id, status, withdrawal_id FROM friday_withdrawal_items WHERE batch_date = ? AND user_id = ? LIMIT 1 FOR UPDATE'
                );
                $itemStmt->execute([$batchDate, $memberId]);
                $existingItem = $itemStmt->fetch(PDO::FETCH_ASSOC);
                if ($existingItem && (!in_array((string) ($existingItem['status'] ?? ''), $retryableStatuses, true) || !empty($existingItem['withdrawal_id']))) {
                    $pdo->commit();
                    $summary['alreadyProcessedCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $payerId,
                        'status' => 'Already Processed',
                        'previousStatus' => (string) $existingItem['status'],
                    ];
                    continue;
                }

                if (($candidate['status'] ?? '') !== 'active') {
                    $reason = 'Beneficiary account is ' . ($candidate['status'] ?? 'inactive') . '; allocation preserved without redistribution.';
                    if ($existingItem) {
                        $pdo->prepare(
                            "UPDATE friday_withdrawal_items
                             SET payer_user_id = ?, gross_amount = ?, fee_amount = 0.00, net_amount = 0.00,
                                 cash_amount = 0.00, reserved_amount = 0.00, status = 'Ineligible',
                                 failure_reason = ?, updated_at = NOW()
                             WHERE id = ?"
                        )->execute([$payerId, $plannedGross, $reason, (int) $existingItem['id']]);
                    } else {
                        $pdo->prepare(
                            "INSERT INTO friday_withdrawal_items
                                (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, status, failure_reason)
                             VALUES (?, ?, ?, ?, ?, 0.00, 0.00, 0.00, 0.00, 'Ineligible', ?)"
                        )->execute([$batchId, $batchDate, $memberId, $payerId, $plannedGross, $reason]);
                    }
                    record_admin_audit(
                        $pdo,
                        $auditAdminId,
                        'friday_withdrawal.ineligible',
                        $memberId,
                        'friday_withdrawal_items',
                        $batchDate . ':' . $memberId,
                        $memberCode,
                        ['planned_gross' => $plannedGross, 'payer_user_id' => $payerId, 'user_status' => $candidate['status'] ?? 'unknown'],
                        ['status' => 'Ineligible', 'fee' => 0.0],
                        $reason,
                        $auditActorType
                    );
                    $pdo->commit();
                    $summary['insufficientCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $payerId,
                        'gross' => $plannedGross,
                        'fee' => 0.0,
                        'net' => 0.0,
                        'cash' => 0.0,
                        'reserved' => 0.0,
                        'status' => 'Ineligible',
                        'reason' => $reason,
                    ];
                    continue;
                }

                $payer = resolve_primary_account($pdo, $candidate, true);
                $lockedPayerId = (int) $payer['id'];
                if ($lockedPayerId !== $payerId) {
                    throw new RuntimeException('PRIMARY_ACCOUNT_CHANGED');
                }

                $wStmt = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ? FOR UPDATE');
                $wStmt->execute([$lockedPayerId]);
                $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
                if (!$wRow) {
                    throw new RuntimeException('WALLET_ROW_MISSING');
                }
                $actualAvailable = round((float) $wRow['available_balance'], 2);

                if ($plannedGross <= $fee) {
                    $reason = $plannedGross <= 0.0
                        ? 'Primary Account available balance is ₦0.00.'
                        : 'Allocated amount (₦' . number_format($plannedGross, 2) . ') does not exceed ₦1,500 processing fee.';
                    if ($existingItem) {
                        $pdo->prepare(
                            "UPDATE friday_withdrawal_items
                             SET payer_user_id = ?, gross_amount = ?, fee_amount = 0.00, net_amount = 0.00,
                                 cash_amount = 0.00, reserved_amount = 0.00, status = 'Insufficient Balance',
                                 failure_reason = ?, updated_at = NOW()
                             WHERE id = ?"
                        )->execute([$lockedPayerId, $plannedGross, $reason, (int) $existingItem['id']]);
                    } else {
                        $pdo->prepare(
                            "INSERT INTO friday_withdrawal_items
                                (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, status, failure_reason)
                             VALUES (?, ?, ?, ?, ?, 0.00, 0.00, 0.00, 0.00, 'Insufficient Balance', ?)"
                        )->execute([$batchId, $batchDate, $memberId, $lockedPayerId, $plannedGross, $reason]);
                    }
                    record_admin_audit(
                        $pdo,
                        $auditAdminId,
                        'friday_withdrawal.insufficient',
                        $memberId,
                        'friday_withdrawal_items',
                        $batchDate . ':' . $memberId,
                        $memberCode,
                        ['available_balance' => $actualAvailable, 'planned_gross' => $plannedGross, 'payer_user_id' => $lockedPayerId],
                        ['status' => 'Insufficient Balance', 'fee' => 0.0],
                        $reason,
                        $auditActorType
                    );
                    $pdo->commit();
                    $summary['insufficientCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $lockedPayerId,
                        'gross' => $plannedGross,
                        'fee' => 0.0,
                        'net' => 0.0,
                        'cash' => 0.0,
                        'reserved' => 0.0,
                        'status' => 'Insufficient Balance',
                        'reason' => $reason,
                    ];
                    continue;
                }

                // Recheck actual wallet balance before deduction so concurrent or external debits can never overspend
                if ($actualAvailable + 0.00001 < $plannedGross) {
                    $reason = 'Primary Account available balance (₦' . number_format($actualAvailable, 2) . ') is below planned allocation (₦' . number_format($plannedGross, 2) . ').';
                    if ($existingItem) {
                        $pdo->prepare(
                            "UPDATE friday_withdrawal_items
                             SET payer_user_id = ?, gross_amount = ?, fee_amount = 0.00, net_amount = 0.00,
                                 cash_amount = 0.00, reserved_amount = 0.00, status = 'Insufficient Balance',
                                 failure_reason = ?, updated_at = NOW()
                             WHERE id = ?"
                        )->execute([$lockedPayerId, $plannedGross, $reason, (int) $existingItem['id']]);
                    } else {
                        $pdo->prepare(
                            "INSERT INTO friday_withdrawal_items
                                (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, status, failure_reason)
                             VALUES (?, ?, ?, ?, ?, 0.00, 0.00, 0.00, 0.00, 'Insufficient Balance', ?)"
                        )->execute([$batchId, $batchDate, $memberId, $lockedPayerId, $plannedGross, $reason]);
                    }
                    record_admin_audit(
                        $pdo,
                        $auditAdminId,
                        'friday_withdrawal.insufficient',
                        $memberId,
                        'friday_withdrawal_items',
                        $batchDate . ':' . $memberId,
                        $memberCode,
                        ['available_balance' => $actualAvailable, 'planned_gross' => $plannedGross, 'payer_user_id' => $lockedPayerId],
                        ['status' => 'Insufficient Balance', 'fee' => 0.0],
                        $reason,
                        $auditActorType
                    );
                    $pdo->commit();
                    $summary['insufficientCount']++;
                    $summary['items'][] = [
                        'userId' => $memberId,
                        'memberCode' => $memberCode,
                        'name' => $memberName,
                        'payerUserId' => $lockedPayerId,
                        'gross' => $plannedGross,
                        'fee' => 0.0,
                        'net' => 0.0,
                        'cash' => 0.0,
                        'reserved' => 0.0,
                        'status' => 'Insufficient Balance',
                        'reason' => $reason,
                    ];
                    continue;
                }

                $gross = $plannedGross;
                $net = round($gross - $fee, 2);
                $policy = withdrawal_policy($candidate);
                $cashPct = (float) ($policy['cashPercent'] ?? 60);
                $cashTarget = round($net * ($cashPct / 100), 2);
                $split = withdrawal_split($cashTarget, $candidate);
                $cash = (float) $split['cash'];
                $reserved = !empty($split['eagleLandsSplit']) ? round($net - $cash, 2) : 0.0;
                $totalDebit = round($fee + $cash + $reserved, 2);

                $beforeWallet = [
                    'available_balance' => $actualAvailable,
                    'eagle_lands_balance' => round((float) $wRow['eagle_lands_balance'], 2),
                ];

                $pdo->prepare(
                    'UPDATE wallets
                     SET available_balance = available_balance - ?,
                         eagle_lands_balance = eagle_lands_balance + ?
                     WHERE user_id = ?'
                )->execute([$totalDebit, $reserved, $lockedPayerId]);

                $bankName = trim((string) ($candidate['bank_name'] ?? '')) ?: 'Pending Bank Details';
                $accNumber = trim((string) ($candidate['account_number'] ?? '')) ?: '0000000000';
                $accName = trim((string) ($candidate['account_name'] ?? '')) ?: $memberName;
                $reqKey = 'FRI-' . $batchDate . '-' . $memberId;

                if ($hasWdPayer && $hasWdKey) {
                    $pdo->prepare(
                        "INSERT INTO withdrawals
                            (user_id, payer_user_id, amount, reserved_amount, bank_name, account_number, account_name, status, source_type, batch_date, gross_amount, fee_amount, net_amount, request_key, requested_on)
                         VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', 'friday_auto', ?, ?, ?, ?, ?, ?)"
                    )->execute([$memberId, $lockedPayerId, $cash, $reserved, $bankName, $accNumber, $accName, $batchDate, $gross, $fee, $net, $reqKey, $batchDate]);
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
                    $txIns->execute([$lockedPayerId, $lockedPayerId, $memberId, $withdrawalId, $cashRef, 'Withdrawal', $cashDesc, -$cash, 'Pending', $batchDate]);
                    $txIns->execute([$lockedPayerId, $lockedPayerId, $memberId, $withdrawalId, $feeRef, 'Withdrawal Fee', $feeDesc, -$fee, 'Approved', $batchDate]);
                    if ($reserved > 0) {
                        $eagleRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                        $resDesc = 'Automated Friday reserve for Eagle land and Homes LTD (40% of net) [' . $batchDate . ']';
                        $txIns->execute([$lockedPayerId, $lockedPayerId, $memberId, $withdrawalId, $eagleRef, 'Eagle land and Homes LTD', $resDesc, -$reserved, 'Approved', $batchDate]);
                    }
                } else {
                    $txIns = $pdo->prepare(
                        'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $txIns->execute([$lockedPayerId, $cashRef, 'Withdrawal', $cashDesc, -$cash, 'Pending', $batchDate]);
                    $txIns->execute([$lockedPayerId, $feeRef, 'Withdrawal Fee', $feeDesc, -$fee, 'Approved', $batchDate]);
                    if ($reserved > 0) {
                        $eagleRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                        $resDesc = 'Automated Friday reserve for Eagle land and Homes LTD (40% of net) [' . $batchDate . ']';
                        $txIns->execute([$lockedPayerId, $eagleRef, 'Eagle land and Homes LTD', $resDesc, -$reserved, 'Approved', $batchDate]);
                    }
                }

                if ($existingItem) {
                    $pdo->prepare(
                        "UPDATE friday_withdrawal_items
                         SET payer_user_id = ?, gross_amount = ?, fee_amount = ?, net_amount = ?,
                             cash_amount = ?, reserved_amount = ?, withdrawal_id = ?,
                             status = 'Completed', failure_reason = NULL, updated_at = NOW()
                         WHERE id = ?"
                    )->execute([$lockedPayerId, $gross, $fee, $net, $cash, $reserved, $withdrawalId, (int) $existingItem['id']]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO friday_withdrawal_items
                            (batch_id, batch_date, user_id, payer_user_id, gross_amount, fee_amount, net_amount, cash_amount, reserved_amount, withdrawal_id, status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Completed')"
                    )->execute([$batchId, $batchDate, $memberId, $lockedPayerId, $gross, $fee, $net, $cash, $reserved, $withdrawalId]);
                }

                record_admin_audit(
                    $pdo,
                    $auditAdminId,
                    'friday_withdrawal.created',
                    $memberId,
                    'withdrawals',
                    (string) $withdrawalId,
                    $memberCode,
                    $beforeWallet,
                    [
                        'batch_date' => $batchDate,
                        'withdrawal_id' => $withdrawalId,
                        'payer_user_id' => $lockedPayerId,
                        'gross_amount' => $gross,
                        'fee_amount' => $fee,
                        'net_amount' => $net,
                        'cash_amount' => $cash,
                        'reserved_amount' => $reserved,
                    ],
                    'Automated Friday withdrawal qualification for batch ' . $batchDate,
                    $auditActorType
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
                    'payerUserId' => $lockedPayerId,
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
                    )->execute([$batchId, $batchDate, $memberId, $payerId, $plannedGross, $errMsg]);
                    record_admin_audit(
                        $pdo,
                        $auditAdminId,
                        'friday_withdrawal.failed',
                        $memberId,
                        'friday_withdrawal_items',
                        $batchDate . ':' . $memberId,
                        $memberCode,
                        null,
                        ['status' => 'Failed', 'planned_gross' => $plannedGross],
                        $errMsg,
                        $auditActorType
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
                    'payerUserId' => $payerId,
                    'status' => 'Failed',
                    'reason' => $errMsg,
                ];
            }
        }
    }

    if (!$dryRun && $batchId > 0) {
        $aggStmt = $pdo->prepare(
            "SELECT
                COUNT(*) AS total_items,
                COALESCE(SUM(CASE WHEN status IN ('Completed','Pending','Processing','Rejected') THEN 1 ELSE 0 END), 0) AS processed_items,
                COALESCE(SUM(CASE WHEN status IN ('Insufficient Balance', 'Ineligible') THEN 1 ELSE 0 END), 0) AS skipped_items,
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
