<?php
/**
 * CLI-only Automated Friday Withdrawal Qualification Runner.
 *
 * Hostinger Cron Example (every Friday at 08:00 Africa/Lagos / 07:00 UTC):
 *   0 7 * * 5 /usr/bin/php /home/<user>/public_html/scripts/run_friday_withdrawals.php --cron >> /home/<user>/public_html/storage/logs/friday_cron.log 2>&1
 *
 * Options:
 *   --cron               Mark execution as scheduled cron job (actor_type='cron')
 *   --dry-run            Preview eligible/ineligible members without writing to DB
 *   --date=YYYY-MM-DD    Override batch date (defaults to today in Africa/Lagos)
 *   --force-non-friday   Allow running on a non-Friday date
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

require_once dirname(__DIR__) . '/bootstrap/app.php';

$tz = new DateTimeZone('Africa/Lagos');
$now = new DateTimeImmutable('now', $tz);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$forceNonFriday = in_array('--force-non-friday', $argv ?? [], true);
$actorType = in_array('--cron', $argv ?? [], true) ? 'cron' : 'system';
$batchDate = $now->format('Y-m-d');

foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--date=')) {
        $batchDate = substr($arg, 7);
    }
}

$logDir = BASE_PATH . '/storage/logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}
$logFile = $logDir . '/friday_withdrawals.log';
$lockFile = $logDir . '/friday_withdrawals.lock';

$writeLog = static function (string $msg) use ($logFile, $tz): void {
    $ts = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s T');
    file_put_contents($logFile, "[{$ts}] {$msg}\n", FILE_APPEND);
};

$lockHandle = fopen($lockFile, 'c+');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    $writeLog("LOCKED: Another Friday withdrawal process is already running for batch {$batchDate}.");
    fwrite(STDERR, "Another Friday withdrawal process is already running.\n");
    exit(1);
}

try {
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $batchDate, $tz);
    $dateErrors = DateTimeImmutable::getLastErrors();
    $hasDateError = !$parsedDate || ($dateErrors !== false && (($dateErrors['warning_count'] ?? 0) > 0 || ($dateErrors['error_count'] ?? 0) > 0));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $batchDate) || $hasDateError) {
        throw new RuntimeException("Invalid batch date '{$batchDate}'. Expected YYYY-MM-DD.");
    }

    $dayOfWeek = $parsedDate->format('N'); // 5 = Friday
    if ($dayOfWeek !== '5' && !$forceNonFriday && !$dryRun) {
        $writeLog("SKIPPED: {$batchDate} is not a Friday (day={$dayOfWeek}). Pass --force-non-friday to override.");
        echo json_encode(['ok' => false, 'skipped' => true, 'reason' => 'Not a Friday in Africa/Lagos', 'batchDate' => $batchDate]) . "\n";
        exit(0);
    }

    $writeLog("START: batchDate={$batchDate}, actorType={$actorType}, dryRun=" . ($dryRun ? 'true' : 'false'));
    $pdo = db();
    $result = run_friday_withdrawal_batch($pdo, $batchDate, $dryRun, null, $actorType);
    $writeLog(sprintf(
        'COMPLETE: batchDate=%s dryRun=%s candidates=%d processed=%d insufficient=%d alreadyProcessed=%d failed=%d totalGross=%.2f totalFee=%.2f totalNet=%.2f',
        $batchDate,
        $dryRun ? 'true' : 'false',
        $result['totalCandidates'],
        $result['processedCount'],
        $result['insufficientCount'],
        $result['alreadyProcessedCount'],
        $result['failedCount'],
        $result['totalGross'],
        $result['totalFee'],
        $result['totalNet']
    ));
    echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
    exit($result['failedCount'] > 0 ? 2 : 0);
} catch (Throwable $e) {
    $writeLog('ERROR: ' . $e->getMessage());
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
