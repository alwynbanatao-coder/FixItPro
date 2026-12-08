-- MariaDB additive, repeatable upgrade. Back up and restore-test before applying.
-- Historical pricing snapshots intentionally remain NULL; no backfill is justified.
ALTER TABLE worker_profiles
    ADD COLUMN IF NOT EXISTS minimum_billable_hours DECIMAL(3,1) NOT NULL DEFAULT 1.0;
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS hourly_rate_snapshot DECIMAL(10,2) NULL,
    ADD COLUMN IF NOT EXISTS minimum_billable_hours_snapshot DECIMAL(3,1) NULL,
    ADD COLUMN IF NOT EXISTS estimated_duration_hours TINYINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS estimated_labor_cost DECIMAL(10,2) NULL,
    ADD COLUMN IF NOT EXISTS pricing_method VARCHAR(16) NULL,
    ADD COLUMN IF NOT EXISTS actual_duration_hours DECIMAL(12,6) NULL;
ALTER TABLE bookings
    ADD INDEX IF NOT EXISTS idx_booking_worker_status_schedule (worker_id,status,scheduled_at);
