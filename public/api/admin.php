<?php
require __DIR__ . '/bootstrap.php';

require_user('admin');
$pdo = db();
ensure_eagle_lands_schema($pdo);
ensure_award_rank_schema($pdo);
ensure_pv_awards_schema($pdo);
// Keep award ranks aligned with generation (first → end of tree).
sync_award_ranks_by_generation($pdo);

$userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
$deactSel = in_array('deactivated_at', $userCols, true)
    ? ', u.deactivated_at, u.deactivation_reason'
    : ', NULL AS deactivated_at, NULL AS deactivation_reason';
$archSel = in_array('archived_at', $userCols, true)
    ? ', u.archived_at, u.archive_reason'
    : ', NULL AS archived_at, NULL AS archive_reason';

$rows = $pdo->query(
    "SELECT u.id, u.member_code, u.username, u.email, u.phone, u.first_name, u.last_name, u.status{$deactSel}{$archSel},
            u.personal_pv, u.left_pv, u.right_pv,
            COALESCE(u.cumulative_left_pv, 0) AS cumulative_left_pv,
            COALESCE(u.cumulative_right_pv, 0) AS cumulative_right_pv,
            u.binary_side, u.parent_id, u.created_at,
            u.award_rank, p.name AS package_name, s.member_code AS sponsor_code, par.member_code AS parent_code,
            COALESCE(w.available_balance, 0) AS available_balance,
            COALESCE(w.eagle_lands_balance, 0) AS eagle_lands_balance
     FROM users u
     LEFT JOIN packages p ON p.id = u.package_id
     LEFT JOIN users s ON s.id = u.sponsor_id
     LEFT JOIN users par ON par.id = u.parent_id
     LEFT JOIN wallets w ON w.user_id = u.id
     WHERE u.role = 'member'
     ORDER BY u.created_at DESC, u.id DESC"
)->fetchAll();

$curPeriod = current_award_period();
$monthlyByUser = [];
if (has_monthly_pv_ledger_schema($pdo)) {
    $mStmt = $pdo->prepare('SELECT user_id, left_pv, right_pv FROM monthly_pv_ledger WHERE period_ym = ?');
    $mStmt->execute([$curPeriod]);
    foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
        $ml = (int) $mr['left_pv'];
        $mrp = (int) $mr['right_pv'];
        $monthlyByUser[(int) $mr['user_id']] = ['period' => $curPeriod, 'left' => $ml, 'right' => $mrp, 'lesser' => min($ml, $mrp)];
    }
}

$byId = [];
foreach ($rows as $row) {
    $byId[(int) $row['id']] = $row;
}

$generationOf = function (array $row) use ($byId): int {
    $count = 0;
    $current = $row;
    $guard = 0;
    while (!empty($current['parent_id']) && $guard < 30) {
        $count++;
        $parent = $byId[(int) $current['parent_id']] ?? null;
        if (!$parent) {
            break;
        }
        $current = $parent;
        $guard++;
    }
    return $count;
};

$members = [];
$rootId = null;
foreach ($rows as $row) {
    $generation = $generationOf($row);
    if ($generation === 0 && $rootId === null) {
        $rootId = (int) $row['id'];
    }
    $uid = (int) $row['id'];
    $members[] = [
        'numericId' => $uid,
        'id' => $row['member_code'],
        'username' => $row['username'] ?: '',
        'name' => trim($row['first_name'] . ' ' . $row['last_name']),
        'email' => $row['email'] ?: '',
        'phone' => $row['phone'] ?: '',
        'package' => $row['package_name'] ?: '',
        'awardRank' => trim((string) ($row['award_rank'] ?? '')) ?: 'Member',
        'pv' => (int) $row['personal_pv'],
        'status' => ucfirst($row['status']),
        'deactivatedAt' => $row['deactivated_at'] ?? null,
        'deactivationReason' => $row['deactivation_reason'] ?? null,
        'archivedAt' => $row['archived_at'] ?? null,
        'archiveReason' => $row['archive_reason'] ?? null,
        'joined' => date('d M Y', strtotime($row['created_at'])),
        'joinedAt' => date('c', strtotime($row['created_at'])),
        'sponsor' => $row['sponsor_code'] ?: '—',
        'parent' => $row['parent_code'] ?: '—',
        'placementId' => $row['parent_code'] ?: '—',
        'placementSide' => $generation === 0 ? 'Root' : ucfirst((string) $row['binary_side']),
        'position' => $generation === 0 ? 'Root' : ucfirst((string) $row['binary_side']),
        'generation' => $generation,
        'leftPv' => (int) $row['left_pv'],
        'rightPv' => (int) $row['right_pv'],
        'cumulativeLeftPv' => (int) ($row['cumulative_left_pv'] ?? 0),
        'cumulativeRightPv' => (int) ($row['cumulative_right_pv'] ?? 0),
        'monthlyPv' => $monthlyByUser[$uid] ?? ['period' => $curPeriod, 'left' => 0, 'right' => 0, 'lesser' => 0],
        'availableBalance' => round((float) ($row['available_balance'] ?? 0), 2),
        'eagleLandsBalance' => round((float) ($row['eagle_lands_balance'] ?? 0), 2),
    ];
}

$commissionRows = $pdo->query(
    'SELECT c.earned_on, c.source_label, c.commission_type, c.package_name, c.pv, c.amount, c.status,
            u.first_name, u.last_name
     FROM commissions c
     INNER JOIN users u ON u.id = c.user_id
     ORDER BY c.earned_on DESC, c.id DESC'
)->fetchAll();
$commissions = [];
$mix = [];
foreach ($commissionRows as $row) {
    $amount = (float) $row['amount'];
    $mix[$row['commission_type']] = ($mix[$row['commission_type']] ?? 0) + $amount;
    $commissions[] = [
        'date' => date('d M Y', strtotime($row['earned_on'])),
        'member' => trim($row['first_name'] . ' ' . $row['last_name']),
        'source' => $row['source_label'],
        'type' => $row['commission_type'],
        'package' => $row['package_name'],
        'pv' => (int) $row['pv'],
        'amount' => $amount,
        'status' => $row['status'],
    ];
}

$hasFridaySchema = has_friday_withdrawals_schema($pdo);
$fridayCols = $hasFridaySchema
    ? ', w.source_type, w.batch_date, w.gross_amount, w.fee_amount, w.net_amount'
    : '';
$withdrawalRows = $pdo->query(
    "SELECT w.id, w.amount, w.reserved_amount, w.bank_name, w.account_number, w.account_name, w.status, w.requested_on{$fridayCols},
            u.first_name, u.last_name, u.member_code, u.username
     FROM withdrawals w
     INNER JOIN users u ON u.id = w.user_id
     ORDER BY w.requested_on DESC, w.id DESC"
)->fetchAll();
$withdrawals = [];
$pending = 0;
foreach ($withdrawalRows as $row) {
    if ($row['status'] === 'Pending') {
        $pending++;
    }
    $cashVal = (float) $row['amount'];
    $resVal = (float) ($row['reserved_amount'] ?? 0);
    $feeVal = $hasFridaySchema ? (float) ($row['fee_amount'] ?? 0) : 0.0;
    $netVal = ($hasFridaySchema && $row['net_amount'] !== null) ? (float) $row['net_amount'] : ($cashVal + $resVal);
    $grossVal = ($hasFridaySchema && $row['gross_amount'] !== null) ? (float) $row['gross_amount'] : ($netVal + $feeVal);
    $withdrawals[] = [
        'id' => (int) $row['id'],
        'member' => trim($row['first_name'] . ' ' . $row['last_name']),
        'memberCode' => (string) ($row['member_code'] ?: $row['username']),
        'sourceType' => $hasFridaySchema ? (string) ($row['source_type'] ?? 'manual') : 'manual',
        'batchDate' => $hasFridaySchema && !empty($row['batch_date']) ? (string) $row['batch_date'] : '',
        'grossAmount' => $grossVal,
        'feeAmount' => $feeVal,
        'netAmount' => $netVal,
        'amount' => $cashVal,
        'reserved' => $resVal,
        'bank' => $row['bank_name'],
        'account' => $row['account_number'],
        'name' => $row['account_name'],
        'date' => date('d M Y', strtotime($row['requested_on'])),
        'status' => $row['status'],
    ];
}

$fridayBatches = [];
$fridayBatchItems = [];
if ($hasFridaySchema) {
    $fridayBatches = $pdo->query(
        'SELECT id, batch_date, status, total_candidates, processed_count, skipped_count, failed_count,
                total_gross_amount, total_fee_amount, total_net_amount, total_cash_amount, total_reserved_amount,
                started_at, finished_at
         FROM friday_withdrawal_batches
         ORDER BY batch_date DESC
         LIMIT 20'
    )->fetchAll(PDO::FETCH_ASSOC);
    $itemRows = $pdo->query(
        'SELECT fi.id, fi.batch_date, fi.user_id, fi.gross_amount, fi.fee_amount, fi.net_amount,
                fi.cash_amount, fi.reserved_amount, fi.withdrawal_id, fi.status, fi.failure_reason, fi.created_at,
                u.first_name, u.last_name, u.member_code, u.username
         FROM friday_withdrawal_items fi
         INNER JOIN users u ON u.id = fi.user_id
         ORDER BY fi.batch_date DESC, fi.id DESC
         LIMIT 200'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($itemRows as $ir) {
        $fridayBatchItems[] = [
            'id' => (int) $ir['id'],
            'batchDate' => (string) $ir['batch_date'],
            'member' => trim(((string) ($ir['first_name'] ?? '')) . ' ' . ((string) ($ir['last_name'] ?? ''))),
            'memberCode' => (string) ($ir['member_code'] ?: $ir['username']),
            'grossAmount' => (float) $ir['gross_amount'],
            'feeAmount' => (float) $ir['fee_amount'],
            'netAmount' => (float) $ir['net_amount'],
            'cashAmount' => (float) $ir['cash_amount'],
            'reservedAmount' => (float) $ir['reserved_amount'],
            'withdrawalId' => $ir['withdrawal_id'] ? (int) $ir['withdrawal_id'] : null,
            'status' => (string) $ir['status'],
            'reason' => (string) ($ir['failure_reason'] ?? ''),
        ];
    }
}

$txRows = $pdo->query(
    'SELECT t.tx_date, t.reference, t.tx_type, t.description, t.amount, t.status, u.first_name, u.last_name
     FROM transactions t
     INNER JOIN users u ON u.id = t.user_id
     ORDER BY t.tx_date DESC, t.id DESC'
)->fetchAll();
$transactions = [];
foreach ($txRows as $row) {
    $transactions[] = [
        'date' => date('d M Y', strtotime($row['tx_date'])),
        'id' => $row['reference'],
        'member' => trim($row['first_name'] . ' ' . $row['last_name']),
        'type' => $row['tx_type'],
        'description' => $row['description'],
        'amount' => (float) $row['amount'],
        'status' => $row['status'],
    ];
}

ensure_package_description_column($pdo);
$hasCompCols = has_package_comp_columns($pdo);
$packageRows = $pdo->query(
    $hasCompCols
        ? 'SELECT code, name, description, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap,
                  indirect_max_generation, unilevel_rate, unilevel_personal_rate, unilevel_generations, unilevel_config_status, unilevel_generation_values
           FROM packages WHERE is_active = 1 ORDER BY price'
        : 'SELECT code, name, description, price, bottles, pv, direct_bonus, daily_pairs, pair_amount, daily_cap FROM packages ORDER BY price'
)->fetchAll();
$packages = [];
foreach ($packageRows as $row) {
    $price = (float) $row['price'];
    $packages[] = [
        'key' => $row['code'],
        'name' => $row['name'],
        'description' => (string) ($row['description'] ?? ''),
        'price' => $price,
        'pv' => (int) $row['pv'],
        'bottles' => (int) $row['bottles'],
        'referral' => (float) setting('direct_rate', '30'),
        'matchingPercent' => (float) ($row['matching_percent'] ?? 0),
        'pairing' => (float) $row['pair_amount'],
        'dailyCap' => (float) $row['daily_cap'],
        'matches' => (int) $row['daily_pairs'],
        'bonus' => (float) $row['direct_bonus'],
        'indirectMaxGeneration' => (int) ($row['indirect_max_generation'] ?? 0),
        'unilevelRate' => (float) ($row['unilevel_rate'] ?? 0),
        'unilevelPersonalRate' => (float) ($row['unilevel_personal_rate'] ?? 0),
        'unilevelGenerations' => (int) ($row['unilevel_generations'] ?? 0),
        'unilevelConfigStatus' => (string) ($row['unilevel_config_status'] ?? 'confirmed'),
        'unilevelGenerationValues' => !empty($row['unilevel_generation_values']) ? json_decode((string) $row['unilevel_generation_values'], true) : null,
    ];
}

$growthRows = $pdo->query(
    'SELECT DATE_FORMAT(created_at, \'%b %Y\') AS label, COUNT(*) AS total
     FROM users WHERE role = \'member\'
     GROUP BY YEAR(created_at), MONTH(created_at)
     ORDER BY MIN(created_at)'
)->fetchAll();
$growth = ['labels' => [], 'values' => []];
foreach ($growthRows as $row) {
    $growth['labels'][] = $row['label'];
    $growth['values'][] = (int) $row['total'];
}

$activeMembers = 0;
$totalPv = 0;
foreach ($members as $member) {
    $totalPv += $member['pv'];
    if ($member['status'] === 'Active') {
        $activeMembers++;
    }
}

$activity = [];
foreach (array_slice($transactions, 0, 4) as $row) {
    $activity[] = $row['date'] . ' · ' . $row['member'] . ' · ' . $row['description'];
}
if ($pending > 0) {
    array_unshift($activity, $pending . ' withdrawal ' . ($pending === 1 ? 'request is' : 'requests are') . ' waiting.');
}

json_out([
    'ok' => true,
    'csrfToken' => csrf_token(),
    'members' => $members,
    'commissions' => $commissions,
    'withdrawals' => $withdrawals,
    'fridayBatches' => $fridayBatches,
    'fridayBatchItems' => $fridayBatchItems,
    'transactions' => $transactions,
    'packages' => $packages,
    'awardRanks' => award_rank_options(),
    'awardRankLadder' => award_rank_ladder(),
    'tree' => $rootId ? member_tree($rootId) : [],
    'settings' => (static function (): array {
        ensure_smtp_settings();
        return [
            'siteName' => setting('site_name', 'Cellvigor Biorevive LTD'),
            'currency' => setting('currency', 'NGN'),
            'supportEmail' => setting('support_email', ''),
            'pvExchangeRate' => setting('pv_exchange_rate', '600'),
            'directRate' => setting('direct_rate', '30'),
            'pairPv' => setting('pair_pv', '40'),
            'unilevelBinaryPvPercent' => setting('unilevel_binary_pv_percent', '20'),
            'unilevelPoolPvPercent' => setting('unilevel_pool_pv_percent', '80'),
            'celebrationDirectPercent' => setting('celebration_direct_percent', '10'),
            'celebrationSecondGenPercent' => setting('celebration_second_gen_percent', '5'),
            'binaryQualification' => setting('binary_qualification', '1') === '1',
            'minWithdrawal' => setting('min_withdrawal', '1000'),
            'storeSalesTarget' => setting('store_sales_target', '3000000'),
            'storeSalesBonus' => setting('store_sales_bonus', '0'),
            'emailAlerts' => setting('email_alerts', '1') === '1',
            'smsAlerts' => setting('sms_alerts', '0') === '1',
            'flwPublicKey' => flutterwave_public_key(),
            'flwSecretSet' => flutterwave_secret_key() !== '',
            'flwSecretHashSet' => flutterwave_secret_hash() !== '',
            'smtpProvider' => setting('smtp_provider', 'hostinger') ?: 'hostinger',
            'smtpHost' => setting('smtp_host', 'smtp.hostinger.com') ?: 'smtp.hostinger.com',
            'smtpPort' => setting('smtp_port', '465') ?: '465',
            'smtpEncryption' => setting('smtp_encryption', 'ssl') ?: 'ssl',
            'smtpUsername' => setting('smtp_username', ''),
            'smtpPasswordSet' => setting('smtp_password', '') !== '',
            'smtpFromEmail' => setting('smtp_from_email', ''),
            'smtpFromName' => setting('smtp_from_name', 'Cellvigor Biorevive LTD'),
            'smtpConfigured' => smtp_is_configured(),
            'heroVideo' => hero_video_config(),
        ];
    })(),
    'stats' => [
        'members' => count($members),
        'active' => $activeMembers,
        'pv' => $totalPv,
        'commissions' => array_sum($mix),
        'pending' => $pending,
        'transactions' => count($transactions),
        'cumulativeLeftPv' => array_sum(array_map(static fn ($m) => (int) ($m['cumulativeLeftPv'] ?? 0), $members)),
        'cumulativeRightPv' => array_sum(array_map(static fn ($m) => (int) ($m['cumulativeRightPv'] ?? 0), $members)),
        'mix' => [
            $mix['Direct Referral'] ?? 0,
            $mix['Indirect Referral'] ?? 0,
            $mix['Pairing'] ?? 0,
            $mix['Upgrade'] ?? 0,
        ],
    ],
    'growth' => $growth,
    'activity' => $activity,
    'pvAwards' => (static function () use ($pdo): array {
        $active = 0;
        try {
            $active = (int) $pdo->query("SELECT COUNT(*) FROM pv_awards WHERE status = 'active'")->fetchColumn();
        } catch (Throwable $e) {
            $active = 0;
        }
        $recent = [];
        try {
            $rows = $pdo->query(
                "SELECT g.granted_at, g.cash_amount, g.material_prize, a.title,
                        u.first_name, u.last_name, u.member_code
                 FROM pv_award_grants g
                 LEFT JOIN pv_awards a ON a.id = g.award_id
                 LEFT JOIN users u ON u.id = g.user_id
                 ORDER BY g.id DESC
                 LIMIT 8"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $name = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
                $recent[] = [
                    'when' => (string) ($row['granted_at'] ?? ''),
                    'member' => $name !== '' ? $name : (string) ($row['member_code'] ?? ''),
                    'title' => (string) ($row['title'] ?? 'Award'),
                    'cashAmount' => round((float) ($row['cash_amount'] ?? 0), 2),
                    'materialPrize' => (string) ($row['material_prize'] ?? ''),
                ];
            }
        } catch (Throwable $e) {
            $recent = [];
        }
        return [
            'activeCount' => $active,
            'recentGrants' => $recent,
        ];
    })(),
    'celebrationBonuses' => (static function () use ($pdo): array {
        try {
            if (!$pdo->query("SHOW TABLES LIKE 'celebration_bonuses'")->fetchColumn()) {
                return [];
            }
            return $pdo->query(
                "SELECT c.id, c.award_grant_id, c.generation, c.percent, c.amount, c.status, c.reference, c.created_at,
                        a.title AS award_title,
                        q.member_code AS qualifier_code, q.username AS qualifier_username,
                        r.member_code AS recipient_code, r.username AS recipient_username
                 FROM celebration_bonuses c
                 LEFT JOIN pv_awards a ON a.id = c.award_id
                 LEFT JOIN users q ON q.id = c.qualifier_user_id
                 LEFT JOIN users r ON r.id = c.recipient_user_id
                 ORDER BY c.id DESC
                 LIMIT 40"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    })(),
    'compensationAuditLog' => (static function () use ($pdo): array {
        try {
            if (!$pdo->query("SHOW TABLES LIKE 'compensation_audit_log'")->fetchColumn()) {
                return [];
            }
            return $pdo->query(
                "SELECT l.id, l.action_type, l.target_key, l.before_json, l.after_json, l.created_at,
                        u.username AS admin_username
                 FROM compensation_audit_log l
                 LEFT JOIN users u ON u.id = l.admin_user_id
                 ORDER BY l.id DESC
                 LIMIT 40"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    })(),
]);
