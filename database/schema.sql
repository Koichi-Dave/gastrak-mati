SET NAMES utf8mb4;
SET @OLD_TIME_ZONE=@@TIME_ZONE;
SET TIME_ZONE='+00:00';
SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;
SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;
SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';

-- ------------------------------------------------------
-- 1. bplo_users
-- ------------------------------------------------------
DROP TABLE IF EXISTS `bplo_users`;
CREATE TABLE `bplo_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('super_admin','inspector','analyst') NOT NULL DEFAULT 'inspector',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 1,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bplo_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 2. gasoline_stations
-- ------------------------------------------------------
DROP TABLE IF EXISTS `gasoline_stations`;
CREATE TABLE `gasoline_stations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `station_name` varchar(150) NOT NULL,
  `brand` varchar(80) NOT NULL,
  `permit_number` varchar(60) NOT NULL,
  `barangay` varchar(100) NOT NULL,
  `address` varchar(255) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `contact_number` varchar(40) DEFAULT NULL,
  `operating_hours` varchar(100) NOT NULL DEFAULT '06:00 AM - 10:00 PM',
  `temporary_operating_hours` varchar(100) DEFAULT NULL,
  `operating_status` enum('open','closed','limited') NOT NULL DEFAULT 'open',
  `temporary_operating_status` enum('open','closed','limited') DEFAULT NULL,
  `temporary_hours_starts_at` datetime DEFAULT NULL,
  `temporary_hours_ends_at` datetime DEFAULT NULL,
  `stock_status` enum('available','low','out_of_stock') NOT NULL DEFAULT 'available',
  `emergency_closed` tinyint(1) NOT NULL DEFAULT 0,
  `emergency_closed_at` datetime DEFAULT NULL,
  `board_photo_path` varchar(255) DEFAULT NULL,
  `onboarding_completed` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `stock_hours_updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stations_permit` (`permit_number`),
  KEY `idx_stations_barangay` (`barangay`),
  KEY `idx_stations_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 3. station_accounts
-- ------------------------------------------------------
DROP TABLE IF EXISTS `station_accounts`;
CREATE TABLE `station_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `station_id` int(10) unsigned NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `must_complete_registration` tinyint(1) NOT NULL DEFAULT 0,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 1,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_station_accounts_station` (`station_id`),
  UNIQUE KEY `uq_station_accounts_email` (`email`),
  CONSTRAINT `fk_station_accounts_station` FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 4. fuel_types
-- ------------------------------------------------------
DROP TABLE IF EXISTS `fuel_types`;
CREATE TABLE `fuel_types` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `name` varchar(80) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fuel_types_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 5. station_fuel_types
-- ------------------------------------------------------
DROP TABLE IF EXISTS `station_fuel_types`;
CREATE TABLE `station_fuel_types` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `station_id` int(10) unsigned NOT NULL,
  `fuel_type_id` int(10) unsigned NOT NULL,
  `is_offered` tinyint(1) NOT NULL DEFAULT 1,
  `stock_status` enum('available','low','out_of_stock') NOT NULL DEFAULT 'available',
  `description` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_station_fuel` (`station_id`,`fuel_type_id`),
  KEY `fk_sft_fuel_type` (`fuel_type_id`),
  CONSTRAINT `fk_sft_fuel_type` FOREIGN KEY (`fuel_type_id`) REFERENCES `fuel_types` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sft_station` FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 6. fuel_prices
-- ------------------------------------------------------
DROP TABLE IF EXISTS `fuel_prices`;
CREATE TABLE `fuel_prices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `station_id` int(10) unsigned NOT NULL,
  `fuel_type_id` int(10) unsigned NOT NULL,
  `price` decimal(8,2) NOT NULL,
  `previous_price` decimal(8,2) DEFAULT NULL,
  `price_change` decimal(8,2) DEFAULT NULL,
  `effective_at` datetime NOT NULL DEFAULT current_timestamp(),
  `is_current` tinyint(1) NOT NULL DEFAULT 1,
  `updated_by_account_id` int(10) unsigned DEFAULT NULL,
  `updated_by_name` varchar(120) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `board_photo_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_fp_station_fuel_current` (`station_id`,`fuel_type_id`,`is_current`),
  KEY `idx_fp_effective_at` (`effective_at`),
  KEY `fk_fp_fuel_type` (`fuel_type_id`),
  CONSTRAINT `fk_fp_fuel_type` FOREIGN KEY (`fuel_type_id`) REFERENCES `fuel_types` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_fp_station` FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 7. motorist_users
-- ------------------------------------------------------
DROP TABLE IF EXISTS `motorist_users`;
CREATE TABLE `motorist_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(150) NOT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `vehicle_type` varchar(80) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_motorist_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 8. price_discrepancy_reports
-- ------------------------------------------------------
DROP TABLE IF EXISTS `price_discrepancy_reports`;
CREATE TABLE `price_discrepancy_reports` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `reference_code` varchar(30) NOT NULL,
  `motorist_id` int(10) unsigned DEFAULT NULL,
  `station_id` int(10) unsigned NOT NULL,
  `fuel_type_id` int(10) unsigned NOT NULL,
  `reported_price` decimal(8,2) NOT NULL,
  `posted_price` decimal(8,2) NOT NULL,
  `description` text NOT NULL,
  `evidence_path` varchar(255) DEFAULT NULL,
  `status` enum('Submitted','Under Review','Contacted Station','Resolved','Referred to DOE','Dismissed') NOT NULL DEFAULT 'Submitted',
  `bplo_notes` text DEFAULT NULL,
  `closure_reason` text DEFAULT NULL,
  `station_response` text DEFAULT NULL,
  `assigned_bplo_user_id` int(10) unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reports_reference` (`reference_code`),
  KEY `idx_reports_status` (`status`),
  KEY `idx_reports_station` (`station_id`),
  KEY `fk_reports_motorist` (`motorist_id`),
  KEY `fk_reports_fuel_type` (`fuel_type_id`),
  KEY `fk_reports_bplo_user` (`assigned_bplo_user_id`),
  CONSTRAINT `fk_reports_bplo_user` FOREIGN KEY (`assigned_bplo_user_id`) REFERENCES `bplo_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_reports_fuel_type` FOREIGN KEY (`fuel_type_id`) REFERENCES `fuel_types` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_reports_motorist` FOREIGN KEY (`motorist_id`) REFERENCES `motorist_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_reports_station` FOREIGN KEY (`station_id`) REFERENCES `gasoline_stations` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 9. report_status_history
-- ------------------------------------------------------
DROP TABLE IF EXISTS `report_status_history`;
CREATE TABLE `report_status_history` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` int(10) unsigned NOT NULL,
  `previous_status` varchar(40) DEFAULT NULL,
  `new_status` varchar(40) NOT NULL,
  `closure_reason` text DEFAULT NULL,
  `changed_by_bplo_id` int(10) unsigned NOT NULL,
  `changed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_rsh_report` (`report_id`),
  KEY `idx_rsh_changed` (`changed_at`),
  KEY `fk_rsh_bplo` (`changed_by_bplo_id`),
  CONSTRAINT `fk_rsh_bplo` FOREIGN KEY (`changed_by_bplo_id`) REFERENCES `bplo_users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_rsh_report` FOREIGN KEY (`report_id`) REFERENCES `price_discrepancy_reports` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 10. announcements
-- ------------------------------------------------------
DROP TABLE IF EXISTS `announcements`;
CREATE TABLE `announcements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(180) NOT NULL,
  `body` text NOT NULL,
  `target_audience` enum('stations_only','all') NOT NULL DEFAULT 'stations_only',
  `target_station_id` int(10) unsigned DEFAULT NULL,
  `created_by_bplo_id` int(10) unsigned DEFAULT NULL,
  `published_at` datetime NOT NULL DEFAULT current_timestamp(),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_announcements_published` (`published_at`),
  KEY `fk_announcements_bplo` (`created_by_bplo_id`),
  KEY `fk_announcements_station` (`target_station_id`),
  CONSTRAINT `fk_announcements_bplo` FOREIGN KEY (`created_by_bplo_id`) REFERENCES `bplo_users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_announcements_station` FOREIGN KEY (`target_station_id`) REFERENCES `gasoline_stations` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 11. notifications
-- ------------------------------------------------------
DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `recipient_type` enum('station','bplo','motorist') NOT NULL,
  `recipient_id` int(10) unsigned NOT NULL,
  `notification_type` enum('discrepancy_alert','clarification_prompt','weekly_reminder','announcement','system') NOT NULL,
  `title` varchar(180) NOT NULL,
  `message` text NOT NULL,
  `related_report_id` int(10) unsigned DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `email_sent` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notif_recipient` (`recipient_type`,`recipient_id`,`is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 12. activity_logs
-- ------------------------------------------------------
DROP TABLE IF EXISTS `activity_logs`;
CREATE TABLE `activity_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `actor_type` enum('bplo','bplo_user','station','motorist','system') DEFAULT NULL,
  `actor_id` int(10) unsigned NOT NULL DEFAULT 0,
  `action` varchar(100) NOT NULL,
  `details` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_activity_actor` (`actor_type`,`actor_id`),
  KEY `idx_activity_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 13. generated_reports
-- ------------------------------------------------------
DROP TABLE IF EXISTS `generated_reports`;
CREATE TABLE `generated_reports` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_name` varchar(255) NOT NULL,
  `report_type` enum('station_registry','current_prices','price_history','price_summary','station_update_status') NOT NULL,
  `filters_json` text DEFAULT NULL,
  `period_start` date DEFAULT NULL,
  `period_end` date DEFAULT NULL,
  `row_count` int(10) unsigned NOT NULL DEFAULT 0,
  `file_path_pdf` varchar(500) DEFAULT NULL,
  `file_path_csv` varchar(500) DEFAULT NULL,
  `generated_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_gr_type` (`report_type`),
  KEY `idx_gr_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------
-- 14. login_attempts (server-side rate limiting for unified login)
-- ------------------------------------------------------
DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(150) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `role` enum('bplo','station_manager') NOT NULL DEFAULT 'bplo',
  `failed_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `last_attempt_at` datetime DEFAULT NULL,
  `locked_until` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_login_attempts_email_ip_role` (`email`,`ip_address`,`role`),
  KEY `idx_login_attempts_locked` (`locked_until`),
  KEY `idx_login_attempts_email_ip` (`email`,`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET TIME_ZONE=@OLD_TIME_ZONE;
SET SQL_MODE=@OLD_SQL_MODE;
SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;
SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;