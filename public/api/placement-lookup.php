<?php
require __DIR__ . '/bootstrap.php';

$code = trim((string) ($_GET['code'] ?? $_POST['code'] ?? ''));
if ($code === '') {
    $body = request_body();
    $code = trim((string) ($body['code'] ?? ''));
}

if ($code === '') {
    json_out(['ok' => false, 'error' => 'Enter a Placement ID or username.'], 422);
}

$pdo = db();
$stmt = $pdo->prepare(
    "SELECT id, member_code, username, first_name, last_name, status
     FROM users
     WHERE (member_code = ? OR username = ?) AND role = 'member'
     LIMIT 1"
);
$stmt->execute([$code, $code]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    json_out(['ok' => false, 'error' => 'Placement ID not found.'], 404);
}
if (($row['status'] ?? '') !== 'active') {
    json_out(['ok' => false, 'error' => 'That placement account is inactive or suspended.'], 422);
}

$childStmt = $pdo->prepare('SELECT binary_side FROM users WHERE parent_id = ?');
$childStmt->execute([(int) $row['id']]);
$sides = $childStmt->fetchAll(PDO::FETCH_COLUMN);

$fullName = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));

json_out([
    'ok' => true,
    'memberCode' => (string) ($row['member_code'] ?: $row['username']),
    'username' => (string) $row['username'],
    'name' => $fullName !== '' ? $fullName : (string) $row['username'],
    'leftOpen' => !in_array('left', $sides, true),
    'rightOpen' => !in_array('right', $sides, true),
]);
