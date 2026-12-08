-- Cash-on-Completion Payment Acknowledgment Migration (Safe / Additive)
-- Apply ONLY with explicit approval to upgrade an existing FixItPro database.
-- Preserves existing bookings, complaints, and historical worker_profiles.total_earnings values.

ALTER TABLE `complaints`
  MODIFY COLUMN `complaint_type` enum('ghosting','scam','other','worker_no_show','cash_discrepancy') NOT NULL DEFAULT 'other',
  ADD COLUMN IF NOT EXISTS `dispute_scope` enum('general','cash_discrepancy') NOT NULL DEFAULT 'general' AFTER `complaint_type`,
  ADD COLUMN IF NOT EXISTS `payment_acknowledgment_id` bigint(20) unsigned DEFAULT NULL AFTER `dispute_scope`,
  ADD KEY IF NOT EXISTS `idx_complaints_payment_ack` (`payment_acknowledgment_id`);

SET @swap_complaint_uq := (
  SELECT IF(
    EXISTS(
      SELECT 1 FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'complaints'
        AND INDEX_NAME = 'uq_complaint_booking_complainant'
    ) AND NOT EXISTS(
      SELECT 1 FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'complaints'
        AND INDEX_NAME = 'uq_complaint_booking_complainant'
        AND COLUMN_NAME = 'dispute_scope'
    ),
    'ALTER TABLE `complaints` DROP INDEX `uq_complaint_booking_complainant`, ADD UNIQUE KEY `uq_complaint_booking_complainant` (`booking_id`,`complainant_id`,`dispute_scope`)',
    IF(
      NOT EXISTS(
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'complaints'
          AND INDEX_NAME = 'uq_complaint_booking_complainant'
      ),
      'ALTER TABLE `complaints` ADD UNIQUE KEY `uq_complaint_booking_complainant` (`booking_id`,`complainant_id`,`dispute_scope`)',
      'SELECT 1'
    )
  )
);
PREPARE fixitpro_payment_migration_stmt FROM @swap_complaint_uq;
EXECUTE fixitpro_payment_migration_stmt;
DEALLOCATE PREPARE fixitpro_payment_migration_stmt;

CREATE TABLE IF NOT EXISTS `booking_payment_acknowledgments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `status` enum('not_received','pending_customer','confirmed','disputed') NOT NULL DEFAULT 'pending_customer',
  `reported_amount` decimal(10,2) DEFAULT NULL,
  `confirmed_amount` decimal(10,2) DEFAULT NULL,
  `worker_note` varchar(500) DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `worker_submitted_at` datetime(3) NOT NULL,
  `customer_responded_at` datetime(3) DEFAULT NULL,
  `complaint_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_ack_booking` (`booking_id`),
  KEY `idx_payment_ack_worker_status` (`worker_id`,`status`,`customer_responded_at`),
  KEY `idx_payment_ack_customer_status` (`customer_id`,`status`),
  KEY `idx_payment_ack_complaint` (`complaint_id`),
  CONSTRAINT `fk_payment_ack_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_payment_ack_worker` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_payment_ack_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_payment_ack_complaint` FOREIGN KEY (`complaint_id`) REFERENCES `complaints` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_payment_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` bigint(20) unsigned NOT NULL,
  `booking_id` int(11) NOT NULL,
  `actor_id` int(11) NOT NULL,
  `actor_role` enum('worker','customer','admin') NOT NULL,
  `event_type` enum('recorded_cash','updated_cash','marked_not_received','customer_confirmed','customer_disputed') NOT NULL,
  `previous_status` varchar(32) DEFAULT NULL,
  `new_status` varchar(32) NOT NULL,
  `previous_amount` decimal(10,2) DEFAULT NULL,
  `new_amount` decimal(10,2) DEFAULT NULL,
  `record_version` int(10) unsigned NOT NULL,
  `note` varchar(1000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_payment_events_payment` (`payment_id`,`id`),
  KEY `idx_payment_events_booking` (`booking_id`,`id`),
  CONSTRAINT `fk_payment_events_payment` FOREIGN KEY (`payment_id`) REFERENCES `booking_payment_acknowledgments` (`id`),
  CONSTRAINT `fk_payment_events_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_payment_events_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

