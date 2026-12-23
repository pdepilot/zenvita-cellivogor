<?php
/**
 * Admin Member Management API:
 * GET  ?memberCode=CBR00001&period=YYYY-MM — detailed member profile, PV, balances, history, audit log
 * POST { action, ... } (requires X-CSRF-Token) — PV, wallet, commission, pending withdrawal, deactivation/reactivation
 */
require __DIR__ . '/bootstrap.php';

$admin = require_user('admin');
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $code = trim((string) ($_GET['memberCode'] ?? ''));
    $period = trim((string) ($_GET['period'] ?? current_award_period()));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
        $period = current_award_period();
    }
    if ($code === '') {
        json_out(['ok' => false, 'error' => 'Provide memberCode.'], 422);
    }

    $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    $deactSel = in_array('deactivated_at', $userCols, true)
        ? ', u.deactivated_at, u.deactivation_reason'
        : ', NULL AS deactivated_at, NULL AS deactivation_reason';
    $archSel = in_array('archived_at', $userCols, true)
        ? ', u.archived_at, u.archive_reason'
        : ', NULL AS archived_at, NULL AS archive_reason';

    $stmt = $pdo->prepare(
        "SELECT u.id, u.member_code, u.username, u.email, u.phone, u.first_name, u.last_name,
                u.status{$deactSel}{$archSel}, u.personal_pv, u.left_pv, u.right_pv,
                COALESCE(u.cumulative_left_pv, 0) AS cumulative_left_pv,
                COALESCE(u.cumulative_right_pv, 0) AS cumulative_right_pv,
                u.binary_side, u.created_at, u.award_rank,
                p.name AS package_name, p.code AS package_code,
                s.member_code AS sponsor_code,
                par.member_code AS parent_code, par.username AS parent_username,
                COALESCE(w.available_balance, 0) AS available_balance,
                COALESCE(w.eagle_lands_balance, 0) AS eagle_lands_balance
         FROM users u
         LEFT JOIN packages p ON p.id = u.package_id
         LEFT JOIN users s ON s.id = u.sponsor_id
         LEFT JOIN users par ON par.id = u.parent_id
         LEFT JOIN wallets w ON w.user_id = u.id
         WHERE u.member_code = ? AND u.role = 'member'
         LIMIT 1"
    );
    $stmt->execute([$code]);
    $m = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$m) {
        json_out(['ok' => false, 'error' => 'Member not found.'], 404);
    }
    $memberId = (int) $m['id'];
    $monthly = get_monthly_leg_pv($pdo, $memberId, $period);

    $commStmt = $pdo->prepare(
        'SELECT id, earned_on, source_label, commission_type, package_name, pv, amount, status
         FROM commissions WHERE user_id = ? ORDER BY id DESC LIMIT 30'
    );
    $commStmt->execute([$memberId]);
    $commissions = $commStmt->fetchAll(PDO::FETCH_ASSOC);

    $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
    $wdPayer = in_array('payer_user_id', $wdCols, true) ? ', payer_user_id' : '';
    $wdStmt = $pdo->prepare(
        "SELECT id, user_id{$wdPayer}, amount, reserved_amount, bank_name, account_number, account_name, status, requested_on
         FROM withdrawals WHERE user_id = ? ORDER BY id DESC LIMIT 30"
    );
    $wdStmt->execute([$memberId]);
    $withdrawals = $wdStmt->fetchAll(PDO::FETCH_ASSOC);

    $auditCols = $pdo->query('SHOW COLUMNS FROM compensation_audit_log')->fetchAll(PDO::FETCH_COLUMN);
    $auditLogs = [];
    if (in_array('target_user_id', $auditCols, true)) {
        $aStmt = $pdo->prepare(
            'SELECT l.id, l.action_type, l.entity_type, l.entity_id, l.before_json, l.after_json, l.reason, l.created_at, u.username AS admin_username
             FROM compensation_audit_log l
             LEFT JOIN users u ON u.id = l.admin_user_id
             WHERE l.target_user_id = ? OR l.target_key = ?
             ORDER BY l.id DESC LIMIT 40'
        );
        $aStmt->execute([$memberId, $code]);
        $auditLogs = $aStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    json_out([
        'ok' => true,
        'member' => [
            'id' => $memberId,
            'memberCode' => (string) $m['member_code'],
            'username' => (string) $m['username'],
            'name' => trim($m['first_name'] . ' ' . $m['last_name']),
            'email' => (string) ($m['email'] ?? ''),
            'phone' => (string) ($m['phone'] ?? ''),
            'package' => (string) ($m['package_name'] ?? ''),
            'status' => (string) $m['status'],
            'deactivatedAt' => $m['deactivated_at'] ?? null,
            'deactivationReason' => $m['deactivation_reason'] ?? null,
            'archivedAt' => $m['archived_at'] ?? null,
            'archiveReason' => $m['archive_reason'] ?? null,
            'personalPv' => (int) $m['personal_pv'],
            'leftPv' => (int) $m['left_pv'],
            'rightPv' => (int) $m['right_pv'],
            'cumulativeLeftPv' => (int) $m['cumulative_left_pv'],
            'cumulativeRightPv' => (int) $m['cumulative_right_pv'],
            'monthlyPv' => $monthly,
            'availableBalance' => round((float) $m['available_balance'], 2),
            'eagleLandsBalance' => round((float) $m['eagle_lands_balance'], 2),
            'sponsorCode' => (string) ($m['sponsor_code'] ?: '—'),
            'placementId' => (string) ($m['parent_code'] ?: '—'),
            'placementSide' => $m['binary_side'] ? ucfirst((string) $m['binary_side']) : 'Root',
            'joinedAt' => (string) $m['created_at'],
        ],
        'commissions' => $commissions,
        'withdrawals' => $withdrawals,
        'auditLogs' => $auditLogs,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use GET or POST.'], 405);
}

verify_csrf_token();
$body = request_body();
$action = strtolower(trim((string) ($body['action'] ?? '')));
$memberId = (int) ($body['memberId'] ?? 0);
$memberCode = trim((string) ($body['memberCode'] ?? ''));
$reason = trim((string) ($body['reason'] ?? ''));

if ($memberId < 1 && $memberCode !== '') {
    $mLookup = $pdo->prepare("SELECT id FROM users WHERE member_code = ? AND role = 'member' LIMIT 1");
    $mLookup->execute([$memberCode]);
    $memberId = (int) ($mLookup->fetchColumn() ?: 0);
}

try {
    switch ($action) {
        case 'adjust_personal_pv':
            $newPv = filter_var($body['personalPv'] ?? null, FILTER_VALIDATE_INT);
            if ($newPv === false || $newPv < 0) {
                json_out(['ok' => false, 'error' => 'Personal PV must be a non-negative integer.'], 422);
            }
            json_out(admin_adjust_personal_pv($pdo, (int) $admin['id'], $memberId, (int) $newPv, $reason));

        case 'adjust_network_pv':
            $fieldMap = [
                'leftPv' => 'left_pv',
                'rightPv' => 'right_pv',
                'cumulativeLeftPv' => 'cumulative_left_pv',
                'cumulativeRightPv' => 'cumulative_right_pv',
            ];
            $vals = [];
            foreach ($fieldMap as $inKey => $dbCol) {
                if (array_key_exists($inKey, $body) && $body[$inKey] !== null && $body[$inKey] !== '') {
                    $parsed = filter_var($body[$inKey], FILTER_VALIDATE_INT);
                    if ($parsed === false || $parsed < 0) {
                        json_out(['ok' => false, 'error' => 'All network PV values must be non-negative integers.'], 422);
                    }
                    $vals[$dbCol] = (int) $parsed;
                }
            }
            if ($vals === []) {
                json_out(['ok' => false, 'error' => 'Provide at least one network PV value to adjust.'], 422);
            }
            json_out(admin_adjust_network_pv($pdo, (int) $admin['id'], $memberId, $vals, $reason));

        case 'adjust_monthly_pv':
            $period = trim((string) ($body['period'] ?? ''));
            $leftPv = (int) ($body['leftPv'] ?? -1);
            $rightPv = (int) ($body['rightPv'] ?? -1);
            json_out(admin_adjust_monthly_pv($pdo, (int) $admin['id'], $memberId, $period, $leftPv, $rightPv, $reason));

        case 'adjust_wallet':
            $bucket = strtolower(trim((string) ($body['bucket'] ?? 'available')));
            $direction = strtolower(trim((string) ($body['direction'] ?? 'credit')));
            $amount = (float) ($body['amount'] ?? 0);
            json_out(admin_adjust_wallet($pdo, (int) $admin['id'], $memberId, $bucket, $direction, $amount, $reason));

        case 'adjust_commission':
            $amountDelta = (float) ($body['amountDelta'] ?? 0);
            $pvDelta = (int) ($body['pvDelta'] ?? 0);
            $commId = isset($body['commissionId']) ? (int) $body['commissionId'] : null;
            json_out(admin_adjust_commission($pdo, (int) $admin['id'], $memberId, $amountDelta, $pvDelta, $reason, $commId));

        case 'edit_pending_withdrawal':
            $wdId = (int) ($body['withdrawalId'] ?? 0);
            $newAmount = (float) ($body['amount'] ?? 0);
            json_out(admin_edit_pending_withdrawal($pdo, (int) $admin['id'], $wdId, $newAmount, $reason));

        case 'deactivate_member':
            json_out(admin_set_member_active_state($pdo, (int) $admin['id'], $memberId, false, $reason));

        case 'reactivate_member':
            json_out(admin_set_member_active_state($pdo, (int) $admin['id'], $memberId, true, $reason));

        case 'archive_member':
            json_out(admin_archive_member($pdo, (int) $admin['id'], $memberId, $reason));

        case 'delete_member':
            json_out(admin_delete_member($pdo, (int) $admin['id'], $memberId, $reason));

        default:
            json_out(['ok' => false, 'error' => 'Unknown management action.'], 422);
    }
} catch (RuntimeException $e) {
    $map = [
        'AUDIT_REASON_REQUIRED' => ['An adjustment reason is required.', 422],
        'INVALID_PV' => ['PV values must be non-negative integers.', 422],
        'INVALID_PERIOD' => ['Period must be in YYYY-MM format.', 422],
        'INVALID_BUCKET' => ['Invalid wallet bucket.', 422],
        'INVALID_DIRECTION' => ['Invalid adjustment direction.', 422],
        'INVALID_AMOUNT' => ['Amount must be greater than zero.', 422],
        'NEGATIVE_BALANCE_FORBIDDEN' => ['Adjustment would result in a negative wallet balance.', 422],
        'MEMBER_NOT_FOUND' => ['Member not found.', 404],
        'COMMISSION_NOT_FOUND' => ['Commission record not found.', 404],
        'NO_ADJUSTMENT_SPECIFIED' => ['Specify an amount or PV adjustment.', 422],
        'WITHDRAWAL_NOT_FOUND' => ['Withdrawal request not found.', 404],
        'WITHDRAWAL_NOT_PENDING' => ['Only pending withdrawal requests can be edited.', 422],
        'FRIDAY_WITHDRAWAL_EDIT_BLOCKED' => ['Automated Friday withdrawals cannot be edited from Member Management. Manage them from the Admin Withdrawals page.', 422],
        'WITHDRAWAL_TX_MISSING_OR_AMBIGUOUS' => ['Linked cash withdrawal transaction is missing or ambiguous; adjustment rolled back.', 422],
        'RESERVE_TX_MISSING_OR_AMBIGUOUS' => ['Linked Eagle Lands reserve transaction is missing or ambiguous; adjustment rolled back.', 422],
        'WITHDRAWAL_AUDIT_SCHEMA_MISSING' => ['Withdrawal audit columns are not migrated yet.', 503],
        'AUDIT_SCHEMA_MISSING' => ['Structured audit log schema is not migrated yet.', 503],
        'MONTHLY_LEDGER_SCHEMA_MISSING' => ['Monthly PV ledger table is not migrated yet.', 503],
        'DEACTIVATION_SCHEMA_MISSING' => ['Deactivation schema is not migrated yet.', 503],
        'ALREADY_DEACTIVATED' => ['This account is already deactivated.', 422],
        'ALREADY_SUSPENDED_INDEPENDENTLY' => ['This account was independently suspended and cannot be deactivated via this action.', 422],
        'NOT_ADMIN_DEACTIVATED' => ['Only accounts deactivated through Admin Member Management can be reactivated here.', 422],
        'ARCHIVE_SCHEMA_MISSING' => ['Member archive schema is not migrated yet.', 503],
        'PROTECTED_ACCOUNT' => ['System, admin, and store accounts cannot be archived or deleted.', 403],
        'PROTECTED_ROOT_ACCOUNT' => ['The root binary member account is protected and cannot be archived or deleted.', 422],
        'ALREADY_ARCHIVED' => ['This member account is already archived.', 422],
        'MEMBER_ARCHIVED' => ['This member account is archived and cannot be modified via deactivation.', 422],
        'DELETE_BLOCKED_DOWNLINES' => ['Cannot permanently delete this member because they have sponsored or placed downlines. Use Archive Member instead to disable access while preserving network history.', 422],
        'DELETE_BLOCKED_PRIMARY_GROUP' => ['Cannot permanently delete this Primary Account while other accounts share its email. Use Archive Member instead.', 422],
        'DELETE_BLOCKED_FINANCIAL_HISTORY' => ['Cannot permanently delete this member because they have wallet balances, commissions, withdrawals, transactions, orders, or PV/award history. Use Archive Member instead to disable access while preserving financial records.', 422],
        'WALLET_NOT_FOUND' => ['Wallet not found.', 404],
        'WALLET_UPDATE_FAILED' => ['Wallet update failed.', 500],
    ];
    $err = $map[$e->getMessage()] ?? [$e->getMessage(), 422];
    json_out(['ok' => false, 'error' => $err[0]], $err[1]);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Adjustment failed and was rolled back.'], 500);
}
