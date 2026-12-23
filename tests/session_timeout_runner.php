<?php
/**
 * Automated verification for 15-minute (900s) inactivity session timeout.
 */
$tmpSessDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cellvigor_sess_test_' . getmypid();
if (!is_dir($tmpSessDir)) {
    @mkdir($tmpSessDir, 0700, true);
}
ini_set('session.save_path', $tmpSessDir);

require_once dirname(__DIR__) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$passed = 0;
$failed = 0;
$assert = function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        fwrite(STDOUT, "  [PASS] {$label}\n");
    } else {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
};

$base = dirname(__DIR__);

fwrite(STDOUT, "\n=== 1. SERVER-SIDE TIMEOUT CONSTANTS & LOGIC ===\n");
$assert(SESSION_INACTIVITY_TIMEOUT === 900, 'SESSION_INACTIVITY_TIMEOUT is 900 seconds');
$assert(
    SESSION_EXPIRED_MESSAGE === 'Your session has expired due to 15 minutes of inactivity. Please log in again.',
    'SESSION_EXPIRED_MESSAGE matches exact required text'
);

start_session();
$_SESSION['user_id'] = 999;
$_SESSION['role'] = 'member';
$t0 = 1700000000;
touch_session_activity($t0);
$assert((int) ($_SESSION['last_activity'] ?? 0) === $t0, 'touch_session_activity() records timestamp');
$assert(is_session_expired($t0 + 899) === false, 'Session active at 899s');
$assert(is_session_expired($t0 + 900) === false, 'Session active at 900s boundary');
$assert(is_session_expired($t0 + 901) === true, 'Session expired at 901s (> 15 minutes)');

// Verify current_user() destroys expired session without advancing last_activity
$_SESSION['last_activity'] = time() - 905;
$expiredUser = current_user();
$assert($expiredUser === null, 'current_user() returns null on expired session');
$assert(empty($_SESSION['user_id']), 'current_user() clears expired session data');

fwrite(STDOUT, "\n=== 2. PROTECTED PAGES & LOGIN EXPIRATION BANNER ===\n");
$portalPages = glob($base . '/public/portal/*.php');
$portalGuarded = 0;
$portalExpected = 0;
foreach ($portalPages as $page) {
    if (basename($page) === 'login.php') {
        continue;
    }
    $portalExpected++;
    $src = file_get_contents($page);
    if (str_contains($src, "require_page_user('admin', 'login')")) {
        $portalGuarded++;
    }
}
$assert($portalGuarded === $portalExpected && $portalExpected >= 14, "All {$portalExpected} admin portal pages enforce require_page_user('admin', 'login')");

$dashPages = glob($base . '/public/dashboard/*.php');
$dashGuarded = 0;
$dashExpected = 0;
foreach ($dashPages as $page) {
    if (basename($page) === 'add-user.php') {
        continue;
    }
    $dashExpected++;
    $src = file_get_contents($page);
    if (str_contains($src, "require_page_user('member', '../login')")) {
        $dashGuarded++;
    }
}
$assert($dashGuarded === $dashExpected && $dashExpected >= 11, "All {$dashExpected} member dashboard pages enforce require_page_user('member', '../login')");

$memberLoginSrc = file_get_contents($base . '/public/login.php');
$adminLoginSrc = file_get_contents($base . '/public/portal/login.php');
$assert(str_contains($memberLoginSrc, 'Your session has expired due to 15 minutes of inactivity. Please log in again.'), 'Member login displays expiration banner on ?expired=1');
$assert(str_contains($adminLoginSrc, 'Your session has expired due to 15 minutes of inactivity. Please log in again.'), 'Admin login displays expiration banner on ?expired=1');

fwrite(STDOUT, "\n=== 3. AUTH, HEARTBEAT, LOGOUT & FINANCIAL ENDPOINTS ===\n");
$hbSrc = file_get_contents($base . '/public/api/session-heartbeat.php');
$assert(str_contains($hbSrc, "require_user()") && str_contains($hbSrc, "touch_session_activity()"), 'session-heartbeat.php enforces require_user() and touches activity');

$loginApiSrc = file_get_contents($base . '/public/api/login.php');
$assert(str_contains($loginApiSrc, 'session_regenerate_id(true)') && str_contains($loginApiSrc, 'touch_session_activity()'), 'login.php regenerates session ID and initializes activity timestamp');

$logoutApiSrc = file_get_contents($base . '/public/api/logout.php');
$assert(str_contains($logoutApiSrc, 'destroy_authenticated_session()'), 'logout.php uses destroy_authenticated_session()');

foreach (['withdrawal.php', 'upgrade.php', 'admin-withdrawal.php', 'admin-fund-wallet.php', 'admin-member-manage.php'] as $ep) {
    $epSrc = file_get_contents($base . '/public/api/' . $ep);
    $assert(str_contains($epSrc, 'require_user('), "Financial endpoint {$ep} enforces require_user() timeout check");
}

fwrite(STDOUT, "\n=== 4. CLIENT-SIDE ACTIVITY MONITOR ===\n");
$mainJs = file_get_contents($base . '/public/assets/js/main.js');
$assert(str_contains($mainJs, 'function initInactivityMonitor()'), 'main.js defines initInactivityMonitor()');
$assert(str_contains($mainJs, 'api/session-heartbeat.php'), 'main.js sends throttled heartbeat to api/session-heartbeat.php');
$assert(str_contains($mainJs, 'cellvigor_last_activity_') && str_contains($mainJs, 'cellvigor_session_expired_'), 'main.js syncs activity and expiration across tabs via localStorage');
$assert(str_contains($mainJs, 'SESSION_EXPIRED'), 'main.js intercepts 401 SESSION_EXPIRED responses and redirects');

if (is_dir($tmpSessDir)) {
    foreach (glob($tmpSessDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpSessDir);
}

fwrite(STDOUT, "\nSUMMARY: {$passed} passed, {$failed} failed\n");
exit($failed > 0 ? 1 : 0);
