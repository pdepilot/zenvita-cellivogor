<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$actor = require_user();
$pdo = db();
if (!has_multi_account_schema($pdo)) {
    json_out(['ok' => false, 'error' => 'Multi-account primary designation migration has not been run yet.'], 503);
}

$body = request_body();
$targetId = (int) ($body['targetUserId'] ?? 0);
$memberCode = trim((string) ($body['memberCode'] ?? ''));

if ($targetId < 1 && $memberCode !== '') {
    $lookup = $pdo->prepare("SELECT id FROM users WHERE member_code = ? AND role = 'member' LIMIT 1");
    $lookup->execute([$memberCode]);
    $targetId = (int) ($lookup->fetchColumn() ?: 0);
}
if ($targetId < 1) {
    json_out(['ok' => false, 'error' => 'Choose a valid member account to designate as Primary.'], 422);
}

if (($actor['role'] ?? '') !== 'admin') {
    if (($actor['role'] ?? '') !== 'member') {
        json_out(['ok' => false, 'error' => 'Not authorized.'], 403);
    }
    $targetStmt = $pdo->prepare("SELECT id, email, role FROM users WHERE id = ? AND role = 'member' LIMIT 1");
    $targetStmt->execute([$targetId]);
    $targetRow = $targetStmt->fetch(PDO::FETCH_ASSOC);
    if (!$targetRow) {
        json_out(['ok' => false, 'error' => 'Account not found.'], 404);
    }
    $actorEmail = normalize_account_email($actor['email'] ?? '');
    $targetEmail = normalize_account_email($targetRow['email'] ?? '');
    if ($actorEmail === '' || $actorEmail !== $targetEmail) {
        json_out(['ok' => false, 'error' => 'You can only designate a Primary Account within your own email group.'], 403);
    }
}

try {
    $primary = set_primary_account_for_email($pdo, $targetId);
} catch (RuntimeException $e) {
    $map = [
        'MEMBER_NOT_FOUND' => ['Account not found.', 404],
        'ACCOUNT_SUSPENDED' => ['A suspended account cannot be designated as Primary.', 422],
        'EMAIL_REQUIRED' => ['Account must have an email address.', 422],
    ];
    $err = $map[$e->getMessage()] ?? ['Could not update Primary Account.', 422];
    json_out(['ok' => false, 'error' => $err[0]], $err[1]);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Could not update Primary Account.'], 500);
}

json_out([
    'ok' => true,
    'primaryAccount' => [
        'id' => (int) $primary['id'],
        'memberCode' => (string) ($primary['member_code'] ?? ''),
        'username' => (string) ($primary['username'] ?? ''),
        'email' => (string) ($primary['email'] ?? ''),
    ],
]);
