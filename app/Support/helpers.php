<?php

/**
 * Core PHP application helpers (not Laravel).
 * Loaded via bootstrap/app.php and public/api/bootstrap.php.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__, 2));
}

$config = require BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/app/Services/Mailer.php';

/**
 * Environments that may enable debug / runtime DDL when explicitly configured.
 */
function app_dev_like_environments(): array
{
    return ['local', 'development', 'dev', 'testing'];
}

function normalize_app_env(string $env): string
{
    $env = strtolower(trim($env));
    if ($env === '') {
        return 'production';
    }
    $allowed = ['local', 'development', 'dev', 'testing', 'staging', 'production'];
    if (!in_array($env, $allowed, true)) {
        return 'production';
    }
    return $env;
}

function app_env_is_production_like(string $env): bool
{
    return !in_array(normalize_app_env($env), app_dev_like_environments(), true);
}

/**
 * Pure config resolver (unit-testable). Does not read files or the process environment itself.
 *
 * @param array<string,mixed> $fileConfig   From config/app.php
 * @param array<string,mixed>|null $localConfig From config/app.local.php when present
 * @param array<string,string|bool|null> $envVars Keys: ZENVITA_APP_ENV, ZENVITA_APP_DEBUG, ZENVITA_ALLOW_RUNTIME_DDL
 * @return array<string,mixed>
 */
function resolve_app_config(array $fileConfig, ?array $localConfig, array $envVars = []): array
{
    $defaults = [
        'name' => 'Zenvita Green City',
        'env' => 'production',
        'debug' => false,
        'url' => '',
        'allow_runtime_ddl' => false,
    ];
    $merged = array_merge($defaults, $fileConfig);
    if (is_array($localConfig)) {
        $merged = array_merge($merged, $localConfig);
    }

    if (array_key_exists('ZENVITA_APP_ENV', $envVars) && $envVars['ZENVITA_APP_ENV'] !== null && $envVars['ZENVITA_APP_ENV'] !== '') {
        $merged['env'] = (string) $envVars['ZENVITA_APP_ENV'];
    }
    if (array_key_exists('ZENVITA_APP_DEBUG', $envVars) && $envVars['ZENVITA_APP_DEBUG'] !== null && $envVars['ZENVITA_APP_DEBUG'] !== '') {
        $merged['debug'] = filter_var($envVars['ZENVITA_APP_DEBUG'], FILTER_VALIDATE_BOOLEAN);
    }
    if (array_key_exists('ZENVITA_ALLOW_RUNTIME_DDL', $envVars) && $envVars['ZENVITA_ALLOW_RUNTIME_DDL'] !== null && $envVars['ZENVITA_ALLOW_RUNTIME_DDL'] !== '') {
        $merged['allow_runtime_ddl'] = filter_var($envVars['ZENVITA_ALLOW_RUNTIME_DDL'], FILTER_VALIDATE_BOOLEAN);
    }

    $merged['env'] = normalize_app_env((string) ($merged['env'] ?? 'production'));
    $merged['debug'] = (bool) ($merged['debug'] ?? false);
    $merged['allow_runtime_ddl'] = (bool) ($merged['allow_runtime_ddl'] ?? false);

    // Hard locks: production-like environments never get runtime DDL or debug,
    // even if an env var or local file mistakenly requests them.
    if (app_env_is_production_like((string) $merged['env'])) {
        $merged['allow_runtime_ddl'] = false;
        $merged['debug'] = false;
    }

    return $merged;
}

function load_app_config_from_disk(): array
{
    $file = [];
    $path = BASE_PATH . '/config/app.php';
    if (is_file($path)) {
        $loaded = require $path;
        if (is_array($loaded)) {
            $file = $loaded;
        }
    }
    $local = null;
    $localPath = BASE_PATH . '/config/app.local.php';
    if (is_file($localPath)) {
        $loadedLocal = require $localPath;
        if (is_array($loadedLocal)) {
            $local = $loadedLocal;
        }
    }
    $envVars = [];
    foreach (['ZENVITA_APP_ENV', 'ZENVITA_APP_DEBUG', 'ZENVITA_ALLOW_RUNTIME_DDL'] as $key) {
        $val = getenv($key);
        if ($val !== false) {
            $envVars[$key] = $val;
        }
    }
    return resolve_app_config($file, $local, $envVars);
}

function app_settings(bool $reload = false): array
{
    static $app = null;
    if (isset($GLOBALS['__zenvita_app_settings_override']) && is_array($GLOBALS['__zenvita_app_settings_override'])) {
        return $GLOBALS['__zenvita_app_settings_override'];
    }
    if ($reload) {
        $app = null;
    }
    if (!is_array($app)) {
        $app = load_app_config_from_disk();
    }
    return $app;
}

/** @internal tests only ? bypasses disk/env loader. */
function app_settings_set_for_tests(array $config): void
{
    $GLOBALS['__zenvita_app_settings_override'] = resolve_app_config($config, null, []);
}

function app_settings_clear_test_override(): void
{
    unset($GLOBALS['__zenvita_app_settings_override']);
    app_settings(true);
}

/**
 * Runtime CREATE/ALTER is allowed only for explicit local/dev/testing config.
 * Production-like environments NEVER allow runtime DDL.
 */
function app_allows_runtime_ddl(): bool
{
    $app = app_settings();
    $env = normalize_app_env((string) ($app['env'] ?? 'production'));
    if (app_env_is_production_like($env)) {
        return false;
    }
    return !empty($app['allow_runtime_ddl']);
}

function app_debug(): bool
{
    $app = app_settings();
    $env = normalize_app_env((string) ($app['env'] ?? 'production'));
    if (app_env_is_production_like($env)) {
        return false;
    }
    return !empty($app['debug']);
}

function app_env(): string
{
    return normalize_app_env((string) (app_settings()['env'] ?? 'production'));
}

function schema_missing(string $code, string $detail = ''): void
{
    payment_audit_log('schema.missing', [
        'outcome' => 'missing',
        'error_code' => $code,
        'detail' => $detail !== '' ? $detail : null,
    ]);
    throw new RuntimeException($code);
}

/**
 * Run DDL only when local runtime DDL is enabled; otherwise fail safely.
 */
function apply_runtime_ddl(string $missingCode, callable $ddl): void
{
    if (!app_allows_runtime_ddl()) {
        schema_missing($missingCode, 'Runtime DDL is disabled for this environment.');
    }
    $ddl();
}

function db(): PDO
{
    static $pdo = null;
    static $boundName = null;
    global $config;
    $name = getenv('ZENVITA_DB_NAME') ?: (string) ($config['name'] ?? '');
    if ($pdo instanceof PDO && $boundName === $name) {
        return $pdo;
    }
    $pdo = new PDO(
        'mysql:host=' . $config['host'] . ';dbname=' . $name . ';charset=utf8mb4',
        $config['user'],
        $config['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    $boundName = $name;
    return $pdo;
}

const SESSION_INACTIVITY_TIMEOUT = 900;
const SESSION_EXPIRED_MESSAGE = 'Your session has expired due to 15 minutes of inactivity. Please log in again.';

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        if (!headers_sent()) {
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.use_only_cookies', '1');
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => is_https_request(),
            ]);
        }
        session_start();
    }
}

function destroy_authenticated_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        start_session();
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?? '/',
            'domain' => $params['domain'] ?? '',
            'secure' => (bool) ($params['secure'] ?? is_https_request()),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function is_session_expired(?int $now = null): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $now = $now ?? time();
    $lastActivity = isset($_SESSION['last_activity']) ? (int) $_SESSION['last_activity'] : 0;
    if ($lastActivity > 0 && ($now - $lastActivity) > SESSION_INACTIVITY_TIMEOUT) {
        return true;
    }
    return false;
}

function touch_session_activity(?int $now = null): void
{
    if (session_status() === PHP_SESSION_ACTIVE || !empty($_SESSION['user_id'])) {
        $_SESSION['last_activity'] = $now ?? time();
    }
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        $json = json_encode([
            'ok' => false,
            'error' => 'Response encoding failed.',
        ]);
    }
    echo $json;
    exit;
}

function request_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (is_array($data)) {
        return $data;
    }
    return $_POST;
}

function ensure_package_description_column(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    $col = $pdo->query("SHOW COLUMNS FROM packages LIKE 'description'")->fetch();
    if (!$col) {
        apply_runtime_ddl('SCHEMA_PACKAGE_DESCRIPTION_MISSING', static function () use ($pdo): void {
        $pdo->exec("ALTER TABLE packages ADD COLUMN description TEXT NOT NULL DEFAULT '' AFTER name");
        });
    }
    $done = true;
}

/**
 * Payment columns for member product orders (Paystack).
 * Existing bookings (pre-payment gate) are marked paid so stores keep them.
 */
function ensure_order_payment_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    $exists = $pdo->query("SHOW TABLES LIKE 'orders'")->fetch();
    if (!$exists) {
        $done = true;
        return;
    }
    $cols = $pdo->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
    $needCols = ['payment_status', 'payment_reference', 'paystack_reference', 'paid_amount', 'paid_at'];
    $missingCols = array_values(array_filter($needCols, static fn ($c) => !in_array($c, $cols, true)));
    $indexes = $pdo->query('SHOW INDEX FROM orders')->fetchAll(PDO::FETCH_ASSOC);
    $indexNames = [];
    foreach ($indexes as $idx) {
        $indexNames[(string) $idx['Key_name']] = true;
    }
    $missingIdx = [];
    if (empty($indexNames['uq_orders_payment_reference'])) {
        $missingIdx[] = 'uq_orders_payment_reference';
    }
    if (empty($indexNames['uq_orders_paystack_reference'])) {
        $missingIdx[] = 'uq_orders_paystack_reference';
    }

    if ($missingCols !== [] || $missingIdx !== []) {
        apply_runtime_ddl('SCHEMA_ORDER_PAYMENT_MISSING', static function () use ($pdo, $cols, $indexNames): void {
            if (!in_array('payment_status', $cols, true)) {
                $pdo->exec(
                    "ALTER TABLE orders
                     ADD COLUMN payment_status ENUM('unpaid','pending','paid','failed') NOT NULL DEFAULT 'unpaid'
                     AFTER status"
                );
                $cols[] = 'payment_status';
            }
            if (!in_array('payment_reference', $cols, true)) {
                $pdo->exec('ALTER TABLE orders ADD COLUMN payment_reference VARCHAR(64) NULL DEFAULT NULL AFTER payment_status');
            }
            if (!in_array('paystack_reference', $cols, true)) {
                $pdo->exec('ALTER TABLE orders ADD COLUMN paystack_reference VARCHAR(64) NULL DEFAULT NULL AFTER payment_reference');
            }
            if (!in_array('paid_amount', $cols, true)) {
                $pdo->exec('ALTER TABLE orders ADD COLUMN paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER paystack_reference');
            }
            if (!in_array('paid_at', $cols, true)) {
                $pdo->exec('ALTER TABLE orders ADD COLUMN paid_at DATETIME NULL DEFAULT NULL AFTER paid_amount');
            }
            // Never silently convert unpaid orders to paid when adding columns.
            if (empty($indexNames['uq_orders_payment_reference'])) {
                $pdo->exec('ALTER TABLE orders ADD UNIQUE KEY uq_orders_payment_reference (payment_reference)');
            }
            if (empty($indexNames['uq_orders_paystack_reference'])) {
                $pdo->exec('ALTER TABLE orders ADD UNIQUE KEY uq_orders_paystack_reference (paystack_reference)');
            }
        });
    }

    $notifExists = $pdo->query("SHOW TABLES LIKE 'order_notifications'")->fetch();
    if ($notifExists) {
        $nIndexes = $pdo->query('SHOW INDEX FROM order_notifications')->fetchAll(PDO::FETCH_ASSOC);
        $nNames = [];
        foreach ($nIndexes as $idx) {
            $nNames[(string) $idx['Key_name']] = true;
        }
        if (empty($nNames['uq_order_notifications_order'])) {
            $dup = (int) $pdo->query(
                'SELECT COUNT(*) FROM (
                    SELECT order_id FROM order_notifications GROUP BY order_id HAVING COUNT(*) > 1
                 ) d'
            )->fetchColumn();
            if ($dup === 0) {
                apply_runtime_ddl('SCHEMA_ORDER_NOTIFICATIONS_INDEX_MISSING', static function () use ($pdo): void {
                    $pdo->exec('ALTER TABLE order_notifications ADD UNIQUE KEY uq_order_notifications_order (order_id)');
                });
            }
        }
    }

    $done = true;
}

function ensure_product_landing_columns(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    $cols = $pdo->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
    $need = ['features', 'sort_order', 'show_on_landing', 'image_path'];
    $missing = array_values(array_filter($need, static fn ($c) => !in_array($c, $cols, true)));
    $landingExists = (bool) $pdo->query("SHOW TABLES LIKE 'landing_features'")->fetch();
    if ($missing !== [] || !$landingExists) {
        apply_runtime_ddl('SCHEMA_PRODUCT_LANDING_MISSING', static function () use ($pdo, $cols, $landingExists): void {
    if (!in_array('features', $cols, true)) {
        $pdo->exec("ALTER TABLE products ADD COLUMN features TEXT NOT NULL DEFAULT '[]' AFTER description");
    }
    if (!in_array('sort_order', $cols, true)) {
        $pdo->exec('ALTER TABLE products ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER status');
    }
    if (!in_array('show_on_landing', $cols, true)) {
        $pdo->exec("ALTER TABLE products ADD COLUMN show_on_landing TINYINT(1) NOT NULL DEFAULT 1 AFTER sort_order");
    }
    if (!in_array('image_path', $cols, true)) {
        $pdo->exec('ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL DEFAULT NULL AFTER description');
    }
            if (!$landingExists) {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS landing_features (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(160) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
            }
        });
    }
    $done = true;
}

function ensure_smtp_settings(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    if (app_allows_runtime_ddl()) {
    try {
        $pdo->exec('ALTER TABLE settings MODIFY setting_value TEXT NOT NULL');
    } catch (Throwable $e) {
        // Column may already be TEXT or migration may lack privilege; ignore.
        }
    }
    // Hostinger webmail SMTP defaults
    $defaults = [
        'smtp_host' => 'smtp.hostinger.com',
        'smtp_port' => '465',
        'smtp_encryption' => 'ssl',
        'smtp_username' => '',
        'smtp_password' => '',
        'smtp_from_email' => '',
        'smtp_from_name' => 'Cellvigor Biorevive LTD',
        'smtp_provider' => 'hostinger',
    ];
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_key = setting_key'
    );
    foreach ($defaults as $key => $value) {
        $stmt->execute([$key, $value]);
    }
    // If host was never filled in, apply Hostinger defaults.
    $pdo->exec(
        "UPDATE settings SET setting_value = 'smtp.hostinger.com'
         WHERE setting_key = 'smtp_host' AND TRIM(setting_value) = ''"
    );
    $pdo->exec(
        "UPDATE settings SET setting_value = '465'
         WHERE setting_key = 'smtp_port' AND TRIM(setting_value) = ''"
    );
    $pdo->exec(
        "UPDATE settings SET setting_value = 'ssl'
         WHERE setting_key = 'smtp_encryption' AND TRIM(setting_value) = ''"
    );
    $done = true;
}

function product_image_public_url(?string $imagePath): string
{
    $imagePath = trim((string) $imagePath);
    if ($imagePath === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $imagePath)) {
        return $imagePath;
    }
    return 'assets/' . ltrim(str_replace('\\', '/', $imagePath), '/');
}

function product_uploads_dir(): string
{
    $dir = BASE_PATH . '/public/assets/uploads/products';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function store_product_image_upload(array $file, ?string $oldPath = null): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return (string) ($oldPath ?? '');
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Invalid uploaded image.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > 3 * 1024 * 1024) {
        throw new RuntimeException('Image must be between 1 byte and 3 MB.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp) ?: '';
    $map = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    if (!isset($map[$mime])) {
        throw new RuntimeException('Use a JPG, PNG, WEBP, or GIF image.');
    }
    $name = 'product_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $map[$mime];
    $dest = product_uploads_dir() . DIRECTORY_SEPARATOR . $name;
    if (!move_uploaded_file($tmp, $dest)) {
        throw new RuntimeException('Could not save the uploaded image.');
    }
    if ($oldPath) {
        delete_product_image_file($oldPath);
    }
    return 'uploads/products/' . $name;
}

function delete_product_image_file(?string $imagePath): void
{
    $imagePath = trim((string) $imagePath);
    if ($imagePath === '' || preg_match('#^https?://#i', $imagePath)) {
        return;
    }
    $full = BASE_PATH . '/public/assets/' . ltrim(str_replace('\\', '/', $imagePath), '/');
    $root = realpath(BASE_PATH . '/public/assets/uploads/products');
    $real = realpath($full);
    if ($root && $real && str_starts_with($real, $root) && is_file($real)) {
        @unlink($real);
    }
}

function award_image_public_url(?string $imagePath): string
{
    return product_image_public_url($imagePath);
}

function award_uploads_dir(): string
{
    $dir = BASE_PATH . '/public/assets/uploads/awards';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function store_award_image_upload(array $file, ?string $oldPath = null): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return (string) ($oldPath ?? '');
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Invalid uploaded image.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > 3 * 1024 * 1024) {
        throw new RuntimeException('Image must be between 1 byte and 3 MB.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp) ?: '';
    $map = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    if (!isset($map[$mime])) {
        throw new RuntimeException('Use a JPG, PNG, WEBP, or GIF image.');
    }
    $name = 'award_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $map[$mime];
    $dest = award_uploads_dir() . DIRECTORY_SEPARATOR . $name;
    if (!move_uploaded_file($tmp, $dest)) {
        throw new RuntimeException('Could not save the uploaded image.');
    }
    if ($oldPath) {
        delete_award_image_file($oldPath);
    }
    return 'uploads/awards/' . $name;
}

function delete_award_image_file(?string $imagePath): void
{
    $imagePath = trim((string) $imagePath);
    if ($imagePath === '' || preg_match('#^https?://#i', $imagePath)) {
        return;
    }
    $full = BASE_PATH . '/public/assets/' . ltrim(str_replace('\\', '/', $imagePath), '/');
    $root = realpath(BASE_PATH . '/public/assets/uploads/awards');
    $real = realpath($full);
    if ($root && $real && str_starts_with($real, $root) && is_file($real)) {
        @unlink($real);
    }
}

/**
 * Ensure cumulative PV columns + pv_awards / pv_award_grants tables.
 * Runtime DDL is gated by app_allows_runtime_ddl().
 */
function ensure_pv_awards_schema(?PDO $pdo = null): void
{
    static $done = false;
    $pdo = $pdo ?: db();
    if ($done) {
        ensure_cumulative_pv_backfill($pdo);
        return;
    }
    $cols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    $needLeft = !in_array('cumulative_left_pv', $cols, true);
    $needRight = !in_array('cumulative_right_pv', $cols, true);
    if ($needLeft || $needRight) {
        apply_runtime_ddl('SCHEMA_CUMULATIVE_PV_MISSING', static function () use ($pdo, $needLeft, $needRight): void {
            if ($needLeft) {
                $pdo->exec('ALTER TABLE users ADD COLUMN cumulative_left_pv INT UNSIGNED NOT NULL DEFAULT 0 AFTER left_pv');
            }
            if ($needRight) {
                $pdo->exec('ALTER TABLE users ADD COLUMN cumulative_right_pv INT UNSIGNED NOT NULL DEFAULT 0 AFTER right_pv');
            }
        });
    }

    $awardsExist = (bool) $pdo->query("SHOW TABLES LIKE 'pv_awards'")->fetch();
    if (!$awardsExist) {
        apply_runtime_ddl('SCHEMA_PV_AWARDS_MISSING', static function () use ($pdo): void {
            $pdo->exec(
                "CREATE TABLE pv_awards (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    title VARCHAR(120) NOT NULL,
                    description TEXT NOT NULL,
                    left_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
                    right_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
                    cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                    material_prize TEXT NOT NULL,
                    image_path VARCHAR(255) NULL,
                    sort_order INT NOT NULL DEFAULT 0,
                    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_pv_awards_status_sort (status, sort_order)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        });
    }

    $grantsExist = (bool) $pdo->query("SHOW TABLES LIKE 'pv_award_grants'")->fetch();
    if (!$grantsExist) {
        apply_runtime_ddl('SCHEMA_PV_AWARD_GRANTS_MISSING', static function () use ($pdo): void {
            $pdo->exec(
                "CREATE TABLE pv_award_grants (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    award_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                    material_prize TEXT NOT NULL,
                    granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_pv_award_grants_award_user (award_id, user_id),
                    KEY idx_pv_award_grants_user (user_id),
                    KEY idx_pv_award_grants_granted (granted_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        });
    }
    $done = true;
    ensure_cumulative_pv_backfill($pdo);
}

/**
 * Settings flag for cumulative PV reconstruction / historical award review.
 * - 0 / missing: reconstruction not done
 * - pending_awards: cumulative reconstructed; historical cash awards still need CLI review
 * - 1: historical award processing completed with zero failures
 */
function cumulative_pv_backfill_flag(?PDO $pdo = null): string
{
    try {
        $flag = trim(setting('cumulative_pv_backfilled_v1', '0'));
    } catch (Throwable $e) {
        return '0';
    }
    if (in_array($flag, ['1', 'pending_awards'], true)) {
        return $flag;
    }
    return '0';
}

function set_cumulative_pv_backfill_flag(string $value, ?PDO $pdo = null): void
{
    if (!in_array($value, ['0', 'pending_awards', '1'], true)) {
        throw new InvalidArgumentException('Invalid cumulative_pv_backfilled_v1 value.');
    }
    $pdo = $pdo ?: db();
    $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    )->execute(['cumulative_pv_backfilled_v1', $value]);
}

/**
 * Seed cumulative left/right PV from residual balances + pairing-consumed PV.
 * Pairing deducts the same PV from both legs (see settle_binary_pairing), so paired
 * volume is added to both sides. Only Approved Pairing commissions count.
 * Idempotent via GREATEST(...). Never grants awards or credits wallets.
 */
function backfill_cumulative_leg_pv(?PDO $pdo = null): int
{
    $pdo = $pdo ?: db();
    $sql = "UPDATE users u
            LEFT JOIN (
                SELECT user_id, COALESCE(SUM(pv), 0) AS paired_pv
                FROM commissions
                WHERE commission_type = 'Pairing'
                  AND status = 'Approved'
                GROUP BY user_id
            ) p ON p.user_id = u.id
            SET u.cumulative_left_pv = GREATEST(
                    COALESCE(u.cumulative_left_pv, 0),
                    COALESCE(u.left_pv, 0) + COALESCE(p.paired_pv, 0)
                ),
                u.cumulative_right_pv = GREATEST(
                    COALESCE(u.cumulative_right_pv, 0),
                    COALESCE(u.right_pv, 0) + COALESCE(p.paired_pv, 0)
                )
            WHERE u.role = 'member'";
    $pdo->exec($sql);
    return (int) $pdo->query(
        'SELECT COUNT(*) FROM users
         WHERE role = \'member\'
           AND (cumulative_left_pv > 0 OR cumulative_right_pv > 0)'
    )->fetchColumn();
}

/**
 * Reconstruct cumulative PV once. Never issues historical award payouts.
 * Leaves flag at pending_awards so CLI historical processing can be reviewed.
 */
function ensure_cumulative_pv_backfill(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    $flag = cumulative_pv_backfill_flag($pdo);
    if ($flag === '1' || $flag === 'pending_awards') {
        $done = true;
        return;
    }

    // Avoid bulk reconstruction inside an open caller transaction (e.g. add_leg_pv).
    if ($pdo->inTransaction()) {
        return;
    }

    backfill_cumulative_leg_pv($pdo);
    set_cumulative_pv_backfill_flag('pending_awards', $pdo);
    $done = true;
}

/**
 * Preview unmet active awards for members based on current cumulative PV.
 * Read-only; does not grant awards or credit wallets.
 *
 * @return list<array{
 *   user_id:int,
 *   member_code:string,
 *   name:string,
 *   cumulative_left_pv:int,
 *   cumulative_right_pv:int,
 *   awards:list<array{award_id:int,title:string,cash_amount:float,material_prize:string}>,
 *   cash_total:float
 * }>
 */
function preview_historical_pv_award_grants(?PDO $pdo = null): array
{
    $pdo = $pdo ?: db();
    ensure_pv_awards_schema($pdo);

    $awards = $pdo->query(
        "SELECT id, title, left_pv_required, right_pv_required, cash_amount, material_prize
         FROM pv_awards
         WHERE status = 'active'
         ORDER BY sort_order ASC, left_pv_required ASC, right_pv_required ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($awards === []) {
        return [];
    }

    $members = $pdo->query(
        "SELECT id, member_code, first_name, last_name, cumulative_left_pv, cumulative_right_pv
         FROM users
         WHERE role = 'member' AND status = 'active'
         ORDER BY id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $grantedStmt = $pdo->prepare('SELECT award_id FROM pv_award_grants WHERE user_id = ?');
    $out = [];
    foreach ($members as $member) {
        $userId = (int) $member['id'];
        $cumLeft = (int) ($member['cumulative_left_pv'] ?? 0);
        $cumRight = (int) ($member['cumulative_right_pv'] ?? 0);
        $grantedStmt->execute([$userId]);
        $already = [];
        foreach ($grantedStmt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $already[(int) $aid] = true;
        }

        $eligible = [];
        $cashTotal = 0.0;
        foreach ($awards as $award) {
            $awardId = (int) $award['id'];
            if (isset($already[$awardId])) {
                continue;
            }
            if ($cumLeft < (int) $award['left_pv_required'] || $cumRight < (int) $award['right_pv_required']) {
                continue;
            }
            $cash = round((float) $award['cash_amount'], 2);
            $eligible[] = [
                'award_id' => $awardId,
                'title' => trim((string) ($award['title'] ?? 'PV Award')),
                'cash_amount' => $cash,
                'material_prize' => trim((string) ($award['material_prize'] ?? '')),
            ];
            $cashTotal += $cash;
        }
        if ($eligible === []) {
            continue;
        }
        $name = trim(((string) ($member['first_name'] ?? '')) . ' ' . ((string) ($member['last_name'] ?? '')));
        $out[] = [
            'user_id' => $userId,
            'member_code' => (string) ($member['member_code'] ?? ''),
            'name' => $name !== '' ? $name : (string) ($member['member_code'] ?? ''),
            'cumulative_left_pv' => $cumLeft,
            'cumulative_right_pv' => $cumRight,
            'awards' => $eligible,
            'cash_total' => round($cashTotal, 2),
        ];
    }
    return $out;
}

/**
 * Apply unmet PV awards for each eligible member in its own transaction.
 * Idempotent via pv_award_grants unique (award_id, user_id).
 * Does not mark cumulative_pv_backfilled_v1 complete while any failure remains.
 *
 * @return array{
 *   processed:int,
 *   granted:int,
 *   cash_total:float,
 *   failures:list<array{user_id:int,error:string}>,
 *   completed:bool,
 *   flag:string
 * }
 */
function process_historical_pv_award_grants(PDO $pdo): array
{
    ensure_pv_awards_schema($pdo);
    if ($pdo->inTransaction()) {
        throw new RuntimeException('HISTORICAL_AWARDS_NESTED_TRANSACTION');
    }

    $preview = preview_historical_pv_award_grants($pdo);
    $failures = [];
    $granted = 0;
    $cashTotal = 0.0;
    $processed = 0;

    foreach ($preview as $row) {
        $userId = (int) $row['user_id'];
        $processed++;
        try {
            $pdo->beginTransaction();
            $newly = evaluate_pv_awards($pdo, $userId);
            $pdo->commit();
            $granted += count($newly);
            foreach ($newly as $item) {
                $cashTotal += (float) ($item['cash_amount'] ?? 0);
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $failures[] = [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ];
        }
    }

    $completed = $failures === [];
    if ($completed) {
        set_cumulative_pv_backfill_flag('1', $pdo);
    } else {
        // Keep pending so operators can review failures and retry safely.
        $flag = cumulative_pv_backfill_flag($pdo);
        if ($flag !== 'pending_awards') {
            set_cumulative_pv_backfill_flag('pending_awards', $pdo);
        }
    }

    return [
        'processed' => $processed,
        'granted' => $granted,
        'cash_total' => round($cashTotal, 2),
        'failures' => $failures,
        'completed' => $completed,
        'flag' => cumulative_pv_backfill_flag($pdo),
    ];
}

function parse_feature_list($raw): array
{
    if (is_array($raw)) {
        $items = $raw;
    } else {
        $text = trim((string) $raw);
        if ($text === '') {
            return [];
        }
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            $items = $decoded;
        } else {
            $items = preg_split('/\r\n|\r|\n/', $text) ?: [];
        }
    }
    $out = [];
    foreach ($items as $item) {
        $line = trim((string) $item);
        if ($line !== '') {
            $out[] = mb_substr($line, 0, 160);
        }
    }
    return array_values(array_unique($out));
}

function ensure_registration_payments_table(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    $tableExists = (bool) $pdo->query("SHOW TABLES LIKE 'registration_payments'")->fetch();
    if (!$tableExists) {
        apply_runtime_ddl('SCHEMA_REGISTRATION_PAYMENTS_MISSING', static function () use ($pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS registration_payments (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            reference VARCHAR(64) NOT NULL,
            paystack_reference VARCHAR(64) NULL,
            email VARCHAR(120) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            package_id INT UNSIGNED NOT NULL,
            package_name VARCHAR(80) NOT NULL,
                    payment_method VARCHAR(20) NOT NULL DEFAULT 'paystack',
                    proof_path VARCHAR(255) NULL,
                    notes VARCHAR(255) NOT NULL DEFAULT '',
                    admin_note VARCHAR(255) NOT NULL DEFAULT '',
                    reviewed_by INT UNSIGNED NULL,
                    reviewed_at DATETIME NULL,
                    status ENUM('pending','paid','registered','funded','rejected') NOT NULL DEFAULT 'pending',
            user_id INT UNSIGNED NULL,
            funded_by INT UNSIGNED NULL,
            funded_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_reg_pay_reference (reference),
            KEY idx_reg_pay_status (status),
            KEY idx_reg_pay_email (email),
            KEY idx_reg_pay_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
        });
    }

    $cols = $pdo->query('SHOW COLUMNS FROM registration_payments')->fetchAll(PDO::FETCH_COLUMN);
    $need = ['payment_method', 'proof_path', 'notes', 'admin_note', 'reviewed_by', 'reviewed_at', 'sponsor_code', 'placement_code', 'placement_side'];
    $missing = array_values(array_filter($need, static fn ($c) => !in_array($c, $cols, true)));
    $statusCol = $pdo->query("SHOW COLUMNS FROM registration_payments LIKE 'status'")->fetch();
    $type = (string) ($statusCol['Type'] ?? '');
    $needsStatusEnum = $type !== '' && stripos($type, 'rejected') === false;

    if ($missing !== [] || $needsStatusEnum) {
        apply_runtime_ddl('SCHEMA_REGISTRATION_PAYMENTS_COLUMNS_MISSING', static function () use ($pdo, $cols, $needsStatusEnum): void {
            $add = static function (string $sql) use ($pdo): void {
                $pdo->exec($sql);
            };
            if (!in_array('payment_method', $cols, true)) {
                $add("ALTER TABLE registration_payments ADD COLUMN payment_method VARCHAR(20) NOT NULL DEFAULT 'paystack' AFTER package_name");
            }
            if (!in_array('proof_path', $cols, true)) {
                $add('ALTER TABLE registration_payments ADD COLUMN proof_path VARCHAR(255) NULL AFTER payment_method');
            }
            if (!in_array('notes', $cols, true)) {
                $add("ALTER TABLE registration_payments ADD COLUMN notes VARCHAR(255) NOT NULL DEFAULT '' AFTER proof_path");
            }
            if (!in_array('admin_note', $cols, true)) {
                $add("ALTER TABLE registration_payments ADD COLUMN admin_note VARCHAR(255) NOT NULL DEFAULT '' AFTER notes");
            }
            if (!in_array('reviewed_by', $cols, true)) {
                $add('ALTER TABLE registration_payments ADD COLUMN reviewed_by INT UNSIGNED NULL AFTER admin_note');
            }
            if (!in_array('reviewed_at', $cols, true)) {
                $add('ALTER TABLE registration_payments ADD COLUMN reviewed_at DATETIME NULL AFTER reviewed_by');
            }
            $cols2 = $pdo->query('SHOW COLUMNS FROM registration_payments')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('sponsor_code', $cols2, true)) {
                $add("ALTER TABLE registration_payments ADD COLUMN sponsor_code VARCHAR(80) NOT NULL DEFAULT '' AFTER package_name");
            }
            if (!in_array('placement_code', $cols2, true)) {
                $add("ALTER TABLE registration_payments ADD COLUMN placement_code VARCHAR(80) NOT NULL DEFAULT '' AFTER sponsor_code");
            }
            if (!in_array('placement_side', $cols2, true)) {
                $add("ALTER TABLE registration_payments ADD COLUMN placement_side VARCHAR(10) NOT NULL DEFAULT '' AFTER placement_code");
            }
            if ($needsStatusEnum) {
                $pdo->exec(
                    "ALTER TABLE registration_payments
                     MODIFY COLUMN status ENUM('pending','paid','registered','funded','rejected') NOT NULL DEFAULT 'pending'"
                );
            }
        });
    }

    $done = true;
}

/**
 * Private receipt storage (outside public webroot).
 * Legacy public paths under public/assets/uploads/receipts remain readable for existing records.
 */
function private_receipt_uploads_dir(): string
{
    $dir = BASE_PATH . '/storage/receipts';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n");
    }
    return $dir;
}

/** @deprecated Prefer private_receipt_uploads_dir(); kept for legacy path resolution. */
function receipt_uploads_dir(): string
{
    $dir = BASE_PATH . '/public/assets/uploads/receipts';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function store_registration_receipt_upload(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Receipt upload failed. Please try again.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Invalid uploaded receipt.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > 5 * 1024 * 1024) {
        throw new RuntimeException('Receipt must be between 1 byte and 5 MB.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp) ?: '';
    $map = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];
    if (!isset($map[$mime])) {
        throw new RuntimeException('Use a JPG, PNG, WEBP, or PDF receipt.');
    }
    $name = 'receipt_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $map[$mime];
    $dest = private_receipt_uploads_dir() . DIRECTORY_SEPARATOR . $name;
    if (!move_uploaded_file($tmp, $dest)) {
        throw new RuntimeException('Could not save the receipt.');
    }
    // Stored relative to BASE_PATH; never under public/.
    return 'storage/receipts/' . $name;
}

/**
 * Resolve a receipt path from DB to an absolute filesystem path.
 * Allows private storage paths and legacy public upload paths only.
 */
function resolve_registration_receipt_path(string $proofPath): ?string
{
    $proofPath = str_replace('\\', '/', trim($proofPath));
    if ($proofPath === '' || strpos($proofPath, "\0") !== false) {
        return null;
    }
    // Normalize accidental leading ../assets/ or assets/ prefixes from older API responses.
    $proofPath = preg_replace('#^(\.\./)+assets/#', 'uploads/', $proofPath) ?: $proofPath;
    $proofPath = ltrim($proofPath, '/');

    $candidates = [];
    if (str_starts_with($proofPath, 'storage/receipts/')) {
        $candidates[] = BASE_PATH . '/' . $proofPath;
    } elseif (str_starts_with($proofPath, 'uploads/receipts/')) {
        $candidates[] = BASE_PATH . '/public/assets/' . $proofPath;
        // Migration target if an admin later moves the file privately with the same basename.
        $candidates[] = BASE_PATH . '/storage/receipts/' . basename($proofPath);
    } elseif (str_starts_with($proofPath, 'receipts/')) {
        $candidates[] = BASE_PATH . '/public/assets/uploads/' . $proofPath;
        $candidates[] = BASE_PATH . '/storage/' . $proofPath;
    } else {
        // Basename-only legacy values.
        $base = basename($proofPath);
        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }
        $candidates[] = private_receipt_uploads_dir() . DIRECTORY_SEPARATOR . $base;
        $candidates[] = receipt_uploads_dir() . DIRECTORY_SEPARATOR . $base;
    }

    $privateRoot = realpath(private_receipt_uploads_dir());
    $legacyRoot = realpath(receipt_uploads_dir());
    foreach ($candidates as $candidate) {
        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            continue;
        }
        $okPrivate = $privateRoot && str_starts_with($real, $privateRoot . DIRECTORY_SEPARATOR);
        $okLegacy = $legacyRoot && str_starts_with($real, $legacyRoot . DIRECTORY_SEPARATOR);
        if ($okPrivate || $okLegacy) {
            return $real;
        }
    }
    return null;
}

function naira_to_kobo(float|string $naira): int
{
    return (int) round(((float) $naira) * 100);
}

/**
 * Require unique (parent_id, binary_side). Never creates the index at request time.
 * Apply explicitly via database/migrations/2026_phase1b_uq_users_parent_side.sql
 * or scripts/phase1b_apply_local_uq.php (local loopback only).
 */
function users_has_parent_side_unique(?PDO $pdo = null): bool
{
    $pdo = $pdo ?: db();
    $indexes = $pdo->query('SHOW INDEX FROM users')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($indexes as $idx) {
        if ((string) ($idx['Key_name'] ?? '') === 'uq_users_parent_side') {
            return true;
        }
    }
    return false;
}

/**
 * @deprecated Name retained for callers; check-only ? never runs ALTER/CREATE.
 */
function ensure_binary_placement_schema(?PDO $pdo = null): void
{
    require_binary_placement_schema($pdo);
}

function require_binary_placement_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    if (!users_has_parent_side_unique($pdo)) {
        schema_missing(
            'SCHEMA_BINARY_PLACEMENT_MISSING',
            'uq_users_parent_side is required. Apply database/migrations/2026_phase1b_uq_users_parent_side.sql before registration.'
        );
    }
    $done = true;
}

/**
 * Migration-only helper to ADD UNIQUE KEY uq_users_parent_side.
 *
 * SAFETY GATE (Phase 1F):
 * - Must run under CLI (PHP_SAPI === 'cli'). Ordinary HTTP requests cannot invoke DDL via this helper.
 * - Must set ZENVITA_ALLOW_BINARY_INDEX_DDL=1 in the process environment (explicit opt-in).
 * - Does not change binary placement business logic; only schema DDL after a duplicate audit.
 *
 * Prefer the Phase 1D/1F schema readiness migrator for production-bound schema work.
 * Local loopback apply: scripts/phase1b_apply_local_uq.php (sets the env flag).
 */
function apply_binary_placement_unique_index(PDO $pdo): void
{
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException(
            'apply_binary_placement_unique_index is migration-only and cannot run under HTTP.'
        );
    }
    $allow = getenv('ZENVITA_ALLOW_BINARY_INDEX_DDL');
    if ($allow !== '1' && $allow !== 'true') {
        throw new RuntimeException(
            'apply_binary_placement_unique_index refused: set ZENVITA_ALLOW_BINARY_INDEX_DDL=1 for CLI migration only.'
        );
    }
    if (users_has_parent_side_unique($pdo)) {
        return;
    }
    $dup = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT parent_id, binary_side
            FROM users
            WHERE parent_id IS NOT NULL
              AND binary_side IN ('left', 'right')
            GROUP BY parent_id, binary_side
            HAVING COUNT(*) > 1
         ) d"
    )->fetchColumn();
    if ($dup > 0) {
        throw new RuntimeException(
            'Cannot add uq_users_parent_side: duplicate (parent_id, binary_side) rows exist. Resolve manually first.'
        );
    }
    $pdo->exec('ALTER TABLE users ADD UNIQUE KEY uq_users_parent_side (parent_id, binary_side)');
}

/**
 * Spillover binary seat finder with row locks.
 * Must run inside an open transaction.
 *
 * Strategy:
 * 1. Lock the current candidate parent (`SELECT ... FOR UPDATE`).
 * 2. Re-check whether the requested side already has a child.
 * 3. If empty, return that seat while holding the parent lock until commit.
 * 4. If occupied, walk to the child and repeat.
 * Competing transactions block on the same parent lock, then re-check and spill deeper.
 * Unique index uq_users_parent_side is the final safety net on INSERT.
 */
function open_seat(PDO $pdo, int $startId, string $side): array
{
    $side = strtolower(trim($side));
    if (!in_array($side, ['left', 'right'], true)) {
        throw new RuntimeException('SIDE_REQUIRED');
    }
    if ($pdo->inTransaction() !== true) {
        throw new RuntimeException('PLACEMENT_REQUIRES_TRANSACTION');
    }

    $current = $startId;
    $guard = 0;
    $lockParent = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
    $findChild = $pdo->prepare(
        "SELECT id FROM users WHERE parent_id = ? AND binary_side = ? LIMIT 1"
    );

    while ($guard < 50) {
        $lockParent->execute([$current]);
        $parentId = $lockParent->fetchColumn();
        if (!$parentId) {
            throw new RuntimeException('PLACEMENT_PARENT_MISSING');
        }

        $findChild->execute([$current, $side]);
        $child = $findChild->fetchColumn();
        if (!$child) {
            return ['parent_id' => (int) $current, 'side' => $side];
        }
        $current = (int) $child;
        $guard++;
    }

    throw new RuntimeException('That side has no open seat.');
}

/**
 * Roles that may register a member without a paid registration_payments row.
 * Documented policy ? do not expand without management approval.
 */
function registration_payment_bypass_role(?array $actor): ?string
{
    if (!$actor) {
        return null;
    }
    $role = (string) ($actor['role'] ?? '');
    if ($role === 'admin') {
        return 'admin';
    }
    if ($role === 'member') {
        return 'member_downline';
    }
    return null;
}

function registration_requires_payment(?array $actor): bool
{
    return registration_payment_bypass_role($actor) === null;
}

function payment_audit_logs_dir(): string
{
    $dir = BASE_PATH . '/storage/logs/payments';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n");
    }
    return $dir;
}

/**
 * Append-only JSONL payment audit logger. Never throws to callers.
 * Strips secrets and dangerous keys; sanitizes scalars against log injection.
 */
function payment_audit_log(string $eventType, array $context = []): void
{
    try {
        $eventType = preg_replace('/[^a-z0-9._-]+/i', '_', strtolower(trim($eventType))) ?: 'event';
        $blocked = [
            'password', 'password_hash', 'secret', 'paystack_secret', 'paystack_secret_key',
        'flw_secret', 'flw_secret_key', 'flw_secret_hash', 'verif-hash',
            'authorization', 'authorization_url', 'card', 'cvv', 'pin', 'account_number',
            'tmp_name', 'proof_path', 'absolute_path', 'exception', 'trace', 'token',
        ];
        $clean = [];
        foreach ($context as $key => $value) {
            $k = strtolower((string) $key);
            foreach ($blocked as $needle) {
                if ($k === $needle || str_contains($k, $needle)) {
                    continue 2;
                }
            }
            if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $clean[(string) $key] = $value;
                continue;
            }
            if (is_scalar($value)) {
                $text = str_replace(["\r", "\n", "\t"], ' ', (string) $value);
                if (strlen($text) > 240) {
                    $text = substr($text, 0, 240) . '...';
                }
                $clean[(string) $key] = $text;
            }
        }
        $record = [
            'ts' => gmdate('c'),
            'event' => $eventType,
            'reference' => $clean['reference'] ?? ($clean['payment_reference'] ?? null),
            'related_id' => $clean['related_id'] ?? ($clean['order_id'] ?? ($clean['payment_id'] ?? null)),
            'outcome' => $clean['outcome'] ?? null,
            'admin_id' => $clean['admin_id'] ?? null,
            'context' => $clean,
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            return;
        }
        $file = payment_audit_logs_dir() . DIRECTORY_SEPARATOR . gmdate('Y-m-d') . '.log';
        file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // Never break payment processing because of logging.
    }
}

function app_root_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
    $scheme = $https ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    // When called from /api/*.php, project root is the parent of /api.
    if (substr($dir, -4) === '/api') {
        $dir = substr($dir, 0, -4);
    }
    return rtrim($scheme . '://' . $host . $dir, '/');
}

function flutterwave_env_or_setting(string $envKey, string $settingKey, string $configKey, string $default = ''): string
{
    global $config;
    $envVal = getenv($envKey);
    if ($envVal !== false && trim((string) $envVal) !== '') {
        return trim((string) $envVal);
    }
    if (!empty($_ENV[$envKey]) && trim((string) $_ENV[$envKey]) !== '') {
        return trim((string) $_ENV[$envKey]);
    }
    if ($settingKey !== '') {
        $fromSettings = trim(setting($settingKey, ''));
        if ($fromSettings !== '') {
            return $fromSettings;
        }
    }
    if ($configKey !== '' && !empty($config[$configKey])) {
        return trim((string) $config[$configKey]);
    }
    return $default;
}

function flutterwave_public_key(): string
{
    return flutterwave_env_or_setting('FLW_PUBLIC_KEY', 'flw_public_key', 'flw_public_key');
}

function flutterwave_secret_key(): string
{
    return flutterwave_env_or_setting('FLW_SECRET_KEY', 'flw_secret_key', 'flw_secret_key');
}

function flutterwave_secret_hash(): string
{
    return flutterwave_env_or_setting('FLW_SECRET_HASH', 'flw_secret_hash', 'flw_secret_hash');
}

function flutterwave_base_url(): string
{
    return rtrim(flutterwave_env_or_setting('FLW_BASE_URL', '', 'flw_base_url', 'https://api.flutterwave.com/v3'), '/');
}

function flutterwave_currency(): string
{
    return strtoupper(flutterwave_env_or_setting('FLW_CURRENCY', 'currency', 'flw_currency', 'NGN')) ?: 'NGN';
}

function flutterwave_request(string $method, string $path, ?array $payload = null): array
{
    $secret = flutterwave_secret_key();
    if ($secret === '') {
        return ['ok' => false, 'error' => 'Flutterwave secret key is not configured.'];
    }
    $url = flutterwave_base_url() . $path;
    $ch = curl_init($url);
    $headers = [
        'Authorization: Bearer ' . $secret,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 45,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno) {
        return ['ok' => false, 'error' => 'Could not reach Flutterwave: ' . $err];
    }
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Invalid Flutterwave response.', 'http' => $code];
    }
    $data['ok'] = strtolower((string) ($data['status'] ?? '')) === 'success';
    $data['http'] = $code;
    return $data;
}

/**
 * Pure Flutterwave success-payload checks (no HTTP). Used by verify_flutterwave_transaction and tests.
 *
 * $expects keys:
 * - amount_kobo (int, required for money checks)
 * - currency (default flutterwave_currency())
 * - purpose (optional; compared to meta.purpose)
 * - reference (optional; must match verified tx_ref exactly)
 * - email (optional; compared case-insensitively to customer.email when present)
 */
function validate_flutterwave_success_payload(array $data, string $expectedTxRef, array $expects = []): array
{
    $txStatus = strtolower(trim((string) ($data['status'] ?? '')));
    if ($txStatus !== 'successful') {
        if (in_array($txStatus, ['pending', 'new'], true)) {
            return ['ok' => false, 'pending' => true, 'error' => 'Payment is still pending confirmation.'];
        }
        if ($txStatus === 'cancelled' || $txStatus === 'canceled') {
            return ['ok' => false, 'cancelled' => true, 'error' => 'Payment was cancelled.'];
        }
        return ['ok' => false, 'error' => 'Payment was not successful.'];
    }

    $verifiedRef = trim((string) ($data['tx_ref'] ?? ''));
    $expectedRef = trim((string) ($expects['reference'] ?? $expectedTxRef));
    if ($verifiedRef === '' || !hash_equals($expectedRef, $verifiedRef)) {
        return ['ok' => false, 'error' => 'Flutterwave reference does not match the expected payment reference.'];
    }

    $currency = strtoupper(trim((string) ($expects['currency'] ?? flutterwave_currency())));
    $verifiedCurrency = strtoupper(trim((string) ($data['currency'] ?? '')));
    if ($verifiedCurrency !== $currency) {
        return ['ok' => false, 'error' => 'Payment currency must be ' . $currency . '.'];
    }

    if (!array_key_exists('amount_kobo', $expects)) {
        return ['ok' => false, 'error' => 'Expected payment amount was not provided for verification.'];
    }
    $expectedKobo = (int) $expects['amount_kobo'];
    $verifiedKobo = naira_to_kobo((float) ($data['amount'] ?? -1));
    if ($expectedKobo < 1 || $verifiedKobo !== $expectedKobo) {
        return ['ok' => false, 'error' => 'Paid amount does not match the expected amount.'];
    }

    $expectedPurpose = trim((string) ($expects['purpose'] ?? ''));
    if ($expectedPurpose !== '') {
        $meta = $data['meta'] ?? [];
        if (!is_array($meta)) {
            $meta = [];
        }
        $purpose = trim((string) ($meta['purpose'] ?? ''));
        if ($purpose !== '' && !hash_equals($expectedPurpose, $purpose)) {
            return ['ok' => false, 'error' => 'Payment purpose does not match this transaction type.'];
        }
    }

    $expectedEmail = trim((string) ($expects['email'] ?? ''));
    if ($expectedEmail !== '') {
        $cust = $data['customer'] ?? [];
        $custEmail = is_array($cust) ? trim((string) ($cust['email'] ?? '')) : '';
        if ($custEmail !== '' && strcasecmp($expectedEmail, $custEmail) !== 0) {
            return ['ok' => false, 'error' => 'Payment customer email does not match this record.'];
        }
    }

    $flwId = trim((string) ($data['id'] ?? ''));
    $flwRef = trim((string) ($data['flw_ref'] ?? ''));

    return [
        'ok' => true,
        'data' => $data,
        'reference' => $verifiedRef,
        'flw_id' => $flwId,
        'flw_ref' => $flwRef !== '' ? $flwRef : ($flwId !== '' ? $flwId : $verifiedRef),
        'amount_kobo' => $verifiedKobo,
        'currency' => $verifiedCurrency,
    ];
}

/**
 * Parse MySQL 1062 duplicate-key name from a PDOException message.
 */
function mysql_duplicate_key_name(PDOException $error): string
{
    $msg = $error->getMessage();
    if (preg_match("/for key ['`](?:[\\w]+\\.)?([^'`]+)['`]/i", $msg, $m)) {
        return strtolower((string) $m[1]);
    }
    return '';
}

/**
 * Authorize and resolve a registration receipt for an admin actor.
 * Used by admin-receipt.php and tests (no filesystem path leaked to clients).
 *
 * @return array{ok:bool,code?:int,error?:string,absolute?:string,mime?:string,download_name?:string}
 */
function registration_receipt_access(?array $actor, string $reference): array
{
    if (!$actor) {
        return ['ok' => false, 'code' => 401, 'error' => 'Sign in required.'];
    }
    if (($actor['role'] ?? '') !== 'admin') {
        return ['ok' => false, 'code' => 403, 'error' => 'This account cannot open that area.'];
    }
    $reference = trim($reference);
    if ($reference === '') {
        return ['ok' => false, 'code' => 422, 'error' => 'Missing payment reference.'];
    }
    ensure_registration_payments_table();
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT reference, payment_method, proof_path, status
         FROM registration_payments
         WHERE reference = ?
         LIMIT 1'
    );
    $stmt->execute([$reference]);
    $payment = $stmt->fetch();
    if (!$payment) {
        return ['ok' => false, 'code' => 404, 'error' => 'Payment record not found.'];
    }
    $proofPath = trim((string) ($payment['proof_path'] ?? ''));
    if ($proofPath === '') {
        return ['ok' => false, 'code' => 404, 'error' => 'No receipt is attached to this payment.'];
    }
    $absolute = resolve_registration_receipt_path($proofPath);
    if ($absolute === null) {
        return ['ok' => false, 'code' => 404, 'error' => 'Receipt file could not be found securely.'];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($absolute) ?: 'application/octet-stream';
    $allowed = [
        'image/jpeg' => true,
        'image/png' => true,
        'image/webp' => true,
        'application/pdf' => true,
    ];
    if (empty($allowed[$mime])) {
        return ['ok' => false, 'code' => 415, 'error' => 'Unsupported receipt file type.'];
    }
    return [
        'ok' => true,
        'absolute' => $absolute,
        'mime' => $mime,
        'download_name' => basename($absolute),
    ];
}

/**
 * Resolve and validate an explicit Placement ID (member_code or username) for binary tree placement.
 *
 * @return array{id:int,member_code:?string,username:string,first_name:string,last_name:string,status:string,role:string}
 */
function resolve_placement_member(PDO $pdo, string $identifier, ?string $newUsername = null): array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        throw new RuntimeException('PLACEMENT_NOT_FOUND');
    }
    if ($newUsername !== null && $newUsername !== '' && strcasecmp($identifier, trim($newUsername)) === 0) {
        throw new RuntimeException('PLACEMENT_SELF_INVALID');
    }
    $stmt = $pdo->prepare(
        "SELECT id, member_code, username, first_name, last_name, status, role
         FROM users
         WHERE (member_code = ? OR username = ?) AND role = 'member'
         LIMIT 1"
    );
    $stmt->execute([$identifier, $identifier]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('PLACEMENT_NOT_FOUND');
    }
    if (($row['status'] ?? '') !== 'active') {
        throw new RuntimeException('PLACEMENT_INACTIVE');
    }
    return $row;
}

/**
 * Shared registration transaction used by add-user.php and integration tests.
 *
 * @param array<string,mixed> $input
 * @return array{ok:true,username:string,memberCode:string,side:?string,userId:int}
 */
function process_member_registration(PDO $pdo, ?array $actor, array $input): array
{
    require_binary_placement_schema($pdo);
    ensure_award_rank_schema($pdo);

    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $first = trim((string) ($input['firstName'] ?? ''));
    $last = trim((string) ($input['lastName'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $phone = trim((string) ($input['phone'] ?? ''));
    $bankName = trim((string) ($input['bankName'] ?? $input['bank_name'] ?? ''));
    $accountName = trim((string) ($input['accountName'] ?? $input['account_name'] ?? ''));
    $accountNumber = trim((string) ($input['accountNumber'] ?? $input['account_number'] ?? ''));
    $packageName = trim((string) ($input['package'] ?? 'Vision'));
    $side = strtolower(trim((string) ($input['side'] ?? '')));
    $sponsorName = trim((string) ($input['sponsor'] ?? ''));
    $placementInput = trim((string) ($input['placementId'] ?? $input['placement'] ?? $input['placementCode'] ?? ''));
    $paymentReferenceToUse = trim((string) ($input['paymentReference'] ?? ''));

    $bypassKind = registration_payment_bypass_role($actor);
    $isAdminBypass = $bypassKind === 'admin';
    $isMemberDownlineBypass = $bypassKind === 'member_downline';
    $requiresPayment = registration_requires_payment($actor);
    $actorRole = $actor ? (string) ($actor['role'] ?? '') : '';

    if ($actorRole === 'store') {
        throw new RuntimeException('STORE_BLOCKED');
    }
    if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
        throw new RuntimeException('USERNAME_INVALID');
    }
    if (strlen($password) < 8) {
        throw new RuntimeException('PASSWORD_INVALID');
    }
    if ($first === '') {
        throw new RuntimeException('FIRST_NAME_REQUIRED');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
        throw new RuntimeException('EMAIL_INVALID');
    }
    if (strlen(preg_replace('/\D+/', '', $phone)) < 10 || strlen($phone) > 30) {
        throw new RuntimeException('PHONE_INVALID');
    }
    $bankDetailsRequired = $requiresPayment || !empty($input['requireBankDetails'])
        || $bankName !== '' || $accountName !== '' || $accountNumber !== '';
    if ($bankDetailsRequired) {
        if ($bankName === '') {
            throw new RuntimeException('BANK_NAME_REQUIRED');
        }
        if (mb_strlen($bankName) > 80) {
            throw new RuntimeException('BANK_NAME_TOO_LONG');
        }
        if ($accountName === '') {
            throw new RuntimeException('ACCOUNT_NAME_REQUIRED');
        }
        if (mb_strlen($accountName) > 120) {
            throw new RuntimeException('ACCOUNT_NAME_TOO_LONG');
        }
        if (!preg_match('/^\d{10}$/', $accountNumber)) {
            throw new RuntimeException('ACCOUNT_NUMBER_INVALID');
        }
    }

    $package = $pdo->prepare('SELECT id, name, price, pv, direct_bonus FROM packages WHERE name = ? OR code = ? LIMIT 1');
    $package->execute([$packageName, strtolower($packageName)]);
    $packageRow = $package->fetch();
    if (!$packageRow) {
        throw new RuntimeException('PACKAGE_MISSING');
    }

    if ($requiresPayment && $paymentReferenceToUse === '') {
        throw new RuntimeException('PAYMENT_REQUIRED');
    }

    $taken = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $taken->execute([$username]);
    if ($taken->fetch()) {
        throw new RuntimeException('USERNAME_TAKEN');
    }

    $sponsorId = null;
    $parentId = null;
    $binarySide = null;
    $code = '';
    $userId = 0;

    $pdo->beginTransaction();
    try {
        $paymentRow = null;
        if ($requiresPayment) {
            $payStmt = $pdo->prepare('SELECT * FROM registration_payments WHERE reference = ? LIMIT 1 FOR UPDATE');
            $payStmt->execute([$paymentReferenceToUse]);
            $paymentRow = $payStmt->fetch();
            if (!$paymentRow) {
                throw new RuntimeException('PAYMENT_MISSING');
            }
            if (($paymentRow['status'] ?? '') !== 'paid') {
                throw new RuntimeException('PAYMENT_NOT_PAID');
            }
            if (strcasecmp((string) $paymentRow['email'], $email) !== 0) {
                throw new RuntimeException('PAYMENT_EMAIL_MISMATCH');
            }
            assert_registration_payment_package_match($paymentRow, $packageRow);
            if (naira_to_kobo($paymentRow['amount']) !== naira_to_kobo($packageRow['price'])) {
                throw new RuntimeException('PAYMENT_AMOUNT_MISMATCH');
            }

            // Placement is bound to the payment record ? never trust later editable form values.
            $boundSponsor = trim((string) ($paymentRow['sponsor_code'] ?? ''));
            $boundPlacement = trim((string) ($paymentRow['placement_code'] ?? ''));
            $boundSide = strtolower(trim((string) ($paymentRow['placement_side'] ?? '')));
            if ($boundSponsor === '' || !in_array($boundSide, ['left', 'right'], true)) {
                throw new RuntimeException('PAYMENT_PLACEMENT_INCOMPLETE');
            }
            if ($sponsorName !== '' && strcasecmp($sponsorName, $boundSponsor) !== 0) {
                throw new RuntimeException('PAYMENT_SPONSOR_TAMPER');
            }
            if ($boundPlacement !== '') {
                if ($placementInput !== '' && strcasecmp($placementInput, $boundPlacement) !== 0) {
                    throw new RuntimeException('PAYMENT_PLACEMENT_MISMATCH');
                }
                $placementInput = $boundPlacement;
            }
            if ($side !== '' && $side !== $boundSide) {
                throw new RuntimeException('PAYMENT_SIDE_TAMPER');
            }
            $sponsorName = $boundSponsor;
            $side = $boundSide;
        }

        if ($isMemberDownlineBypass) {
            if (!in_array($side, ['left', 'right'], true)) {
                throw new RuntimeException('SIDE_REQUIRED');
            }
            $sponsorId = (int) $actor['id'];
            $placementTargetId = $sponsorId;
            if ($placementInput !== '') {
                $placementRow = resolve_placement_member($pdo, $placementInput, $username);
                $placementTargetId = (int) $placementRow['id'];
            }
            $placed = open_seat($pdo, $placementTargetId, $side);
            $parentId = $placed['parent_id'];
            $binarySide = $placed['side'];
        } elseif ($isAdminBypass) {
            $root = $pdo->query("SELECT id FROM users WHERE role = 'member' AND parent_id IS NULL LIMIT 1")->fetch();
            if ($sponsorName === '') {
                if ($root) {
                    throw new RuntimeException('SPONSOR_REQUIRED_ROOT_EXISTS');
                }
                if ($placementInput !== '') {
                    resolve_placement_member($pdo, $placementInput, $username);
                }
            } else {
                if (!in_array($side, ['left', 'right'], true)) {
                    throw new RuntimeException('SIDE_REQUIRED');
                }
                $sponsor = $pdo->prepare("SELECT id, status FROM users WHERE (username = ? OR member_code = ?) AND role = 'member' LIMIT 1");
                $sponsor->execute([$sponsorName, $sponsorName]);
                $sponsorRow = $sponsor->fetch();
                if (!$sponsorRow) {
                    throw new RuntimeException('SPONSOR_NOT_FOUND');
                }
                if ($sponsorRow['status'] !== 'active') {
                    throw new RuntimeException('SPONSOR_INACTIVE');
                }
                $sponsorId = (int) $sponsorRow['id'];
                $placementTargetId = $sponsorId;
                if ($placementInput !== '') {
                    $placementRow = resolve_placement_member($pdo, $placementInput, $username);
                    $placementTargetId = (int) $placementRow['id'];
                }
                $placed = open_seat($pdo, $placementTargetId, $side);
                $parentId = $placed['parent_id'];
                $binarySide = $placed['side'];
            }
        } else {
            if ($sponsorName === '') {
                throw new RuntimeException('SPONSOR_REQUIRED');
            }
            if (!in_array($side, ['left', 'right'], true)) {
                throw new RuntimeException('SIDE_REQUIRED');
            }
            $sponsor = $pdo->prepare("SELECT id, status FROM users WHERE (username = ? OR member_code = ?) AND role = 'member' LIMIT 1");
            $sponsor->execute([$sponsorName, $sponsorName]);
            $sponsorRow = $sponsor->fetch();
            if (!$sponsorRow) {
                throw new RuntimeException('SPONSOR_NOT_FOUND');
            }
            if ($sponsorRow['status'] !== 'active') {
                throw new RuntimeException('SPONSOR_INACTIVE');
            }
            $sponsorId = (int) $sponsorRow['id'];
            $placementTargetId = $sponsorId;
            if ($placementInput !== '') {
                $placementRow = resolve_placement_member($pdo, $placementInput, $username);
                $placementTargetId = (int) $placementRow['id'];
            }
            $placed = open_seat($pdo, $placementTargetId, $side);
            $parentId = $placed['parent_id'];
            $binarySide = $placed['side'];
        }

        $generation = 0;
        if ($parentId) {
            $genStmt = $pdo->prepare('SELECT parent_id FROM users WHERE id = ?');
            $walk = (int) $parentId;
            $guard = 0;
            $generation = 1;
            while ($walk > 0 && $guard < 50) {
                $genStmt->execute([$walk]);
                $nextParent = $genStmt->fetchColumn();
                if ($nextParent === false || $nextParent === null || (int) $nextParent < 1) {
                    break;
                }
                $generation++;
                $walk = (int) $nextParent;
                $guard++;
            }
        }
        $awardRank = award_rank_for_generation($generation);
        $hasMulti = has_multi_account_schema($pdo);
        $normEmail = normalize_account_email($email);
        $isPrimary = 0;
        $primaryEmail = null;
        if ($hasMulti && $normEmail !== '') {
            $primaryCheck = $pdo->prepare(
                "SELECT id FROM users WHERE role = 'member' AND primary_email = ? AND is_primary = 1 LIMIT 1 FOR UPDATE"
            );
            $primaryCheck->execute([$normEmail]);
            if (!$primaryCheck->fetchColumn()) {
                $isPrimary = 1;
                $primaryEmail = $normEmail;
            }
        }

        if ($hasMulti) {
            $pdo->prepare(
                'INSERT INTO users (member_code, username, email, is_primary, primary_email, phone, password_hash, first_name, last_name, role, package_id, award_rank, sponsor_id, parent_id, binary_side, status, personal_pv, country, bank_name, account_name, account_number)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, \'member\', ?, ?, ?, ?, ?, \'active\', ?, \'Nigeria\', ?, ?, ?)'
            )->execute([
                $username,
                $email,
                $isPrimary,
                $primaryEmail,
                $phone,
                password_hash($password, PASSWORD_DEFAULT),
                $first,
                $last,
                $packageRow['id'],
                $awardRank,
                $sponsorId,
                $parentId,
                $binarySide,
                (int) $packageRow['pv'],
                $bankName,
                $accountName,
                $accountNumber,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO users (member_code, username, email, phone, password_hash, first_name, last_name, role, package_id, award_rank, sponsor_id, parent_id, binary_side, status, personal_pv, country, bank_name, account_name, account_number)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, \'member\', ?, ?, ?, ?, ?, \'active\', ?, \'Nigeria\', ?, ?, ?)'
            )->execute([
                $username,
                $email,
                $phone,
                password_hash($password, PASSWORD_DEFAULT),
                $first,
                $last,
                $packageRow['id'],
                $awardRank,
                $sponsorId,
                $parentId,
                $binarySide,
                (int) $packageRow['pv'],
                $bankName,
                $accountName,
                $accountNumber,
            ]);
        }
        $userId = (int) $pdo->lastInsertId();
        if ($hasMulti && !empty($input['makePrimary']) && $isPrimary === 0 && $normEmail !== '') {
            if (($actor['role'] ?? null) === 'admin' || (is_array($actor) && normalize_account_email($actor['email'] ?? '') === $normEmail)) {
                set_primary_account_for_email($pdo, $userId);
            }
        }
        $code = 'CBR' . str_pad((string) $userId, 5, '0', STR_PAD_LEFT);
        $pdo->prepare('UPDATE users SET member_code = ? WHERE id = ?')->execute([$code, $userId]);
        $pdo->prepare('INSERT INTO wallets (user_id, available_balance) VALUES (?, 0)')->execute([$userId]);

        if ($paymentRow) {
            $consume = $pdo->prepare(
                "UPDATE registration_payments
                 SET status = 'registered', user_id = ?, updated_at = NOW()
                 WHERE reference = ? AND status = 'paid'"
            );
            $consume->execute([$userId, $paymentRow['reference']]);
            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('PAYMENT_CONSUME_FAILED');
            }
            payment_audit_log('registration.payment_consumed', [
                'outcome' => 'registered',
                'reference' => (string) $paymentRow['reference'],
                'related_id' => (int) ($paymentRow['id'] ?? 0),
                'user_id' => $userId,
            ]);
        }

        if ($sponsorId) {
            registration_apply_sponsor_rewards($pdo, $userId, $first, $last, $sponsorId, $parentId, $binarySide, $packageRow);
        }

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    return [
        'ok' => true,
        'username' => $username,
        'memberCode' => $code,
        'side' => $binarySide,
        'userId' => $userId,
    ];
}

/**
 * Package identity rules for registration payments.
 * Both package_id and package_name must match when both are present on the payment row.
 */
function assert_registration_payment_package_match(array $paymentRow, array $packageRow): void
{
    $payId = (int) ($paymentRow['package_id'] ?? 0);
    $payName = trim((string) ($paymentRow['package_name'] ?? ''));
    $pkgId = (int) $packageRow['id'];
    $pkgName = (string) $packageRow['name'];

    if ($payId > 0 && $payName !== '') {
        if ($payId !== $pkgId || strcasecmp($payName, $pkgName) !== 0) {
            throw new RuntimeException('PAYMENT_PACKAGE_MISMATCH');
        }
        return;
    }
    if ($payId > 0) {
        // Historical: id only.
        if ($payId !== $pkgId) {
            throw new RuntimeException('PAYMENT_PACKAGE_MISMATCH');
        }
        payment_audit_log('registration.package_legacy', [
            'outcome' => 'id_only',
            'related_id' => (int) ($paymentRow['id'] ?? 0),
        ]);
        return;
    }
    if ($payName !== '') {
        // Historical: name only.
        if (strcasecmp($payName, $pkgName) !== 0) {
            throw new RuntimeException('PAYMENT_PACKAGE_MISMATCH');
        }
        payment_audit_log('registration.package_legacy', [
            'outcome' => 'name_only',
            'related_id' => (int) ($paymentRow['id'] ?? 0),
        ]);
        return;
    }
    throw new RuntimeException('PAYMENT_PACKAGE_INCOMPLETE');
}

function registration_apply_sponsor_rewards(
    PDO $pdo,
    int $userId,
    string $first,
    string $last,
    int $sponsorId,
    $parentId,
    $binarySide,
    array $packageRow
): void {
    add_leg_pv($pdo, (int) $parentId, (string) $binarySide, (int) $packageRow['pv']);
    process_upline_pairing($pdo, (int) $parentId);
    $pv = (int) ($packageRow['pv'] ?? 0);
    $directRate = (float) setting('direct_rate', '30');
    $bonus = $pv > 0
        ? decimal_calc_pv_bonus($pv, pv_exchange_rate(), $directRate)
        : (float) ($packageRow['direct_bonus'] ?? 0);
    $label = trim($first . ' ' . $last);

    // Lock sponsor wallet before any commission/transaction writes (caller owns the txn).
    $walletLock = $pdo->prepare('SELECT user_id, available_balance FROM wallets WHERE user_id = ? FOR UPDATE');
    $walletLock->execute([$sponsorId]);
    $walletRow = $walletLock->fetch(PDO::FETCH_ASSOC);
    if (!$walletRow) {
        throw new RuntimeException('SPONSOR_WALLET_MISSING');
    }

    $pdo->prepare(
        'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
         VALUES (?, ?, \'Direct Referral\', ?, ?, ?, \'Approved\', CURDATE())'
    )->execute([$sponsorId, $label, $packageRow['name'], (int) $packageRow['pv'], $bonus]);
    $reference = 'TX-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    $pdo->prepare(
        'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
         VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
    )->execute([$sponsorId, $reference, 'Direct referral', $bonus]);
    if ($bonus > 0) {
        $walletUpd = $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?');
        $walletUpd->execute([$bonus, $sponsorId]);
        if ($walletUpd->rowCount() !== 1) {
            throw new RuntimeException('SPONSOR_WALLET_UPDATE_FAILED');
        }
    }
    registration_pay_indirect($pdo, $userId, $label, $sponsorId, $packageRow);
}

/**
 * Pay unilevel indirect commissions for generations 1-6 above the direct sponsor.
 * Rates come only from indirect_generation_rates() (authoritative).
 * Traversal: start at direct sponsor, walk sponsor_id chain; each hop is one generation.
 * Suspended ancestors are skipped (no pay) but the walk continues.
 */
function registration_pay_indirect(PDO $pdo, int $newUserId, string $newName, int $sponsorId, array $packageRow): void
{
    $rates = indirect_generation_rates();
    $pv = (int) ($packageRow['pv'] ?? 0);
    $pvRate = pv_exchange_rate();
    $hasMaxGenCol = has_package_comp_columns($pdo);
    $upline = $pdo->prepare('SELECT sponsor_id FROM users WHERE id = ?');
    $status = $pdo->prepare(
        $hasMaxGenCol
            ? 'SELECT u.status, COALESCE(p.indirect_max_generation, 6) AS max_gen FROM users u LEFT JOIN packages p ON p.id = u.package_id WHERE u.id = ?'
            : 'SELECT status, 6 AS max_gen FROM users WHERE id = ?'
    );
    $walletLock = $pdo->prepare('SELECT user_id, available_balance FROM wallets WHERE user_id = ? FOR UPDATE');
    $walletUpd = $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?');
    $current = $sponsorId;
    $paidAncestors = [];
    foreach ($rates as $index => $rate) {
        $genNumber = $index + 2;
        $upline->execute([$current]);
        $ancestorId = (int) $upline->fetchColumn();
        if ($ancestorId < 1) {
            break;
        }
        if (isset($paidAncestors[$ancestorId])) {
            $current = $ancestorId;
            continue;
        }
        $status->execute([$ancestorId]);
        $ancRow = $status->fetch(PDO::FETCH_ASSOC);
        $ancestorStatus = (string) ($ancRow['status'] ?? '');
        $maxGen = (int) ($ancRow['max_gen'] ?? 0);
        $amount = decimal_calc_pv_bonus($pv, $pvRate, (float) $rate);
        if ($ancestorStatus !== 'suspended' && $genNumber <= $maxGen && $amount > 0) {
            $walletLock->execute([$ancestorId]);
            $walletRow = $walletLock->fetch(PDO::FETCH_ASSOC);
            if (!$walletRow) {
                throw new RuntimeException('INDIRECT_WALLET_MISSING');
            }

            $pdo->prepare(
                'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
                 VALUES (?, ?, \'Indirect Referral\', ?, ?, ?, \'Approved\', CURDATE())'
            )->execute([$ancestorId, $newName, $packageRow['name'], $pv, $amount]);
            $reference = sprintf(
                'ZGV-I%d-%05d-%05d-%s',
                $genNumber,
                $newUserId,
                $ancestorId,
                strtoupper(bin2hex(random_bytes(4)))
            );
            $pdo->prepare(
                'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
            )->execute([$ancestorId, $reference, 'Indirect referral gen ' . $genNumber, $amount]);
            $walletUpd->execute([$amount, $ancestorId]);
            if ($walletUpd->rowCount() !== 1) {
                throw new RuntimeException('INDIRECT_WALLET_UPDATE_FAILED');
            }
            $paidAncestors[$ancestorId] = true;
        }
        $current = $ancestorId;
    }
}

function verify_flutterwave_transaction(string $txRef, ?string $transactionId = null, array $expects = []): array
{
    $txRef = trim($txRef);
    $transactionId = $transactionId !== null ? trim($transactionId) : '';
    if ($txRef === '' && $transactionId === '') {
        return ['ok' => false, 'error' => 'Missing payment reference.'];
    }

    if ($transactionId !== '' && ctype_digit($transactionId)) {
        $result = flutterwave_request('GET', '/transactions/' . rawurlencode($transactionId) . '/verify');
    } else {
        $result = flutterwave_request('GET', '/transactions/verify_by_reference?tx_ref=' . rawurlencode($txRef));
    }

    if (empty($result['ok'])) {
        return [
            'ok' => false,
            'error' => (string) ($result['message'] ?? $result['error'] ?? 'Payment could not be verified.'),
        ];
    }
    $data = $result['data'] ?? [];
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Payment was not successful.'];
    }
    return validate_flutterwave_success_payload($data, $txRef, $expects);
}

function ensure_award_rank_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();
    $cols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('award_rank', $cols, true)) {
        apply_runtime_ddl('SCHEMA_AWARD_RANK_MISSING', static function () use ($pdo): void {
            $pdo->exec("ALTER TABLE users ADD COLUMN award_rank VARCHAR(60) NOT NULL DEFAULT 'Member' AFTER package_id");
        });
    }
    $done = true;
}

function award_rank_options(): array
{
    return [
        'Member',
        '1 Star',
        '2 Star',
        '3 Star',
        'Bronze',
        'Silver',
        'Gold',
        'Diamond',
        'Crown',
        'Ambassador',
    ];
}

/**
 * Indirect (unilevel) commission % for generations 1 through 6
 * above the direct sponsor. Combined total: 5.5%.
 */
function indirect_generation_rates(): array
{
    return [2, 1, 1, 0.5, 0.5];
}

/**
 * Generation ladder from root (first) down to the deepest end.
 * Gen 0 = Ambassador ? later gens step down until Member.
 */
function award_rank_ladder(): array
{
    return [
        'Ambassador',
        'Crown',
        'Diamond',
        'Gold',
        'Silver',
        'Bronze',
        '3 Star',
        '2 Star',
        '1 Star',
        'Member',
    ];
}

function award_rank_for_generation(int $generation): string
{
    $ladder = award_rank_ladder();
    $generation = max(0, $generation);
    if ($generation >= count($ladder)) {
        return 'Member';
    }
    return $ladder[$generation];
}

/**
 * Recalculate every member's award_rank from binary-tree generation.
 * Returns number of rows updated.
 */
function sync_award_ranks_by_generation(?PDO $pdo = null): int
{
    $pdo = $pdo ?: db();
    ensure_award_rank_schema($pdo);

    $rows = $pdo->query(
        "SELECT id, parent_id, award_rank
         FROM users
         WHERE role = 'member'"
    )->fetchAll();
    if (!$rows) {
        return 0;
    }

    $byId = [];
    foreach ($rows as $row) {
        $byId[(int) $row['id']] = $row;
    }

    $generationOf = static function (array $row) use ($byId): int {
        $count = 0;
        $current = $row;
        $guard = 0;
        while (!empty($current['parent_id']) && $guard < 50) {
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

    $update = $pdo->prepare('UPDATE users SET award_rank = ? WHERE id = ? AND award_rank <> ?');
    $changed = 0;
    foreach ($rows as $row) {
        $rank = award_rank_for_generation($generationOf($row));
        $current = trim((string) ($row['award_rank'] ?? '')) ?: 'Member';
        if ($current === $rank) {
            continue;
        }
        // Only rewrite when the stored value differs from the target rank.
        $update->execute([$rank, (int) $row['id'], $rank]);
        $changed += $update->rowCount() > 0 ? 1 : 0;
    }
    return $changed;
}

function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    if (is_session_expired()) {
        destroy_authenticated_session();
        return null;
    }
    ensure_award_rank_schema();
    ensure_pv_awards_schema();
    $pdo = db();
    $primarySelect = has_multi_account_schema($pdo)
        ? 'u.is_primary, u.primary_email,'
        : '1 AS is_primary, u.email AS primary_email,';
    $stmt = $pdo->prepare(
        "SELECT u.id, u.member_code, u.username, u.email, $primarySelect u.phone, u.first_name, u.last_name,
                u.role, u.status, u.personal_pv, u.left_pv, u.right_pv,
                COALESCE(u.cumulative_left_pv, 0) AS cumulative_left_pv,
                COALESCE(u.cumulative_right_pv, 0) AS cumulative_right_pv,
                u.binary_side,
                u.city, u.country, u.bank_name, u.account_name, u.account_number,
                u.award_rank,
                p.code AS package_code, p.name AS package_name,
                s.member_code AS sponsor_code,
                par.member_code AS parent_code,
                par.username AS parent_username
         FROM users u
         LEFT JOIN packages p ON p.id = u.package_id
         LEFT JOIN users s ON s.id = u.sponsor_id
         LEFT JOIN users par ON par.id = u.parent_id
         WHERE u.id = ?"
    );
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    return $user ?: null;
}

function member_tree(int $userId): array
{
    $stmt = db()->query(
        'SELECT u.id, u.member_code, u.first_name, u.last_name, u.status, u.personal_pv,
                u.left_pv, u.right_pv, u.binary_side, u.parent_id,
                p.name AS package_name, s.member_code AS sponsor_code, par.member_code AS parent_code
         FROM users u
         LEFT JOIN packages p ON p.id = u.package_id
         LEFT JOIN users s ON s.id = u.sponsor_id
         LEFT JOIN users par ON par.id = u.parent_id
         WHERE u.role = \'member\''
    );
    $byId = [];
    $children = [];
    foreach ($stmt as $row) {
        $id = (int) $row['id'];
        $byId[$id] = $row;
        if ($row['parent_id']) {
            $children[(int) $row['parent_id']][$row['binary_side']] = $id;
        }
    }
    if (!isset($byId[$userId])) {
        return [];
    }
    $build = function (int $id, int $generation, ?string $rootLeg) use (&$build, $byId, $children): array {
        $row = $byId[$id];
        $node = [
            'id' => $row['member_code'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'package' => $row['package_name'] ?: '',
            'pv' => (int) $row['personal_pv'],
            'status' => $row['status'],
            'position' => $generation === 0 ? 'Root' : ucfirst((string) $row['binary_side']),
            'generation' => $generation,
            'sponsor' => $row['sponsor_code'] ?: '-',
            'parent' => $row['parent_code'] ?: '-',
            'placementId' => $row['parent_code'] ?: '-',
            'binarySide' => $row['binary_side'] ? ucfirst((string) $row['binary_side']) : 'Root',
            'leftPv' => $generation === 0 ? (int) $row['left_pv'] : null,
            'rightPv' => $generation === 0 ? (int) $row['right_pv'] : null,
            'isYou' => $generation === 0,
            'side' => $rootLeg,
        ];
        if ($generation === 0) {
            $node['shortName'] = 'You';
        }
        $leftId = $children[$id]['left'] ?? null;
        $rightId = $children[$id]['right'] ?? null;
        if ($leftId || $rightId) {
            $node['showEmpty'] = true;
        }
        if ($leftId) {
            $node['left'] = $build($leftId, $generation + 1, $generation === 0 ? 'left' : $rootLeg);
        }
        if ($rightId) {
            $node['right'] = $build($rightId, $generation + 1, $generation === 0 ? 'right' : $rootLeg);
        }
        return $node;
    };
    return $build($userId, 0, null);
}

function setting(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string) $value;
}

function app_timezone(): DateTimeZone
{
    return new DateTimeZone('Africa/Lagos');
}

function ensure_eagle_lands_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();

    $walletCols = $pdo->query('SHOW COLUMNS FROM wallets')->fetchAll(PDO::FETCH_COLUMN);
    $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
    $needWallet = !in_array('eagle_lands_balance', $walletCols, true);
    $needWd = !in_array('reserved_amount', $wdCols, true);
    if ($needWallet || $needWd) {
        apply_runtime_ddl('SCHEMA_EAGLE_LANDS_MISSING', static function () use ($pdo, $needWallet, $needWd): void {
            if ($needWallet) {
                $pdo->exec('ALTER TABLE wallets ADD COLUMN eagle_lands_balance DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER available_balance');
            }
            if ($needWd) {
                $pdo->exec('ALTER TABLE withdrawals ADD COLUMN reserved_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER amount');
            }
        });
    }

    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_key = setting_key'
    );
    foreach ([
        'withdraw_day' => 'saturday',
        'withdraw_cash_percent' => '60',
        'withdraw_reserve_percent' => '40',
    ] as $key => $value) {
        $stmt->execute([$key, $value]);
    }

    $done = true;
}

function ensure_store_sales_bonus_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = $pdo ?: db();

    // Never run DDL inside an active transaction � MySQL implicitly commits on CREATE TABLE.
    $tableExists = (bool) $pdo->query(
        "SELECT 1
         FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name = 'store_sales_bonus_awards'
         LIMIT 1"
    )->fetchColumn();

    if (!$tableExists) {
        if ($pdo->inTransaction()) {
            throw new RuntimeException(
                'store_sales_bonus_awards is missing; call ensure_store_sales_bonus_schema() before beginning a transaction.'
            );
        }
        apply_runtime_ddl('SCHEMA_STORE_SALES_BONUS_MISSING', static function () use ($pdo): void {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS store_sales_bonus_awards (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    store_id INT UNSIGNED NOT NULL,
                    owner_user_id INT UNSIGNED NOT NULL,
                    threshold_level INT UNSIGNED NOT NULL,
                    target_amount DECIMAL(14,2) NOT NULL,
                    bonus_amount DECIMAL(14,2) NOT NULL,
                    sales_total DECIMAL(14,2) NOT NULL,
                    reference VARCHAR(40) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_store_bonus_level (store_id, threshold_level),
                    UNIQUE KEY uq_store_bonus_reference (reference),
                    KEY idx_store_bonus_owner (owner_user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        });
    }

    // Settings inserts are DML and safe inside a transaction.
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_key = setting_key'
    );
    foreach ([
        'store_sales_target' => '3000000',
        'store_sales_bonus' => '0',
    ] as $key => $value) {
        $stmt->execute([$key, $value]);
    }
    $done = true;
}

function store_sales_bonus_config(?PDO $pdo = null): array
{
    ensure_store_sales_bonus_schema($pdo);
    $target = max(0, (float) setting('store_sales_target', '3000000'));
    $bonus = max(0, (float) setting('store_sales_bonus', '0'));
    if ($target <= 0) {
        $target = 3000000;
    }
    return [
        'target' => $target,
        'bonus' => $bonus,
        'enabled' => $bonus > 0,
    ];
}

function store_completed_sales_total(int $storeId, ?PDO $pdo = null): float
{
    $pdo = $pdo ?: db();
    ensure_order_payment_schema($pdo);
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(quantity * unit_price), 0)
         FROM orders
         WHERE store_id = ? AND status = 'Completed' AND payment_status = 'paid'"
    );
    $stmt->execute([$storeId]);
    return round((float) $stmt->fetchColumn(), 2);
}

/**
 * Award repeating store sales bonuses each time completed sales cross the admin target
 * (default ?3,000,000). Bonus amount is set by admin.
 */
function maybe_award_store_sales_bonuses(int $storeId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?: db();
    // Schema/DDL must already be ensured before any outer transaction begins.
    // This call is a no-op once warm, and refuses CREATE TABLE while inTransaction().
    ensure_store_sales_bonus_schema($pdo);
    $config = store_sales_bonus_config($pdo);
    $awarded = [];
    $ownsTx = false;

    if ($config['bonus'] <= 0 || $config['target'] <= 0) {
        return [
            'awarded' => [],
            'salesTotal' => store_completed_sales_total($storeId, $pdo),
            'config' => $config,
        ];
    }

    try {
        // Join the caller's transaction when present; never commit/roll it back yourself.
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $ownsTx = true;
        }

        $storeStmt = $pdo->prepare('SELECT id, owner_user_id, name FROM stores WHERE id = ? LIMIT 1 FOR UPDATE');
        $storeStmt->execute([$storeId]);
        $store = $storeStmt->fetch();
        if (!$store) {
            if ($ownsTx) {
                $pdo->rollBack();
            }
            return ['awarded' => [], 'salesTotal' => 0.0, 'config' => $config];
        }

        $ownerId = (int) $store['owner_user_id'];
        $salesTotal = store_completed_sales_total($storeId, $pdo);
        $levelsDue = (int) floor($salesTotal / $config['target']);
        if ($levelsDue < 1) {
            if ($ownsTx) {
                $pdo->commit();
            }
            return ['awarded' => [], 'salesTotal' => $salesTotal, 'config' => $config];
        }

        $existingStmt = $pdo->prepare(
            'SELECT threshold_level FROM store_sales_bonus_awards WHERE store_id = ? FOR UPDATE'
        );
        $existingStmt->execute([$storeId]);
        $have = [];
        foreach ($existingStmt->fetchAll(PDO::FETCH_COLUMN) as $level) {
            $have[(int) $level] = true;
        }

        for ($level = 1; $level <= $levelsDue; $level++) {
            if (isset($have[$level])) {
                continue;
            }

            $wallet = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ? FOR UPDATE');
            $wallet->execute([$ownerId]);
            if ($wallet->fetch() === false) {
                $pdo->prepare('INSERT INTO wallets (user_id, available_balance, eagle_lands_balance) VALUES (?, 0, 0)')
                    ->execute([$ownerId]);
            }

            $reference = 'SB-' . $storeId . '-L' . $level . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            try {
                $pdo->prepare(
                    'INSERT INTO store_sales_bonus_awards
                        (store_id, owner_user_id, threshold_level, target_amount, bonus_amount, sales_total, reference)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $storeId,
                    $ownerId,
                    $level,
                    $config['target'],
                    $config['bonus'],
                    $salesTotal,
                    $reference,
                ]);
            } catch (PDOException $e) {
                // Only treat MySQL duplicate-key (1062) as an already-awarded race.
                $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
                if ($driverCode === 1062) {
                    continue;
                }
                throw $e;
            }

            $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?')
                ->execute([$config['bonus'], $ownerId]);

            $milestone = $config['target'] * $level;
            $pdo->prepare(
                'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, \'Store Bonus\', ?, ?, \'Approved\', CURDATE())'
            )->execute([
                $ownerId,
                $reference,
                'Store sales bonus for reaching ?' . number_format($milestone, 0) . ' completed sales',
                $config['bonus'],
            ]);

            $awarded[] = [
                'level' => $level,
                'target' => $config['target'],
                'milestone' => $milestone,
                'bonus' => $config['bonus'],
                'reference' => $reference,
            ];
        }

        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'awarded' => $awarded,
        'salesTotal' => store_completed_sales_total($storeId, $pdo),
        'config' => $config,
    ];
}

function store_sales_bonus_summary(int $storeId, int $ownerUserId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?: db();
    ensure_store_sales_bonus_schema($pdo);
    $config = store_sales_bonus_config($pdo);
    $salesTotal = store_completed_sales_total($storeId, $pdo);
    $target = (float) $config['target'];
    $levelsEarned = $target > 0 ? (int) floor($salesTotal / $target) : 0;
    $intoCurrent = $target > 0 ? fmod($salesTotal, $target) : 0.0;
    if ($intoCurrent < 0) {
        $intoCurrent = 0.0;
    }
    $remaining = $target > 0 ? max(0, $target - $intoCurrent) : 0.0;
    if ($levelsEarned > 0 && abs($intoCurrent) < 0.00001) {
        $intoCurrent = $target;
        $remaining = 0.0;
    }

    $wallet = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ?');
    $wallet->execute([$ownerUserId]);
    $balance = (float) ($wallet->fetchColumn() ?: 0);

    $awardsStmt = $pdo->prepare(
        'SELECT threshold_level, target_amount, bonus_amount, sales_total, reference, created_at
         FROM store_sales_bonus_awards
         WHERE store_id = ?
         ORDER BY threshold_level DESC'
    );
    $awardsStmt->execute([$storeId]);
    $awards = [];
    $bonusPaid = 0.0;
    foreach ($awardsStmt as $row) {
        $bonusPaid += (float) $row['bonus_amount'];
        $awards[] = [
            'level' => (int) $row['threshold_level'],
            'target' => (float) $row['target_amount'],
            'bonus' => (float) $row['bonus_amount'],
            'salesTotal' => (float) $row['sales_total'],
            'milestone' => (float) $row['target_amount'] * (int) $row['threshold_level'],
            'reference' => $row['reference'],
            'date' => date('d M Y H:i', strtotime($row['created_at'])),
        ];
    }

    return [
        'target' => $target,
        'bonus' => (float) $config['bonus'],
        'enabled' => !empty($config['enabled']),
        'salesTotal' => $salesTotal,
        'levelsEarned' => $levelsEarned,
        'progressAmount' => round($intoCurrent, 2),
        'remainingToNext' => round($remaining, 2),
        'progressPercent' => $target > 0 ? min(100, round(($intoCurrent / $target) * 100, 1)) : 0,
        'walletBalance' => $balance,
        'bonusPaid' => round($bonusPaid, 2),
        'awards' => $awards,
    ];
}

/**
 * Eagle land and Homes LTD 40/60 split applies only from Vision through Platinum.
 * Plans below Vision (or no package) withdraw without that reduction.
 */
function eagle_lands_package_codes(): array
{
    return ['vision', 'silver', 'gold', 'diamond', 'platinum', 'visionary', 'imperial', 'gold_growth', 'outstanding', 'royal'];
}

function package_uses_eagle_lands_split(?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    $code = strtolower(trim((string) ($user['package_code'] ?? '')));
    if ($code === '') {
        return false;
    }
    // Strict: Vision through Platinum only (no package-price fallback).
    return in_array($code, eagle_lands_package_codes(), true);
}

function withdrawal_policy(?array $user = null): array
{
    ensure_eagle_lands_schema();
    $cashPercent = max(0, min(100, (float) setting('withdraw_cash_percent', '60')));
    $reservePercent = max(0, min(100, (float) setting('withdraw_reserve_percent', '40')));
    if ($cashPercent <= 0) {
        $cashPercent = 60;
    }
    if ($reservePercent <= 0) {
        $reservePercent = 40;
    }
    $now = new DateTimeImmutable('now', app_timezone());
    $isSaturday = ((int) $now->format('N')) === 6;
    $eligible = package_uses_eagle_lands_split($user);
    if (!$eligible) {
        $cashPercent = 100;
        $reservePercent = 0;
    }
    return [
        'day' => 'Saturday',
        'cashPercent' => $cashPercent,
        'reservePercent' => $reservePercent,
        'isWithdrawDay' => $isSaturday,
        'today' => $now->format('l'),
        'timezone' => 'Africa/Lagos',
        'eagleLandsEligible' => $eligible,
        'eagleLandsSplit' => $eligible && $reservePercent > 0,
        'eagleLandsPackages' => eagle_lands_package_codes(),
    ];
}

function withdrawal_split(float $cashAmount, ?array $user = null): array
{
    $policy = withdrawal_policy($user);
    $cashPercent = (float) $policy['cashPercent'];
    $reservePercent = (float) $policy['reservePercent'];
    $cash = round($cashAmount, 2);
    if ($reservePercent <= 0 || $cashPercent <= 0 || empty($policy['eagleLandsSplit'])) {
    return [
            'cash' => $cash,
            'reserved' => 0.0,
            'total' => $cash,
            'cashPercent' => $cashPercent,
            'reservePercent' => 0.0,
            'eagleLandsSplit' => false,
        ];
    }
    $reserved = round($cash * ($reservePercent / $cashPercent), 2);
    return [
        'cash' => $cash,
        'reserved' => $reserved,
        'total' => round($cash + $reserved, 2),
        'cashPercent' => $cashPercent,
        'reservePercent' => $reservePercent,
        'eagleLandsSplit' => true,
    ];
}

function require_user(?string $role = null): array
{
    start_session();
    if (!empty($_SESSION['user_id']) && is_session_expired()) {
        destroy_authenticated_session();
        json_out([
            'ok' => false,
            'code' => 'SESSION_EXPIRED',
            'expired' => true,
            'error' => SESSION_EXPIRED_MESSAGE,
        ], 401);
    }
    $user = current_user();
    if (!$user) {
        json_out(['ok' => false, 'error' => 'Sign in required.'], 401);
    }
    if (($user['status'] ?? '') === 'suspended') {
        destroy_authenticated_session();
        json_out(['ok' => false, 'error' => 'This account has been suspended or deactivated.'], 403);
    }
    if ($role !== null && $user['role'] !== $role) {
        json_out(['ok' => false, 'error' => 'This account cannot open that area.'], 403);
    }
    return $user;
}

function require_page_user(string $role, string $loginUrl): array
{
    start_session();
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    if (empty($_SESSION['user_id'])) {
        header('Location: ' . $loginUrl);
        exit;
    }
    if (is_session_expired()) {
        destroy_authenticated_session();
        $sep = str_contains($loginUrl, '?') ? '&' : '?';
        header('Location: ' . $loginUrl . $sep . 'expired=1');
        exit;
    }
    $user = current_user();
    if (!$user || ($user['status'] ?? '') === 'suspended' || ($user['role'] ?? '') !== $role) {
        destroy_authenticated_session();
        header('Location: ' . $loginUrl);
        exit;
    }
    touch_session_activity();
    return $user;
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token = null): void
{
    start_session();
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    $provided = $token ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? ''));
    if ($expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
        json_out(['ok' => false, 'error' => 'Invalid or missing security token. Please refresh and try again.'], 403);
    }
    if (!empty($_SESSION['user_id'])) {
        touch_session_activity();
    }
}

function get_leg_under_ancestor(PDO $pdo, int $childId, int $ancestorId): ?string
{
    $parentStmt = $pdo->prepare('SELECT parent_id, binary_side FROM users WHERE id = ?');
    $curr = $childId;
    $guard = 0;
    while ($curr > 0 && $guard < 60) {
        $parentStmt->execute([$curr]);
        $row = $parentStmt->fetch();
        if (!$row || empty($row['parent_id'])) {
            return null;
        }
        if ((int) $row['parent_id'] === $ancestorId) {
            return $row['binary_side'] ?: null;
        }
        $curr = (int) $row['parent_id'];
        $guard++;
    }
    return null;
}

function is_binary_qualified(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare("SELECT id FROM users WHERE sponsor_id = ? AND status = 'active'");
    $stmt->execute([$userId]);
    $sponsored = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($sponsored) < 2) {
        return false;
    }
    $hasLeft = false;
    $hasRight = false;
    foreach ($sponsored as $childId) {
        $leg = get_leg_under_ancestor($pdo, (int) $childId, $userId);
        if ($leg === 'left') {
            $hasLeft = true;
        } elseif ($leg === 'right') {
            $hasRight = true;
        }
        if ($hasLeft && $hasRight) {
            return true;
        }
    }
    return false;
}

function settle_binary_pairing(PDO $pdo, int $userId): ?array
{
    $pairPv = (int) setting('pair_pv', '40');
    if ($pairPv <= 0) {
        $pairPv = 40;
    }

    $stmt = $pdo->prepare(
        'SELECT u.id, u.first_name, u.last_name, u.left_pv, u.right_pv, u.status, u.package_id,
                p.name AS package_name, p.pair_amount, p.daily_pairs, p.daily_cap
         FROM users u
         LEFT JOIN packages p ON p.id = u.package_id
         WHERE u.id = ? AND u.role = \'member\' FOR UPDATE'
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user || $user['status'] !== 'active' || empty($user['package_id'])) {
        return null;
    }

    $qualRequired = setting('binary_qualification', '1') === '1';
    if ($qualRequired && !is_binary_qualified($pdo, $userId)) {
        return null;
    }

    $leftPv = (int) $user['left_pv'];
    $rightPv = (int) $user['right_pv'];
    $possiblePairs = (int) floor(min($leftPv, $rightPv) / $pairPv);
    if ($possiblePairs < 1) {
        return null;
    }

    $pairAmount = (float) $user['pair_amount'];
    $dailyPairsLimit = (int) $user['daily_pairs'];
    $dailyCapLimit = (float) $user['daily_cap'];

    $todayStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(amount), 0) AS amount_today, COALESCE(SUM(pv), 0) AS pv_today
         FROM commissions
         WHERE user_id = ? AND commission_type = \'Pairing\' AND earned_on = CURDATE()'
    );
    $todayStmt->execute([$userId]);
    $todayRow = $todayStmt->fetch();
    $amountEarnedToday = (float) $todayRow['amount_today'];
    $pairsEarnedToday = (int) floor(((int) $todayRow['pv_today']) / $pairPv);

    $remainingPairs = max(0, $dailyPairsLimit - $pairsEarnedToday);
    if ($dailyCapLimit > 0 && $pairAmount > 0) {
        $remainingByCap = max(0, (int) floor(($dailyCapLimit - $amountEarnedToday) / $pairAmount));
        $remainingPairs = min($remainingPairs, $remainingByCap);
    }

    $pairsToPay = min($possiblePairs, $remainingPairs);
    if ($pairsToPay < 1) {
        return null;
    }

    $pvDeducted = $pairsToPay * $pairPv;
    $totalAmount = round($pairsToPay * $pairAmount, 2);

    // Lock wallet before PV deduction or commission/transaction writes (caller owns the txn).
    $walletLock = $pdo->prepare('SELECT user_id FROM wallets WHERE user_id = ? FOR UPDATE');
    $walletLock->execute([$userId]);
    if ($walletLock->fetch(PDO::FETCH_ASSOC) === false) {
        throw new RuntimeException('PAIRING_WALLET_MISSING');
    }

    // Deduct matched PV
    $pdo->prepare('UPDATE users SET left_pv = left_pv - ?, right_pv = right_pv - ? WHERE id = ?')
        ->execute([$pvDeducted, $pvDeducted, $userId]);

    // Insert commission
    $pdo->prepare(
        'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
         VALUES (?, \'Left / Right match\', \'Pairing\', ?, ?, ?, \'Approved\', CURDATE())'
    )->execute([$userId, $user['package_name'], $pvDeducted, $totalAmount]);

    // Insert transaction
    $reference = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    $description = $pairsToPay === 1 ? 'Pairing match (1 pair)' : "Pairing match ({$pairsToPay} pairs)";
    $pdo->prepare(
        'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
         VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
    )->execute([$userId, $reference, $description, $totalAmount]);

    // Credit wallet and require exactly one affected row.
    $walletUpd = $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?');
    $walletUpd->execute([$totalAmount, $userId]);
    if ($walletUpd->rowCount() !== 1) {
        throw new RuntimeException('PAIRING_WALLET_UPDATE_FAILED');
    }

    return [
        'userId' => $userId,
        'pairs' => $pairsToPay,
        'pv' => $pvDeducted,
        'amount' => $totalAmount,
    ];
}

function process_upline_pairing(PDO $pdo, int $startParentId): array
{
    $results = [];
    $current = $startParentId;
    $parentStmt = $pdo->prepare('SELECT parent_id FROM users WHERE id = ?');
    $guard = 0;
    while ($current > 0 && $guard < 60) {
        $res = settle_binary_pairing($pdo, $current);
        if ($res) {
            $results[] = $res;
        }
        $parentStmt->execute([$current]);
        $next = $parentStmt->fetchColumn();
        $current = $next ? (int) $next : 0;
        $guard++;
    }
    return $results;
}

if (!function_exists('add_leg_pv')) {
    function add_leg_pv(PDO $pdo, int $parentId, string $side, int $pv): void
    {
        ensure_pv_awards_schema($pdo);
        $updateLeft = $pdo->prepare(
            'UPDATE users
             SET left_pv = left_pv + ?, cumulative_left_pv = cumulative_left_pv + ?
             WHERE id = ?'
        );
        $updateRight = $pdo->prepare(
            'UPDATE users
             SET right_pv = right_pv + ?, cumulative_right_pv = cumulative_right_pv + ?
             WHERE id = ?'
        );
        $parent = $pdo->prepare('SELECT parent_id, binary_side FROM users WHERE id = ?');
        $current = $parentId;
        $leg = $side;
        $guard = 0;
        $touched = [];
        while ($current && $guard < 60) {
            if ($leg === 'left') {
                $updateLeft->execute([$pv, $pv, $current]);
            } else {
                $updateRight->execute([$pv, $pv, $current]);
            }
            record_monthly_leg_pv($pdo, (int) $current, $leg, $pv);
            $touched[(int) $current] = true;
            $parent->execute([$current]);
            $row = $parent->fetch();
            if (!$row || empty($row['parent_id'])) {
                break;
            }
            $leg = $row['binary_side'] ?: $leg;
            $current = (int) $row['parent_id'];
            $guard++;
        }
        foreach (array_keys($touched) as $userId) {
            evaluate_pv_awards($pdo, (int) $userId);
        }
    }
}

/**
 * Grant active PV awards once when cumulative left/right thresholds are met.
 * Caller owns the transaction. Cash credits require a locked wallet row.
 *
 * @return list<array{award_id:int,title:string,cash_amount:float,material_prize:string}>
 */
function evaluate_pv_awards(PDO $pdo, int $userId): array
{
    if (has_monthly_awards_schema($pdo)) {
        return evaluate_monthly_wealth_awards($pdo, $userId);
    }
    if ($userId < 1) {
        return [];
    }
    ensure_pv_awards_schema($pdo);

    $userStmt = $pdo->prepare(
        'SELECT id, cumulative_left_pv, cumulative_right_pv, status
         FROM users
         WHERE id = ? AND role = \'member\'
         LIMIT 1'
    );
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || ($user['status'] ?? '') !== 'active') {
        return [];
    }

    $cumLeft = (int) ($user['cumulative_left_pv'] ?? 0);
    $cumRight = (int) ($user['cumulative_right_pv'] ?? 0);

    $awards = $pdo->query(
        "SELECT id, title, left_pv_required, right_pv_required, cash_amount, material_prize
         FROM pv_awards
         WHERE status = 'active'
         ORDER BY sort_order ASC, left_pv_required ASC, right_pv_required ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($awards === []) {
        return [];
    }

    $grantedStmt = $pdo->prepare('SELECT award_id FROM pv_award_grants WHERE user_id = ?');
    $grantedStmt->execute([$userId]);
    $already = [];
    foreach ($grantedStmt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        $already[(int) $aid] = true;
    }

    $insertGrant = $pdo->prepare(
        'INSERT INTO pv_award_grants (award_id, user_id, cash_amount, material_prize, granted_at)
         VALUES (?, ?, ?, ?, NOW())'
    );
    $walletLock = $pdo->prepare('SELECT user_id FROM wallets WHERE user_id = ? FOR UPDATE');
    $walletUpd = $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?');
    $commIns = $pdo->prepare(
        'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
         VALUES (?, ?, \'Award\', ?, 0, ?, \'Approved\', CURDATE())'
    );
    $txIns = $pdo->prepare(
        'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
         VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
    );

    $newly = [];
    foreach ($awards as $award) {
        $awardId = (int) $award['id'];
        if (isset($already[$awardId])) {
            continue;
        }
        $needLeft = (int) $award['left_pv_required'];
        $needRight = (int) $award['right_pv_required'];
        if ($cumLeft < $needLeft || $cumRight < $needRight) {
            continue;
        }

        $cash = round((float) $award['cash_amount'], 2);
        $material = trim((string) ($award['material_prize'] ?? ''));
        $title = trim((string) ($award['title'] ?? 'PV Award'));

        try {
            $insertGrant->execute([$awardId, $userId, $cash, $material]);
        } catch (PDOException $e) {
            // Unique (award_id, user_id) race — already granted.
            if (mysql_duplicate_key_name($e) !== '') {
                continue;
            }
            throw $e;
        }

        if ($cash > 0) {
            $walletLock->execute([$userId]);
            if ($walletLock->fetch(PDO::FETCH_ASSOC) === false) {
                throw new RuntimeException('AWARD_WALLET_MISSING');
            }
            $commIns->execute([$userId, $title, $title, $cash]);
            $reference = 'ZGV-AWD-' . $awardId . '-' . $userId . '-' . strtoupper(bin2hex(random_bytes(3)));
            $txIns->execute([$userId, $reference, 'PV award: ' . $title, $cash]);
            $walletUpd->execute([$cash, $userId]);
            if ($walletUpd->rowCount() !== 1) {
                throw new RuntimeException('AWARD_WALLET_UPDATE_FAILED');
            }
        }

        $newly[] = [
            'award_id' => $awardId,
            'title' => $title,
            'cash_amount' => $cash,
            'material_prize' => $material,
        ];
    }

    return $newly;
}

if (!function_exists('pay_indirect')) {
    /** Alias ? authoritative implementation is registration_pay_indirect(). */
    function pay_indirect(PDO $pdo, int $newUserId, string $newName, int $sponsorId, array $packageRow): void
    {
        registration_pay_indirect($pdo, $newUserId, $newName, $sponsorId, $packageRow);
    }
}

function normalize_account_email(?string $email): string
{
    return strtolower(trim((string) $email));
}

function has_multi_account_schema(?PDO $pdo = null): bool
{
    static $cache = [];
    $conn = $pdo ?: db();
    $key = spl_object_id($conn);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $cols = $conn->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
        $cache[$key] = in_array('is_primary', $cols, true) && in_array('primary_email', $cols, true);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * Resolve the Primary Account (central wallet payer) for a member account's email group.
 * Never falls back to a Secondary Account when no Primary Account exists.
 */
function resolve_primary_account(PDO $pdo, array $accountUser, bool $forUpdate = false): array
{
    if (!has_multi_account_schema($pdo) || ($accountUser['role'] ?? 'member') !== 'member') {
        return $accountUser;
    }

    $normEmail = normalize_account_email($accountUser['email'] ?? '');
    if ($normEmail === '') {
        if ((int) ($accountUser['is_primary'] ?? 0) === 1) {
            return $accountUser;
        }
        throw new RuntimeException('PRIMARY_ACCOUNT_MISSING');
    }

    $lockSql = $forUpdate ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare(
        "SELECT id, member_code, username, email, is_primary, primary_email, status, role, package_id, first_name, last_name
         FROM users
         WHERE role = 'member' AND primary_email = ? AND is_primary = 1
         LIMIT 1" . $lockSql
    );
    $stmt->execute([$normEmail]);
    $primary = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$primary) {
        throw new RuntimeException('PRIMARY_ACCOUNT_MISSING');
    }
    if (($primary['status'] ?? '') === 'suspended') {
        throw new RuntimeException('PRIMARY_ACCOUNT_SUSPENDED');
    }
    return $primary;
}

/**
 * Explicitly designate one member account as the Primary Account for its email group.
 */
function set_primary_account_for_email(PDO $pdo, int $targetUserId): array
{
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT id, member_code, username, email, role, status, is_primary, primary_email
             FROM users
             WHERE id = ?
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$targetUserId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target || ($target['role'] ?? '') !== 'member') {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }
        if (($target['status'] ?? '') === 'suspended') {
            throw new RuntimeException('ACCOUNT_SUSPENDED');
        }
        $normEmail = normalize_account_email($target['email'] ?? '');
        if ($normEmail === '') {
            throw new RuntimeException('EMAIL_REQUIRED');
        }

        // Lock all accounts in this email group to prevent concurrent primary switches.
        $groupLock = $pdo->prepare(
            "SELECT id FROM users WHERE role = 'member' AND LOWER(TRIM(email)) = ? FOR UPDATE"
        );
        $groupLock->execute([$normEmail]);
        $groupLock->fetchAll(PDO::FETCH_COLUMN);

        $pdo->prepare(
            "UPDATE users
             SET is_primary = 0, primary_email = NULL
             WHERE role = 'member' AND (LOWER(TRIM(email)) = ? OR primary_email = ?) AND id <> ?"
        )->execute([$normEmail, $normEmail, $targetUserId]);

        $pdo->prepare(
            'UPDATE users SET is_primary = 1, primary_email = ? WHERE id = ?'
        )->execute([$normEmail, $targetUserId]);

        if ($ownTx) {
            $pdo->commit();
        }
        $target['is_primary'] = 1;
        $target['primary_email'] = $normEmail;
        return $target;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function linked_accounts_for_email(PDO $pdo, string $email): array
{
    $normEmail = normalize_account_email($email);
    if ($normEmail === '' || !has_multi_account_schema($pdo)) {
        return [];
    }
    $stmt = $pdo->prepare(
        "SELECT u.id, u.member_code, u.username, u.first_name, u.last_name, u.status, u.is_primary,
                p.name AS package_name
         FROM users u
         LEFT JOIN packages p ON p.id = u.package_id
         WHERE u.role = 'member' AND LOWER(TRIM(u.email)) = ?
         ORDER BY u.is_primary DESC, u.id ASC"
    );
    $stmt->execute([$normEmail]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sync_primary_on_email_change(PDO $pdo, int $userId, string $oldEmail, string $newEmail): void
{
    if (!has_multi_account_schema($pdo)) {
        return;
    }
    $oldNorm = normalize_account_email($oldEmail);
    $newNorm = normalize_account_email($newEmail);
    if ($newNorm === '') {
        return;
    }

    $meStmt = $pdo->prepare('SELECT id, is_primary FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
    $meStmt->execute([$userId]);
    $me = $meStmt->fetch(PDO::FETCH_ASSOC);
    if (!$me) {
        return;
    }

    $wasPrimary = (int) ($me['is_primary'] ?? 0) === 1;
    if ($oldNorm === $newNorm) {
        if ($wasPrimary) {
            $pdo->prepare('UPDATE users SET primary_email = ? WHERE id = ?')->execute([$newNorm, $userId]);
        }
        return;
    }

    if ($wasPrimary && $oldNorm !== '') {
        $pdo->prepare('UPDATE users SET is_primary = 0, primary_email = NULL WHERE id = ?')->execute([$userId]);
        $nextStmt = $pdo->prepare(
            "SELECT id FROM users
             WHERE role = 'member' AND LOWER(TRIM(email)) = ? AND id <> ?
             ORDER BY (status = 'active') DESC, id ASC
             LIMIT 1 FOR UPDATE"
        );
        $nextStmt->execute([$oldNorm, $userId]);
        $nextId = (int) $nextStmt->fetchColumn();
        if ($nextId > 0) {
            $pdo->prepare('UPDATE users SET is_primary = 1, primary_email = ? WHERE id = ?')
                ->execute([$oldNorm, $nextId]);
        }
    }

    $hasNewPrimary = $pdo->prepare(
        "SELECT id FROM users WHERE role = 'member' AND primary_email = ? AND is_primary = 1 LIMIT 1 FOR UPDATE"
    );
    $hasNewPrimary->execute([$newNorm]);
    if (!$hasNewPrimary->fetchColumn()) {
        $pdo->prepare('UPDATE users SET is_primary = 1, primary_email = ? WHERE id = ?')
            ->execute([$newNorm, $userId]);
    } else {
        $pdo->prepare('UPDATE users SET is_primary = 0, primary_email = NULL WHERE id = ?')
            ->execute([$userId]);
    }
}

function has_audit_trail_columns(PDO $pdo): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $txCols = $pdo->query('SHOW COLUMNS FROM transactions')->fetchAll(PDO::FETCH_COLUMN);
        $cache[$key] = in_array('payer_user_id', $txCols, true)
            && in_array('beneficiary_user_id', $txCols, true)
            && in_array('withdrawal_id', $txCols, true)
            && in_array('upgrade_id', $txCols, true);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function has_package_upgrades_table(PDO $pdo): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $cache[$key] = (bool) $pdo->query("SHOW TABLES LIKE 'package_upgrades'")->fetchColumn();
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * Upgrade a member's package while deducting the upgrade fee from their email group's Primary Account wallet.
 */
function process_member_package_upgrade(PDO $pdo, array $actorUser, string $targetKey, ?string $requestKey = null): array
{
    $targetKey = strtolower(trim($targetKey));
    if ($targetKey === '') {
        throw new RuntimeException('TARGET_PACKAGE_REQUIRED');
    }
    $requestKey = $requestKey !== null && trim($requestKey) !== '' ? substr(trim($requestKey), 0, 80) : null;

    $hasAudit = has_audit_trail_columns($pdo);
    $hasUpgradesTable = has_package_upgrades_table($pdo);

    $pdo->beginTransaction();
    try {
        // Lock beneficiary account row to serialize concurrent upgrade requests on the same account.
        $bStmt = $pdo->prepare(
            'SELECT id, member_code, username, email, role, status, package_id, sponsor_id, parent_id, binary_side, first_name, last_name'
            . (has_multi_account_schema($pdo) ? ', is_primary, primary_email' : '')
            . ' FROM users WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        $bStmt->execute([(int) $actorUser['id']]);
        $beneficiary = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$beneficiary || ($beneficiary['role'] ?? '') !== 'member') {
            throw new RuntimeException('MEMBER_NOT_FOUND');
        }
        $beneficiaryId = (int) $beneficiary['id'];

        // Idempotency check on request_key.
        if ($requestKey !== null && $hasUpgradesTable) {
            $dupStmt = $pdo->prepare(
                'SELECT u.id, u.payer_user_id, u.beneficiary_user_id, u.amount, u.pv_added, p.name AS package_name
                 FROM package_upgrades u
                 JOIN packages p ON p.id = u.to_package_id
                 WHERE u.request_key = ?
                 LIMIT 1'
            );
            $dupStmt->execute([$requestKey]);
            $dup = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if ($dup) {
                $wBal = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ?');
                $wBal->execute([(int) $dup['payer_user_id']]);
                $bal = (float) ($wBal->fetchColumn() ?: 0);
                $pdo->commit();
                return [
                    'ok' => true,
                    'idempotent' => true,
                    'upgradeId' => (int) $dup['id'],
                    'payerUserId' => (int) $dup['payer_user_id'],
                    'beneficiaryUserId' => (int) $dup['beneficiary_user_id'],
                    'package' => (string) $dup['package_name'],
                    'pvAdded' => (int) $dup['pv_added'],
                    'pricePaid' => (float) $dup['amount'],
                    'newBalance' => $bal,
                ];
            }
        }

        $currStmt = $pdo->prepare('SELECT id, code, name, price, pv, direct_bonus FROM packages WHERE id = ?');
        $currStmt->execute([$beneficiary['package_id']]);
        $currentPkg = $currStmt->fetch(PDO::FETCH_ASSOC);

        $targetStmt = $pdo->prepare(
            'SELECT id, code, name, price, pv, direct_bonus FROM packages WHERE code = ? OR LOWER(name) = ? LIMIT 1'
        );
        $targetStmt->execute([$targetKey, $targetKey]);
        $targetPkg = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$targetPkg) {
            throw new RuntimeException('TARGET_PACKAGE_NOT_FOUND');
        }

        $currentPrice = (float) ($currentPkg['price'] ?? 0);
        $targetPrice = (float) $targetPkg['price'];
        if ($targetPrice <= $currentPrice) {
            throw new RuntimeException('INVALID_UPGRADE_TIER');
        }

        $priceDiff = round($targetPrice - $currentPrice, 2);
        $currentPv = (int) ($currentPkg['pv'] ?? 0);
        $pvDiff = max(0, (int) $targetPkg['pv'] - $currentPv);

        // Resolve and lock Primary Account (central payer) and its wallet.
        $payer = resolve_primary_account($pdo, $beneficiary, true);
        $payerId = (int) $payer['id'];

        $wStmt = $pdo->prepare('SELECT available_balance FROM wallets WHERE user_id = ? FOR UPDATE');
        $wStmt->execute([$payerId]);
        $available = (float) ($wStmt->fetchColumn() ?: 0);

        if ($available < $priceDiff) {
            throw new RuntimeException('INSUFFICIENT_PRIMARY_BALANCE|' . number_format($priceDiff, 2) . '|' . number_format($available, 2));
        }

        $pdo->prepare('UPDATE wallets SET available_balance = available_balance - ? WHERE user_id = ?')
            ->execute([$priceDiff, $payerId]);

        $upgradeId = null;
        if ($hasUpgradesTable) {
            $pdo->prepare(
                'INSERT INTO package_upgrades (beneficiary_user_id, payer_user_id, from_package_id, to_package_id, amount, pv_added, request_key, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'Approved\')'
            )->execute([
                $beneficiaryId,
                $payerId,
                $beneficiary['package_id'] ? (int) $beneficiary['package_id'] : null,
                (int) $targetPkg['id'],
                $priceDiff,
                $pvDiff,
                $requestKey,
            ]);
            $upgradeId = (int) $pdo->lastInsertId();
        }

        $beneficiaryLabel = trim((string) ($beneficiary['member_code'] ?: $beneficiary['username']));
        $desc = $payerId !== $beneficiaryId
            ? "Package upgrade to {$targetPkg['name']} ({$beneficiaryLabel})"
            : "Package upgrade to {$targetPkg['name']}";

        $refUpgrade = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        if ($hasAudit) {
            $pdo->prepare(
                'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, upgrade_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, ?, ?, ?, \'Package\', ?, ?, \'Approved\', CURDATE())'
            )->execute([
                $payerId,
                $payerId,
                $beneficiaryId,
                $upgradeId,
                $refUpgrade,
                $desc,
                -$priceDiff,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, \'Package\', ?, ?, \'Approved\', CURDATE())'
            )->execute([
                $payerId,
                $refUpgrade,
                $desc,
                -$priceDiff,
            ]);
        }

        // Apply upgrade ONLY to the beneficiary (Secondary/initiating) account.
        $pdo->prepare('UPDATE users SET package_id = ?, personal_pv = personal_pv + ? WHERE id = ?')
            ->execute([$targetPkg['id'], $pvDiff, $beneficiaryId]);

        if (!empty($beneficiary['parent_id']) && !empty($beneficiary['binary_side']) && $pvDiff > 0) {
            add_leg_pv($pdo, (int) $beneficiary['parent_id'], (string) $beneficiary['binary_side'], $pvDiff);
            process_upline_pairing($pdo, (int) $beneficiary['parent_id']);
        }

        if (!empty($beneficiary['sponsor_id']) && $pvDiff > 0) {
            $sponsorId = (int) $beneficiary['sponsor_id'];
            $directRate = (float) setting('direct_rate', '30');
            $pvRate = pv_exchange_rate();
            $upgradeBonus = decimal_calc_pv_bonus($pvDiff, $pvRate, $directRate);
            $memberName = trim($beneficiary['first_name'] . ' ' . $beneficiary['last_name']);

            if ($upgradeBonus > 0) {
                $pdo->prepare(
                    'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
                     VALUES (?, ?, \'Upgrade\', ?, ?, ?, \'Approved\', CURDATE())'
                )->execute([$sponsorId, $memberName, $targetPkg['name'], $pvDiff, $upgradeBonus]);

                $refBonus = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                if ($hasAudit) {
                    $pdo->prepare(
                        'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, upgrade_id, reference, tx_type, description, amount, status, tx_date)
                         VALUES (?, NULL, ?, ?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
                    )->execute([$sponsorId, $sponsorId, $upgradeId, $refBonus, "Upgrade referral bonus ({$targetPkg['name']})", $upgradeBonus]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                         VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
                    )->execute([$sponsorId, $refBonus, "Upgrade referral bonus ({$targetPkg['name']})", $upgradeBonus]);
                }

                $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?')
                    ->execute([$upgradeBonus, $sponsorId]);
            }

            $indirectRates = indirect_generation_rates();
            $hasMaxGenCol = has_package_comp_columns($pdo);
            $uplineStmt = $pdo->prepare('SELECT sponsor_id FROM users WHERE id = ?');
            $statusStmt = $pdo->prepare(
                $hasMaxGenCol
                    ? 'SELECT u.status, COALESCE(p.indirect_max_generation, 6) AS max_gen FROM users u LEFT JOIN packages p ON p.id = u.package_id WHERE u.id = ?'
                    : 'SELECT status, 6 AS max_gen FROM users WHERE id = ?'
            );
            $currSponsor = $sponsorId;
            $paidAncestors = [];

            foreach ($indirectRates as $idx => $rate) {
                $genNumber = $idx + 2;
                $uplineStmt->execute([$currSponsor]);
                $ancestorId = (int) $uplineStmt->fetchColumn();
                if ($ancestorId < 1) {
                    break;
                }
                if (isset($paidAncestors[$ancestorId])) {
                    $currSponsor = $ancestorId;
                    continue;
                }
                $statusStmt->execute([$ancestorId]);
                $ancRow = $statusStmt->fetch(PDO::FETCH_ASSOC);
                $ancestorStatus = (string) ($ancRow['status'] ?? '');
                $maxGen = (int) ($ancRow['max_gen'] ?? 0);
                $indBonus = decimal_calc_pv_bonus($pvDiff, $pvRate, (float) $rate);

                if ($ancestorStatus !== 'suspended' && $genNumber <= $maxGen && $indBonus > 0) {
                    $pdo->prepare(
                        'INSERT INTO commissions (user_id, source_label, commission_type, package_name, pv, amount, status, earned_on)
                         VALUES (?, ?, \'Indirect Referral\', ?, ?, ?, \'Approved\', CURDATE())'
                    )->execute([$ancestorId, $memberName, $targetPkg['name'], $pvDiff, $indBonus]);

                    $indRef = $upgradeId !== null
                        ? sprintf('ZGV-U%d-%05d-%05d-%d', $genNumber, $beneficiaryId, $ancestorId, $upgradeId)
                        : sprintf('ZGV-U%d-%05d-%05d', $genNumber, $beneficiaryId, $ancestorId);
                    if ($hasAudit) {
                        $pdo->prepare(
                            'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, upgrade_id, reference, tx_type, description, amount, status, tx_date)
                             VALUES (?, NULL, ?, ?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
                        )->execute([$ancestorId, $ancestorId, $upgradeId, $indRef, "Indirect upgrade bonus gen {$genNumber} ({$targetPkg['name']})", $indBonus]);
                    } else {
                        $pdo->prepare(
                            'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                             VALUES (?, ?, \'Commission\', ?, ?, \'Approved\', CURDATE())'
                        )->execute([$ancestorId, $indRef, "Indirect upgrade bonus gen {$genNumber} ({$targetPkg['name']})", $indBonus]);
                    }

                    $pdo->prepare('UPDATE wallets SET available_balance = available_balance + ? WHERE user_id = ?')
                        ->execute([$indBonus, $ancestorId]);
                    $paidAncestors[$ancestorId] = true;
                }
                $currSponsor = $ancestorId;
            }
        }

        $pdo->commit();
        return [
            'ok' => true,
            'idempotent' => false,
            'upgradeId' => $upgradeId,
            'payerUserId' => $payerId,
            'beneficiaryUserId' => $beneficiaryId,
            'package' => (string) $targetPkg['name'],
            'pvAdded' => $pvDiff,
            'pricePaid' => $priceDiff,
            'newBalance' => round($available - $priceDiff, 2),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Process a member withdrawal request:
 * - Withdrawal belongs to the initiating (beneficiary) account.
 * - Wallet deduction is charged to the email group's Primary Account wallet.
 */
function process_member_withdrawal(
    PDO $pdo,
    array $beneficiaryUser,
    float $amount,
    string $bank,
    string $accountName,
    string $accountNumber,
    ?string $requestKey = null,
    bool $ignoreDayRule = false
): array {
    $policy = withdrawal_policy($beneficiaryUser);
    if (!$ignoreDayRule && !$policy['isWithdrawDay']) {
        throw new RuntimeException('WITHDRAW_DAY_INVALID|' . $policy['today']);
    }

    $minimum = (float) setting('min_withdrawal', '1000');
    if ($amount < $minimum) {
        throw new RuntimeException('WITHDRAW_MIN|' . number_format($minimum, 0));
    }
    if ($bank === '' || $accountName === '') {
        throw new RuntimeException('WITHDRAW_BANK_REQUIRED');
    }
    if (strlen($accountNumber) !== 10) {
        throw new RuntimeException('WITHDRAW_ACCOUNT_INVALID');
    }

    $requestKey = $requestKey !== null && trim($requestKey) !== '' ? substr(trim($requestKey), 0, 80) : null;
    $split = withdrawal_split($amount, $beneficiaryUser);
    $hasAudit = has_audit_trail_columns($pdo);
    $wdCols = $pdo->query('SHOW COLUMNS FROM withdrawals')->fetchAll(PDO::FETCH_COLUMN);
    $hasWdPayer = in_array('payer_user_id', $wdCols, true);
    $hasWdKey = in_array('request_key', $wdCols, true);

    $pdo->beginTransaction();
    try {
        $beneficiaryId = (int) $beneficiaryUser['id'];

        if ($requestKey !== null && $hasWdKey) {
            $dupStmt = $pdo->prepare(
                'SELECT id, user_id, payer_user_id, amount, reserved_amount, bank_name, account_number, account_name, status
                 FROM withdrawals WHERE request_key = ? LIMIT 1'
            );
            $dupStmt->execute([$requestKey]);
            $dup = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if ($dup) {
                $pId = (int) ($dup['payer_user_id'] ?: $dup['user_id']);
                $wRow = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ?');
                $wRow->execute([$pId]);
                $wData = $wRow->fetch(PDO::FETCH_ASSOC) ?: ['available_balance' => 0, 'eagle_lands_balance' => 0];
                $rem = round((float) $wData['available_balance'], 2);
                $pdo->commit();
                return [
                    'ok' => true,
                    'idempotent' => true,
                    'withdrawalId' => (int) $dup['id'],
                    'payerUserId' => $pId,
                    'beneficiaryUserId' => (int) $dup['user_id'],
                    'available' => $rem,
                    'eagleLands' => round((float) $wData['eagle_lands_balance'], 2),
                    'withdrawable' => round($rem * ((float) $policy['cashPercent'] / 100), 2),
                    'withdrawalPolicy' => $policy,
                    'withdrawal' => [
                        'id' => (int) $dup['id'],
                        'date' => date('d M Y'),
                        'amount' => (float) $dup['amount'],
                        'reserved' => (float) $dup['reserved_amount'],
                        'bank' => (string) $dup['bank_name'],
                        'account' => (string) $dup['account_number'],
                        'name' => (string) $dup['account_name'],
                        'status' => (string) $dup['status'],
                    ],
                ];
            }
        }

        $payer = resolve_primary_account($pdo, $beneficiaryUser, true);
        $payerId = (int) $payer['id'];

        $wallet = $pdo->prepare('SELECT available_balance, eagle_lands_balance FROM wallets WHERE user_id = ? FOR UPDATE');
        $wallet->execute([$payerId]);
        $walletRow = $wallet->fetch(PDO::FETCH_ASSOC);
        $available = (float) ($walletRow['available_balance'] ?? 0);
        $eagle = (float) ($walletRow['eagle_lands_balance'] ?? 0);

        $maxCash = round($available * ((float) $policy['cashPercent'] / 100), 2);
        if ($amount > $maxCash + 0.00001) {
            throw new RuntimeException('WITHDRAW_MAX_EXCEEDED|' . number_format($maxCash, 0));
        }
        if ($split['total'] > $available + 0.00001) {
            throw new RuntimeException('WITHDRAW_INSUFFICIENT');
        }

        $pdo->prepare(
            'UPDATE wallets
             SET available_balance = available_balance - ?,
                 eagle_lands_balance = eagle_lands_balance + ?
             WHERE user_id = ?'
        )->execute([$split['total'], $split['reserved'], $payerId]);

        if ($hasWdPayer && $hasWdKey) {
            $pdo->prepare(
                'INSERT INTO withdrawals (user_id, payer_user_id, amount, reserved_amount, bank_name, account_number, account_name, status, request_key, requested_on)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'Pending\', ?, CURDATE())'
            )->execute([$beneficiaryId, $payerId, $split['cash'], $split['reserved'], $bank, $accountNumber, $accountName, $requestKey]);
        } else {
            $pdo->prepare(
                'INSERT INTO withdrawals (user_id, amount, reserved_amount, bank_name, account_number, account_name, status, requested_on)
                 VALUES (?, ?, ?, ?, ?, ?, \'Pending\', CURDATE())'
            )->execute([$beneficiaryId, $split['cash'], $split['reserved'], $bank, $accountNumber, $accountName]);
        }
        $withdrawalId = (int) $pdo->lastInsertId();

        $cashRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $beneficiaryLabel = trim((string) ($beneficiaryUser['member_code'] ?: $beneficiaryUser['username']));
        $cashLabel = !empty($split['eagleLandsSplit'])
            ? 'Cash withdrawal request (60%)'
            : 'Cash withdrawal request';
        if ($payerId !== $beneficiaryId && $beneficiaryLabel !== '') {
            $cashLabel .= ' (' . $beneficiaryLabel . ')';
        }

        if ($hasAudit) {
            $pdo->prepare(
                'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, withdrawal_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, ?, ?, ?, \'Withdrawal\', ?, ?, \'Pending\', CURDATE())'
            )->execute([$payerId, $payerId, $beneficiaryId, $withdrawalId, $cashRef, $cashLabel, -$split['cash']]);
        } else {
            $pdo->prepare(
                'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                 VALUES (?, ?, \'Withdrawal\', ?, ?, \'Pending\', CURDATE())'
            )->execute([$payerId, $cashRef, $cashLabel, -$split['cash']]);
        }

        $eagleRef = null;
        if ($split['reserved'] > 0) {
            $eagleRef = 'TX-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $reserveDesc = 'Reserved for Eagle land and Homes LTD (40%)';
            if ($payerId !== $beneficiaryId && $beneficiaryLabel !== '') {
                $reserveDesc .= ' (' . $beneficiaryLabel . ')';
            }
            if ($hasAudit) {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, payer_user_id, beneficiary_user_id, withdrawal_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, ?, ?, ?, \'Eagle land and Homes LTD\', ?, ?, \'Approved\', CURDATE())'
                )->execute([$payerId, $payerId, $beneficiaryId, $withdrawalId, $eagleRef, $reserveDesc, -$split['reserved']]);
            } else {
                $pdo->prepare(
                    'INSERT INTO transactions (user_id, reference, tx_type, description, amount, status, tx_date)
                     VALUES (?, ?, \'Eagle land and Homes LTD\', ?, ?, \'Approved\', CURDATE())'
                )->execute([$payerId, $eagleRef, $reserveDesc, -$split['reserved']]);
            }
        }

        $pdo->commit();
        $remaining = round($available - $split['total'], 2);
        $res = [
            'ok' => true,
            'idempotent' => false,
            'withdrawalId' => $withdrawalId,
            'payerUserId' => $payerId,
            'beneficiaryUserId' => $beneficiaryId,
            'available' => $remaining,
            'eagleLands' => round($eagle + $split['reserved'], 2),
            'withdrawable' => round($remaining * ((float) $policy['cashPercent'] / 100), 2),
            'withdrawalPolicy' => $policy,
            'withdrawal' => [
                'id' => $withdrawalId,
                'date' => date('d M Y'),
                'amount' => $split['cash'],
                'reserved' => $split['reserved'],
                'bank' => $bank,
                'account' => $accountNumber,
                'name' => $accountName,
                'status' => 'Pending',
            ],
            'transaction' => [
                'date' => date('d M Y'),
                'id' => $cashRef,
                'type' => 'Withdrawal',
                'description' => $cashLabel,
                'amount' => -$split['cash'],
                'status' => 'Pending',
            ],
        ];
        if ($eagleRef) {
            $res['eagleTransaction'] = [
                'date' => date('d M Y'),
                'id' => $eagleRef,
                'type' => 'Eagle land and Homes LTD',
                'description' => $reserveDesc ?? 'Reserved for Eagle land and Homes LTD (40%)',
                'amount' => -$split['reserved'],
                'status' => 'Approved',
            ];
        }
        return $res;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function hero_video_default_path(): string
{
    return 'assets/videos/cellvigor-hero.mp4';
}

function hero_video_upload_dir(): string
{
    $dir = BASE_PATH . '/public/assets/uploads/hero';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents(
            $htaccess,
            "# Block script execution in hero video upload directory\n"
            . "Options -ExecCGI\n"
            . "<FilesMatch \"\\.(?i:php|phtml|php3|php4|php5|phar|cgi|pl|py|asp|aspx|sh|exe|js|html|htm)$\">\n"
            . "  Require all denied\n"
            . "</FilesMatch>\n"
        );
    }
    return $dir;
}

function hero_video_config(): array
{
    $default = hero_video_default_path();
    $mode = strtolower(trim((string) setting('hero_video_mode', 'default')));
    $storedUrl = trim((string) setting('hero_video_url', ''));
    $src = $default;
    $isCustom = false;

    if ($mode === 'upload' && $storedUrl !== '') {
        $clean = ltrim(str_replace('\\', '/', $storedUrl), '/');
        if (str_starts_with($clean, 'assets/uploads/hero/') && !str_contains($clean, '..')) {
            $abs = BASE_PATH . '/public/' . $clean;
            if (is_file($abs)) {
                $src = $clean;
                $isCustom = true;
            }
        }
    } elseif ($mode === 'url' && $storedUrl !== '') {
        if (filter_var($storedUrl, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $storedUrl)) {
            $src = $storedUrl;
            $isCustom = true;
        }
    }

    if (!$isCustom) {
        $mode = 'default';
    }

    return [
        'mode' => $mode,
        'url' => $isCustom ? $src : '',
        'src' => $src,
        'defaultSrc' => $default,
        'poster' => 'assets/images/cellvigor-bottle.png',
        'isCustom' => $isCustom,
    ];
}

function validate_hero_video_upload(array $file, int $maxBytes = 52428800, bool $requireUploadedFile = true): array
{
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('Video exceeds the maximum upload size limit.');
        }
        throw new RuntimeException('Video upload failed. Please try again.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp) || ($requireUploadedFile && !is_uploaded_file($tmp))) {
        throw new RuntimeException('Invalid uploaded video file.');
    }
    $size = (int) ($file['size'] ?? filesize($tmp));
    if ($size < 1 || $size > $maxBytes) {
        throw new RuntimeException('Hero video must be between 1 byte and ' . (int) round($maxBytes / (1024 * 1024)) . ' MB.');
    }
    $origName = (string) ($file['name'] ?? '');
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if ($ext !== 'mp4') {
        throw new RuntimeException('Only MP4 video files (.mp4) are allowed.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = strtolower((string) ($finfo->file($tmp) ?: ''));
    if (!in_array($mime, ['video/mp4', 'application/mp4'], true)) {
        throw new RuntimeException('Invalid video format. Upload a valid MP4 video.');
    }
    return ['tmp' => $tmp, 'size' => $size, 'mime' => $mime];
}

function store_hero_video_upload(array $file, int $maxBytes = 52428800): string
{
    $validated = validate_hero_video_upload($file, $maxBytes, true);
    $name = 'hero_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.mp4';
    $dir = hero_video_upload_dir();
    $dest = $dir . '/' . $name;
    if (!move_uploaded_file($validated['tmp'], $dest)) {
        throw new RuntimeException('Could not save the uploaded hero video.');
    }
    return 'assets/uploads/hero/' . $name;
}
