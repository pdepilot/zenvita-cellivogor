CREATE DATABASE IF NOT EXISTS zenvita_phase1b_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE zenvita_phase1b_test;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS compensation_audit_log;
DROP TABLE IF EXISTS unilevel_purchases;
DROP TABLE IF EXISTS celebration_bonuses;
DROP TABLE IF EXISTS monthly_pv_ledger;
DROP TABLE IF EXISTS order_notifications;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS stores;
DROP TABLE IF EXISTS registration_payments;
DROP TABLE IF EXISTS pv_award_grants;
DROP TABLE IF EXISTS pv_awards;
DROP TABLE IF EXISTS package_upgrades;
DROP TABLE IF EXISTS withdrawals;
DROP TABLE IF EXISTS transactions;
DROP TABLE IF EXISTS commissions;
DROP TABLE IF EXISTS pairs;
DROP TABLE IF EXISTS settings;
DROP TABLE IF EXISTS wallets;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS packages;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE packages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  name VARCHAR(40) NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  price DECIMAL(12,2) NOT NULL,
  bottles INT UNSIGNED NOT NULL DEFAULT 0,
  pv INT UNSIGNED NOT NULL DEFAULT 0,
  direct_bonus DECIMAL(12,2) NOT NULL DEFAULT 0,
  daily_pairs INT UNSIGNED NOT NULL DEFAULT 0,
  pair_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  daily_cap DECIMAL(12,2) NOT NULL DEFAULT 0,
  matching_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
  indirect_max_generation TINYINT UNSIGNED NOT NULL DEFAULT 0,
  unilevel_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
  unilevel_personal_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
  unilevel_generations TINYINT UNSIGNED NOT NULL DEFAULT 0,
  unilevel_config_status ENUM('confirmed','pending_confirmation') NOT NULL DEFAULT 'confirmed',
  unilevel_generation_values TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1
);

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_code VARCHAR(20) NULL UNIQUE,
  username VARCHAR(60) NOT NULL UNIQUE,
  email VARCHAR(120) NULL,
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  primary_email VARCHAR(120) NULL,
  phone VARCHAR(30) NULL,
  password_hash VARCHAR(255) NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL DEFAULT '',
  role ENUM('member','admin','store') NOT NULL DEFAULT 'member',
  package_id INT UNSIGNED NULL,
  award_rank VARCHAR(60) NOT NULL DEFAULT 'Member',
  sponsor_id INT UNSIGNED NULL,
  parent_id INT UNSIGNED NULL,
  binary_side ENUM('left','right') NULL,
  status ENUM('active','inactive','suspended') NOT NULL DEFAULT 'active',
  previous_status VARCHAR(20) NULL,
  deactivated_at DATETIME NULL,
  deactivated_by INT UNSIGNED NULL,
  deactivation_reason VARCHAR(255) NULL,
  personal_pv INT UNSIGNED NOT NULL DEFAULT 0,
  left_pv INT UNSIGNED NOT NULL DEFAULT 0,
  cumulative_left_pv INT UNSIGNED NOT NULL DEFAULT 0,
  right_pv INT UNSIGNED NOT NULL DEFAULT 0,
  cumulative_right_pv INT UNSIGNED NOT NULL DEFAULT 0,
  city VARCHAR(80) NOT NULL DEFAULT '',
  country VARCHAR(80) NOT NULL DEFAULT '',
  bank_name VARCHAR(80) NOT NULL DEFAULT '',
  account_name VARCHAR(120) NOT NULL DEFAULT '',
  account_number VARCHAR(30) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_t_users_package FOREIGN KEY (package_id) REFERENCES packages(id),
  CONSTRAINT fk_t_users_sponsor FOREIGN KEY (sponsor_id) REFERENCES users(id),
  CONSTRAINT fk_t_users_parent FOREIGN KEY (parent_id) REFERENCES users(id),
  UNIQUE KEY uq_users_parent_side (parent_id, binary_side),
  KEY idx_users_email (email),
  UNIQUE KEY uq_users_primary_email (primary_email)
);

CREATE TABLE wallets (
  user_id INT UNSIGNED PRIMARY KEY,
  available_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  eagle_lands_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  CONSTRAINT fk_t_wallets_user FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE TABLE pv_awards (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(120) NOT NULL,
  description TEXT NOT NULL,
  cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  reward_type ENUM('cash','physical') NOT NULL DEFAULT 'cash',
  reward_value DECIMAL(14,2) NOT NULL DEFAULT 0,
  material_prize TEXT NOT NULL,
  image_path VARCHAR(255) NULL,
  left_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
  right_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
  lesser_leg_pv_required INT UNSIGNED NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_pv_awards_status_sort (status, sort_order)
);

CREATE TABLE pv_award_grants (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  award_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  period_ym CHAR(7) NOT NULL DEFAULT '',
  qualifying_pv INT UNSIGNED NOT NULL DEFAULT 0,
  reward_type ENUM('cash','physical') NOT NULL DEFAULT 'cash',
  reward_value DECIMAL(14,2) NOT NULL DEFAULT 0,
  cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  material_prize TEXT NOT NULL,
  approval_status ENUM('pending','approved','delivered','paid') NOT NULL DEFAULT 'pending',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  delivered_at DATETIME NULL,
  paid_at DATETIME NULL,
  notes VARCHAR(255) NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pv_award_grants_award_user_period (award_id, user_id, period_ym),
  KEY idx_pv_award_grants_user (user_id),
  KEY idx_pv_award_grants_granted (granted_at)
);

CREATE TABLE monthly_pv_ledger (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  period_ym CHAR(7) NOT NULL,
  left_pv INT UNSIGNED NOT NULL DEFAULT 0,
  right_pv INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_monthly_pv_user_period (user_id, period_ym)
);

CREATE TABLE celebration_bonuses (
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
  UNIQUE KEY uq_celeb_grant_gen (award_grant_id, generation)
);

CREATE TABLE unilevel_purchases (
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
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE compensation_audit_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_user_id INT UNSIGNED NOT NULL,
  target_user_id INT UNSIGNED NULL,
  action_type VARCHAR(60) NOT NULL,
  entity_type VARCHAR(40) NOT NULL DEFAULT '',
  entity_id VARCHAR(60) NOT NULL DEFAULT '',
  target_key VARCHAR(80) NOT NULL,
  before_json TEXT NULL,
  after_json TEXT NULL,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_comp_audit_target (target_user_id)
);

CREATE TABLE settings (
  setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
  setting_value TEXT NOT NULL
);

CREATE TABLE pairs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  pair_count INT UNSIGNED NOT NULL DEFAULT 0,
  earned_on DATE NOT NULL,
  KEY idx_pairs_user_day (user_id, earned_on)
);

CREATE TABLE registration_payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(80) NOT NULL UNIQUE,
  email VARCHAR(120) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  package_id INT UNSIGNED NULL,
  package_name VARCHAR(40) NOT NULL DEFAULT '',
  sponsor_code VARCHAR(60) NULL,
  placement_side ENUM('left','right') NULL,
  payment_method VARCHAR(20) NOT NULL DEFAULT 'paystack',
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  paystack_reference VARCHAR(80) NULL,
  proof_path VARCHAR(255) NULL,
  admin_note VARCHAR(255) NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  user_id INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL
);

CREATE TABLE stores (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL
);

CREATE TABLE products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  price DECIMAL(12,2) NOT NULL,
  CONSTRAINT fk_t_products_store FOREIGN KEY (store_id) REFERENCES stores(id)
);

CREATE TABLE orders (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(80) NOT NULL UNIQUE,
  store_id INT UNSIGNED NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL,
  email VARCHAR(120) NULL,
  payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
  payment_reference VARCHAR(80) NULL,
  paystack_reference VARCHAR(80) NULL,
  paid_amount DECIMAL(12,2) NULL,
  paid_at DATETIME NULL,
  CONSTRAINT fk_t_orders_store FOREIGN KEY (store_id) REFERENCES stores(id),
  CONSTRAINT fk_t_orders_member FOREIGN KEY (member_id) REFERENCES users(id),
  CONSTRAINT fk_t_orders_product FOREIGN KEY (product_id) REFERENCES products(id)
);

CREATE TABLE order_notifications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  order_id INT UNSIGNED NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_order_notifications_order (order_id)
);

CREATE TABLE commissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  source_label VARCHAR(120) NOT NULL,
  commission_type VARCHAR(40) NOT NULL,
  package_name VARCHAR(40) NOT NULL,
  pv INT UNSIGNED NOT NULL DEFAULT 0,
  amount DECIMAL(12,2) NOT NULL,
  status ENUM('Pending','Approved','Paid','Rejected') NOT NULL DEFAULT 'Pending',
  earned_on DATE NOT NULL
);

CREATE TABLE transactions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  payer_user_id INT UNSIGNED NULL,
  beneficiary_user_id INT UNSIGNED NULL,
  withdrawal_id INT UNSIGNED NULL,
  upgrade_id INT UNSIGNED NULL,
  reference VARCHAR(40) NOT NULL UNIQUE,
  tx_type VARCHAR(40) NOT NULL,
  description VARCHAR(180) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  status ENUM('Pending','Approved','Paid','Rejected') NOT NULL DEFAULT 'Pending',
  tx_date DATE NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE package_upgrades (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  beneficiary_user_id INT UNSIGNED NOT NULL,
  payer_user_id INT UNSIGNED NOT NULL,
  from_package_id INT UNSIGNED NULL,
  to_package_id INT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  pv_added INT UNSIGNED NOT NULL DEFAULT 0,
  request_key VARCHAR(80) NULL UNIQUE,
  status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Approved',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE withdrawals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  payer_user_id INT UNSIGNED NULL,
  amount DECIMAL(12,2) NOT NULL,
  reserved_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  bank_name VARCHAR(80) NOT NULL,
  account_number VARCHAR(30) NOT NULL,
  account_name VARCHAR(120) NOT NULL,
  status ENUM('Pending','Approved','Paid','Rejected') NOT NULL DEFAULT 'Pending',
  request_key VARCHAR(80) NULL UNIQUE,
  requested_on DATE NOT NULL
);

INSERT INTO packages (id, code, name, price, bottles, pv, direct_bonus, daily_pairs, pair_amount, daily_cap) VALUES
(1, 'vision', 'Vision', 150000.00, 8, 150, 45000.00, 10, 3000.00, 30000.00);

INSERT INTO settings (setting_key, setting_value) VALUES
('pair_pv', '60'),
('binary_qualification', '0'),
('site_name', 'Cellvigor Biorevive LTD');

INSERT INTO users (id, member_code, username, email, is_primary, primary_email, phone, password_hash, first_name, last_name, role, package_id, sponsor_id, parent_id, binary_side, status)
VALUES
(1, 'ZGV00001', 'rootmember', 'root@example.test', 1, 'root@example.test', '08000000001', '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUV', 'Root', 'Member', 'member', 1, NULL, NULL, NULL, 'active'),
(2, 'ZGV00002', 'adminuser', 'admin@example.test', 0, NULL, '08000000002', '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUV', 'Admin', 'User', 'admin', NULL, NULL, NULL, NULL, 'active'),
(3, 'ZGV00003', 'storeuser', 'store@example.test', 0, NULL, '08000000003', '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUV', 'Store', 'User', 'store', NULL, NULL, NULL, NULL, 'active');

INSERT INTO wallets (user_id, available_balance) VALUES (1, 0), (2, 0), (3, 0);

INSERT INTO stores (id, name) VALUES (1, 'Test Store');
INSERT INTO products (id, store_id, name, price) VALUES (1, 1, 'Test Product', 10000.00);
