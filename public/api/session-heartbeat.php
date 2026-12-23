<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$user = require_user();
touch_session_activity();

json_out([
    'ok' => true,
    'role' => (string) ($user['role'] ?? ''),
    'timeoutSeconds' => SESSION_INACTIVITY_TIMEOUT,
    'lastActivity' => (int) ($_SESSION['last_activity'] ?? time()),
]);
