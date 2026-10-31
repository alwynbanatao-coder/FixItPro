-- ============================================================
-- SkilledWorkers2 — Database Schema
-- ============================================================
CREATE DATABASE IF NOT EXISTS skilledworkers CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE skilledworkers;

-- ------------------------------------------------------------
-- USERS
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(150) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('customer','worker','admin') NOT NULL DEFAULT 'customer',
    avatar VARCHAR(255) DEFAULT NULL,
    phone VARCHAR(20) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    is_active TINYINT(1) DEFAULT 1,
    is_verified TINYINT(1) DEFAULT 0,
    email_verified_at TIMESTAMP NULL DEFAULT NULL,
    google_subject VARCHAR(255) DEFAULT NULL,
    UNIQUE KEY uq_users_google_subject (google_subject),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS login_attempts (
    id INT PRIMARY KEY AUTO_INCREMENT,
    email VARCHAR(150) NOT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    success TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_time (email, attempted_at)
);

CREATE TABLE IF NOT EXISTS password_resets (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    expires_at TIMESTAMP NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_token_hash (token_hash)
);

CREATE TABLE IF NOT EXISTS email_verifications (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    expires_at TIMESTAMP NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_token_hash (token_hash)
);

-- ------------------------------------------------------------
-- WORKER PROFILES
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS worker_profiles (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL UNIQUE,
    bio TEXT DEFAULT NULL,
    id_document VARCHAR(255) DEFAULT NULL,
    hourly_rate DECIMAL(10,2) DEFAULT 0.00,
    service_radius_km INT DEFAULT 10,
    accepts_advance_booking TINYINT(1) NOT NULL DEFAULT 1,
    service_lat DECIMAL(10,8) DEFAULT NULL,
    service_lng DECIMAL(11,8) DEFAULT NULL,
    experience_years TINYINT UNSIGNED NOT NULL DEFAULT 0,
    certifications TEXT DEFAULT NULL,
    is_available TINYINT(1) DEFAULT 0,
    lat DECIMAL(10,8) DEFAULT NULL,
    lng DECIMAL(11,8) DEFAULT NULL,
    avg_rating DECIMAL(3,2) DEFAULT 0.00,
    total_jobs INT DEFAULT 0,
    total_earnings DECIMAL(12,2) DEFAULT 0.00,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS worker_schedule (
    worker_id INT NOT NULL,
    weekday TINYINT UNSIGNED NOT NULL COMMENT '0=Sunday through 6=Saturday',
    is_working TINYINT(1) NOT NULL DEFAULT 1,
    start_time TIME NOT NULL DEFAULT '08:00:00',
    end_time TIME NOT NULL DEFAULT '18:00:00',
    PRIMARY KEY (worker_id, weekday),
    FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS worker_unavailable_dates (
    worker_id INT NOT NULL,
    unavailable_date DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, unavailable_date),
    FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE
);

-- ------------------------------------------------------------
-- SERVICE CATEGORIES
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    icon VARCHAR(10) DEFAULT '🔧',
    description TEXT DEFAULT NULL,
    suggested_min_rate DECIMAL(10,2) DEFAULT 0.00,
    suggested_max_rate DECIMAL(10,2) DEFAULT 0.00,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Verification documents (gov't ID etc.) submitted by workers for admin review
CREATE TABLE IF NOT EXISTS worker_verifications (
    id INT PRIMARY KEY AUTO_INCREMENT,
    worker_id INT NOT NULL,
    document_type VARCHAR(50) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    status ENUM('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
    admin_notes TEXT DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

-- Certifications (TESDA NC II, trade licenses, etc.)
CREATE TABLE IF NOT EXISTS worker_certifications (
    id INT PRIMARY KEY AUTO_INCREMENT,
    worker_id INT NOT NULL,
    category_id INT DEFAULT NULL,
    cert_name VARCHAR(150) NOT NULL,
    issuing_body VARCHAR(150) DEFAULT NULL,
    file_path VARCHAR(255) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    admin_notes TEXT DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

-- Portfolio images (past work samples) - require admin approval before showing publicly
CREATE TABLE IF NOT EXISTS portfolio_images (
    id INT PRIMARY KEY AUTO_INCREMENT,
    worker_id INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    caption VARCHAR(200) DEFAULT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    admin_notes TEXT DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

-- ------------------------------------------------------------
-- WORKER ↔ CATEGORY (many-to-many)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS worker_services (
    worker_id INT NOT NULL,
    category_id INT NOT NULL,
    PRIMARY KEY (worker_id, category_id),
    FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
);

-- ------------------------------------------------------------
-- BOOKINGS
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bookings (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL,
    worker_id INT NOT NULL,
    category_id INT NOT NULL,
    title VARCHAR(200) DEFAULT NULL COMMENT 'Legacy nullable field retained for existing bookings',
    scheduled_at DATETIME NOT NULL,
    proposed_time DATETIME DEFAULT NULL,
    proposal_expires_at DATETIME DEFAULT NULL,
    pending_expires_at DATETIME DEFAULT NULL,
    travel_started_at DATETIME(3) DEFAULT NULL,
    travel_started_at_ms BIGINT UNSIGNED DEFAULT NULL,
    arrival_method ENUM('gps','manual') DEFAULT NULL,
    arrival_verified_at DATETIME DEFAULT NULL,
    arrival_lat DECIMAL(10,8) DEFAULT NULL,
    arrival_lng DECIMAL(11,8) DEFAULT NULL,
    arrival_accuracy_m DECIMAL(8,2) DEFAULT NULL,
    arrival_distance_m DECIMAL(10,2) DEFAULT NULL,
    address TEXT NOT NULL,
    lat DECIMAL(10,8) DEFAULT NULL,
    lng DECIMAL(11,8) DEFAULT NULL,
    status ENUM('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue') NOT NULL DEFAULT 'pending',
    is_advance_booking TINYINT(1) NOT NULL DEFAULT 0,
    started_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    proof_image VARCHAR(255) DEFAULT NULL,
    job_photo VARCHAR(255) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    total_price DECIMAL(10,2) DEFAULT NULL,
    duration_hours DECIMAL(4,2) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES users(id),
    FOREIGN KEY (worker_id) REFERENCES users(id),
    FOREIGN KEY (category_id) REFERENCES categories(id)
);

-- ------------------------------------------------------------
-- REVIEWS
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS reviews (
    id INT PRIMARY KEY AUTO_INCREMENT,
    booking_id INT NOT NULL UNIQUE,
    customer_id INT NOT NULL,
    worker_id INT NOT NULL,
    rating TINYINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
    punctuality_rating TINYINT DEFAULT NULL CHECK (punctuality_rating BETWEEN 1 AND 5),
    quality_rating TINYINT DEFAULT NULL CHECK (quality_rating BETWEEN 1 AND 5),
    communication_rating TINYINT DEFAULT NULL CHECK (communication_rating BETWEEN 1 AND 5),
    comment TEXT DEFAULT NULL,
    worker_reply TEXT DEFAULT NULL,
    worker_replied_at TIMESTAMP NULL DEFAULT NULL,
    is_hidden TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (booking_id) REFERENCES bookings(id),
    FOREIGN KEY (customer_id) REFERENCES users(id),
    FOREIGN KEY (worker_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS review_reports (
    id INT PRIMARY KEY AUTO_INCREMENT,
    review_id INT NOT NULL,
    reported_by INT NOT NULL,
    reason VARCHAR(255) NOT NULL,
    status ENUM('pending','dismissed','removed') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (review_id) REFERENCES reviews(id) ON DELETE CASCADE,
    FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE CASCADE
);

-- ------------------------------------------------------------
-- WORKER REAL-TIME LOCATIONS
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS worker_locations (
    worker_id INT PRIMARY KEY,
    lat DECIMAL(10,8) NOT NULL,
    lng DECIMAL(11,8) NOT NULL,
    accuracy_m DECIMAL(8,2) DEFAULT NULL,
    fix_timestamp_ms BIGINT UNSIGNED DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (worker_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS booking_arrival_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    worker_id INT NOT NULL,
    reason TEXT NOT NULL,
    gps_failure_details TEXT NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    resolved_by INT DEFAULT NULL,
    resolved_actor_role ENUM('customer','admin','worker') DEFAULT NULL,
    resolution_reason TEXT DEFAULT NULL,
    independent_evidence TEXT DEFAULT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME DEFAULT NULL,
    KEY idx_arrival_request_booking (booking_id, status, requested_at),
    CONSTRAINT fk_arrival_request_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_arrival_request_worker FOREIGN KEY (worker_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_arrival_request_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- NOTIFICATIONS
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT DEFAULT NULL,
    type VARCHAR(50) DEFAULT 'info',
    is_read TINYINT(1) DEFAULT 0,
    dedupe_key VARCHAR(190) DEFAULT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS booking_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    from_status VARCHAR(40) DEFAULT NULL,
    to_status VARCHAR(40) NOT NULL,
    changed_by INT DEFAULT NULL,
    actor_role VARCHAR(20) NOT NULL,
    reason TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_booking_history (booking_id, created_at),
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- COMPLAINTS
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS complaints (
    id INT PRIMARY KEY AUTO_INCREMENT,
    booking_id INT NOT NULL,
    complainant_id INT NOT NULL,
    against_id INT NOT NULL,
    subject VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    status ENUM('open','under_review','resolved','dismissed') DEFAULT 'open',
    admin_notes TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (booking_id) REFERENCES bookings(id),
    FOREIGN KEY (complainant_id) REFERENCES users(id),
    FOREIGN KEY (against_id) REFERENCES users(id)
);

-- ------------------------------------------------------------
-- ADMIN AUDIT LOG
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NOT NULL,
    action VARCHAR(80) NOT NULL,
    target_type VARCHAR(40) NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    reason TEXT DEFAULT NULL,
    before_state JSON DEFAULT NULL,
    after_state JSON DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_admin_audit_target (target_type, target_id, created_at),
    INDEX idx_admin_audit_admin (admin_id, created_at),
    CONSTRAINT fk_admin_audit_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- SEED DATA
-- ============================================================

-- Admin user (password: admin123)
INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES
('System Admin', 'admin@skilledworkers.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', 1, 1, NOW());

-- Sample customers (password: password)
INSERT INTO users (name, email, password, role, phone, address, is_active, is_verified, email_verified_at) VALUES
('Maria Santos', 'maria@example.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'customer', '09171234567', '123 Rizal St, Brgy. Mansilingan, Bacolod City', 1, 1, NOW()),
('Juan Cruz', 'juan@example.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'customer', '09181234567', '456 Lacson St, Brgy. Mandalagan, Bacolod City', 1, 1, NOW());

-- Sample workers (password: password)
INSERT INTO users (name, email, password, role, phone, address, is_active, is_verified, email_verified_at) VALUES
('Carlos Reyes', 'carlos@example.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'worker', '09191234567', 'Brgy. Singcang-Airport, Bacolod City', 1, 1, NOW()),
('Ana Garcia', 'ana@example.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'worker', '09201234567', 'Brgy. Villamonte, Bacolod City', 1, 1, NOW()),
('Ben Torres', 'ben@example.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'worker', '09211234567', 'Brgy. Mandalagan, Bacolod City', 1, 1, NOW());

-- Service categories
INSERT INTO categories (name, icon, description) VALUES
('Plumbing', 'wrench', 'Pipe repairs, installations, and leak fixes'),
('Electrical', 'zap', 'Wiring, outlets, fixtures, and panel work'),
('House Cleaning', 'broom', 'Deep cleaning, regular maintenance, and sanitizing'),
('Carpentry', 'saw', 'Furniture assembly, repairs, and custom woodwork'),
('Painting', 'palette', 'Interior and exterior painting services'),
('HVAC', 'snowflake', 'Air conditioning installation, repair, and maintenance'),
('Gardening', 'plant', 'Lawn care, landscaping, and garden maintenance'),
('Moving', 'package', 'Home and office moving and hauling services');

-- Worker profiles
INSERT INTO worker_profiles (user_id, bio, hourly_rate, service_radius_km, is_available, lat, lng, avg_rating, total_jobs) VALUES
(4, 'Licensed plumber with 8 years of experience. Available 7 days a week.', 350.00, 15, 1, 10.6840, 122.9740, 4.80, 142),
(5, 'Professional electrician. Fast, safe, and affordable home services.',   400.00, 20, 1, 10.6621, 122.9475, 4.60, 98),
(6, 'Versatile handyman specializing in carpentry and moving services.',      300.00, 15, 1, 10.7011, 122.9638, 4.40, 75);

-- Worker services
INSERT INTO worker_services (worker_id, category_id) VALUES
(1, 1), -- Carlos: Plumbing
(1, 3), -- Carlos: Cleaning
(2, 2), -- Ana: Electrical
(2, 6), -- Ana: HVAC
(3, 4), -- Ben: Carpentry
(3, 8); -- Ben: Moving

-- Sample bookings
INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, total_price, duration_hours) VALUES
(2, 4, 1, '2026-04-20 09:00:00', '123 Rizal St, Brgy. Mansilingan, Bacolod City', 'completed', 700.00, 2.00),
(3, 5, 2, '2026-04-21 14:00:00', '456 Lacson St, Brgy. Mandalagan, Bacolod City', 'completed', 800.00, 2.00),
(2, 4, 3, '2026-04-22 10:00:00', '123 Rizal St, Brgy. Mansilingan, Bacolod City', 'accepted', NULL, NULL);

-- Sample reviews
INSERT INTO reviews (booking_id, customer_id, worker_id, rating, comment) VALUES
(1, 2, 4, 5, 'Carlos was excellent! Fixed my leaky pipe quickly and cleanly.'),
(2, 3, 5, 4, 'Ana did a great job with the electrical panel. Very professional.');
