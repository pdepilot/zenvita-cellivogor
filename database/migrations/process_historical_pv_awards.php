<?php
/**
 * Historical PV award grants (CLI only).
 *
 * Reviews members whose cumulative left/right PV already meet active award thresholds
 * and optionally grants those awards once (wallet-safe, idempotent).
 *
 * Default: dry-run preview (no grants / no wallet credits).
 * Apply:   php database/migrations/process_historical_pv_awards.php \
 *            --apply --i-understand-payouts --expect-db=DBNAME
 *
 * Completion flag cumulative_pv_backfilled_v1 becomes 1 only when apply finishes
 * with zero member-level failures. Retries are safe due to unique award grants.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$argvList = array_slice($argv ?? [], 1);
$apply = in_array('--apply', $argvList, true);
$confirm = in_array('--i-understand-payouts', $argvList, true);
$expectDb = '';
foreach ($argvList as $arg) {
    if (str_starts_with($arg, '--expect-db=')) {
        $expectDb = substr($arg, strlen('--expect-db='));
    }
}

require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

$pdo = db();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

echo "=== process_historical_pv_awards ===\n";
echo 'Mode: ' . ($apply ? 'apply' : 'dry-run') . "\n";
echo 'Database: ' . $dbName . "\n";
echo 'Flag: ' . cumulative_pv_backfill_flag($pdo) . "\n";

if ($apply) {
    if (!$confirm) {
        fwrite(STDERR, "REFUSED: apply requires --i-understand-payouts.\n");
        exit(1);
    }
    if ($expectDb === '') {
        fwrite(STDERR, "REFUSED: apply requires --expect-db=DBNAME.\n");
        exit(1);
    }
    if (!hash_equals($expectDb, $dbName)) {
        fwrite(STDERR, "REFUSED: database identity does not match --expect-db.\n");
        exit(1);
    }
}

ensure_pv_awards_schema($pdo);
$preview = preview_historical_pv_award_grants($pdo);

$memberCount = count($preview);
$awardSlots = 0;
$cashPreview = 0.0;
foreach ($preview as $row) {
    $awardSlots += count($row['awards']);
    $cashPreview += (float) $row['cash_total'];
}

echo "Eligible members: {$memberCount}\n";
echo "Unmet award grants: {$awardSlots}\n";
echo 'Potential cash total: ₦' . number_format($cashPreview, 2) . "\n";

if ($preview === []) {
    echo "No unmet historical awards.\n";
    if ($apply) {
        set_cumulative_pv_backfill_flag('1', $pdo);
        echo "Flag set to 1 (nothing to grant).\n";
    }
    exit(0);
}

$shown = 0;
foreach ($preview as $row) {
    if ($shown >= 40) {
        echo '... (' . ($memberCount - $shown) . " more members)\n";
        break;
    }
    $titles = [];
    foreach ($row['awards'] as $award) {
        $titles[] = $award['title'] . ' (₦' . number_format((float) $award['cash_amount'], 2) . ')';
    }
    echo sprintf(
        "user #%d %s cum L/R %d/%d → %s\n",
        (int) $row['user_id'],
        (string) $row['member_code'],
        (int) $row['cumulative_left_pv'],
        (int) $row['cumulative_right_pv'],
        implode('; ', $titles)
    );
    $shown++;
}

if (!$apply) {
    echo "Dry-run complete. No grants issued.\n";
    echo "Apply with: --apply --i-understand-payouts --expect-db={$dbName}\n";
    exit(0);
}

$result = process_historical_pv_award_grants($pdo);
echo 'Processed members: ' . (int) $result['processed'] . "\n";
echo 'New grants: ' . (int) $result['granted'] . "\n";
echo 'Cash credited: ₦' . number_format((float) $result['cash_total'], 2) . "\n";
echo 'Failures: ' . count($result['failures']) . "\n";
echo 'Flag now: ' . (string) $result['flag'] . "\n";

foreach ($result['failures'] as $failure) {
    fwrite(
        STDERR,
        'FAIL user #' . (int) $failure['user_id'] . ': ' . (string) $failure['error'] . "\n"
    );
}

if (!$result['completed']) {
    fwrite(STDERR, "Incomplete: flag left pending_awards. Fix failures and re-run apply (idempotent).\n");
    exit(1);
}

echo "Historical award processing completed successfully.\n";
exit(0);
