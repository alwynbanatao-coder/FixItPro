-- Task 3.4: additive provenance only. Existing coordinates/fixes remain unconfirmed.
-- Apply manually after a verified backup; never infer confirmation for old destinations.
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS destination_confirmed tinyint(1) NOT NULL DEFAULT 0 AFTER lng;
ALTER TABLE worker_locations ADD COLUMN IF NOT EXISTS booking_id int(11) DEFAULT NULL AFTER worker_id;
