-- Minimal additive migration: track per-message read state independently of notification bell dismissal.
-- Safe against reapplication and partial installation.

SET @col_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'messages'
    AND COLUMN_NAME = 'read_at'
);

SET @add_col_sql := IF(
  @col_exists = 0,
  'ALTER TABLE `messages` ADD COLUMN `read_at` TIMESTAMP NULL DEFAULT NULL AFTER `created_at`',
  'SELECT 1'
);
PREPARE stmt_add_col FROM @add_col_sql;
EXECUTE stmt_add_col;
DEALLOCATE PREPARE stmt_add_col;

-- Backfill historical messages only when read_at was just introduced so pre-migration
-- conversations start with a clean initial read baseline rather than false unread badges.
SET @backfill_sql := IF(
  @col_exists = 0,
  'UPDATE `messages` SET `read_at` = `created_at` WHERE `read_at` IS NULL',
  'SELECT 1'
);
PREPARE stmt_backfill FROM @backfill_sql;
EXECUTE stmt_backfill;
DEALLOCATE PREPARE stmt_backfill;

SET @idx_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'messages'
    AND INDEX_NAME = 'idx_messages_unread'
);

SET @add_idx_sql := IF(
  @idx_exists = 0,
  'ALTER TABLE `messages` ADD KEY `idx_messages_unread` (`receiver_id`, `read_at`, `booking_id`)',
  'SELECT 1'
);
PREPARE stmt_add_idx FROM @add_idx_sql;
EXECUTE stmt_add_idx;
DEALLOCATE PREPARE stmt_add_idx;
