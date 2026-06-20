-- ==========================================================
-- EASYWAY Lead & Account Management - Database Schema
-- Target: MySQL 5.7+ / MariaDB 10.3+
-- Charset: utf8mb4 (full unicode + emoji safe)
-- ==========================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------
-- USERS (Partners login here)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- LEAD STATUS MASTER (editable from Settings)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `lead_statuses`;
CREATE TABLE `lead_statuses` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `color` VARCHAR(20) NOT NULL DEFAULT '#6c757d',
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `is_won` TINYINT(1) NOT NULL DEFAULT 0,
  `is_lost` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_lead_status_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- LEAD SOURCE MASTER (editable from Settings)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `lead_sources`;
CREATE TABLE `lead_sources` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_lead_source_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- LEADS
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `leads`;
CREATE TABLE `leads` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(30) NULL,
  `email` VARCHAR(150) NULL,
  `company` VARCHAR(150) NULL,
  `city` VARCHAR(100) NULL,
  `requirement` TEXT NULL,
  `source_id` INT UNSIGNED NULL,
  `status_id` INT UNSIGNED NULL,
  `assigned_to` INT UNSIGNED NULL,
  `expected_value` DECIMAL(12,2) NULL,
  `external_id` VARCHAR(64) NULL COMMENT 'External lead id (e.g. Meta/Facebook lead id) for import de-duplication',
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_leads_status` (`status_id`),
  KEY `idx_leads_source` (`source_id`),
  KEY `idx_leads_assigned` (`assigned_to`),
  KEY `idx_leads_created` (`created_at`),
  KEY `idx_leads_external` (`external_id`),
  CONSTRAINT `fk_leads_source` FOREIGN KEY (`source_id`) REFERENCES `lead_sources`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_leads_status` FOREIGN KEY (`status_id`) REFERENCES `lead_statuses`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_leads_assigned` FOREIGN KEY (`assigned_to`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_leads_created_by` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- LEAD NOTES (internal comments thread per lead)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `lead_notes`;
CREATE TABLE `lead_notes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lead_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `note` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lead_notes_lead` (`lead_id`),
  CONSTRAINT `fk_lead_notes_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lead_notes_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- LEAD STATUS HISTORY (audit trail)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `lead_status_history`;
CREATE TABLE `lead_status_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lead_id` INT UNSIGNED NOT NULL,
  `from_status_id` INT UNSIGNED NULL,
  `to_status_id` INT UNSIGNED NULL,
  `changed_by` INT UNSIGNED NULL,
  `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lsh_lead` (`lead_id`),
  CONSTRAINT `fk_lsh_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- FOLLOWUPS
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `followups`;
CREATE TABLE `followups` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lead_id` INT UNSIGNED NOT NULL,
  `due_at` DATETIME NOT NULL,
  `note` VARCHAR(500) NULL,
  `is_done` TINYINT(1) NOT NULL DEFAULT 0,
  `done_at` DATETIME NULL,
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_followups_lead` (`lead_id`),
  KEY `idx_followups_due` (`due_at`),
  KEY `idx_followups_done` (`is_done`),
  CONSTRAINT `fk_followups_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_followups_created_by` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- PARTNERS (linked to users; not every user is a partner)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `partners`;
CREATE TABLE `partners` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NULL,
  `name` VARCHAR(100) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_partners_user` (`user_id`),
  CONSTRAINT `fk_partners_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- PARTNER TRANSACTIONS
-- type: contribution | withdrawal | interest_credit | adjustment
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `partner_transactions`;
CREATE TABLE `partner_transactions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `partner_id` INT UNSIGNED NOT NULL,
  `txn_type` ENUM('contribution','withdrawal','interest_credit','adjustment') NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `txn_date` DATE NOT NULL,
  `notes` VARCHAR(500) NULL,
  `interest_period` VARCHAR(7) NULL COMMENT 'YYYY-MM for interest_credit rows',
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pt_partner` (`partner_id`),
  KEY `idx_pt_type` (`txn_type`),
  KEY `idx_pt_date` (`txn_date`),
  UNIQUE KEY `uniq_interest_per_period` (`partner_id`, `interest_period`, `txn_type`),
  CONSTRAINT `fk_pt_partner` FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pt_created_by` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- EXPENSE CATEGORIES (editable master)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `expense_categories`;
CREATE TABLE `expense_categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_expense_cat_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- ACCOUNT TRANSACTIONS (business cash inflow/outflow)
-- txn_type: credit | debit | expense
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `account_transactions`;
CREATE TABLE `account_transactions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `txn_type` ENUM('credit','debit','expense') NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `txn_date` DATE NOT NULL,
  `category_id` INT UNSIGNED NULL,
  `description` VARCHAR(500) NULL,
  `related_lead_id` INT UNSIGNED NULL,
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_at_type` (`txn_type`),
  KEY `idx_at_date` (`txn_date`),
  KEY `idx_at_category` (`category_id`),
  CONSTRAINT `fk_at_category` FOREIGN KEY (`category_id`) REFERENCES `expense_categories`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_at_lead` FOREIGN KEY (`related_lead_id`) REFERENCES `leads`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_at_created_by` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- SETTINGS (key-value)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `setting_key` VARCHAR(80) NOT NULL,
  `setting_value` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- PARTNER INTEREST LOG (audit of each monthly run)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `partner_interest_log`;
CREATE TABLE `partner_interest_log` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `partner_id` INT UNSIGNED NOT NULL,
  `period` VARCHAR(7) NOT NULL COMMENT 'YYYY-MM',
  `opening_balance` DECIMAL(14,2) NOT NULL,
  `rate_percent` DECIMAL(7,4) NOT NULL,
  `interest_amount` DECIMAL(14,2) NOT NULL,
  `computed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `computed_by` INT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pil_partner_period` (`partner_id`,`period`),
  CONSTRAINT `fk_pil_partner` FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ==========================================================
-- SEED DATA
-- ==========================================================

-- Default lead statuses (user can edit / add later)
INSERT INTO `lead_statuses` (`name`, `color`, `sort_order`, `is_won`, `is_lost`) VALUES
  ('New',        '#0d6efd', 10, 0, 0),
  ('Contacted',  '#0dcaf0', 20, 0, 0),
  ('Qualified',  '#6610f2', 30, 0, 0),
  ('Proposal',   '#fd7e14', 40, 0, 0),
  ('Won',        '#198754', 50, 1, 0),
  ('Lost',       '#dc3545', 60, 0, 1);

-- Default sources
INSERT INTO `lead_sources` (`name`) VALUES
  ('Website'), ('Referral'), ('Walk-in'), ('Phone Call'), ('Social Media'), ('Facebook Lead Ads');

-- Default expense categories
INSERT INTO `expense_categories` (`name`) VALUES
  ('Office Rent'), ('Salaries'), ('Utilities'), ('Marketing'),
  ('Software & Tools'), ('Travel'), ('Misc');

-- Default settings
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
  ('interest_enabled',      '0'),
  ('interest_monthly_rate', '1.00'),
  ('company_name',          'EASYWAY IT Solutions'),
  ('currency_symbol',       '₹');
