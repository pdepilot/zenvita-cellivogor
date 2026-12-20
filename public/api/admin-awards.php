<?php
/**
 * Admin PV awards CRUD + recent grants.
 * GET  — list awards and recent grants
 * POST — save / delete (multipart supported for image)
 */
require __DIR__ . '/bootstrap.php';

$admin = require_user('admin');
$pdo = db();
try {
    ensure_pv_awards_schema($pdo);
} catch (Throwable $e) {
    $code = $e->getMessage();
    $hint = str_starts_with($code, 'SCHEMA_')
        ? ' Run: php database/migrations/migrate_pv_awards.php --apply --i-understand-ddl'
        : '';
    json_out(['ok' => false, 'error' => 'Awards schema is not ready (' . $code . ').' . $hint], 503);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $awards = $pdo->query(
            "SELECT id, title, description, left_pv_required, right_pv_required, cash_amount,
                    material_prize, image_path, sort_order, status, created_at, updated_at
             FROM pv_awards
             ORDER BY sort_order ASC, left_pv_required ASC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => 'Could not load awards.'], 500);
    }

    $list = [];
    foreach ($awards as $row) {
        $list[] = [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'description' => (string) ($row['description'] ?? ''),
            'leftPvRequired' => (int) $row['left_pv_required'],
            'rightPvRequired' => (int) $row['right_pv_required'],
            'cashAmount' => round((float) $row['cash_amount'], 2),
            'materialPrize' => (string) ($row['material_prize'] ?? ''),
            'imagePath' => (string) ($row['image_path'] ?? ''),
            'imageUrl' => award_image_public_url($row['image_path'] ?? ''),
            'sortOrder' => (int) $row['sort_order'],
            'status' => (string) $row['status'],
            'createdAt' => (string) ($row['created_at'] ?? ''),
            'updatedAt' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    $grants = [];
    try {
        $hasMonthly = has_monthly_awards_schema($pdo);
        $extraSelect = $hasMonthly ? ', g.period_ym, g.qualifying_pv, g.reward_type, g.reward_value, g.approval_status, g.delivered_at, g.paid_at' : '';
        $rows = $pdo->query(
            "SELECT g.id, g.award_id, g.user_id, g.cash_amount, g.material_prize, g.granted_at{$extraSelect},
                    a.title AS award_title,
                    u.username, u.member_code, u.first_name, u.last_name
             FROM pv_award_grants g
             LEFT JOIN pv_awards a ON a.id = g.award_id
             LEFT JOIN users u ON u.id = g.user_id
             ORDER BY g.id DESC
             LIMIT 40"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $name = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
            $grants[] = [
                'id' => (int) $row['id'],
                'awardId' => (int) $row['award_id'],
                'awardTitle' => (string) ($row['award_title'] ?? ''),
                'userId' => (int) $row['user_id'],
                'member' => $name !== '' ? $name : (string) ($row['username'] ?? ''),
                'memberCode' => (string) ($row['member_code'] ?? ''),
                'periodYm' => (string) ($row['period_ym'] ?? ''),
                'qualifyingPv' => (int) ($row['qualifying_pv'] ?? 0),
                'rewardType' => (string) ($row['reward_type'] ?? 'cash'),
                'rewardValue' => round((float) ($row['reward_value'] ?? $row['cash_amount'] ?? 0), 2),
                'cashAmount' => round((float) $row['cash_amount'], 2),
                'materialPrize' => (string) ($row['material_prize'] ?? ''),
                'approvalStatus' => (string) ($row['approval_status'] ?? 'pending'),
                'deliveredAt' => (string) ($row['delivered_at'] ?? ''),
                'paidAt' => (string) ($row['paid_at'] ?? ''),
                'grantedAt' => (string) ($row['granted_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        $grants = [];
    }

    $activeCount = 0;
    foreach ($list as $item) {
        if ($item['status'] === 'active') {
            $activeCount++;
        }
    }

    json_out([
        'ok' => true,
        'awards' => $list,
        'grants' => $grants,
        'stats' => [
            'activeAwards' => $activeCount,
            'totalAwards' => count($list),
            'recentGrants' => count($grants),
        ],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use GET or POST.'], 405);
}

$body = request_body();
// multipart forms often land in $_POST
if ($body === [] && !empty($_POST)) {
    $body = $_POST;
}
$action = strtolower(trim((string) ($body['action'] ?? 'save')));

if ($action === 'update_grant_status') {
    if (!has_monthly_awards_schema($pdo)) {
        json_out(['ok' => false, 'error' => 'Monthly awards schema has not been migrated yet.'], 503);
    }
    $grantId = (int) ($body['grantId'] ?? 0);
    $newStatus = strtolower(trim((string) ($body['approvalStatus'] ?? '')));
    $notes = trim((string) ($body['notes'] ?? ''));
    if ($grantId < 1 || !in_array($newStatus, ['approved', 'delivered', 'paid'], true)) {
        json_out(['ok' => false, 'error' => 'Choose a valid grant and status (approved, delivered, or paid).'], 422);
    }

    $pdo->beginTransaction();
    try {
        $gStmt = $pdo->prepare('SELECT * FROM pv_award_grants WHERE id = ? LIMIT 1 FOR UPDATE');
        $gStmt->execute([$grantId]);
        $grant = $gStmt->fetch(PDO::FETCH_ASSOC);
        if (!$grant) {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => 'Award grant not found.'], 404);
        }
        $prevStatus = (string) ($grant['approval_status'] ?? 'pending');
        $rType = (string) ($grant['reward_type'] ?? 'cash');

        if ($newStatus === 'paid' && $rType === 'physical') {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => 'Physical rewards cannot be paid as cash. Mark them as approved or delivered instead.'], 422);
        }
        if ($prevStatus === 'paid') {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => 'This cash award has already been paid.'], 422);
        }

        if ($newStatus === 'approved') {
            $pdo->prepare("UPDATE pv_award_grants SET approval_status = 'approved', approved_by = ?, approved_at = NOW(), notes = ? WHERE id = ?")
                ->execute([(int) $admin['id'], $notes !== '' ? $notes : null, $grantId]);
        } elseif ($newStatus === 'delivered') {
            $pdo->prepare("UPDATE pv_award_grants SET approval_status = 'delivered', approved_by = COALESCE(approved_by, ?), approved_at = COALESCE(approved_at, NOW()), delivered_at = NOW(), notes = ? WHERE id = ?")
                ->execute([(int) $admin['id'], $notes !== '' ? $notes : null, $grantId]);
        } elseif ($newStatus === 'paid') {
            $cashVal = round((float) ($grant['cash_amount'] > 0 ? $grant['cash_amount'] : $grant['reward_value']), 2);
            $userId = (int) $grant['user_id'];
            if ($cashVal > 0) {
                $wLock = $pdo->prepare('SELECT user_id FROM wallets WHERE user_id = ? FOR UPDATE');
                $wLock->execute([$userId]);
                if (!$wLock->fetch(PDO::FETCH_ASSOC)) {
                    throw new RuntimeException('AWARD_WALLET_MISSING');
                }
                $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?')
                    ->execute([$cashVal, $userId]);
                $pdo->prepare(
                    "INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
                     VALUES (?, ?, 'Award', ?, 0, ?, 'Paid', CURDATE())"
                )->execute([$userId, 'Wealth Award #' . (int) $grant['award_id'], 'Wealth Award', $cashVal]);
                $ref = sprintf('ZGV-AWD-PAY-%d-%d', $grantId, $userId);
                $pdo->prepare(
                    "INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, 'Commission', ?, ?, 'Paid', CURDATE())"
                )->execute([$userId, $ref, 'Wealth award cash payout #' . $grantId, $cashVal]);
            }
            $pdo->prepare("UPDATE pv_award_grants SET approval_status = 'paid', approved_by = COALESCE(approved_by, ?), approved_at = COALESCE(approved_at, NOW()), paid_at = NOW(), notes = ? WHERE id = ?")
                ->execute([(int) $admin['id'], $notes !== '' ? $notes : null, $grantId]);
        }

        log_compensation_audit($pdo, (int) $admin['id'], 'award_grant.status', (string) $grantId, ['approval_status' => $prevStatus], ['approval_status' => $newStatus, 'notes' => $notes]);
        $pdo->commit();
        json_out(['ok' => true, 'grantId' => $grantId, 'approvalStatus' => $newStatus]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_out(['ok' => false, 'error' => 'Could not update award grant: ' . $e->getMessage()], 500);
    }
}

if ($action === 'delete') {
    $id = (int) ($body['id'] ?? 0);
    if ($id < 1) {
        json_out(['ok' => false, 'error' => 'Choose an award to delete.'], 422);
    }
    $imgStmt = $pdo->prepare('SELECT image_path FROM pv_awards WHERE id = ?');
    $imgStmt->execute([$id]);
    $oldImage = $imgStmt->fetchColumn();
    $gc = $pdo->prepare('SELECT COUNT(*) FROM pv_award_grants WHERE award_id = ?');
    $gc->execute([$id]);
    $grantCount = (int) $gc->fetchColumn();
    if ($grantCount > 0) {
        $pdo->prepare("UPDATE pv_awards SET status = 'inactive' WHERE id = ?")->execute([$id]);
        json_out(['ok' => true, 'deactivated' => true]);
    }
    $pdo->prepare('DELETE FROM pv_awards WHERE id = ?')->execute([$id]);
    if ($oldImage) {
        delete_award_image_file((string) $oldImage);
    }
    json_out(['ok' => true, 'deleted' => true]);
}

$id = (int) ($body['id'] ?? 0);
$title = trim((string) ($body['title'] ?? ''));
$description = trim((string) ($body['description'] ?? ''));
$leftPv = max(0, (int) ($body['leftPvRequired'] ?? $body['left_pv_required'] ?? 0));
$rightPv = max(0, (int) ($body['rightPvRequired'] ?? $body['right_pv_required'] ?? 0));
$cashAmount = round((float) ($body['cashAmount'] ?? $body['cash_amount'] ?? 0), 2);
$material = trim((string) ($body['materialPrize'] ?? $body['material_prize'] ?? ''));
$sortOrder = (int) ($body['sortOrder'] ?? $body['sort_order'] ?? 0);
$status = strtolower(trim((string) ($body['status'] ?? 'active')));
$removeImage = in_array($body['removeImage'] ?? '0', [1, '1', true, 'true', 'on', 'yes'], true);

if ($title === '' || mb_strlen($title) > 120) {
    json_out(['ok' => false, 'error' => 'Enter an award title (max 120 characters).'], 422);
}
if ($leftPv < 1 && $rightPv < 1) {
    json_out(['ok' => false, 'error' => 'Set left and/or right PV required (at least one must be greater than 0).'], 422);
}
if ($cashAmount < 0) {
    json_out(['ok' => false, 'error' => 'Cash amount cannot be negative.'], 422);
}
if ($cashAmount <= 0 && $material === '') {
    json_out(['ok' => false, 'error' => 'Provide a cash amount and/or a material prize.'], 422);
}
if (!in_array($status, ['active', 'inactive'], true)) {
    $status = 'active';
}
if (mb_strlen($description) > 4000) {
    json_out(['ok' => false, 'error' => 'Description is too long.'], 422);
}
if (mb_strlen($material) > 4000) {
    json_out(['ok' => false, 'error' => 'Material prize text is too long.'], 422);
}

$currentImage = '';
if ($id > 0) {
    $cur = $pdo->prepare('SELECT image_path FROM pv_awards WHERE id = ?');
    $cur->execute([$id]);
    $found = $cur->fetch();
    if (!$found) {
        json_out(['ok' => false, 'error' => 'Award not found.'], 404);
    }
    $currentImage = (string) ($found['image_path'] ?? '');
}

$imagePath = $currentImage;
try {
    if ($removeImage && empty($_FILES['image']['name'])) {
        delete_award_image_file($currentImage);
        $imagePath = '';
    } elseif (!empty($_FILES['image']) && is_array($_FILES['image'])) {
        $imagePath = store_award_image_upload($_FILES['image'], $currentImage ?: null);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 422);
}

try {
    if ($id > 0) {
        $pdo->prepare(
            'UPDATE pv_awards
             SET title = ?, description = ?, left_pv_required = ?, right_pv_required = ?,
                 cash_amount = ?, material_prize = ?, image_path = ?, sort_order = ?, status = ?
             WHERE id = ?'
        )->execute([
            $title,
            $description,
            $leftPv,
            $rightPv,
            $cashAmount,
            $material,
            $imagePath !== '' ? $imagePath : null,
            $sortOrder,
            $status,
            $id,
        ]);
        json_out([
            'ok' => true,
            'id' => $id,
            'created' => false,
            'imageUrl' => award_image_public_url($imagePath),
        ]);
    }

    $pdo->prepare(
        'INSERT INTO pv_awards
            (title, description, left_pv_required, right_pv_required, cash_amount, material_prize, image_path, sort_order, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $title,
        $description,
        $leftPv,
        $rightPv,
        $cashAmount,
        $material,
        $imagePath !== '' ? $imagePath : null,
        $sortOrder,
        $status,
    ]);

    json_out([
        'ok' => true,
        'id' => (int) $pdo->lastInsertId(),
        'created' => true,
        'imageUrl' => award_image_public_url($imagePath),
    ]);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Could not save award: ' . $e->getMessage()], 500);
}
