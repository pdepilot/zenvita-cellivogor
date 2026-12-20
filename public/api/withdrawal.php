<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$user = require_user('member');
ensure_eagle_lands_schema();
$body = request_body();
$amount = (float) ($body['amount'] ?? 0);
$bank = trim((string) ($body['bank'] ?? ''));
$accountName = trim((string) ($body['accountName'] ?? ''));
$accountNumber = preg_replace('/\D+/', '', (string) ($body['accountNumber'] ?? ''));
$requestKey = trim((string) ($body['requestKey'] ?? ''));

$pdo = db();
$policy = withdrawal_policy($user);

try {
    $response = process_member_withdrawal(
        $pdo,
        $user,
        $amount,
        $bank,
        $accountName,
        $accountNumber,
        $requestKey !== '' ? $requestKey : null
    );
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'WITHDRAW_DAY_INVALID|')) {
        [, $today] = explode('|', $msg);
        json_out([
            'ok' => false,
            'error' => 'Withdrawals are only allowed on Saturdays (Africa/Lagos). Today is ' . $today . '.',
        ], 422);
    }
    if (str_starts_with($msg, 'WITHDRAW_MIN|')) {
        [, $min] = explode('|', $msg);
        json_out(['ok' => false, 'error' => 'Enter at least ₦' . $min . '.'], 422);
    }
    if (str_starts_with($msg, 'WITHDRAW_MAX_EXCEEDED|')) {
        [, $maxCash] = explode('|', $msg);
        if (!empty($policy['eagleLandsSplit'])) {
            json_out([
                'ok' => false,
                'error' => 'You can withdraw only ' . (int) $policy['cashPercent'] . '% of your Primary Account balance (max ₦' . $maxCash . '). The remaining ' . (int) $policy['reservePercent'] . '% goes to Eagle land and Homes LTD (Vision–Platinum plans).',
            ], 422);
        }
        json_out([
            'ok' => false,
            'error' => 'Insufficient Primary Account wallet balance (max ₦' . $maxCash . ').',
        ], 422);
    }
    $split = withdrawal_split($amount, $user);
    $map = [
        'WITHDRAW_BANK_REQUIRED' => ['Enter the bank and account name.', 422],
        'WITHDRAW_ACCOUNT_INVALID' => ['Enter a 10-digit account number.', 422],
        'WITHDRAW_INSUFFICIENT' => ['Not enough balance on your Primary Account for this withdrawal' . (!empty($split['eagleLandsSplit']) ? ' plus Eagle land and Homes LTD reserve.' : '.'), 422],
        'PRIMARY_ACCOUNT_MISSING' => ['No Primary Account is designated for your email group. Contact support or designate a Primary Account first.', 422],
        'PRIMARY_ACCOUNT_SUSPENDED' => ['The Primary Account for your email group is suspended.', 403],
    ];
    if (isset($map[$msg])) {
        json_out(['ok' => false, 'error' => $map[$msg][0]], $map[$msg][1]);
    }
    json_out(['ok' => false, 'error' => 'The withdrawal could not be saved.'], 500);
} catch (Throwable $error) {
    json_out(['ok' => false, 'error' => 'The withdrawal could not be saved.'], 500);
}

json_out($response);
