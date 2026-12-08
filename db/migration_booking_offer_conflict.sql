-- Apply only after the cancellation-policy migration. Preserve all existing statuses.
ALTER TABLE bookings MODIFY COLUMN status
  ENUM('pending','accepted','arrived','in_progress','completed','cancelled',
       'reschedule_requested','declined','overdue','ended_early','unavailable_conflict')
  NOT NULL DEFAULT 'pending';
