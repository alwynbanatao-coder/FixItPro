-- Service-specific hourly rates. Apply after the category eligibility migration.
ALTER TABLE worker_services ADD COLUMN IF NOT EXISTS hourly_rate DECIMAL(10,2) NULL;
UPDATE worker_services ws
JOIN worker_profiles wp ON wp.id = ws.worker_id
SET ws.hourly_rate = COALESCE(wp.hourly_rate, 0.00)
WHERE ws.hourly_rate IS NULL;
ALTER TABLE worker_services MODIFY COLUMN hourly_rate DECIMAL(10,2) NOT NULL;
