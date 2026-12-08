-- DEMO-ONLY data for local development. Never import into production.
-- The demo accounts use the disposable password "FixItDemo2026!".
-- Use install.sql alone for an empty deployment and create an administrator
-- with create_first_admin.php.

START TRANSACTION;

INSERT INTO users (name, email, password, role, phone, address, is_active, is_verified, email_verified_at)
VALUES
    ('Maria Santos', 'maria@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'customer', '09171234567', '123 Rizal St, Bacolod City', 1, 1, NOW()),
    ('Jose Dela Cruz', 'jose@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'customer', '09182345678', '456 Lacson St, Bacolod City', 1, 1, NOW()),
    ('Carlos Reyes', 'carlos@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'worker', '09191234567', 'Bacolod City', 1, 1, NOW()),
    ('Ana Garcia', 'ana@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'worker', '09201234567', 'Bacolod City', 1, 1, NOW()),
    ('Sofia Mendoza', 'sofia@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'worker', '09212345678', 'Bacolod City', 1, 1, NOW()),
    ('Miguel Torres', 'miguel@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'worker', '09223456789', 'Bacolod City', 1, 1, NOW()),
    ('Elena Cruz', 'elena@example.com', '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC', 'worker', '09234567890', 'Bacolod City', 1, 1, NOW());

SET @demo_customer_id = (SELECT id FROM users WHERE email = 'maria@example.com');
SET @demo_customer_two_id = (SELECT id FROM users WHERE email = 'jose@example.com');
SET @demo_worker_id = (SELECT id FROM users WHERE email = 'carlos@example.com');
SET @demo_worker_two_id = (SELECT id FROM users WHERE email = 'ana@example.com');
SET @demo_worker_three_id = (SELECT id FROM users WHERE email = 'sofia@example.com');
SET @demo_worker_four_id = (SELECT id FROM users WHERE email = 'miguel@example.com');
SET @demo_worker_five_id = (SELECT id FROM users WHERE email = 'elena@example.com');
SET @demo_plumbing_id = (SELECT id FROM categories WHERE name = 'Plumbing' LIMIT 1);
SET @demo_electrical_id = (SELECT id FROM categories WHERE name = 'Electrical' LIMIT 1);
SET @demo_cleaning_id = (SELECT id FROM categories WHERE name = 'House Cleaning' LIMIT 1);
SET @demo_carpentry_id = (SELECT id FROM categories WHERE name = 'Carpentry' LIMIT 1);
SET @demo_painting_id = (SELECT id FROM categories WHERE name = 'Painting' LIMIT 1);

INSERT INTO worker_profiles (user_id, bio, hourly_rate, experience_years, service_radius_km, accepts_advance_booking, service_lat, service_lng, is_available, lat, lng)
VALUES
    (@demo_worker_id, 'Demo plumber profile for local development.', 350.00, 8, 15, 1, 10.68400000, 122.97400000, 1, NULL, NULL),
    (@demo_worker_two_id, 'Demo electrician profile for local development.', 400.00, 6, 20, 1, 10.66210000, 122.94750000, 0, NULL, NULL),
    (@demo_worker_three_id, 'Demo home-cleaning profile for local development.', 300.00, 5, 12, 1, 10.67520000, 122.96100000, 1, NULL, NULL),
    (@demo_worker_four_id, 'Demo carpentry profile for local development.', 450.00, 10, 18, 1, 10.68900000, 122.95500000, 0, NULL, NULL),
    (@demo_worker_five_id, 'Demo painting profile for local development.', 375.00, 7, 15, 1, 10.67000000, 122.97000000, 1, NULL, NULL);

SET @demo_worker_profile_id = (SELECT id FROM worker_profiles WHERE user_id = @demo_worker_id);
SET @demo_worker_two_profile_id = (SELECT id FROM worker_profiles WHERE user_id = @demo_worker_two_id);
SET @demo_worker_three_profile_id = (SELECT id FROM worker_profiles WHERE user_id = @demo_worker_three_id);
SET @demo_worker_four_profile_id = (SELECT id FROM worker_profiles WHERE user_id = @demo_worker_four_id);
SET @demo_worker_five_profile_id = (SELECT id FROM worker_profiles WHERE user_id = @demo_worker_five_id);

INSERT INTO worker_services (worker_id, category_id)
VALUES
    (@demo_worker_profile_id, @demo_plumbing_id),
    (@demo_worker_two_profile_id, @demo_electrical_id),
    (@demo_worker_three_profile_id, @demo_cleaning_id),
    (@demo_worker_four_profile_id, @demo_carpentry_id),
    (@demo_worker_five_profile_id, @demo_painting_id);

INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time)
SELECT id, weekday, 1, '08:00:00', '18:00:00'
FROM worker_profiles
CROSS JOIN (
    SELECT 0 AS weekday UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL
    SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6
) AS weekdays
WHERE user_id IN (
    @demo_worker_id, @demo_worker_two_id, @demo_worker_three_id,
    @demo_worker_four_id, @demo_worker_five_id
);

INSERT INTO bookings (
    customer_id, worker_id, category_id, scheduled_at, address, lat, lng,
    status, started_at, completed_at, total_price, duration_hours, notes
)
VALUES (
    @demo_customer_id, @demo_worker_id, @demo_plumbing_id,
    DATE_SUB(NOW(), INTERVAL 7 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
    'completed', DATE_SUB(NOW(), INTERVAL 7 DAY), DATE_SUB(NOW(), INTERVAL 7 DAY),
    700.00, 2.00, 'Demo completed plumbing repair.'
);
SET @demo_completed_booking_id = LAST_INSERT_ID();

INSERT INTO reviews (booking_id, customer_id, worker_id, rating, comment)
VALUES (@demo_completed_booking_id, @demo_customer_id, @demo_worker_id, 5, 'Demo review for local development.');

INSERT INTO bookings (
    customer_id, worker_id, category_id, scheduled_at, address, lat, lng,
    status, started_at, completed_at, total_price, duration_hours, notes
)
VALUES
    (@demo_customer_two_id, @demo_worker_id, @demo_plumbing_id,
     DATE_SUB(NOW(), INTERVAL 14 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 14 DAY), DATE_SUB(NOW(), INTERVAL 14 DAY),
     700.00, 2.00, 'Demo DSS score: carlos-2'),
    (@demo_customer_id, @demo_worker_id, @demo_plumbing_id,
     DATE_SUB(NOW(), INTERVAL 21 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 21 DAY), DATE_SUB(NOW(), INTERVAL 21 DAY),
     350.00, 1.00, 'Demo DSS score: carlos-3'),
    (@demo_customer_id, @demo_worker_two_id, @demo_electrical_id,
     DATE_SUB(NOW(), INTERVAL 10 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_SUB(NOW(), INTERVAL 10 DAY),
     800.00, 2.00, 'Demo DSS score: ana-1'),
    (@demo_customer_two_id, @demo_worker_two_id, @demo_electrical_id,
     DATE_SUB(NOW(), INTERVAL 18 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 18 DAY), DATE_SUB(NOW(), INTERVAL 18 DAY),
     400.00, 1.00, 'Demo DSS score: ana-2'),
    (@demo_customer_id, @demo_worker_two_id, @demo_electrical_id,
     DATE_SUB(NOW(), INTERVAL 26 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 26 DAY), DATE_SUB(NOW(), INTERVAL 26 DAY),
     800.00, 2.00, 'Demo DSS score: ana-3'),
    (@demo_customer_two_id, @demo_worker_three_id, @demo_cleaning_id,
     DATE_SUB(NOW(), INTERVAL 11 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 11 DAY), DATE_SUB(NOW(), INTERVAL 11 DAY),
     600.00, 2.00, 'Demo DSS score: sofia-1'),
    (@demo_customer_id, @demo_worker_three_id, @demo_cleaning_id,
     DATE_SUB(NOW(), INTERVAL 19 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 19 DAY), DATE_SUB(NOW(), INTERVAL 19 DAY),
     300.00, 1.00, 'Demo DSS score: sofia-2'),
    (@demo_customer_two_id, @demo_worker_three_id, @demo_cleaning_id,
     DATE_SUB(NOW(), INTERVAL 27 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 27 DAY), DATE_SUB(NOW(), INTERVAL 27 DAY),
     600.00, 2.00, 'Demo DSS score: sofia-3'),
    (@demo_customer_id, @demo_worker_four_id, @demo_carpentry_id,
     DATE_SUB(NOW(), INTERVAL 12 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 12 DAY), DATE_SUB(NOW(), INTERVAL 12 DAY),
     900.00, 2.00, 'Demo DSS score: miguel-1'),
    (@demo_customer_two_id, @demo_worker_four_id, @demo_carpentry_id,
     DATE_SUB(NOW(), INTERVAL 20 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 20 DAY), DATE_SUB(NOW(), INTERVAL 20 DAY),
     450.00, 1.00, 'Demo DSS score: miguel-2'),
    (@demo_customer_id, @demo_worker_four_id, @demo_carpentry_id,
     DATE_SUB(NOW(), INTERVAL 28 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 28 DAY), DATE_SUB(NOW(), INTERVAL 28 DAY),
     900.00, 2.00, 'Demo DSS score: miguel-3'),
    (@demo_customer_two_id, @demo_worker_five_id, @demo_painting_id,
     DATE_SUB(NOW(), INTERVAL 13 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 13 DAY), DATE_SUB(NOW(), INTERVAL 13 DAY),
     750.00, 2.00, 'Demo DSS score: elena-1'),
    (@demo_customer_id, @demo_worker_five_id, @demo_painting_id,
     DATE_SUB(NOW(), INTERVAL 22 DAY), '123 Rizal St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 22 DAY), DATE_SUB(NOW(), INTERVAL 22 DAY),
     375.00, 1.00, 'Demo DSS score: elena-2'),
    (@demo_customer_two_id, @demo_worker_five_id, @demo_painting_id,
     DATE_SUB(NOW(), INTERVAL 29 DAY), '456 Lacson St, Bacolod City', 10.67650000, 122.95090000,
     'completed', DATE_SUB(NOW(), INTERVAL 29 DAY), DATE_SUB(NOW(), INTERVAL 29 DAY),
     750.00, 2.00, 'Demo DSS score: elena-3');

INSERT INTO reviews (booking_id, customer_id, worker_id, rating, comment)
SELECT b.id, b.customer_id, b.worker_id,
       CASE b.notes
           WHEN 'Demo DSS score: carlos-2' THEN 4
           WHEN 'Demo DSS score: carlos-3' THEN 5
           WHEN 'Demo DSS score: ana-1' THEN 4
           WHEN 'Demo DSS score: ana-2' THEN 5
           WHEN 'Demo DSS score: ana-3' THEN 4
           WHEN 'Demo DSS score: sofia-1' THEN 5
           WHEN 'Demo DSS score: sofia-2' THEN 4
           WHEN 'Demo DSS score: sofia-3' THEN 5
           WHEN 'Demo DSS score: miguel-1' THEN 4
           WHEN 'Demo DSS score: miguel-2' THEN 4
           WHEN 'Demo DSS score: miguel-3' THEN 5
           WHEN 'Demo DSS score: elena-1' THEN 5
           WHEN 'Demo DSS score: elena-2' THEN 4
           WHEN 'Demo DSS score: elena-3' THEN 4
       END,
       'Demo-only review used to populate DSS sample ratings.'
FROM bookings b
WHERE b.notes IN (
    'Demo DSS score: carlos-2', 'Demo DSS score: carlos-3',
    'Demo DSS score: ana-1', 'Demo DSS score: ana-2', 'Demo DSS score: ana-3',
    'Demo DSS score: sofia-1', 'Demo DSS score: sofia-2', 'Demo DSS score: sofia-3',
    'Demo DSS score: miguel-1', 'Demo DSS score: miguel-2', 'Demo DSS score: miguel-3',
    'Demo DSS score: elena-1', 'Demo DSS score: elena-2', 'Demo DSS score: elena-3'
);

UPDATE worker_profiles wp
JOIN users u ON u.id = wp.user_id
SET wp.avg_rating = COALESCE((
        SELECT ROUND(AVG(r.rating), 2) FROM reviews r
        WHERE r.worker_id = u.id AND r.is_hidden = 0
    ), 0.00),
    wp.total_jobs = (
        SELECT COUNT(*) FROM bookings b
        WHERE b.worker_id = u.id AND b.status = 'completed'
    ),
    wp.total_earnings = (
        SELECT COALESCE(SUM(b.total_price), 0) FROM bookings b
        WHERE b.worker_id = u.id AND b.status = 'completed'
    )
WHERE u.email IN (
    'carlos@example.com', 'ana@example.com', 'sofia@example.com',
    'miguel@example.com', 'elena@example.com'
);

INSERT INTO bookings (
    customer_id, worker_id, category_id, scheduled_at, pending_expires_at,
    address, lat, lng, status, total_price, duration_hours, notes
)
VALUES (
    @demo_customer_two_id, @demo_worker_two_id, @demo_electrical_id,
    DATE_ADD(NOW(), INTERVAL 7 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY),
    '456 Lacson St, Bacolod City', 10.67650000, 122.95090000, 'pending',
    800.00, 1.00, 'Demo pending electrical inspection.'
);

COMMIT;
