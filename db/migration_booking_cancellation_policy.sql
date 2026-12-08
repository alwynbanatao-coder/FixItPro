-- Apply to the selected schema after booking receipts and notification deduplication.
-- Enrollment stays disabled until a reviewed policy is published.
CREATE TABLE IF NOT EXISTS booking_cancellation_policies (
  version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  summary TEXT NOT NULL,
  policy_text TEXT NOT NULL,
  text_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  published_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER IF NOT EXISTS booking_policy_no_update
  BEFORE UPDATE ON booking_cancellation_policies FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Policy versions are immutable; publish a new version.';

CREATE TRIGGER IF NOT EXISTS booking_policy_no_delete
  BEFORE DELETE ON booking_cancellation_policies FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Policy versions are retained for booking history.';

ALTER TABLE bookings
  MODIFY COLUMN status ENUM('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue','ended_early','unavailable_conflict','quotation_pending','expired') NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS cancellation_policy_version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN IF NOT EXISTS proposed_policy_agreed_at DATETIME(3) NULL,
  ADD CONSTRAINT fk_booking_cancellation_policy FOREIGN KEY IF NOT EXISTS (cancellation_policy_version)
    REFERENCES booking_cancellation_policies(version);

CREATE TABLE IF NOT EXISTS booking_policy_acknowledgments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  actor_role ENUM('customer','worker') NOT NULL,
  booking_id INT NOT NULL,
  policy_version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  text_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  accepted_at DATETIME(3) NOT NULL,
  customer_booking_id INT AS (CASE WHEN actor_role='customer' THEN booking_id ELSE NULL END) PERSISTENT,
  worker_user_id INT AS (CASE WHEN actor_role='worker' THEN user_id ELSE NULL END) PERSISTENT,
  UNIQUE KEY uq_customer_booking_agreement (customer_booking_id),
  UNIQUE KEY uq_worker_policy_agreement (worker_user_id,policy_version),
  CONSTRAINT fk_ack_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
  CONSTRAINT fk_ack_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_ack_policy FOREIGN KEY (policy_version) REFERENCES booking_cancellation_policies(version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_cancellation_cases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  initiator_id INT NOT NULL,
  initiator_role ENUM('customer','worker','admin') NOT NULL,
  case_type ENUM('cancellation','early_termination') NOT NULL,
  state ENUM('pending_counterparty','pending_admin','resolved','withdrawn') NOT NULL,
  original_status VARCHAR(32) NOT NULL,
  scheduled_snapshot DATETIME NOT NULL,
  travel_snapshot DATETIME(3) NULL,
  travel_session_snapshot_ms BIGINT UNSIGNED NULL,
  arrival_snapshot DATETIME NULL,
  work_start_snapshot DATETIME NULL,
  reason VARCHAR(1000) NOT NULL,
  is_late TINYINT(1) NOT NULL,
  opened_at DATETIME(3) NOT NULL,
  reply_due_at DATETIME(3) NULL,
  escalation_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  escalation_retry_at DATETIME(3) NULL,
  closed_at DATETIME(3) NULL,
  work_stopped_at DATETIME(3) NULL,
  elapsed_seconds BIGINT UNSIGNED NULL,
  reviewed_stop_at DATETIME(3) NULL,
  reviewed_elapsed_seconds BIGINT UNSIGNED NULL,
  resolution VARCHAR(32) NULL,
  complaint_id INT NULL,
  active_booking_id INT AS (CASE WHEN state IN ('pending_counterparty','pending_admin') THEN booking_id ELSE NULL END) PERSISTENT,
  UNIQUE KEY uq_booking_open_cancellation (active_booking_id),
  KEY idx_cancellation_booking (booking_id,id),
  KEY idx_cancellation_due (state,reply_due_at,id),
  KEY idx_cancellation_age (state,opened_at,id),
  CONSTRAINT fk_cancellation_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
  CONSTRAINT fk_cancellation_initiator FOREIGN KEY (initiator_id) REFERENCES users(id),
  CONSTRAINT fk_cancellation_complaint FOREIGN KEY (complaint_id) REFERENCES complaints(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_cancellation_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  case_id BIGINT UNSIGNED NOT NULL,
  booking_id INT NOT NULL,
  actor_id INT NULL,
  actor_role ENUM('customer','worker','admin','system') NOT NULL,
  action VARCHAR(32) NOT NULL,
  request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  result VARCHAR(32) NOT NULL,
  note VARCHAR(2000) NOT NULL DEFAULT '',
  cash_reported DECIMAL(10,2) NULL,
  materials_reported DECIMAL(10,2) NULL,
  occurred_at DATETIME(3) NOT NULL,
  UNIQUE KEY uq_cancellation_request (booking_id,request_key),
  KEY idx_cancellation_event_case (case_id,id),
  CONSTRAINT fk_cancellation_event_case FOREIGN KEY (case_id) REFERENCES booking_cancellation_cases(id),
  CONSTRAINT fk_cancellation_event_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
  CONSTRAINT fk_cancellation_event_actor FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_notification_outbox (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  recipient_id INT NOT NULL,
  title VARCHAR(255) NOT NULL,
  message TEXT NOT NULL,
  type VARCHAR(32) NOT NULL,
  dedupe_key VARCHAR(190) NOT NULL,
  next_attempt_at DATETIME(3) NOT NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  delivered_at DATETIME(3) NULL,
  last_error VARCHAR(40) NULL,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uq_booking_outbox_event (dedupe_key),
  KEY idx_booking_outbox_due (delivered_at,next_attempt_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
