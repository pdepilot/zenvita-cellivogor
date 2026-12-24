<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$admin = require_user('admin');
ensure_smtp_settings();
$body = request_body();
$values = [
    'site_name' => trim((string) ($body['siteName'] ?? 'Cellvigor Biorevive LTD')),
    'currency' => trim((string) ($body['currency'] ?? 'NGN')),
    'support_email' => trim((string) ($body['supportEmail'] ?? '')),
    'pv_exchange_rate' => (string) max(1, (float) ($body['pvExchangeRate'] ?? setting('pv_exchange_rate', '600'))),
    'direct_rate' => (string) max(0, (float) ($body['directRate'] ?? 30)),
    'pair_pv' => (string) max(0, (int) ($body['pairPv'] ?? 40)),
    'unilevel_binary_pv_percent' => (string) max(0, min(100, (float) ($body['unilevelBinaryPvPercent'] ?? setting('unilevel_binary_pv_percent', '20')))),
    'unilevel_pool_pv_percent' => (string) max(0, min(100, (float) ($body['unilevelPoolPvPercent'] ?? setting('unilevel_pool_pv_percent', '80')))),
    'celebration_direct_percent' => (string) max(0, (float) ($body['celebrationDirectPercent'] ?? setting('celebration_direct_percent', '10'))),
    'celebration_second_gen_percent' => (string) max(0, (float) ($body['celebrationSecondGenPercent'] ?? setting('celebration_second_gen_percent', '5'))),
    'min_withdrawal' => (string) max(0, (float) ($body['minWithdrawal'] ?? 1000)),
    'store_sales_target' => (string) max(1, (float) ($body['storeSalesTarget'] ?? 3000000)),
    'store_sales_bonus' => (string) max(0, (float) ($body['storeSalesBonus'] ?? 0)),
    'binary_qualification' => !empty($body['binaryQualification']) ? '1' : '0',
    'email_alerts' => !empty($body['emailAlerts']) ? '1' : '0',
    'sms_alerts' => !empty($body['smsAlerts']) ? '1' : '0',
    'flw_public_key' => trim((string) ($body['flwPublicKey'] ?? '')),
    'smtp_provider' => 'hostinger',
    'smtp_host' => trim((string) ($body['smtpHost'] ?? 'smtp.hostinger.com')) ?: 'smtp.hostinger.com',
    'smtp_port' => (string) max(1, (int) ($body['smtpPort'] ?? 465)),
    'smtp_encryption' => strtolower(trim((string) ($body['smtpEncryption'] ?? 'ssl'))),
    'smtp_username' => trim((string) ($body['smtpUsername'] ?? '')),
    'smtp_from_email' => trim((string) ($body['smtpFromEmail'] ?? '')),
    'smtp_from_name' => trim((string) ($body['smtpFromName'] ?? 'Cellvigor Biorevive LTD')),
];

if (!in_array($values['smtp_encryption'], ['tls', 'ssl', 'none'], true)) {
    $values['smtp_encryption'] = 'ssl';
}
if ($values['smtp_from_email'] !== '' && !filter_var($values['smtp_from_email'], FILTER_VALIDATE_EMAIL)) {
    json_out(['ok' => false, 'error' => 'Enter a valid SMTP from email.'], 422);
}

$secretIncoming = trim((string) ($body['flwSecretKey'] ?? ''));
if ($secretIncoming !== '') {
    $values['flw_secret_key'] = $secretIncoming;
}
$hashIncoming = trim((string) ($body['flwSecretHash'] ?? ''));
if ($hashIncoming !== '') {
    $values['flw_secret_hash'] = $hashIncoming;
}

$smtpPassword = (string) ($body['smtpPassword'] ?? '');
if ($smtpPassword !== '') {
    $values['smtp_password'] = $smtpPassword;
}

$stmt = db()->prepare(
    'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
);
foreach ($values as $key => $value) {
    $stmt->execute([$key, $value]);
}
log_compensation_audit(db(), (int) $admin['id'], 'settings.update', 'compensation_settings', null, [
    'pv_exchange_rate' => $values['pv_exchange_rate'],
    'direct_rate' => $values['direct_rate'],
    'pair_pv' => $values['pair_pv'],
    'unilevel_binary_pv_percent' => $values['unilevel_binary_pv_percent'],
    'unilevel_pool_pv_percent' => $values['unilevel_pool_pv_percent'],
    'celebration_direct_percent' => $values['celebration_direct_percent'],
    'celebration_second_gen_percent' => $values['celebration_second_gen_percent'],
]);

json_out(['ok' => true, 'smtpConfigured' => smtp_is_configured()]);
