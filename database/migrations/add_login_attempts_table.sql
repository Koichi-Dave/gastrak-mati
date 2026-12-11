-- Migration: Add login_attempts table for unified login rate limiting
-- Applies to existing gastrak_mati database

CREATE TABLE IF NOT EXISTS `login_attempts` (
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
