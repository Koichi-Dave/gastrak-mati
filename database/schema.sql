-- GasTrak Mati — MySQL Database Schema
-- City Government of Mati — Business Permits and Licensing Office (BPLO)

CREATE DATABASE IF NOT EXISTS `gastrak_mati`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `gastrak_mati`;

-- ---------------------------------------------------------------------------
-- 1. BPLO Users (Regulatory / Admin Staff)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bplo_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('super_admin', 'inspector', 'analyst') NOT NULL DEFAULT 'inspector',
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 1,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME NULL DEFAULT NULL,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bplo_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Gasoline Stations (1:1 with station_accounts)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `gasoline_stations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `station_name` VARCHAR(150) NOT NULL,
  `brand` VARCHAR(80) NOT NULL,
  `permit_number` VARCHAR(60) NOT NULL,
  `barangay` VARCHAR(100) NOT NULL,
  `address` VARCHAR(255) NOT NULL,
  `latitude` DECIMAL(10,7) NULL DEFAULT NULL,
  `longitude` DECIMAL(10,7) NULL DEFAULT NULL,
  `contact_number` VARCHAR(40) NULL DEFAULT NULL,
  `operating_hours` VARCHAR(100) NOT NULL DEFAULT '06:00 AM - 10:00 PM',
  `operating_status` ENUM('open', 'closed', 'limited') NOT NULL DEFAULT 'open',
  `temporary_operating_hours` VARCHAR(100) NULL DEFAULT NULL,
  `temporary_operating_status` ENUM('open', 'closed', 'limited') NULL DEFAULT NULL,
  `temporary_hours_starts_at` DATETIME NULL DEFAULT NULL,
  `temporary_hours_ends_at` DATETIME NULL DEFAULT NULL,
  `stock_status` ENUM('available', 'low', 'out_of_stock') NOT NULL DEFAULT 'available',
  `board_photo_path` VARCHAR(255) NULL DEFAULT NULL,
  `onboarding_completed` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `stock_hours_updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stations_permit` (`permit_number`),
  KEY `idx_stations_barangay` (`barangay`),
  KEY `idx_stations_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Station Accounts (1:1 with gasoline_stations)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `station_accounts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `station_id` INT UNSIGNED NOT NULL,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `must_complete_registration` TINYINT(1) NOT NULL DEFAULT 0,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME NULL DEFAULT NULL,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_station_accounts_station` (`station_id`),
  UNIQUE KEY `uq_station_accounts_email` (`email`),
  CONSTRAINT `fk_station_accounts_station`
    FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Motorist Users
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `motorist_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(40) NULL DEFAULT NULL,
  `vehicle_type` VARCHAR(80) NULL DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME NULL DEFAULT NULL,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_motorist_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Fuel Types
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `fuel_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(30) NOT NULL,
  `name` VARCHAR(80) NOT NULL,
  `description` VARCHAR(255) NULL DEFAULT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fuel_types_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. Station Fuel Types (offered fuels & per-fuel stock status)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `station_fuel_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `station_id` INT UNSIGNED NOT NULL,
  `fuel_type_id` INT UNSIGNED NOT NULL,
  `is_offered` TINYINT(1) NOT NULL DEFAULT 1,
  `stock_status` ENUM('available', 'low', 'out_of_stock') NOT NULL DEFAULT 'available',
  `description` VARCHAR(255) NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_station_fuel` (`station_id`, `fuel_type_id`),
  CONSTRAINT `fk_sft_station`
    FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sft_fuel_type`
    FOREIGN KEY (`fuel_type_id`) REFERENCES `fuel_types` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 7. Fuel Prices (current & historical log)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `fuel_prices` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `station_id` INT UNSIGNED NOT NULL,
  `fuel_type_id` INT UNSIGNED NOT NULL,
  `price` DECIMAL(8,2) NOT NULL,
  `previous_price` DECIMAL(8,2) NULL DEFAULT NULL,
  `price_change` DECIMAL(8,2) NULL DEFAULT NULL,
  `effective_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_current` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_by_account_id` INT UNSIGNED NULL DEFAULT NULL,
  `updated_by_name` VARCHAR(120) NULL DEFAULT NULL,
  `notes` VARCHAR(255) NULL DEFAULT NULL,
  `board_photo_path` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fp_station_fuel_current` (`station_id`, `fuel_type_id`, `is_current`),
  KEY `idx_fp_effective_at` (`effective_at`),
  CONSTRAINT `fk_fp_station`
    FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_fp_fuel_type`
    FOREIGN KEY (`fuel_type_id`) REFERENCES `fuel_types` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 8. Price Discrepancy Reports
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `price_discrepancy_reports` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reference_code` VARCHAR(30) NOT NULL,
  `motorist_id` INT UNSIGNED NULL DEFAULT NULL,
  `station_id` INT UNSIGNED NOT NULL,
  `fuel_type_id` INT UNSIGNED NOT NULL,
  `reported_price` DECIMAL(8,2) NOT NULL,
  `posted_price` DECIMAL(8,2) NOT NULL,
  `description` TEXT NOT NULL,
  `evidence_path` VARCHAR(255) NULL DEFAULT NULL,
  `status` ENUM('pending', 'under_review', 'clarification_requested', 'verified', 'resolved', 'dismissed') NOT NULL DEFAULT 'pending',
  `bplo_notes` TEXT NULL DEFAULT NULL,
  `station_response` TEXT NULL DEFAULT NULL,
  `assigned_bplo_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `resolved_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reports_reference` (`reference_code`),
  KEY `idx_reports_status` (`status`),
  KEY `idx_reports_station` (`station_id`),
  CONSTRAINT `fk_reports_motorist`
    FOREIGN KEY (`motorist_id`) REFERENCES `motorist_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_reports_station`
    FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_reports_fuel_type`
    FOREIGN KEY (`fuel_type_id`) REFERENCES `fuel_types` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_reports_bplo_user`
    FOREIGN KEY (`assigned_bplo_user_id`) REFERENCES `bplo_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 9. Announcements (Station-Only Notices from BPLO)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `announcements` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(180) NOT NULL,
  `body` TEXT NOT NULL,
  `target_audience` ENUM('stations_only', 'all') NOT NULL DEFAULT 'stations_only',
  `target_station_id` INT UNSIGNED NULL DEFAULT NULL,
  `created_by_bplo_id` INT UNSIGNED NOT NULL,
  `published_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_announcements_published` (`published_at`),
  CONSTRAINT `fk_announcements_bplo`
    FOREIGN KEY (`created_by_bplo_id`) REFERENCES `bplo_users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_announcements_station`
    FOREIGN KEY (`target_station_id`) REFERENCES `gasoline_stations` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 10. Notifications (In-app alerts & email dispatch log)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `recipient_type` ENUM('station', 'bplo', 'motorist') NOT NULL,
  `recipient_id` INT UNSIGNED NOT NULL,
  `notification_type` ENUM('discrepancy_alert', 'clarification_prompt', 'weekly_reminder', 'announcement', 'system') NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `message` TEXT NOT NULL,
  `related_report_id` INT UNSIGNED NULL DEFAULT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `email_sent` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_recipient` (`recipient_type`, `recipient_id`, `is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 11. Activity Logs (Audit Trail)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_type` ENUM('bplo', 'station', 'motorist', 'system') NOT NULL,
  `actor_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `action` VARCHAR(100) NOT NULL,
  `details` TEXT NULL DEFAULT NULL,
  `ip_address` VARCHAR(45) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_activity_actor` (`actor_type`, `actor_id`),
  KEY `idx_activity_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
