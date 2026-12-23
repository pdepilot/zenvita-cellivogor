<?php
/**
 * Reversible CLI migration: migrate existing member_code prefix from ZGV to CBR.
 * Preserves all historical financial, transaction, commission, withdrawal, and audit records.
 *
 * Usage:
 *   php database/migrations/migrate_member_code_zgv_to_cbr.php --dry-run
 *   php database/migrations/migrate_member_code_zgv_to_cbr.php --apply
 *   php database/migrations/migrate_member_code_zgv_to_cbr.php --rollback
 */
require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$args = $argv ?? [];
$apply = in_array('--apply', $args, true);
$rollback = in_array('--rollback', $args, true);
$dryRun = !$apply && !$rollback;

$pdo = db();

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS member_code_migrations (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      old_code VARCHAR(20) NOT NULL,
      new_code VARCHAR(20) NOT NULL,
      migrated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      rolled_back_at DATETIME NULL,
      KEY idx_mcm_user (user_id),
      KEY idx_mcm_old (old_code),
      KEY idx_mcm_new (new_code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

if ($rollback) {
    $rows = $pdo->query(
        "SELECT m.id, m.user_id, m.old_code, m.new_code, u.member_code AS current_code
         FROM member_code_migrations m
         INNER JOIN users u ON u.id = m.user_id
         WHERE m.rolled_back_at IS NULL
         ORDER BY m.id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if (!$rows) {
        fwrite(STDOUT, "Rollback: no active ZGV->CBR member code migrations to revert.\n");
        exit(0);
    }

    $collisions = [];
    $chk = $pdo->prepare('SELECT id FROM users WHERE member_code = ? AND id <> ? LIMIT 1');
    foreach ($rows as $r) {
        $chk->execute([$r['old_code'], (int) $r['user_id']]);
        if ($chk->fetchColumn()) {
            $collisions[] = $r['old_code'] . ' (user #' . $r['user_id'] . ')';
        }
    }
    if ($collisions) {
        fwrite(STDERR, "Rollback aborted due to member_code collisions: " . implode(', ', $collisions) . "\n");
        exit(1);
    }

    $pdo->beginTransaction();
    try {
        $updUser = $pdo->prepare('UPDATE users SET member_code = ? WHERE id = ? AND member_code = ?');
        $updMig = $pdo->prepare('UPDATE member_code_migrations SET rolled_back_at = NOW() WHERE id = ?');
        $reverted = 0;
        foreach ($rows as $r) {
            if ((string) $r['current_code'] === (string) $r['new_code']) {
                $updUser->execute([$r['old_code'], (int) $r['user_id'], $r['new_code']]);
                $reverted += $updUser->rowCount();
            }
            $updMig->execute([(int) $r['id']]);
        }
        $pdo->commit();
        fwrite(STDOUT, "Rollback complete: reverted {$reverted} member_code(s) back to ZGV. Historical financial/audit records untouched.\n");
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "Rollback failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}

$candidates = $pdo->query(
    "SELECT id, username, member_code
     FROM users
     WHERE member_code LIKE 'ZGV%'
     ORDER BY id ASC"
)->fetchAll(PDO::FETCH_ASSOC);

if (!$candidates) {
    fwrite(STDOUT, "Audit report: 0 users found with ZGV-prefixed member_code.\n");
    exit(0);
}

$plan = [];
$collisions = [];
$chk = $pdo->prepare('SELECT id FROM users WHERE member_code = ? AND id <> ? LIMIT 1');
foreach ($candidates as $u) {
    $oldCode = (string) $u['member_code'];
    $newCode = 'CBR' . substr($oldCode, 3);
    $chk->execute([$newCode, (int) $u['id']]);
    $conflictId = $chk->fetchColumn();
    if ($conflictId) {
        $collisions[] = "{$oldCode} -> {$newCode} conflicts with user #{$conflictId}";
        continue;
    }
    $plan[] = [
        'user_id' => (int) $u['id'],
        'username' => (string) $u['username'],
        'old_code' => $oldCode,
        'new_code' => $newCode,
    ];
}

fwrite(STDOUT, "Audit report: found " . count($candidates) . " ZGV member_code(s); eligible=" . count($plan) . ", collisions=" . count($collisions) . ".\n");
if ($collisions) {
    fwrite(STDERR, "Collision(s) detected:\n - " . implode("\n - ", $collisions) . "\n");
    if ($apply) {
        fwrite(STDERR, "Migration aborted to prevent member_code collision. Resolve conflicts first.\n");
        exit(1);
    }
}

if ($dryRun) {
    foreach (array_slice($plan, 0, 20) as $item) {
        fwrite(STDOUT, "  [DRY-RUN] user #{$item['user_id']} ({$item['username']}): {$item['old_code']} -> {$item['new_code']}\n");
    }
    if (count($plan) > 20) {
        fwrite(STDOUT, "  ... and " . (count($plan) - 20) . " more.\n");
    }
    fwrite(STDOUT, "Dry-run complete. Re-run with --apply to execute.\n");
    exit(0);
}

$pdo->beginTransaction();
try {
    $upd = $pdo->prepare('UPDATE users SET member_code = ? WHERE id = ? AND member_code = ?');
    $ins = $pdo->prepare('INSERT INTO member_code_migrations (user_id, old_code, new_code) VALUES (?, ?, ?)');
    $migrated = 0;
    foreach ($plan as $item) {
        $upd->execute([$item['new_code'], $item['user_id'], $item['old_code']]);
        if ($upd->rowCount() === 1) {
            $ins->execute([$item['user_id'], $item['old_code'], $item['new_code']]);
            $migrated++;
        }
    }
    $pdo->commit();
    fwrite(STDOUT, "Migration complete: updated {$migrated} member_code(s) from ZGV to CBR. Historical transactions, commissions, withdrawals, and audit logs were preserved.\n");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
