# SkilledWorkers / FixItPro — System Improvement Plan (Phase 3)

**Project:** SkilledWorkers / FixItPro (Bacolod City Home-Repair Booking Platform)  
**Methodology:** Ordered by impact and safety: Security -> DSS & Discovery -> Broken Flows & Missing Features -> Redundancy & UI/UX -> Responsive Polish.  
**Constraint:** Non-destructive changes only; preserve panelist-mandated features (worker certifications, portfolio approval, verified/non-verified pricing caps, double confirmation, Leaflet maps, Bacolod City boundary polygon, advance booking, and three isolated roles).

---

## Batch 1: Security Hardening & Root Script Quarantine
*Priority: Critical | Goal: Eliminate unauthenticated remote script execution, credential exposure, and unauthorized file access.*

### Task 1.1: Secure Configuration & Credential Sanitization
- **Files Touched:** [includes/config.php](file:///c:/xampp/htdocs/Skilledworkers2/includes/config.php), `includes/config.local.example.php`, `.gitignore`
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low (safe fallback mechanism provided)
- **Implementation:**
  1. Create `includes/config.local.example.php` containing sanitized placeholder credentials.
  2. Ensure `.gitignore` explicitly prevents `includes/config.local.php` from being tracked.
  3. Ensure `includes/config.php` gracefully notifies developers if local secrets are missing without hard-crashing production.
- **Testing Procedure:**
  1. Verify app boots with valid `config.local.php`.
  2. Temporarily rename `config.local.php` and verify clear configuration setup instructions appear.

### Task 1.2: Quarantine and Authenticate Root Maintenance Scripts
- **Files Touched:** [db_billing_times.php](file:///c:/xampp/htdocs/Skilledworkers2/db_billing_times.php), [db_chat.php](file:///c:/xampp/htdocs/Skilledworkers2/db_chat.php), [db_check.php](file:///c:/xampp/htdocs/Skilledworkers2/db_check.php), [db_fix_enum.php](file:///c:/xampp/htdocs/Skilledworkers2/db_fix_enum.php), [db_otp.php](file:///c:/xampp/htdocs/Skilledworkers2/db_otp.php), [db_update.php](file:///c:/xampp/htdocs/Skilledworkers2/db_update.php), [db_worker_features.php](file:///c:/xampp/htdocs/Skilledworkers2/db_worker_features.php), [search_booking.php](file:///c:/xampp/htdocs/Skilledworkers2/search_booking.php), [update_logo_name.php](file:///c:/xampp/htdocs/Skilledworkers2/update_logo_name.php), [update_logo_name2.php](file:///c:/xampp/htdocs/Skilledworkers2/update_logo_name2.php)
- **DB Migration:** None
- **Dependencies:** `includes/auth.php`
- **Risk:** Low (these are developer-only one-time utility scripts)
- **Implementation:**
  1. Move utility scripts into `maintenance/` or wrap with `requireLogin(ROLE_ADMIN)`.
  2. Prevent public unauthenticated invocation from the browser.
- **Testing Procedure:**
  1. Request `http://localhost/Skilledworkers2/db_check.php` as guest and verify 403 Forbidden / redirect to login.
  2. Verify admin access remains intact.

### Task 1.3: Real MIME Validation & Upload Access Control
- **Files Touched:** [register.php](file:///c:/xampp/htdocs/Skilledworkers2/register.php), [worker/verification.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/verification.php), `api/serve_document.php` (new secure document viewer)
- **DB Migration:** None
- **Dependencies:** PHP `fileinfo` extension
- **Risk:** Low
- **Implementation:**
  1. Replace extension-only check with `finfo_file(FILEINFO_MIME_TYPE)` in `register.php` and `worker/verification.php`, allowing only `image/jpeg`, `image/png`, and `application/pdf`.
  2. Place an `.htaccess` (`Deny from all`) in `assets/uploads/verifications/`.
  3. Create an authenticated endpoint `api/serve_document.php` allowing only authorized admins or the document owner to view sensitive IDs.
- **Testing Procedure:**
  1. Attempt to upload a renamed `.txt` or `.php` file with a `.jpg` extension; verify upload is rejected with a validation error.
  2. Upload valid PDF and JPEG; verify documents are viewable only by authenticated admin and owning worker.

### Task 1.4: Session Invalidation on Account Suspension
- **Files Touched:** [includes/auth.php](file:///c:/xampp/htdocs/Skilledworkers2/includes/auth.php)
- **DB Migration:** None
- **Dependencies:** `users.is_active`
- **Risk:** Low
- **Implementation:**
  1. In `requireLogin()`, inspect `users.is_active` from session cache or fast DB lookup.
  2. If `is_active == 0`, immediately destroy session and redirect to `login.php?error=suspended`.
- **Testing Procedure:**
  1. Log into a customer or worker account in browser.
  2. In admin panel (`admin/users.php`), deactivate the user.
  3. Reload any page in the user's browser; verify immediate logout and suspension banner.

### Task 1.5: CSRF Protection for Chat API
- **Files Touched:** [api/chat.php](file:///c:/xampp/htdocs/Skilledworkers2/api/chat.php), [chat.php](file:///c:/xampp/htdocs/Skilledworkers2/chat.php), [assets/js/app.js](file:///c:/xampp/htdocs/Skilledworkers2/assets/js/app.js)
- **DB Migration:** None
- **Dependencies:** `verifyCsrf()` in `includes/auth.php`
- **Risk:** Low
- **Implementation:**
  1. Pass CSRF header (`X-CSRF-Token`) or JSON payload field `csrf_token` in chat POST requests.
  2. Enforce CSRF token verification in `api/chat.php` for `action=send`.
- **Testing Procedure:**
  1. Send chat message through normal chat interface; verify message sends successfully.
  2. Send forged POST request without CSRF token; verify HTTP 403 Forbidden.

---

## Batch 2: DSS Recommendation Engine & Map Discovery Accuracy
*Priority: High | Goal: Enforce geographic service radiuses, calculate fair ranking scores for new workers, and support environment-agnostic configuration.*

### Task 2.1: Enforce Worker Service Radius in DSS Engine
- **Files Touched:** [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2/api/dss.php)
- **DB Migration:** None
- **Dependencies:** `worker_profiles.service_radius_km`
- **Risk:** Low
- **Implementation:**
  1. In the DSS scoring loop in `api/dss.php`, check `$dist <= (float)$w['service_radius_km']` when `service_radius_km` is populated (> 0).
  2. Exclude workers who cannot service the customer's location.
- **Testing Procedure:**
  1. Set a worker's `service_radius_km` to 2 km.
  2. Request DSS recommendations for a customer location 5 km away; verify worker is not recommended.
  3. Request DSS recommendations for a customer location 1 km away; verify worker is included.

### Task 2.2: Implement Bayesian/Neutral Prior for New Workers
- **Files Touched:** [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2/api/dss.php)
- **DB Migration:** None
- **Dependencies:** `reviews` count
- **Risk:** Low
- **Implementation:**
  1. Modify the rating score calculation: if `$reviewCount == 0`, assign a neutral prior score equivalent to 3.5 / 5.0 (0.70) instead of 0.0.
  2. Label new workers as "New Verified Provider" so customers have transparent context.
- **Testing Procedure:**
  1. Create a newly verified worker with 0 reviews.
  2. Query DSS API with customer location close to the new worker.
  3. Verify the new worker is not penalized with a score of 0.0 and ranks competitively based on proximity and availability.

### Task 2.3: Clean Up Unreachable & Buggy Offline Fallback
- **Files Touched:** [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2/api/dss.php)
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. Clean up lines 138–145 in `api/dss.php`.
  2. Use clean fallback precedence: (1) Live fresh GPS coordinates, (2) Worker-defined saved service location (`service_lat`/`service_lng`), (3) Most recent valid coordinates in `worker_locations` within Bacolod boundary.
- **Testing Procedure:**
  1. Query DSS for an offline worker with only a saved service location; verify correct map pin.
  2. Query DSS for a worker with neither; verify worker is safely omitted without PHP notices.

### Task 2.4: Environment-Agnostic Database Port & Redirect Configuration
- **Files Touched:** [includes/config.php](file:///c:/xampp/htdocs/Skilledworkers2/includes/config.php)
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. Allow `DB_PORT` to be overridden by `DB_PORT` in `config.local.php` or `getenv('DB_PORT')`, defaulting to `3306` (standard XAMPP) or `3307` if running on alternate port.
  2. Build `GOOGLE_REDIRECT_URI` dynamically using current host and scheme: `(isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . BASE_URL . '/google_login.php'`.
- **Testing Procedure:**
  1. Run on standard localhost port; verify connection succeeds.
  2. Verify Google OAuth redirect URI matches the actual hosting URL dynamically.

---

## Batch 3: Broken Flows & Missing Core Functionality
*Priority: High | Goal: Complete half-wired workflows (earnings, disputes, rating updates, and error handling).*

### Task 3.1: Worker Earnings Ledger & Income Breakdown
- **Files Touched:** [worker/dashboard.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/dashboard.php), [worker/reports.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/reports.php), [worker/profile.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/profile.php)
- **DB Migration:** None (`worker_profiles.total_earnings` and `bookings.total_price` already exist)
- **Dependencies:** `bookings` table
- **Risk:** Low
- **Implementation:**
  1. Ensure the "Completed Job Value / Total Earnings" KPI card in `worker/dashboard.php` is always visible with proper empty state (`₱0.00`) when total jobs is 0.
  2. Add `b.total_price` to completed job queries in `worker/reports.php`.
  3. Display an itemized earnings table showing date, customer, category, hours/service, and earnings amount.
  4. Show all-time cumulative earnings in `worker/profile.php`.
- **Testing Procedure:**
  1. Complete a test booking with price ₱750.
  2. Check `worker/dashboard.php`, `worker/reports.php`, and `worker/profile.php`; verify ₱750 is reflected accurately.

### Task 3.2: Worker Dispute Filing Interface (Complete Half-Wired Feature)
- **Files Touched:** [worker/dashboard.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/dashboard.php), [worker/reports.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/reports.php), [assets/js/app.js](file:///c:/xampp/htdocs/Skilledworkers2/assets/js/app.js)
- **DB Migration:** None (`api/complaints.php` and `complaints` table already exist)
- **Dependencies:** `api/complaints.php`
- **Risk:** Low
- **Implementation:**
  1. Add a "Report / Dispute" button on completed, cancelled, or in-progress jobs in `worker/dashboard.php` and `worker/reports.php`.
  2. Enable `fileComplaint(bookingId, title)` modal for workers with reasons tailored to providers (e.g., "Customer refused payment", "Unsafe work environment", "No-show / Fake address").
- **Testing Procedure:**
  1. As a worker, click "Report / Dispute" on a completed job.
  2. Submit complaint modal; verify entry appears in `complaints` table and is visible in `admin/complaints.php` with worker marked as complainant.

### Task 3.3: Automatic Worker Rating Recalculation on Admin Review Removal
- **Files Touched:** [admin/reviews.php](file:///c:/xampp/htdocs/Skilledworkers2/admin/reviews.php)
- **DB Migration:** None
- **Dependencies:** `worker_profiles.avg_rating`, `worker_profiles.total_jobs`
- **Risk:** Low
- **Implementation:**
  1. When admin clicks "Remove Review" (`action === 'remove_review'`), execute a rating recalculation query for the affected worker:
     `UPDATE worker_profiles SET avg_rating = COALESCE((SELECT AVG(rating) FROM reviews WHERE worker_id = ? AND is_hidden = 0), 0) WHERE user_id = ?`.
  2. Record audit log entry in `admin_audit_log`.
- **Testing Procedure:**
  1. Post a 1-star review for a worker; verify worker's rating drops.
  2. As admin, hide/remove the review in `admin/reviews.php`.
  3. Verify worker's rating immediately recalibrates to exclude the hidden review.

### Task 3.4: Fix Role-Aware Error Redirects in Booking API
- **Files Touched:** [api/booking.php](file:///c:/xampp/htdocs/Skilledworkers2/api/booking.php)
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. Update line 40 and error handling in `api/booking.php` to redirect based on `$_SESSION['user_role']`:
     `ROLE_WORKER => /worker/dashboard.php`, `ROLE_CUSTOMER => /customer/history.php`, `ROLE_ADMIN => /admin/bookings.php`.
- **Testing Procedure:**
  1. Trigger an invalid booking action as a worker; verify redirection lands cleanly on `worker/dashboard.php` with a flash error banner.

---

## Batch 4: UI/UX, Notification Reliability & Redundancy Removal
*Priority: Medium | Goal: Eliminate fake data, fix deceptive copy, remove polling page reloads, and simplify booking inputs.*

### Task 4.1: Authentic Landing Page Statistics & Localized References
- **Files Touched:** [index.php](file:///c:/xampp/htdocs/Skilledworkers2/index.php)
- **DB Migration:** None
- **Dependencies:** `users`, `bookings`, `reviews`
- **Risk:** Low
- **Implementation:**
  1. Replace fallback counters (`500+ workers`, `1000+ jobs`, `4.8`) with actual database counts or friendly fallback counters (e.g. `Active verified workers in Bacolod City`).
  2. Fix worker mini-card: replace "Pasig" with a valid Bacolod City barangay (e.g. "Mandalagan", "Villamonte", or "Singcang").
  3. Replace hardcoded "3 workers near you right now" with dynamic count of currently available verified workers.
- **Testing Procedure:**
  1. View landing page in light and dark mode; verify actual counts match database records.
  2. Confirm all location labels reference Bacolod City barangays.

### Task 4.2: Fix Deceptive Login Page Copy and Non-Functional Inputs
- **Files Touched:** [login.php](file:///c:/xampp/htdocs/Skilledworkers2/login.php)
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. In [login.php:127](file:///c:/xampp/htdocs/Skilledworkers2/login.php#L127), update copy from "Secure payments & OTP verification" to "Cash on service & OTP verification".
  2. Remove non-functional "Remember me" checkbox, or wire it to an authentic remember-token cookie with persistent session handling.
- **Testing Procedure:**
  1. Inspect `login.php`; verify accurate copy and functional form inputs.

### Task 4.3: Optimize Real-Time Notification Polling & Eliminate Destructive Reloads
- **Files Touched:** [includes/header.php](file:///c:/xampp/htdocs/Skilledworkers2/includes/header.php), `assets/sounds/notification.mp3`
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. Download or generate a lightweight notification audio file saved locally in `assets/sounds/notification.mp3`.
  2. Increase poll interval to 15 seconds (reduced server load).
  3. Replace `location.reload()` on "View Now" with direct navigation to the booking page (`window.location.href = data.url || 'customer/history.php'`).
- **Testing Procedure:**
  1. Trigger a notification; verify local audio plays without external CDN dependence.
  2. Click "View Now"; verify navigation to booking detail without blind page reload.

### Task 4.4: Streamline Booking Address Fields
- **Files Touched:** [customer/book.php](file:///c:/xampp/htdocs/Skilledworkers2/customer/book.php)
- **DB Migration:** None
- **Dependencies:** Leaflet reverse geocoder
- **Risk:** Low
- **Implementation:**
  1. Streamline address form inputs: when the customer drops a map pin, auto-populate the full address and barangay.
  2. Combine redundant Street and Zone fields into a clean "Street Address / Landmark" input while preserving required Barangay selection.
- **Testing Procedure:**
  1. Click location on map in `customer/book.php`; verify address fields populate automatically.
  2. Submit booking; verify address is correctly saved in `bookings.address`.

---

## Batch 5: Responsive Layout (375px) & Mobile Polish
*Priority: Medium | Goal: Eliminate horizontal scrollbars, responsive grid overflows, and reconcile database schema.*

### Task 5.1: Responsive Layout Fix for Worker Verification
- **Files Touched:** [worker/verification.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/verification.php)
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. Replace hardcoded inline `grid-template-columns: repeat(2, minmax(0, 1fr))` with CSS class or media query that collapses to 1 column on screens under 768px.
- **Testing Procedure:**
  1. View `worker/verification.php` at 375px width in responsive mode; verify no horizontal scrolling and full-width form inputs.

### Task 5.2: Responsive Layout Fix for Customer Profile
- **Files Touched:** [customer/profile.php](file:///c:/xampp/htdocs/Skilledworkers2/customer/profile.php)
- **DB Migration:** None
- **Dependencies:** None
- **Risk:** Low
- **Implementation:**
  1. Replace hardcoded inline `grid-template-columns: 280px 1fr` with responsive layout that stacks sidebar above main form on viewports < 768px.
- **Testing Procedure:**
  1. View `customer/profile.php` at 375px width; verify seamless vertical flow without overflow.

### Task 5.3: Responsive Layout Fix for Worker Navigation (Superseded)
- **Status:** The separate worker Navigate UI has been retired. Active-job controls and an external Maps route link are consolidated on `worker/dashboard.php`; `worker/navigate.php` remains as a compatibility redirect.
- **Testing note:** The former map-and-details layout is no longer applicable. The consolidated dashboard layout should be included in future mobile UI validation.

### Task 5.4: Non-Destructive Database Schema Synchronization Script
- **Files Touched:** `db/schema_reconciled.sql` (new)
- **DB Migration:** Yes (non-destructive, using `CREATE TABLE IF NOT EXISTS` and `ADD COLUMN IF NOT EXISTS`)
- **Dependencies:** All previous migrations
- **Risk:** Zero
- **Implementation:**
  1. Create a clean, authoritative schema script `db/schema_reconciled.sql` capturing the full live database state including `admin_audit_log`, `booking_status_history`, `worker_verifications`, and all active columns.
- **Testing Procedure:**
  1. Run script on a test database; verify all 21 tables and schemas are created without syntax errors.

---

## Implementation Status Summary
> [!NOTE]
> **Implementation Complete:** All 5 batches of the improvement plan have been fully implemented, integrated, and verified against the live codebase:
> - **Batch 1 (Security Hardening):** Completed. Sanitized config fallback, root scripts quarantine, real MIME validation (`handleSecureUpload`), `.htaccess` protected uploads, authenticated `api/serve_document.php`, immediate session invalidation on suspension, and chat CSRF protection.
> - **Batch 2 (DSS Engine & Discovery):** Completed. Service radius filtering, Bayesian prior (3.5 / 5.0) for new providers, clean fallback precedence for offline locations, and dynamic `GOOGLE_REDIRECT_URI` & `DB_PORT`.
> - **Batch 3 (Broken Flows & Missing Core):** Completed. Worker earnings breakdown & cumulative earnings on profile, provider dispute filing modal (`fileComplaint`), automatic worker rating recalculation with audit logging on admin review removal, and role-aware booking error redirects.
> - **Batch 4 (UI/UX, Notifications & Redundancy):** Completed. Authentic landing page statistics & Bacolod City references, accurate login page copy ("Cash on service") with functional "Remember me", 15s notification polling with local audio and non-blocking toast navigation, and streamlined booking address inputs.
> - **Batch 5 (Responsive Layout & Schema Sync):** Completed. Responsive single-column collapse for verification, profile, and navigation layouts on mobile viewports (< 768px), and consolidated `db/schema_reconciled.sql`.
