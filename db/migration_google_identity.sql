-- ============================================================
-- Google account identity
-- Non-destructive: existing users remain unlinked (NULL); do not backfill by email.
-- Apply once to an existing database using the project's normal db migration process.
-- ============================================================

SET @google_subject_column_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'google_subject'
);
SET @google_subject_column_sql = IF(
    @google_subject_column_exists = 0,
    'ALTER TABLE `users` ADD COLUMN `google_subject` VARCHAR(255) NULL DEFAULT NULL',
    'SELECT 1'
);
PREPARE google_subject_column_stmt FROM @google_subject_column_sql;
EXECUTE google_subject_column_stmt;
DEALLOCATE PREPARE google_subject_column_stmt;

SET @google_subject_index_exists = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND INDEX_NAME = 'uq_users_google_subject'
);
SET @google_subject_index_sql = IF(
    @google_subject_index_exists = 0,
    'ALTER TABLE `users` ADD UNIQUE INDEX `uq_users_google_subject` (`google_subject`)',
    'SELECT 1'
);
PREPARE google_subject_index_stmt FROM @google_subject_index_sql;
EXECUTE google_subject_index_stmt;
DEALLOCATE PREPARE google_subject_index_stmt;
