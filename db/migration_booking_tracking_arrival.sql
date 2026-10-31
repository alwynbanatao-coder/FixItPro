-- Booking travel tracking, explicit proposal deadlines, and auditable manual arrival.
-- Apply once to the target database after taking a backup. This migration does not
-- rewrite existing booking or location records.

ALTER TABLE bookings
    MODIFY COLUMN status ENUM('pending', 'accepted', 'arrived', 'in_progress', 'completed', 'cancelled', 'reschedule_requested', 'declined', 'overdue') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS proposal_expires_at DATETIME NULL AFTER proposed_time,
    ADD COLUMN IF NOT EXISTS pending_expires_at DATETIME NULL AFTER proposal_expires_at,
    ADD COLUMN IF NOT EXISTS travel_started_at DATETIME(3) NULL AFTER proposed_time,
    ADD COLUMN IF NOT EXISTS travel_started_at_ms BIGINT UNSIGNED NULL AFTER travel_started_at,
    ADD COLUMN IF NOT EXISTS arrival_method ENUM('gps', 'manual') NULL AFTER travel_started_at,
    ADD COLUMN IF NOT EXISTS arrival_verified_at DATETIME NULL AFTER arrival_method,
    ADD COLUMN IF NOT EXISTS arrival_lat DECIMAL(10,8) NULL AFTER arrival_verified_at,
    ADD COLUMN IF NOT EXISTS arrival_lng DECIMAL(11,8) NULL AFTER arrival_lat,
    ADD COLUMN IF NOT EXISTS arrival_accuracy_m DECIMAL(8,2) NULL AFTER arrival_lng,
    ADD COLUMN IF NOT EXISTS arrival_distance_m DECIMAL(10,2) NULL AFTER arrival_accuracy_m;

ALTER TABLE worker_locations
    ADD COLUMN IF NOT EXISTS accuracy_m DECIMAL(8,2) NULL AFTER lng,
    ADD COLUMN IF NOT EXISTS fix_timestamp_ms BIGINT UNSIGNED NULL AFTER accuracy_m;

CREATE TABLE IF NOT EXISTS booking_arrival_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    worker_id INT NOT NULL,
    reason TEXT NOT NULL,
    gps_failure_details TEXT NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    resolved_by INT NULL,
    resolved_actor_role ENUM('customer', 'admin', 'worker') NULL,
    resolution_reason TEXT NULL,
    independent_evidence TEXT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    KEY idx_arrival_request_booking (booking_id, status, requested_at),
    CONSTRAINT fk_arrival_request_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_arrival_request_worker FOREIGN KEY (worker_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_arrival_request_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
