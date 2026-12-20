<?php
require __DIR__ . '/bootstrap.php';

$user = require_user('member');
$pdo = db();
ensure_eagle_lands_schema($pdo);
ensure_award_rank_schema($pdo);
ensure_pv_awards_schema($pdo);
sync_award_ranks_by_generation($pdo);
$user = current_user() ?: $user;

function flatten_team(array $node, array &$list): void
{
    foreach (['left', 'right'] as $side) {
        if (empty($node[$side]) || !is_array($node[$side])) {
            continue;
        }
        $list[] = $node[$side];
        flatten_team($node[$side], $list);
    }
}

$tree = member_tree((int) $user['id']);
$team = [];
flatten_team($tree, $team);

$payerUser = $user;
$primaryMissing = false;
try {
    $payerUser = resolve_primary_account($pdo, $user, false);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'PRIMARY_ACCOUNT_MISSING') {
        $primaryMissing = true;
    }
}
$payerId = (int) $payerUser['id'];

$wallet = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ?');
$wallet->execute([$payerId]);
$walletRow = $wallet->fetch() ?: ['available_balance' => 0, 'eagle_lands_balance' => 0];
$available = $primaryMissing ? 0.0 : (float) ($walletRow['available_balance'] ?? 0);
$eagleLands = $primaryMissing ? 0.0 : (float) ($walletRow['eagle_lands_balance'] ?? 0);
$policy = withdrawal_policy($user);
$withdrawable = round($available * ((float) $policy['cashPercent'] / 100), 2);
$reservedHeld = !empty($policy['eagleLandsSplit'])
    ? round($available * ((float) $policy['reservePercent'] / 100), 2)
    : 0.0;
// Reserve card = 60% held from current wallet + amounts already moved on withdrawals.
$eagleLandsReserve = round($eagleLands + $reservedHeld, 2);

$recent = $pdo->prepare(
    'SELECT earned_on, source_label, commission_type, package_name, pv, amount, status
     FROM commissions WHERE user_id = ? ORDER BY earned_on DESC, id DESC'
);
$recent->execute([$user['id']]);
$commissions = [];
$byType = [];
foreach ($recent as $row) {
    $amount = (float) $row['amount'];
    $byType[$row['commission_type']] = ($byType[$row['commission_type']] ?? 0) + $amount;
    $commissions[] = [
        'date' => date('d M Y', strtotime($row['earned_on'])),
        'member' => $row['source_label'],
        'type' => $row['commission_type'],
        'package' => $row['package_name'],
        'pv' => (int) $row['pv'],
        'amount' => $amount,
        'status' => $row['status'],
    ];
}

$hasAudit = has_audit_trail_columns($pdo);
if ($hasAudit) {
    $tx = $pdo->prepare(
        'SELECT t.tx_date, t.created_at, t.reference, t.tx_type, t.description, t.amount, t.status,
                t.payer_user_id, t.beneficiary_user_id, t.withdrawal_id, t.upgrade_id,
                pu.member_code AS payer_member_code,
                bu.member_code AS beneficiary_member_code
         FROM transactions t
         LEFT JOIN users pu ON pu.id = t.payer_user_id
         LEFT JOIN users bu ON bu.id = t.beneficiary_user_id
         WHERE t.user_id = ? OR t.payer_user_id = ? OR t.beneficiary_user_id = ?
         ORDER BY t.tx_date DESC, t.id DESC'
    );
    $tx->execute([$user['id'], $user['id'], $user['id']]);
    $transactions = [];
    foreach ($tx as $row) {
        $transactions[] = [
            'date' => date('d M Y', strtotime($row['tx_date'])),
            'createdAt' => $row['created_at'] ?? $row['tx_date'],
            'id' => $row['reference'],
            'type' => $row['tx_type'],
            'description' => $row['description'],
            'amount' => (float) $row['amount'],
            'status' => $row['status'],
            'payerUserId' => $row['payer_user_id'] ? (int) $row['payer_user_id'] : null,
            'payerMemberCode' => $row['payer_member_code'] ?? null,
            'beneficiaryUserId' => $row['beneficiary_user_id'] ? (int) $row['beneficiary_user_id'] : null,
            'beneficiaryMemberCode' => $row['beneficiary_member_code'] ?? null,
            'withdrawalId' => $row['withdrawal_id'] ? (int) $row['withdrawal_id'] : null,
            'upgradeId' => $row['upgrade_id'] ? (int) $row['upgrade_id'] : null,
        ];
    }
} else {
    $tx = $pdo->prepare(
        'SELECT tx_date, reference, tx_type, description, amount, status
         FROM transactions WHERE user_id = ? ORDER BY tx_date DESC, id DESC'
    );
    $tx->execute([$user['id']]);
    $transactions = [];
    foreach ($tx as $row) {
        $transactions[] = [
            'date' => date('d M Y', strtotime($row['tx_date'])),
            'id' => $row['reference'],
            'type' => $row['tx_type'],
            'description' => $row['description'],
            'amount' => (float) $row['amount'],
            'status' => $row['status'],
        ];
    }
}

$wd = $pdo->prepare(
    'SELECT requested_on, amount, reserved_amount, bank_name, account_number, account_name, status
     FROM withdrawals WHERE user_id = ? ORDER BY requested_on DESC, id DESC'
);
$wd->execute([$user['id']]);
$withdrawals = [];
foreach ($wd as $row) {
    $withdrawals[] = [
        'date' => date('d M Y', strtotime($row['requested_on'])),
        'amount' => (float) $row['amount'],
        'reserved' => (float) ($row['reserved_amount'] ?? 0),
        'bank' => $row['bank_name'],
        'account' => $row['account_number'],
        'name' => $row['account_name'],
        'status' => $row['status'],
    ];
}

$active = 0;
$leftCount = 0;
$rightCount = 0;
$direct = 0;
foreach ($team as $person) {
    if (($person['status'] ?? '') === 'active') {
        $active++;
    }
    if (($person['side'] ?? '') === 'left') {
        $leftCount++;
    }
    if (($person['side'] ?? '') === 'right') {
        $rightCount++;
    }
    if ((int) ($person['generation'] ?? 0) === 1) {
        $direct++;
    }
}

$pvSeries = $pdo->prepare(
    'SELECT DATE_FORMAT(earned_on, \'%b %Y\') AS label, SUM(pv) AS total
     FROM commissions WHERE user_id = ?
     GROUP BY YEAR(earned_on), MONTH(earned_on)
     ORDER BY MIN(earned_on)'
);
$pvSeries->execute([$user['id']]);
$pvChart = ['labels' => [], 'values' => []];
foreach ($pvSeries as $row) {
    $pvChart['labels'][] = $row['label'];
    $pvChart['values'][] = (int) $row['total'];
}

$teamSeries = $pdo->prepare(
    'SELECT DATE_FORMAT(created_at, \'%b %Y\') AS label, COUNT(*) AS total
     FROM users
     WHERE role = \'member\' AND parent_id IS NOT NULL
     GROUP BY YEAR(created_at), MONTH(created_at)
     ORDER BY MIN(created_at)'
);
$teamSeries->execute();
$teamChart = ['labels' => [], 'values' => []];
$running = 0;
foreach ($teamSeries as $row) {
    $running += (int) $row['total'];
    $teamChart['labels'][] = $row['label'];
    $teamChart['values'][] = $running;
}

ensure_package_description_column($pdo);
$hasCompCols = has_package_comp_columns($pdo);
$packageRows = $pdo->query(
    $hasCompCols
        ? 'SELECT code, name, description, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap,
                  indirect_max_generation, unilevel_rate, unilevel_personal_rate, unilevel_generations, unilevel_config_status
           FROM packages WHERE is_active = 1 ORDER BY price'
        : 'SELECT code, name, description, price, bottles, pv, direct_bonus, daily_pairs, pair_amount, daily_cap FROM packages ORDER BY price'
);
$packages = [];
foreach ($packageRows as $row) {
    $packages[] = [
        'key' => $row['code'],
        'name' => $row['name'],
        'description' => (string) ($row['description'] ?? ''),
        'price' => (float) $row['price'],
        'bottles' => (int) $row['bottles'],
        'pv' => (int) $row['pv'],
        'bonus' => (float) $row['direct_bonus'],
        'matchingPercent' => (float) ($row['matching_percent'] ?? 0),
        'matches' => (int) $row['daily_pairs'],
        'perMatch' => (float) $row['pair_amount'],
        'dailyMax' => (float) $row['daily_cap'],
        'indirectMaxGeneration' => (int) ($row['indirect_max_generation'] ?? 0),
        'unilevelRate' => (float) ($row['unilevel_rate'] ?? 0),
        'unilevelPersonalRate' => (float) ($row['unilevel_personal_rate'] ?? 0),
        'unilevelGenerations' => (int) ($row['unilevel_generations'] ?? 0),
        'unilevelConfigStatus' => (string) ($row['unilevel_config_status'] ?? 'confirmed'),
    ];
}

$freshUser = current_user() ?: $user;
$awardRank = trim((string) ($freshUser['award_rank'] ?? '')) ?: 'Member';
$linkedAccounts = linked_accounts_for_email($pdo, (string) ($freshUser['email'] ?? ''));
$monthlyPv = get_monthly_leg_pv($pdo, (int) $user['id']);
$pairPvBase = max(1, (int) setting('pair_pv', '40'));
$dailyPairingStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0) AS amt, COALESCE(SUM(pv), 0) AS pv_used
     FROM commissions
     WHERE user_id = ? AND commission_type = 'Pairing' AND earned_on = CURDATE()"
);
$dailyPairingStmt->execute([(int) $user['id']]);
$dailyPairingRow = $dailyPairingStmt->fetch(PDO::FETCH_ASSOC) ?: ['amt' => 0, 'pv_used' => 0];
$dailyBinaryEarnings = round((float) $dailyPairingRow['amt'], 2);
$dailyMatchedPairs = (int) floor(((int) $dailyPairingRow['pv_used']) / $pairPvBase);

json_out([
    'ok' => true,
    'user' => $freshUser,
    'primaryAccount' => [
        'isPrimary' => ((int) ($freshUser['id'] ?? 0) === $payerId) && !$primaryMissing,
        'primaryUserId' => $primaryMissing ? null : $payerId,
        'primaryMemberCode' => $primaryMissing ? null : ($payerUser['member_code'] ?? null),
        'primaryUsername' => $primaryMissing ? null : ($payerUser['username'] ?? null),
    ],
    'linkedAccounts' => $linkedAccounts,
    'award_rank' => $awardRank,
    'available' => $available,
    'withdrawable' => $withdrawable,
    'reservedHeld' => $reservedHeld,
    'eagleLands' => $eagleLands,
    'eagleLandsReserve' => $eagleLandsReserve,
    'withdrawalPolicy' => $policy,
    'min_withdrawal' => (float) setting('min_withdrawal', '1000'),
    'earnings_total' => array_sum($byType),
    'direct' => $byType['Direct Referral'] ?? 0,
    'indirect' => $byType['Indirect Referral'] ?? 0,
    'pairing' => $byType['Pairing'] ?? 0,
    'upgrade' => $byType['Upgrade'] ?? 0,
    'unilevel' => $byType['Unilevel'] ?? 0,
    'personalRepurchase' => $byType['Personal Repurchase'] ?? 0,
    'celebration' => $byType['Celebration Bonus'] ?? 0,
    'dailyMatchedPairs' => $dailyMatchedPairs,
    'dailyBinaryEarnings' => $dailyBinaryEarnings,
    'monthlyPv' => $monthlyPv,
    'left_pv' => (int) ($freshUser['left_pv'] ?? $user['left_pv'] ?? 0),
    'right_pv' => (int) ($freshUser['right_pv'] ?? $user['right_pv'] ?? 0),
    'cumulative_left_pv' => (int) ($freshUser['cumulative_left_pv'] ?? $user['cumulative_left_pv'] ?? 0),
    'cumulative_right_pv' => (int) ($freshUser['cumulative_right_pv'] ?? $user['cumulative_right_pv'] ?? 0),
    'personal_pv' => (int) ($freshUser['personal_pv'] ?? $user['personal_pv'] ?? 0),
    'team_count' => count($team),
    'active_count' => $active,
    'inactive_count' => count($team) - $active,
    'direct_referrals' => $direct,
    'left_count' => $leftCount,
    'right_count' => $rightCount,
    'member_code' => $user['member_code'],
    'tree' => $tree,
    'commissions' => $commissions,
    'transactions' => $transactions,
    'withdrawals' => $withdrawals,
    'packages' => $packages,
    'pv_awards' => (static function () use ($pdo, $freshUser, $user, $monthlyPv): array {
        $hasMonthly = has_monthly_awards_schema($pdo);
        $cumLeft = (int) ($freshUser['cumulative_left_pv'] ?? $user['cumulative_left_pv'] ?? 0);
        $cumRight = (int) ($freshUser['cumulative_right_pv'] ?? $user['cumulative_right_pv'] ?? 0);
        $lesserMonthly = (int) ($monthlyPv['lesser'] ?? 0);
        $periodYm = (string) ($monthlyPv['period'] ?? date('Y-m'));
        $granted = [];
        try {
            if ($hasMonthly) {
                $g = $pdo->prepare('SELECT award_id, granted_at, cash_amount, material_prize, reward_type, reward_value, approval_status, qualifying_pv FROM pv_award_grants WHERE user_id = ? AND period_ym = ?');
                $g->execute([(int) $user['id'], $periodYm]);
            } else {
                $g = $pdo->prepare('SELECT award_id, granted_at, cash_amount, material_prize FROM pv_award_grants WHERE user_id = ?');
                $g->execute([(int) $user['id']]);
            }
            foreach ($g->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $granted[(int) $row['award_id']] = $row;
            }
        } catch (Throwable $e) {
            $granted = [];
        }
        $out = [];
        try {
            $selectExtra = $hasMonthly ? ', reward_type, reward_value, lesser_leg_pv_required' : '';
            $rows = $pdo->query(
                "SELECT id, title, description, left_pv_required, right_pv_required, cash_amount, material_prize, image_path, sort_order{$selectExtra}
                 FROM pv_awards
                 WHERE status = 'active'
                 ORDER BY sort_order ASC, left_pv_required ASC, id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $aid = (int) $row['id'];
                $needL = (int) $row['left_pv_required'];
                $needR = (int) $row['right_pv_required'];
                $needLesser = (int) ($row['lesser_leg_pv_required'] ?? min($needL, $needR));
                $earned = isset($granted[$aid]);
                $progLesser = $needLesser > 0 ? min(100, (int) floor(($lesserMonthly / $needLesser) * 100)) : 100;
                $out[] = [
                    'id' => $aid,
                    'title' => (string) $row['title'],
                    'description' => (string) ($row['description'] ?? ''),
                    'leftPvRequired' => $needL,
                    'rightPvRequired' => $needR,
                    'lesserLegPvRequired' => $needLesser,
                    'rewardType' => (string) ($row['reward_type'] ?? 'cash'),
                    'rewardValue' => round((float) ($row['reward_value'] ?? $row['cash_amount'] ?? 0), 2),
                    'cashAmount' => round((float) $row['cash_amount'], 2),
                    'materialPrize' => (string) ($row['material_prize'] ?? ''),
                    'imageUrl' => award_image_public_url($row['image_path'] ?? ''),
                    'earned' => $earned,
                    'approvalStatus' => $earned ? (string) ($granted[$aid]['approval_status'] ?? 'pending') : null,
                    'grantedAt' => $earned ? (string) ($granted[$aid]['granted_at'] ?? '') : null,
                    'progressLesser' => $progLesser,
                    'progressLeft' => $hasMonthly ? $progLesser : ($needL > 0 ? min(100, (int) floor(($cumLeft / $needL) * 100)) : 100),
                    'progressRight' => $hasMonthly ? $progLesser : ($needR > 0 ? min(100, (int) floor(($cumRight / $needR) * 100)) : 100),
                ];
            }
        } catch (Throwable $e) {
            $out = [];
        }
        return $out;
    })(),
    'charts' => [
        'pv' => $pvChart,
        'team' => $teamChart,
    ],
]);
