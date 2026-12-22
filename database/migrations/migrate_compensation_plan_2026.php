<?php
/**
 * Implements CellVigor Updated Compensation Plan, 9 Distributor Packages,
 * Monthly Lesser-Leg Wealth & Excellence Awards, Achievers Celebration Bonus,
 * Unilevel Repurchase Engine, and Admin Financial Config Audit Log.
 *
 * Safe & idempotent: preserves existing member, wallet, commission, and transaction records.
 * Usage:
 *   php database/migrations/migrate_compensation_plan_2026.php
 *   php database/migrations/migrate_compensation_plan_2026.php --rollback
 */
require_once dirname(__DIR__, 2) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pdo = db();
$rollback = in_array('--rollback', $argv ?? [], true);

if ($rollback) {
    fwrite(STDOUT, "Rolling back 2026 compensation plan migration...\n");

    $pdo->exec('DROP TABLE IF EXISTS compensation_audit_log');
    $pdo->exec('DROP TABLE IF EXISTS unilevel_purchases');
    $pdo->exec('DROP TABLE IF EXISTS celebration_bonuses');
    $pdo->exec('DROP TABLE IF EXISTS monthly_pv_ledger');

    $grantCols = $pdo->query('SHOW COLUMNS FROM pv_award_grants')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['notes', 'paid_at', 'delivered_at', 'approved_at', 'approved_by', 'approval_status', 'reward_value', 'reward_type', 'qualifying_pv', 'period_ym'] as $col) {
        if (in_array($col, $grantCols, true)) {
            $pdo->exec("ALTER TABLE pv_award_grants DROP COLUMN `$col`");
        }
    }

    $awardCols = $pdo->query('SHOW COLUMNS FROM pv_awards')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['lesser_leg_pv_required', 'reward_value', 'reward_type'] as $col) {
        if (in_array($col, $awardCols, true)) {
            $pdo->exec("ALTER TABLE pv_awards DROP COLUMN `$col`");
        }
    }

    $pkgCols = $pdo->query('SHOW COLUMNS FROM packages')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['is_active', 'unilevel_generation_values', 'unilevel_config_status', 'unilevel_generations', 'unilevel_personal_rate', 'unilevel_rate', 'indirect_max_generation', 'matching_percent'] as $col) {
        if (in_array($col, $pkgCols, true)) {
            $pdo->exec("ALTER TABLE packages DROP COLUMN `$col`");
        }
    }

    fwrite(STDOUT, "Rollback complete (existing user, wallet, commission, and transaction records preserved).\n");
    exit(0);
}

// 1. Extend packages table
$pkgCols = $pdo->query('SHOW COLUMNS FROM packages')->fetchAll(PDO::FETCH_COLUMN);
$pkgAdds = [
    'matching_percent' => 'ALTER TABLE packages ADD COLUMN matching_percent DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER direct_bonus',
    'indirect_max_generation' => 'ALTER TABLE packages ADD COLUMN indirect_max_generation TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER matching_percent',
    'unilevel_rate' => 'ALTER TABLE packages ADD COLUMN unilevel_rate DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER indirect_max_generation',
    'unilevel_personal_rate' => 'ALTER TABLE packages ADD COLUMN unilevel_personal_rate DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER unilevel_rate',
    'unilevel_generations' => 'ALTER TABLE packages ADD COLUMN unilevel_generations TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER unilevel_personal_rate',
    'unilevel_config_status' => "ALTER TABLE packages ADD COLUMN unilevel_config_status ENUM('confirmed','pending_confirmation') NOT NULL DEFAULT 'confirmed' AFTER unilevel_generations",
    'unilevel_generation_values' => 'ALTER TABLE packages ADD COLUMN unilevel_generation_values TEXT NULL AFTER unilevel_config_status',
    'is_active' => 'ALTER TABLE packages ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER unilevel_generation_values',
];
foreach ($pkgAdds as $col => $sql) {
    if (!in_array($col, $pkgCols, true)) {
        $pdo->exec($sql);
        fwrite(STDOUT, "Added packages.$col.\n");
    }
}

// Deactivate legacy packages without deleting them (preserves historical FKs)
$newCodes = ['crystal', 'emerald', 'luxury', 'leadership', 'visionary', 'imperial', 'gold_growth', 'outstanding', 'royal'];
$placeholders = implode(',', array_fill(0, count($newCodes), '?'));
$pdo->prepare("UPDATE packages SET is_active = 0 WHERE code NOT IN ($placeholders)")->execute($newCodes);

// Upsert the 9 official distributor packages
$packagesData = [
    ['crystal', 'Crystal', '1 Big Bottle', 20000.00, 1, 15, 2700.00, 5.00, 10, 1200.00, 12000.00, 0, 5.00, 0.00, 3, 'confirmed', null],
    ['emerald', 'Emerald', '2 Big Bottles', 40000.00, 2, 30, 5400.00, 6.00, 20, 1440.00, 28800.00, 2, 6.00, 0.00, 4, 'confirmed', null],
    ['luxury', 'Luxury', '4 Big Bottles', 80000.00, 4, 60, 10800.00, 7.00, 40, 1680.00, 67200.00, 3, 7.00, 0.00, 5, 'confirmed', null],
    ['leadership', 'Leadership', '8 Big Bottles', 160000.00, 8, 120, 21600.00, 8.00, 50, 1920.00, 96000.00, 4, 8.00, 0.00, 6, 'confirmed', null],
    ['visionary', 'Visionary', '15 Big Bottles', 300000.00, 15, 225, 40500.00, 10.00, 70, 2400.00, 168000.00, 6, 9.00, 0.00, 7, 'confirmed', null],
    ['imperial', 'Imperial', '30 Big Bottles', 600000.00, 30, 459, 82620.00, 11.00, 85, 2640.00, 224400.00, 6, 10.00, 0.00, 8, 'confirmed', null],
    ['gold_growth', 'Gold/Growth', '45 Big Bottles', 900000.00, 45, 675, 121500.00, 12.00, 100, 2880.00, 288000.00, 6, 11.00, 0.00, 9, 'pending_confirmation', json_encode([6, 4, 4, 3, 3, 2, 2, 2, 2])],
    ['outstanding', 'Outstanding', '60 Big Bottles', 1200000.00, 60, 900, 162000.00, 13.00, 120, 3120.00, 374400.00, 6, 12.00, 0.00, 0, 'pending_confirmation', null],
    ['royal', 'Royal', '75 Big Bottles', 1500000.00, 75, 1125, 202500.00, 15.00, 140, 3600.00, 504000.00, 6, 30.00, 15.00, 10, 'confirmed', null],
];

$upsertPkg = $pdo->prepare(
    'INSERT INTO packages (code, name, description, price, bottles, pv, direct_bonus, matching_percent, daily_pairs, pair_amount, daily_cap, indirect_max_generation, unilevel_rate, unilevel_personal_rate, unilevel_generations, unilevel_config_status, unilevel_generation_values, is_active)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
     ON DUPLICATE KEY UPDATE
       name = VALUES(name),
       description = VALUES(description),
       price = VALUES(price),
       bottles = VALUES(bottles),
       pv = VALUES(pv),
       direct_bonus = VALUES(direct_bonus),
       matching_percent = VALUES(matching_percent),
       daily_pairs = VALUES(daily_pairs),
       pair_amount = VALUES(pair_amount),
       daily_cap = VALUES(daily_cap),
       indirect_max_generation = VALUES(indirect_max_generation),
       unilevel_rate = VALUES(unilevel_rate),
       unilevel_personal_rate = VALUES(unilevel_personal_rate),
       unilevel_generations = VALUES(unilevel_generations),
       unilevel_config_status = VALUES(unilevel_config_status),
       unilevel_generation_values = VALUES(unilevel_generation_values),
       is_active = 1'
);
foreach ($packagesData as $row) {
    $upsertPkg->execute($row);
}
fwrite(STDOUT, "Upserted 9 official distributor packages.\n");

// 2. Compensation settings
$settingsData = [
    ['pv_exchange_rate', '600'],
    ['direct_rate', '30'],
    ['pair_pv', '40'],
    ['unilevel_binary_pv_percent', '20'],
    ['unilevel_pool_pv_percent', '80'],
    ['celebration_direct_percent', '10'],
    ['celebration_second_gen_percent', '5'],
    ['withdraw_cash_percent', '60'],
    ['withdraw_reserve_percent', '40'],
];
$setStmt = $pdo->prepare(
    'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
);
foreach ($settingsData as $s) {
    $setStmt->execute($s);
}
fwrite(STDOUT, "Updated compensation settings (PV=₦600, Direct=30%, Pair=40 PV, Unilevel=20%/80%, Celebration=10%/5%).\n");

// 3. Monthly PV Ledger for calendar-month lesser-leg award qualification
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS monthly_pv_ledger (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      period_ym CHAR(7) NOT NULL,
      left_pv INT UNSIGNED NOT NULL DEFAULT 0,
      right_pv INT UNSIGNED NOT NULL DEFAULT 0,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_monthly_pv_user_period (user_id, period_ym),
      KEY idx_monthly_pv_period (period_ym)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
fwrite(STDOUT, "Ensured monthly_pv_ledger table.\n");

// 4. Extend pv_awards & pv_award_grants for monthly lesser-leg awards and physical vs cash workflows
ensure_pv_awards_schema($pdo);
$awardCols = $pdo->query('SHOW COLUMNS FROM pv_awards')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('reward_type', $awardCols, true)) {
    $pdo->exec("ALTER TABLE pv_awards ADD COLUMN reward_type ENUM('cash','physical') NOT NULL DEFAULT 'cash' AFTER cash_amount");
}
if (!in_array('reward_value', $awardCols, true)) {
    $pdo->exec('ALTER TABLE pv_awards ADD COLUMN reward_value DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER reward_type');
}
if (!in_array('lesser_leg_pv_required', $awardCols, true)) {
    $pdo->exec('ALTER TABLE pv_awards ADD COLUMN lesser_leg_pv_required INT UNSIGNED NOT NULL DEFAULT 0 AFTER right_pv_required');
}

$grantCols = $pdo->query('SHOW COLUMNS FROM pv_award_grants')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('period_ym', $grantCols, true)) {
    $pdo->exec("ALTER TABLE pv_award_grants ADD COLUMN period_ym CHAR(7) NOT NULL DEFAULT '' AFTER user_id");
}
if (!in_array('qualifying_pv', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN qualifying_pv INT UNSIGNED NOT NULL DEFAULT 0 AFTER period_ym');
}
if (!in_array('reward_type', $grantCols, true)) {
    $pdo->exec("ALTER TABLE pv_award_grants ADD COLUMN reward_type ENUM('cash','physical') NOT NULL DEFAULT 'cash' AFTER qualifying_pv");
}
if (!in_array('reward_value', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN reward_value DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER reward_type');
}
if (!in_array('approval_status', $grantCols, true)) {
    $pdo->exec("ALTER TABLE pv_award_grants ADD COLUMN approval_status ENUM('pending','approved','delivered','paid') NOT NULL DEFAULT 'pending' AFTER material_prize");
}
if (!in_array('approved_by', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN approved_by INT UNSIGNED NULL AFTER approval_status');
}
if (!in_array('approved_at', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN approved_at DATETIME NULL AFTER approved_by');
}
if (!in_array('delivered_at', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN delivered_at DATETIME NULL AFTER approved_at');
}
if (!in_array('paid_at', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN paid_at DATETIME NULL AFTER delivered_at');
}
if (!in_array('notes', $grantCols, true)) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD COLUMN notes VARCHAR(255) NULL AFTER paid_at');
}

// Replace unique index uq_pv_award_grants_award_user with (award_id, user_id, period_ym) so monthly awards can qualify per calendar month
$hasOldGrantIdx = (bool) $pdo->query("SHOW INDEX FROM pv_award_grants WHERE Key_name = 'uq_pv_award_grants_award_user'")->fetchAll();
if ($hasOldGrantIdx) {
    $pdo->exec('ALTER TABLE pv_award_grants DROP INDEX uq_pv_award_grants_award_user');
}
$hasMonthlyGrantIdx = (bool) $pdo->query("SHOW INDEX FROM pv_award_grants WHERE Key_name = 'uq_pv_award_grants_award_user_period'")->fetchAll();
if (!$hasMonthlyGrantIdx) {
    $pdo->exec('ALTER TABLE pv_award_grants ADD UNIQUE KEY uq_pv_award_grants_award_user_period (award_id, user_id, period_ym)');
}

// Seed the 10 Wealth & Excellence Awards (deactivate legacy awards not in the 10)
$awardsList = [
    ['Rising Star Award', 'Monthly lesser-leg qualification: 1,500 PV', 1500, 'cash', 80000.00, '', 1],
    ['Bronze Achiever Award', 'Monthly lesser-leg qualification: 5,000 PV', 5000, 'physical', 200000.00, 'Tablet worth ₦200,000', 2],
    ['Silver Excellence Award', 'Monthly lesser-leg qualification: 10,000 PV', 10000, 'physical', 300000.00, 'Laptop worth ₦300,000', 3],
    ['Gold Champion Award', 'Monthly lesser-leg qualification: 30,000 PV', 30000, 'cash', 1000000.00, '', 4],
    ['Platinum Elite Award', 'Monthly lesser-leg qualification: 70,000 PV', 70000, 'physical', 2000000.00, 'Trip worth ₦2,000,000', 5],
    ['Diamond Ambassador Award', 'Monthly lesser-leg qualification: 170,000 PV', 170000, 'physical', 7000000.00, 'Car worth ₦7,000,000', 6],
    ['Royal Executive Award', 'Monthly lesser-leg qualification: 380,000 PV', 380000, 'physical', 13000000.00, 'Car worth ₦13,000,000', 7],
    ['Grand Imperial Award', 'Monthly lesser-leg qualification: 1,000,000 PV', 1000000, 'physical', 30000000.00, 'Land worth ₦30,000,000', 8],
    ['Presidential Legacy Award', 'Monthly lesser-leg qualification: 1,900,000 PV', 1900000, 'physical', 50000000.00, 'House worth ₦50,000,000', 9],
    ['Ultimate Billionaire Legacy Award', 'Monthly lesser-leg qualification: 3,500,000 PV', 3500000, 'physical', 100000000.00, 'Mansion worth ₦100,000,000', 10],
];
$titles = array_column($awardsList, 0);
$tPlaceholders = implode(',', array_fill(0, count($titles), '?'));
$pdo->prepare("UPDATE pv_awards SET status = 'inactive' WHERE title NOT IN ($tPlaceholders)")->execute($titles);

$findAward = $pdo->prepare('SELECT id FROM pv_awards WHERE title = ? LIMIT 1');
$insAward = $pdo->prepare(
    "INSERT INTO pv_awards (title, description, left_pv_required, right_pv_required, lesser_leg_pv_required, cash_amount, reward_type, reward_value, material_prize, sort_order, status)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')"
);
$updAward = $pdo->prepare(
    "UPDATE pv_awards
     SET description = ?, left_pv_required = ?, right_pv_required = ?, lesser_leg_pv_required = ?, cash_amount = ?, reward_type = ?, reward_value = ?, material_prize = ?, sort_order = ?, status = 'active'
     WHERE id = ?"
);
foreach ($awardsList as [$title, $desc, $pvReq, $rType, $rVal, $mat, $sort]) {
    $cashAmt = $rType === 'cash' ? $rVal : 0.00;
    $findAward->execute([$title]);
    $eid = (int) ($findAward->fetchColumn() ?: 0);
    if ($eid > 0) {
        $updAward->execute([$desc, $pvReq, $pvReq, $pvReq, $cashAmt, $rType, $rVal, $mat, $sort, $eid]);
    } else {
        $insAward->execute([$title, $desc, $pvReq, $pvReq, $pvReq, $cashAmt, $rType, $rVal, $mat, $sort]);
    }
}
fwrite(STDOUT, "Seeded 10 Wealth & Excellence Awards.\n");

// 5. Achievers Celebration Bonuses table
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS celebration_bonuses (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      award_grant_id INT UNSIGNED NOT NULL,
      award_id INT UNSIGNED NOT NULL,
      qualifier_user_id INT UNSIGNED NOT NULL,
      recipient_user_id INT UNSIGNED NOT NULL,
      generation TINYINT UNSIGNED NOT NULL,
      percent DECIMAL(5,2) NOT NULL,
      amount DECIMAL(14,2) NOT NULL,
      status ENUM('Pending','Approved','Paid') NOT NULL DEFAULT 'Approved',
      reference VARCHAR(60) NOT NULL UNIQUE,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY uq_celeb_grant_gen (award_grant_id, generation),
      KEY idx_celeb_recipient (recipient_user_id),
      KEY idx_celeb_qualifier (qualifier_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
fwrite(STDOUT, "Ensured celebration_bonuses table.\n");

// 6. Unilevel Purchases table
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS unilevel_purchases (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      payer_user_id INT UNSIGNED NOT NULL,
      order_id INT UNSIGNED NULL,
      total_pv INT UNSIGNED NOT NULL,
      binary_pv INT UNSIGNED NOT NULL DEFAULT 0,
      unilevel_pv INT UNSIGNED NOT NULL DEFAULT 0,
      amount DECIMAL(12,2) NOT NULL DEFAULT 0,
      purchase_type ENUM('repurchase','reorder','autoship','reactivation') NOT NULL DEFAULT 'repurchase',
      request_key VARCHAR(80) NULL UNIQUE,
      status ENUM('Approved','Pending') NOT NULL DEFAULT 'Approved',
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_unilevel_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
fwrite(STDOUT, "Ensured unilevel_purchases table.\n");

// 7. Compensation Audit Log table
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS compensation_audit_log (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      admin_user_id INT UNSIGNED NOT NULL,
      action_type VARCHAR(60) NOT NULL,
      target_key VARCHAR(80) NOT NULL,
      before_json TEXT NULL,
      after_json TEXT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_comp_audit_admin (admin_user_id),
      KEY idx_comp_audit_action (action_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
fwrite(STDOUT, "Ensured compensation_audit_log table.\n");
fwrite(STDOUT, "2026 compensation plan migration complete.\n");
