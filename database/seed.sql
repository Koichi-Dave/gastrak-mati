-- GasTrak Mati — Seed Data
-- Default password for ALL seeded test accounts: Test@1234

USE `gastrak_mati`;

SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE `activity_logs`;
TRUNCATE TABLE `notifications`;
TRUNCATE TABLE `announcements`;
TRUNCATE TABLE `price_discrepancy_reports`;
TRUNCATE TABLE `fuel_prices`;
TRUNCATE TABLE `station_fuel_types`;
TRUNCATE TABLE `fuel_types`;
TRUNCATE TABLE `motorist_users`;
TRUNCATE TABLE `station_accounts`;
TRUNCATE TABLE `gasoline_stations`;
TRUNCATE TABLE `bplo_users`;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------------
-- BPLO Users (Password: Test@1234)
-- ---------------------------------------------------------------------------
INSERT INTO `bplo_users` (`id`, `full_name`, `email`, `password_hash`, `role`, `must_change_password`, `is_active`) VALUES
(1, 'Engr. Ramon Villanueva', 'bplo.admin@mati.gov.ph', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 'super_admin', 0, 1),
(2, 'Clarissa Mendoza', 'bplo.inspector@mati.gov.ph', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 'inspector', 1, 1);

-- ---------------------------------------------------------------------------
-- Fuel Types
-- ---------------------------------------------------------------------------
INSERT INTO `fuel_types` (`id`, `code`, `name`, `sort_order`, `is_active`) VALUES
(1, 'RON91', 'Unleaded (RON 91)', 1, 1),
(2, 'RON95', 'Premium (RON 95)', 2, 1),
(3, 'RON97', 'Blaze / Racing (RON 97+)', 3, 1),
(4, 'DIESEL', 'Diesel', 4, 1),
(5, 'KEROSENE', 'Kerosene', 5, 1);

-- ---------------------------------------------------------------------------
-- Gasoline Stations (Mati City sample stations)
-- ---------------------------------------------------------------------------
INSERT INTO `gasoline_stations` (
  `id`, `station_name`, `brand`, `permit_number`, `barangay`, `address`,
  `latitude`, `longitude`, `contact_number`, `operating_hours`,
  `operating_status`, `stock_status`, `onboarding_completed`, `is_active`
) VALUES
(1, 'Petron Mati Central', 'Petron', 'BPLO-MATI-2026-001', 'Central', 'Rizal St. cor. Burgos St., Brgy. Central, Mati City', 6.9551200, 126.2165800, '0917-555-0101', '05:30 AM - 10:00 PM', 'open', 'available', 1, 1),
(2, 'Shell Matiao Highway', 'Shell', 'BPLO-MATI-2026-002', 'Matiao', 'National Highway, Brgy. Matiao, Mati City', 6.9498500, 126.2084200, '0917-555-0102', '24 Hours', 'open', 'available', 1, 1),
(3, 'Caltex Dahican Junction', 'Caltex', 'BPLO-MATI-2026-003', 'Dahican', 'Dahican Coastal Rd., Brgy. Dahican, Mati City', 6.9312400, 126.2569100, '0917-555-0103', '06:00 AM - 09:30 PM', 'open', 'low', 1, 1),
(4, 'Phoenix Sainz Depot', 'Phoenix', 'BPLO-MATI-2026-004', 'Sainz', 'Quezon Ave., Brgy. Sainz, Mati City', 6.9614800, 126.2241100, '0917-555-0104', '06:00 AM - 09:00 PM', 'open', 'available', 1, 1),
(5, 'Seaoil Badas Station', 'Seaoil', 'BPLO-MATI-2026-005', 'Badas', 'Pres. Diosdado Macapagal Hwy, Brgy. Badas, Mati City', 6.9721000, 126.1852300, '0917-555-0105', '06:00 AM - 08:30 PM', 'open', 'available', 0, 1);

-- ---------------------------------------------------------------------------
-- Station Accounts (1:1 with gasoline_stations, Password: Test@1234)
-- ---------------------------------------------------------------------------
INSERT INTO `station_accounts` (`id`, `station_id`, `full_name`, `email`, `password_hash`, `is_active`) VALUES
(1, 1, 'Marco Santos (Petron Central)', 'station.petron@gastrak.mati', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 1),
(2, 2, 'Lorna Bautista (Shell Matiao)', 'station.shell@gastrak.mati', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 1),
(3, 3, 'Joel Dizon (Caltex Dahican)', 'station.caltex@gastrak.mati', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 1),
(4, 4, 'Rhea Navarro (Phoenix Sainz)', 'station.phoenix@gastrak.mati', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 1),
(5, 5, 'Arvin Dela Cruz (Seaoil Badas)', 'station.seaoil@gastrak.mati', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 1);

-- ---------------------------------------------------------------------------
-- Motorist Users (Password: Test@1234)
-- ---------------------------------------------------------------------------
INSERT INTO `motorist_users` (`id`, `full_name`, `email`, `phone`, `vehicle_type`, `password_hash`, `is_active`) VALUES
(1, 'Juan Paolo Reyes', 'motorist@example.com', '0918-555-0201', 'Motorcycle (150cc)', '$2y$12$h/YzQzb.PQe1M3NDds2d1OlLPv623vn6S.qJPX54btOi.PHm/vwme', 1);

-- ---------------------------------------------------------------------------
-- Station Fuel Types
-- ---------------------------------------------------------------------------
INSERT INTO `station_fuel_types` (`station_id`, `fuel_type_id`, `is_offered`, `stock_status`) VALUES
(1, 1, 1, 'available'), (1, 2, 1, 'available'), (1, 3, 1, 'available'), (1, 4, 1, 'available'),
(2, 1, 1, 'available'), (2, 2, 1, 'available'), (2, 3, 1, 'available'), (2, 4, 1, 'available'),
(3, 1, 1, 'available'), (3, 2, 1, 'low'),       (3, 4, 1, 'available'),
(4, 1, 1, 'available'), (4, 2, 1, 'available'), (4, 4, 1, 'available'), (4, 5, 1, 'available'),
(5, 1, 1, 'available'), (5, 2, 1, 'available'), (5, 4, 1, 'available');

-- ---------------------------------------------------------------------------
-- Fuel Prices (Historical + Current)
-- ---------------------------------------------------------------------------
INSERT INTO `fuel_prices` (`station_id`, `fuel_type_id`, `price`, `previous_price`, `price_change`, `effective_at`, `is_current`, `updated_by_account_id`, `notes`) VALUES
-- Historical entries (7+ days ago)
(1, 1, 60.45, NULL, NULL, DATE_SUB(NOW(), INTERVAL 10 DAY), 0, 1, 'Initial weekly posting'),
(1, 4, 57.10, NULL, NULL, DATE_SUB(NOW(), INTERVAL 10 DAY), 0, 1, 'Initial weekly posting'),
(2, 1, 61.10, NULL, NULL, DATE_SUB(NOW(), INTERVAL 9 DAY), 0, 2, 'Weekly price adjustment'),
(5, 1, 59.80, NULL, NULL, DATE_SUB(NOW(), INTERVAL 12 DAY), 1, 5, 'Outdated sample (>7 days)'),
(5, 4, 56.40, NULL, NULL, DATE_SUB(NOW(), INTERVAL 12 DAY), 1, 5, 'Outdated sample (>7 days)'),
-- Current entries
(1, 1, 61.25, 60.45, 0.80, DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 1, 'Tuesday DOE adjustment'),
(1, 2, 63.40, 62.60, 0.80, DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 1, 'Tuesday DOE adjustment'),
(1, 3, 66.85, 66.05, 0.80, DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 1, 'Tuesday DOE adjustment'),
(1, 4, 57.90, 57.10, 0.80, DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 1, 'Tuesday DOE adjustment'),
(2, 1, 61.75, 61.10, 0.65, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 2, 'Current pump rate'),
(2, 2, 64.10, 63.45, 0.65, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 2, 'Current pump rate'),
(2, 3, 67.50, 66.85, 0.65, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 2, 'Current pump rate'),
(2, 4, 58.30, 57.65, 0.65, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 2, 'Current pump rate'),
(3, 1, 60.95, 60.50, 0.45, DATE_SUB(NOW(), INTERVAL 3 DAY), 1, 3, 'Posted rate'),
(3, 2, 63.15, 62.70, 0.45, DATE_SUB(NOW(), INTERVAL 3 DAY), 1, 3, 'Posted rate'),
(3, 4, 57.45, 57.00, 0.45, DATE_SUB(NOW(), INTERVAL 3 DAY), 1, 3, 'Posted rate'),
(4, 1, 60.20, 59.90, 0.30, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 4, 'Current pump rate'),
(4, 2, 62.50, 62.20, 0.30, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 4, 'Current pump rate'),
(4, 4, 56.90, 56.60, 0.30, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 4, 'Current pump rate'),
(4, 5, 71.20, 70.90, 0.30, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, 4, 'Current pump rate');

-- ---------------------------------------------------------------------------
-- Sample Discrepancy Reports
-- ---------------------------------------------------------------------------
INSERT INTO `price_discrepancy_reports` (
  `reference_code`, `motorist_id`, `station_id`, `fuel_type_id`,
  `reported_price`, `posted_price`, `description`, `status`, `closure_reason`, `assigned_bplo_user_id`, `resolved_at`
) VALUES
('RPT-2026-0001', 1, 3, 2, 64.50, 63.15, 'Pump display showed PHP 64.50/L for RON 95 while online board shows PHP 63.15/L.', 'Submitted', NULL, 2, NULL),
('RPT-2026-0002', 1, 2, 4, 58.90, 58.30, 'Discrepancy observed on Lane 2 diesel meter.', 'Contacted Station', NULL, 2, NULL),
('RPT-2026-0003', 1, 1, 1, 61.80, 61.25, 'Customer noted temporary display glare near lane 1 pump price sign.', 'Dismissed', 'On-site BPLO check confirmed physical pump rate and signage matched the posted PHP 61.25/L price.', 2, NOW());

-- ---------------------------------------------------------------------------
-- Sample BPLO Announcement & Station Notifications
-- ---------------------------------------------------------------------------
INSERT INTO `announcements` (`id`, `title`, `body`, `target_audience`, `target_station_id`, `created_by_bplo_id`, `published_at`) VALUES
(1, 'Weekly Tuesday Fuel Price Posting Reminder', 'All licensed gasoline stations in the City of Mati are reminded to update posted pump prices in GasTrak Mati every Tuesday before 10:00 AM.', 'stations_only', NULL, 1, NOW());

INSERT INTO `notifications` (`recipient_type`, `recipient_id`, `notification_type`, `title`, `message`, `related_report_id`, `is_read`) VALUES
('station', 3, 'discrepancy_alert', 'Price Discrepancy Alert (RPT-2026-0001)', 'A price discrepancy was reported for Premium (RON 95): reported pump price PHP 64.50 vs posted price PHP 63.15. Please review and verify.', 1, 0),
('station', 1, 'announcement', 'Weekly Tuesday Fuel Price Posting Reminder', 'All licensed gasoline stations in the City of Mati are reminded to update posted pump prices in GasTrak Mati every Tuesday before 10:00 AM.', NULL, 0);

INSERT INTO `activity_logs` (`actor_type`, `actor_id`, `action`, `details`, `ip_address`) VALUES
('bplo', 1, 'SYSTEM_SEED', 'Initial GasTrak Mati baseline database seeded.', '127.0.0.1');
