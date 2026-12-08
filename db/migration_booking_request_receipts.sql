-- MariaDB upgrade for existing FixItPro installations. Apply before deploying the booking code.
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS request_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_booking_customer_request (customer_id, request_key);
