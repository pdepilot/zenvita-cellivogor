<?php
/**
 * CellVigor 2026 Compensation Plan Engines:
 * - Safe decimal PV/bonus arithmetic
 * - Monthly lesser-leg Wealth & Excellence Awards
 * - Achievers Celebration Bonus (10% Direct Upline, 5% 2nd Gen)
 * - Unilevel Repurchase Engine (20% Binary / 80% Unilevel PV allocation)
 * - Admin compensation audit logging
 */

function pv_exchange_rate(): float
{
    $rate = (float) setting('pv_exchange_rate', '600');
    return $rate > 0 ? $rate : 600.0;
}

/**
 * Exact decimal PV bonus calculation: (pv * pvRate * percent) / 100.
 */
function decimal_calc_pv_bonus($pv, float $pvRate, float $percent): float
{
    $pvNum = (float) $pv;
    if ($pvNum <= 0 || $pvRate <= 0 || $percent <= 0) {
        return 0.0;
    }
    if (function_exists('bcmul') && function_exists('bcdiv')) {
        $base = bcmul(number_format($pvNum, 4, '.', ''), number_format($pvRate, 4, '.', ''), 8);
        $raw = bcmul($base, number_format($percent, 4, '.', ''), 8);
        $div = bcdiv($raw, '100', 4);
        return round((float) $div, 2);
    }
    return round(($pvNum * $pvRate * $percent) / 100, 2);
}

function has_package_comp_columns(PDO $pdo): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM packages')->fetchAll(PDO::FETCH_COLUMN);
        $cache[$key] = in_array('indirect_max_generation', $cols, true) && in_array('matching_percent', $cols, true);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function schema_has_columns(PDO $pdo, string $table, array $requiredCols): bool
{
    $safeTable = str_replace('`', '', $table);
    $exists = (bool) $pdo->query("SHOW TABLES LIKE '" . str_replace("'", "''", $safeTable) . "'")->fetchColumn();
    if (!$exists) {
        return false;
    }
    $cols = $pdo->query("SHOW COLUMNS FROM `{$safeTable}`")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($requiredCols as $col) {
        if (!in_array($col, $cols, true)) {
            return false;
        }
    }
    return true;
}

function schema_has_unique_columns(PDO $pdo, string $table, array $expectedCols): bool
{
    $safeTable = str_replace('`', '', $table);
    $rows = $pdo->query("SHOW INDEX FROM `{$safeTable}` WHERE Non_unique = 0")->fetchAll(PDO::FETCH_ASSOC);
    $byKey = [];
    foreach ($rows as $row) {
        $kName = (string) ($row['Key_name'] ?? '');
        if ($kName === '' || $kName === 'PRIMARY') {
            continue;
        }
        $seq = (int) ($row['Seq_in_index'] ?? 0);
        $byKey[$kName][$seq] = (string) ($row['Column_name'] ?? '');
    }
    foreach ($byKey as $colsBySeq) {
        ksort($colsBySeq);
        if (array_values($colsBySeq) === $expectedCols) {
            return true;
        }
    }
    return false;
}

function has_monthly_pv_ledger_schema(PDO $pdo, bool $refresh = false): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (!$refresh && array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $ok = schema_has_columns($pdo, 'monthly_pv_ledger', ['id', 'user_id', 'period_ym', 'left_pv', 'right_pv'])
            && schema_has_unique_columns($pdo, 'monthly_pv_ledger', ['user_id', 'period_ym']);
        $cache[$key] = $ok;
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function has_monthly_awards_schema(PDO $pdo, bool $refresh = false): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (!$refresh && array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $ok = has_monthly_pv_ledger_schema($pdo, $refresh)
            && schema_has_columns($pdo, 'pv_awards', [
                'id', 'title', 'left_pv_required', 'right_pv_required', 'lesser_leg_pv_required',
                'cash_amount', 'reward_type', 'reward_value', 'material_prize', 'sort_order', 'status',
            ])
            && schema_has_columns($pdo, 'pv_award_grants', [
                'id', 'award_id', 'user_id', 'period_ym', 'qualifying_pv', 'reward_type', 'reward_value',
                'cash_amount', 'material_prize', 'approval_status', 'granted_at',
                'approved_by', 'approved_at', 'delivered_at', 'paid_at', 'notes',
            ])
            && schema_has_unique_columns($pdo, 'pv_award_grants', ['award_id', 'user_id', 'period_ym'])
            && schema_has_columns($pdo, 'celebration_bonuses', [
                'id', 'award_grant_id', 'award_id', 'qualifier_user_id', 'recipient_user_id',
                'generation', 'percent', 'amount', 'status', 'reference', 'created_at',
            ])
            && schema_has_unique_columns($pdo, 'celebration_bonuses', ['award_grant_id', 'generation'])
            && schema_has_unique_columns($pdo, 'celebration_bonuses', ['reference']);
        $cache[$key] = $ok;
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function current_award_period(?DateTimeInterface $at = null): string
{
    $dt = $at ?: new DateTimeImmutable('now', app_timezone());
    return $dt->format('Y-m');
}

function record_monthly_leg_pv(PDO $pdo, int $userId, string $leg, int $pv, ?string $periodYm = null): void
{
    if ($userId < 1 || $pv <= 0 || !has_monthly_pv_ledger_schema($pdo)) {
        return;
    }
    $period = $periodYm ?: current_award_period();
    $leftAdd = $leg === 'left' ? $pv : 0;
    $rightAdd = $leg === 'right' ? $pv : 0;
    $pdo->prepare(
        'INSERT INTO monthly_pv_ledger (user_id, period_ym, left_pv, right_pv)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           left_pv = left_pv + VALUES(left_pv),
           right_pv = right_pv + VALUES(right_pv)'
    )->execute([$userId, $period, $leftAdd, $rightAdd]);
}

function get_monthly_leg_pv(PDO $pdo, int $userId, ?string $periodYm = null): array
{
    $period = $periodYm ?: current_award_period();
    if ($userId < 1 || !has_monthly_pv_ledger_schema($pdo)) {
        return ['period' => $period, 'left' => 0, 'right' => 0, 'lesser' => 0];
    }
    $stmt = $pdo->prepare(
        'SELECT left_pv, right_pv FROM monthly_pv_ledger WHERE user_id = ? AND period_ym = ? LIMIT 1'
    );
    $stmt->execute([$userId, $period]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $left = (int) ($row['left_pv'] ?? 0);
    $right = (int) ($row['right_pv'] ?? 0);
    return [
        'period' => $period,
        'left' => $left,
        'right' => $right,
        'lesser' => min($left, $right),
    ];
}

/**
 * Evaluate monthly lesser-leg Wealth & Excellence Awards for a member.
 * Uses ONLY the calendar month's lesser-leg PV (never lifetime PV).
 * Physical rewards are NEVER auto-paid as cash.
 * Triggers Achievers Celebration Bonuses (10% Direct Upline, 5% 2nd Gen).
 */
function evaluate_monthly_wealth_awards(PDO $pdo, int $userId, ?string $periodYm = null): array
{
    if ($userId < 1 || !has_monthly_awards_schema($pdo)) {
        return [];
    }
    $period = $periodYm ?: current_award_period();
    $userStmt = $pdo->prepare("SELECT id, status FROM users WHERE id = ? AND role = 'member' LIMIT 1");
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || ($user['status'] ?? '') !== 'active') {
        return [];
    }

    $monthly = get_monthly_leg_pv($pdo, $userId, $period);
    $lesserPv = (int) $monthly['lesser'];
    if ($lesserPv <= 0) {
        return [];
    }

    $awards = $pdo->query(
        "SELECT id, title, left_pv_required, right_pv_required, lesser_leg_pv_required,
                cash_amount, reward_type, reward_value, material_prize
         FROM pv_awards
         WHERE status = 'active'
         ORDER BY sort_order ASC, lesser_leg_pv_required ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($awards === []) {
        return [];
    }

    $grantedStmt = $pdo->prepare('SELECT award_id FROM pv_award_grants WHERE user_id = ? AND period_ym = ?');
    $grantedStmt->execute([$userId, $period]);
    $already = [];
    foreach ($grantedStmt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        $already[(int) $aid] = true;
    }

    $insGrant = $pdo->prepare(
        'INSERT INTO pv_award_grants
            (award_id, user_id, period_ym, qualifying_pv, reward_type, reward_value, cash_amount, material_prize, approval_status, granted_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'pending\', NOW())'
    );

    $newly = [];
    foreach ($awards as $award) {
        $awardId = (int) $award['id'];
        if (isset($already[$awardId])) {
            continue;
        }
        $reqPv = (int) ($award['lesser_leg_pv_required'] ?: min((int) $award['left_pv_required'], (int) $award['right_pv_required']));
        if ($reqPv <= 0 || $lesserPv < $reqPv) {
            continue;
        }

        $rewardType = ($award['reward_type'] ?? 'cash') === 'physical' ? 'physical' : 'cash';
        $rewardValue = round((float) ($award['reward_value'] > 0 ? $award['reward_value'] : $award['cash_amount']), 2);
        $cashAmt = $rewardType === 'cash' ? $rewardValue : 0.00;
        $material = trim((string) ($award['material_prize'] ?? ''));
        $title = trim((string) ($award['title'] ?? 'Wealth Award'));

        try {
            $insGrant->execute([
                $awardId,
                $userId,
                $period,
                $lesserPv,
                $rewardType,
                $rewardValue,
                $cashAmt,
                $material,
            ]);
            $grantId = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            if (mysql_duplicate_key_name($e) !== '') {
                continue;
            }
            throw $e;
        }

        // Pay Achievers Celebration Bonus (10% Direct Upline, 5% 2nd Gen Upline)
        $celebration = process_celebration_bonuses($pdo, $grantId, $awardId, $userId, $rewardValue, $title);

        $newly[] = [
            'grant_id' => $grantId,
            'award_id' => $awardId,
            'title' => $title,
            'period_ym' => $period,
            'qualifying_pv' => $lesserPv,
            'reward_type' => $rewardType,
            'reward_value' => $rewardValue,
            'cash_amount' => $cashAmt,
            'material_prize' => $material,
            'approval_status' => 'pending',
            'celebration_bonuses' => $celebration,
        ];
    }

    return $newly;
}

/**
 * Credit Achievers Celebration Bonus when a member qualifies for a Wealth & Excellence Award:
 * - Generation 1 (Direct Upline / Sponsor): 10% of award value
 * - Generation 2 (2nd Generation Upline): 5% of award value
 * Idempotent via UNIQUE(award_grant_id, generation).
 */
function process_celebration_bonuses(
    PDO $pdo,
    int $grantId,
    int $awardId,
    int $qualifierUserId,
    float $awardValue,
    string $awardTitle
): array {
    if ($grantId < 1 || $awardValue <= 0) {
        return [];
    }
    $hasTable = (bool) $pdo->query("SHOW TABLES LIKE 'celebration_bonuses'")->fetchColumn();
    if (!$hasTable) {
        return [];
    }

    $directPct = (float) setting('celebration_direct_percent', '10');
    $secondPct = (float) setting('celebration_second_gen_percent', '5');
    $tiers = [1 => $directPct, 2 => $secondPct];

    $qStmt = $pdo->prepare('SELECT sponsor_id, first_name, last_name, member_code, username FROM users WHERE id = ? LIMIT 1');
    $qStmt->execute([$qualifierUserId]);
    $qualifier = $qStmt->fetch(PDO::FETCH_ASSOC);
    if (!$qualifier) {
        return [];
    }
    $qualifierLabel = trim(((string) $qualifier['first_name']) . ' ' . ((string) $qualifier['last_name'])) ?: (string) $qualifier['username'];

    $uplineStmt = $pdo->prepare('SELECT id, sponsor_id, status FROM users WHERE id = ? LIMIT 1');
    $walletLock = $pdo->prepare('SELECT user_id FROM wallets WHERE user_id = ? FOR UPDATE');
    $walletUpd = $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?');
    $insCeleb = $pdo->prepare(
        'INSERT INTO celebration_bonuses (award_grant_id, award_id, qualifier_user_id, recipient_user_id, generation, percent, amount, status, reference)
         VALUES (?, ?, ?, ?, ?, ?, ?, \'Approved\', ?)'
    );
    $insComm = $pdo->prepare(
        'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
         VALUES (?, ?, \'Celebration Bonus\', ?, 0, ?, \'Approved\', CURDATE())'
    );
    $hasAudit = function_exists('has_audit_trail_columns') && has_audit_trail_columns($pdo);
    $insTx = $hasAudit
        ? $pdo->prepare(
            'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, reference, tx_type, description, amount, status, tx_date)
             VALUES (?, NULL, ?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
        )
        : $pdo->prepare(
            'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
             VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
        );

    $current = (int) ($qualifier['sponsor_id'] ?? 0);
    $paid = [];
    foreach ($tiers as $gen => $pct) {
        if ($current < 1) {
            break;
        }
        $uplineStmt->execute([$current]);
        $recipient = $uplineStmt->fetch(PDO::FETCH_ASSOC);
        if (!$recipient) {
            break;
        }
        $recipientId = (int) $recipient['id'];
        $nextSponsor = (int) ($recipient['sponsor_id'] ?? 0);
        $amount = round(($awardValue * $pct) / 100, 2);

        if (($recipient['status'] ?? '') !== 'suspended' && $amount > 0) {
            $ref = sprintf('ZGV-CEL-%d-%d-%d', $grantId, $gen, $recipientId);
            try {
                $insCeleb->execute([$grantId, $awardId, $qualifierUserId, $recipientId, $gen, $pct, $amount, $ref]);
            } catch (PDOException $e) {
                if (mysql_duplicate_key_name($e) !== '') {
                    $current = $nextSponsor;
                    continue;
                }
                throw $e;
            }

            $walletLock->execute([$recipientId]);
            if ($walletLock->fetch(PDO::FETCH_ASSOC) === false) {
                throw new RuntimeException('CELEBRATION_WALLET_MISSING');
            }
            $insComm->execute([$recipientId, $qualifierLabel, $awardTitle, $amount]);
            $desc = "Achievers celebration bonus ({$awardTitle} · Gen {$gen})";
            if ($hasAudit) {
                $insTx->execute([$recipientId, $recipientId, $ref, $desc, $amount]);
            } else {
                $insTx->execute([$recipientId, $ref, $desc, $amount]);
            }
            $walletUpd->execute([$amount, $recipientId]);

            $paid[] = [
                'generation' => $gen,
                'recipient_user_id' => $recipientId,
                'percent' => $pct,
                'amount' => $amount,
                'reference' => $ref,
            ];
        }
        $current = $nextSponsor;
    }

    return $paid;
}

/**
 * Process a member unilevel repurchase / reorder / autoship / reactivation:
 * - Allocates 20% of PV to Binary system and 80% to Unilevel calculations.
 * - Credits Personal Repurchase Bonus (PRB) if configured on member's package.
 * - Credits Team Unilevel Bonus for confirmed package generation configurations; flags unconfirmed configs.
 * - If $deductFromWallet is true, deducts $amount from the email group's Primary Account wallet.
 */
function process_unilevel_repurchase(
    PDO $pdo,
    array $beneficiaryUser,
    int $totalPv,
    float $amount = 0.0,
    string $purchaseType = 'repurchase',
    ?string $requestKey = null,
    bool $deductFromWallet = false
): array {
    if ($totalPv <= 0) {
        throw new RuntimeException('UNILEVEL_PV_REQUIRED');
    }
    $requestKey = $requestKey !== null && trim($requestKey) !== '' ? substr(trim($requestKey), 0, 80) : null;
    $hasTable = (bool) $pdo->query("SHOW TABLES LIKE 'unilevel_purchases'")->fetchColumn();
    if (!$hasTable) {
        throw new RuntimeException('UNILEVEL_SCHEMA_MISSING');
    }

    $binaryPct = (float) setting('unilevel_binary_pv_percent', '20');
    $unilevelPct = (float) setting('unilevel_pool_pv_percent', '80');
    $binaryPv = (int) round(($totalPv * $binaryPct) / 100);
    $unilevelPv = max(0, $totalPv - $binaryPv);
    $pvRate = pv_exchange_rate();
    $hasAudit = function_exists('has_audit_trail_columns') && has_audit_trail_columns($pdo);

    $pdo->beginTransaction();
    try {
        $bStmt = $pdo->prepare(
            "SELECT u.id, u.member_code, u.username, u.email, u.role, u.status, u.package_id, u.sponsor_id, u.parent_id, u.binary_side, u.first_name, u.last_name,
                    p.name AS package_name, p.unilevel_rate, p.unilevel_personal_rate, p.unilevel_generations, p.unilevel_config_status
             FROM users u
             LEFT JOIN packages p ON p.id = u.package_id
             WHERE u.id = ? LIMIT 1 FOR UPDATE"
        );
        $bStmt->execute([(int) $beneficiaryUser['id']]);
        $beneficiary = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$beneficiary || ($beneficiary['role'] ?? '') !== 'member') {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }
        $beneficiaryId = (int) $beneficiary['id'];

        if ($requestKey !== null) {
            $dupStmt = $pdo->prepare('SELECT * FROM unilevel_purchases WHERE request_key = ? LIMIT 1');
            $dupStmt->execute([$requestKey]);
            $dup = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if ($dup) {
                $pdo->commit();
                return [
                    'ok' => true,
                    'idempotent' => true,
                    'purchaseId' => (int) $dup['id'],
                    'binaryPv' => (int) $dup['binary_pv'],
                    'unilevelPv' => (int) $dup['unilevel_pv'],
                ];
            }
        }

        $payer = resolve_primary_account($pdo, $beneficiary, true);
        $payerId = (int) $payer['id'];

        if ($deductFromWallet && $amount > 0) {
            $wStmt = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ? FOR UPDATE');
            $wStmt->execute([$payerId]);
            $avail = (float) ($wStmt->fetchColumn() ?: 0);
            if ($avail < $amount) {
                throw new RuntimeException('INSUFFICIENT_PRIMARY_BALANCE');
            }
            $pdo->prepare('UPDATE wallets SET available_balance = available_balance - ? WHERE user_id = ?')
                ->execute([$amount, $payerId]);
            $payRef = 'TX-UNI-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            if ($hasAudit) {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, \'Repurchase\', ?, ?, \'Approved\', CURDATE())'
                )->execute([$payerId, $payerId, $beneficiaryId, $payRef, "Unilevel {$purchaseType} ({$totalPv} PV)", -$amount]);
            } else {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, \'Repurchase\', ?, ?, \'Approved\', CURDATE())'
                )->execute([$payerId, $payRef, "Unilevel {$purchaseType} ({$totalPv} PV)", -$amount]);
            }
        }

        $pdo->prepare(
            'INSERT INTO unilevel_purchases (user_id, payer_user_id, total_pv, binary_pv, unilevel_pv, amount, purchase_type, request_key, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'Approved\')'
        )->execute([$beneficiaryId, $payerId, $totalPv, $binaryPv, $unilevelPv, $amount, $purchaseType, $requestKey]);
        $purchaseId = (int) $pdo->lastInsertId();

        // 20% Binary PV allocation
        if ($binaryPv > 0 && !empty($beneficiary['parent_id']) && !empty($beneficiary['binary_side'])) {
            add_leg_pv($pdo, (int) $beneficiary['parent_id'], (string) $beneficiary['binary_side'], $binaryPv);
            process_upline_pairing($pdo, (int) $beneficiary['parent_id']);
        }

        // Personal Repurchase Bonus (PRB)
        $personalBonus = 0.0;
        $personalRate = (float) ($beneficiary['unilevel_personal_rate'] ?? 0);
        if ($personalRate > 0 && $unilevelPv > 0 && ($beneficiary['status'] ?? '') !== 'suspended') {
            $personalBonus = decimal_calc_pv_bonus($unilevelPv, $pvRate, $personalRate);
            if ($personalBonus > 0) {
                $wLock = $pdo->prepare('SELECT user_id FROM wallets WHERE user_id = ? FOR UPDATE');
                $wLock->execute([$beneficiaryId]);
                if ($wLock->fetch(PDO::FETCH_ASSOC)) {
                    $pdo->prepare(
                        'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
                         VALUES (?, ?, \'Personal Repurchase\', ?, ?, ?, \'Approved\', CURDATE())'
                    )->execute([$beneficiaryId, 'Self repurchase', (string) ($beneficiary['package_name'] ?? ''), $unilevelPv, $personalBonus]);
                    $prbRef = sprintf('ZGV-PRB-%d-%d', $purchaseId, $beneficiaryId);
                    $pdo->prepare(
                        'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                         VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
                    )->execute([$beneficiaryId, $prbRef, 'Personal repurchase bonus', $personalBonus]);
                    $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?')
                        ->execute([$personalBonus, $beneficiaryId]);
                }
            }
        }

        // Team Unilevel Bonus (walk sponsor upline up to 10 generations)
        $teamPayouts = [];
        $unconfirmedFlagged = [];
        $uplineStmt = $pdo->prepare(
            "SELECT u.id, u.sponsor_id, u.status, p.name AS package_name, p.unilevel_rate, p.unilevel_generations, p.unilevel_config_status
             FROM users u
             LEFT JOIN packages p ON p.id = u.package_id
             WHERE u.id = ? LIMIT 1"
        );
        $walletLock = $pdo->prepare('SELECT user_id FROM wallets WHERE user_id = ? FOR UPDATE');
        $walletUpd = $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?');
        $buyerLabel = trim(((string) $beneficiary['first_name']) . ' ' . ((string) $beneficiary['last_name'])) ?: (string) $beneficiary['username'];

        $current = (int) ($beneficiary['sponsor_id'] ?? 0);
        for ($gen = 1; $gen <= 10 && $current > 0; $gen++) {
            $uplineStmt->execute([$current]);
            $anc = $uplineStmt->fetch(PDO::FETCH_ASSOC);
            if (!$anc) {
                break;
            }
            $ancId = (int) $anc['id'];
            $next = (int) ($anc['sponsor_id'] ?? 0);
            $cfgStatus = (string) ($anc['unilevel_config_status'] ?? 'confirmed');
            $maxGens = (int) ($anc['unilevel_generations'] ?? 0);
            $rate = (float) ($anc['unilevel_rate'] ?? 0);

            if ($cfgStatus !== 'confirmed') {
                $unconfirmedFlagged[] = ['user_id' => $ancId, 'package' => $anc['package_name'], 'generation' => $gen];
                $current = $next;
                continue;
            }

            if (($anc['status'] ?? '') !== 'suspended' && $gen <= $maxGens && $rate > 0 && $unilevelPv > 0) {
                $bonus = decimal_calc_pv_bonus($unilevelPv, $pvRate, $rate);
                if ($bonus > 0) {
                    $walletLock->execute([$ancId]);
                    if ($walletLock->fetch(PDO::FETCH_ASSOC)) {
                        $pdo->prepare(
                            'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
                             VALUES (?, ?, \'Unilevel\', ?, ?, ?, \'Approved\', CURDATE())'
                        )->execute([$ancId, $buyerLabel, (string) ($anc['package_name'] ?? ''), $unilevelPv, $bonus]);
                        $uRef = sprintf('ZGV-UNI-%d-%d-%d', $purchaseId, $gen, $ancId);
                        $pdo->prepare(
                            'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                             VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
                        )->execute([$ancId, $uRef, "Team unilevel bonus (Gen {$gen})", $bonus]);
                        $walletUpd->execute([$bonus, $ancId]);
                        $teamPayouts[] = ['user_id' => $ancId, 'generation' => $gen, 'amount' => $bonus];
                    }
                }
            }
            $current = $next;
        }

        $pdo->commit();
        return [
            'ok' => true,
            'idempotent' => false,
            'purchaseId' => $purchaseId,
            'payerUserId' => $payerId,
            'beneficiaryUserId' => $beneficiaryId,
            'totalPv' => $totalPv,
            'binaryPv' => $binaryPv,
            'unilevelPv' => $unilevelPv,
            'personalBonus' => $personalBonus,
            'teamPayouts' => $teamPayouts,
            'unconfirmedFlagged' => $unconfirmedFlagged,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function sanitize_audit_payload($value)
{
    if (!is_array($value)) {
        return $value;
    }
    $out = [];
    foreach ($value as $k => $v) {
        $lk = strtolower((string) $k);
        if (str_contains($lk, 'password') || str_contains($lk, 'secret') || str_contains($lk, 'token') || str_contains($lk, 'csrf')) {
            continue;
        }
        $out[$k] = sanitize_audit_payload($v);
    }
    return $out;
}

/**
 * Strict transactional audit logger for all admin member/PV/financial adjustments.
 * Throws on any failure so the enclosing database transaction rolls back.
 */
function record_admin_audit(
    PDO $pdo,
    ?int $adminUserId,
    string $actionType,
    ?int $targetUserId,
    string $entityType,
    string $entityId,
    string $targetKey,
    $before,
    $after,
    string $reason,
    string $actorType = 'admin'
): int {
    $reasonClean = trim($reason);
    if ($reasonClean === '') {
        throw new RuntimeException('AUDIT_REASON_REQUIRED');
    }
    $actorTypeClean = strtolower(trim($actorType));
    if (!in_array($actorTypeClean, ['admin', 'system', 'cron'], true)) {
        throw new InvalidArgumentException('INVALID_AUDIT_ACTOR_TYPE');
    }
    if ($adminUserId === null || $adminUserId <= 0) {
        $adminUserId = null;
        if ($actorTypeClean === 'admin') {
            $actorTypeClean = 'system';
        }
    }

    $beforeJson = $before !== null ? json_encode(sanitize_audit_payload($before), JSON_UNESCAPED_UNICODE) : null;
    $afterJson = $after !== null ? json_encode(sanitize_audit_payload($after), JSON_UNESCAPED_UNICODE) : null;

    $cols = $pdo->query('SHOW COLUMNS FROM compensation_audit_log')->fetchAll(PDO::FETCH_COLUMN);
    $requiredCols = ['target_user_id', 'entity_type', 'entity_id', 'reason'];
    foreach ($requiredCols as $reqCol) {
        if (!in_array($reqCol, $cols, true)) {
            throw new RuntimeException('AUDIT_SCHEMA_MISSING');
        }
    }

    $hasActorType = in_array('actor_type', $cols, true);
    if ($adminUserId === null) {
        $adminColMeta = $pdo->query("SHOW COLUMNS FROM compensation_audit_log LIKE 'admin_user_id'")->fetch(PDO::FETCH_ASSOC);
        if (!$adminColMeta || strtoupper((string) ($adminColMeta['Null'] ?? 'NO')) !== 'YES' || !$hasActorType) {
            throw new RuntimeException('AUDIT_SYSTEM_ACTOR_SCHEMA_MISSING');
        }
    }

    if ($hasActorType) {
        $stmt = $pdo->prepare(
            'INSERT INTO compensation_audit_log
                (admin_user_id, actor_type, target_user_id, action_type, entity_type, entity_id, target_key, before_json, after_json, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $adminUserId,
            $actorTypeClean,
            $targetUserId,
            $actionType,
            $entityType,
            $entityId,
            $targetKey,
            $beforeJson,
            $afterJson,
            mb_substr($reasonClean, 0, 255),
        ]);
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO compensation_audit_log
                (admin_user_id, target_user_id, action_type, entity_type, entity_id, target_key, before_json, after_json, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $adminUserId,
            $targetUserId,
            $actionType,
            $entityType,
            $entityId,
            $targetKey,
            $beforeJson,
            $afterJson,
            mb_substr($reasonClean, 0, 255),
        ]);
    }
    return (int) $pdo->lastInsertId();
}

function log_compensation_audit(PDO $pdo, int $adminUserId, string $actionType, string $targetKey, $before, $after): void
{
    try {
        $hasTable = (bool) $pdo->query("SHOW TABLES LIKE 'compensation_audit_log'")->fetchColumn();
        if (!$hasTable) {
            return;
        }
        $pdo->prepare(
            'INSERT INTO compensation_audit_log (admin_user_id, action_type, target_key, before_json, after_json)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $adminUserId,
            $actionType,
            $targetKey,
            $before !== null ? json_encode($before) : null,
            $after !== null ? json_encode($after) : null,
        ]);
    } catch (Throwable $e) {
        // Non-fatal if audit table not yet migrated
    }
}
