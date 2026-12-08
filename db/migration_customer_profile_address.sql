-- Additive customer default-address storage for profile completion and booking prefill.
-- Apply manually once after taking a verified backup. Existing addresses and bookings are untouched.
ALTER TABLE `users`
  ADD COLUMN `default_barangay` varchar(100) DEFAULT NULL AFTER `address`,
  ADD COLUMN `default_landmark` varchar(255) DEFAULT NULL AFTER `default_barangay`,
  ADD COLUMN `default_lat` decimal(10,8) DEFAULT NULL AFTER `default_landmark`,
  ADD COLUMN `default_lng` decimal(11,8) DEFAULT NULL AFTER `default_lat`;
