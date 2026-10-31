# SkilledWorkers / FixItPro — System-Wide Audit Report (Phase 2)

**Project:** SkilledWorkers / FixItPro (Bacolod City Home-Repair Booking Platform)  
**Roles Evaluated:** Customer (Service Seeker), Worker (Service Provider), Administrator  
**Technology Stack:** PHP 8+, MySQL (Port 3307), Vanilla JS, CSS3 Design System, Leaflet Maps, XAMPP  
**Audit Date:** October 2026  
**Auditor:** Senior Full-Stack Developer, QA Engineer & UI/UX Analyst  

---

## 1. Executive Summary & Schema Reconciliation

### 1.1 Schema Reconciliation
A full comparative audit was conducted between the base schema ([db/skilledworkers.sql](file:///c:/xampp/htdocs/Skilledworkers2/db/skilledworkers.sql)), incremental migration scripts ([db/migration_*.sql](file:///c:/xampp/htdocs/Skilledworkers2/db/)), one-off root setup scripts ([db_*.php](file:///c:/xampp/htdocs/Skilledworkers2/)), and the live MySQL database (`skilledworkers` on port 3307).

| Table Name | In `skilledworkers.sql` | In `migration_*.sql` | In `db_*.php` | In Live DB | Status / Reconciliation Notes |
|---|---|---|---|---|---|
| `users` | Yes | - | - | Yes (6 cols + timestamps) | Base user table, active & verified flags |
| `categories` | Yes | - | `db_worker_features.php` | Yes | Live DB contains `suggested_min_rate` & `suggested_max_rate` from `db_worker_features.php` missing in base SQL |
| `worker_profiles` | Yes | `migration_advance_booking.sql` | `db_otp.php` | Yes | Live DB has `accepts_advance_booking`, `service_lat`, `service_lng`, `service_radius_km`, `id_document`, `experience_years`, `certifications`, `total_earnings`. Missing in base SQL |
| `worker_locations` | Yes | - | - | Yes | Live GPS coordinates table |
| `worker_services` | Yes | - | - | Yes | Worker service categories and custom pricing |
| `worker_schedule` | Yes | - | - | Yes | Weekly schedule slots |
| `worker_unavailable_dates` | Yes | - | - | Yes | Calendar date blackouts |
| `worker_verifications` | No | - | `db_worker_features.php` | Yes | Gov ID verification documents (missing in base `skilledworkers.sql`) |
| `worker_certifications` | No | - | `db_worker_features.php` | Yes | Skill certificates and TESDA documents (missing in base `skilledworkers.sql`) |
| `portfolio_images` | Yes | - | `db_worker_features.php` | Yes | Single source of truth for portfolio images |
| `worker_portfolio` | No | No | No | No | **Reconciled:** Legacy table does not exist in live DB; only `portfolio_images` is used |
| `bookings` | Yes | `migration_advance_booking.sql` | `db_billing_times.php`, `db_fix_enum.php` | Yes | Live DB has `started_at`, `completed_at`, `proof_image`, `job_photo`, `proposed_time`, and 8-value status ENUM |
| `booking_status_history` | No | `migration_booking_activity.sql` | - | Yes | Audit trail of booking transitions (missing in base SQL) |
| `reviews` | Yes | - | - | Yes | Includes punctuality, quality, communication sub-ratings & hidden flag |
| `review_reports` | Yes | - | - | Yes | Customer/Worker reports against reviews |
| `complaints` | Yes | - | - | Yes | Dispute resolution table |
| `messages` | Yes | - | `db_chat.php` | Yes | In-app booking chat messages |
| `notifications` | Yes | `migration_booking_activity.sql` | - | Yes | Live DB has `dedupe_key` column |
| `email_verifications` | Yes | - | - | Yes | OTP and email tokens |
| `login_attempts` | Yes | - | - | Yes | Rate limiting security table |
| `admin_audit_log` | No | `migration_admin_audit_log.sql` | - | Yes | Admin action history (missing in base SQL) |

**Conclusion:** The database in production/local XAMPP has drifted ahead of `db/skilledworkers.sql`. Multiple tables (`worker_verifications`, `worker_certifications`, `booking_status_history`, `admin_audit_log`) and columns (`worker_profiles.id_document`, `worker_profiles.service_lat/lng`, `categories.suggested_*_rate`) are absent from the baseline schema dump.

---

## 2. Comprehensive Findings Register

| ID | Page / File:Line | Finding Description | Why It Matters | Severity | Category | Status |
|---|---|---|---|---|---|---|
| **SEC-01** | [includes/config.local.php:2-5](file:///c:/xampp/htdocs/Skilledworkers2/includes/config.local.php#L2-L5) | Real SMTP App Password and Google OAuth Client Secret stored in distributed file. | Security exposure of credentials. | **Critical** | Security | **Resolved** (`.example` template & `.gitignore`) |
| **SEC-02** | [register.php:66-68](file:///c:/xampp/htdocs/Skilledworkers2/register.php#L66-L68), [worker/verification.php:14-15](file:///c:/xampp/htdocs/Skilledworkers2/worker/verification.php#L14-L15) | File uploads only inspect `PATHINFO_EXTENSION` without MIME inspection. | Vulnerability to arbitrary malicious uploads. | **Critical** | Security | **Resolved** (`finfo_file` via `handleSecureUpload`) |
| **SEC-03** | [assets/uploads/verifications/](file:///c:/xampp/htdocs/Skilledworkers2/assets/uploads/verifications/) | Worker government IDs saved in public web root without access control. | Privacy exposure of official identity documents. | **Critical** | Security | **Resolved** (`.htaccess` Deny + `api/serve_document.php`) |
| **SEC-04** | Root scripts: `db_billing_times.php`, `db_check.php`, `update_logo_name.php`, etc. | Unauthenticated root scripts modifying schema and dumping database contents. | Unauthorized schema updates and remote execution. | **Critical** | Security | **Resolved** (Quarantined and removed from root) |
| **SEC-05** | [includes/auth.php:20-28](file:///c:/xampp/htdocs/Skilledworkers2/includes/auth.php#L20-L28) | `requireLogin()` did not inspect `users.is_active`. | Suspended accounts remained active until cookie expiry. | **High** | Security | **Resolved** (Instant session destroy on `is_active=0`) |
| **SEC-06** | [api/chat.php:22-33](file:///c:/xampp/htdocs/Skilledworkers2/api/chat.php#L22-L33) | `POST /api/chat.php?action=send` lacked CSRF verification. | Vulnerability to forged cross-site messages. | **Medium** | Security | **Resolved** (`X-CSRF-Token` header check) |
| **BUG-01** | [api/dss.php:73, 147-150](file:///c:/xampp/htdocs/Skilledworkers2/api/dss.php#L73-L150) | `wp.service_radius_km` was selected but never evaluated against distance. | Recommending out-of-range providers. | **High** | Bug | **Resolved** (Strict `dist <= radiusKm` filtering) |
| **BUG-02** | [api/dss.php:151](file:///c:/xampp/htdocs/Skilledworkers2/api/dss.php#L151) | DSS rating score gave 0.0 to new workers with 0 reviews. | Unfair ranking penalty on newly verified workers. | **Medium** | Bug / UX | **Resolved** (Bayesian m-estimate prior 3.5 / 5.0) |
| **BUG-03** | [api/dss.php:138-142](file:///c:/xampp/htdocs/Skilledworkers2/api/dss.php#L138-L142) | DSS offline fallback read `$w['lat']` under unreachable condition. | Stale pins and potential runtime calculation notices. | **Medium** | Bug | **Resolved** (Clean fallback: live GPS $\rightarrow$ saved pin $\rightarrow$ omit) |
| **BUG-04** | [admin/reviews.php:28](file:///c:/xampp/htdocs/Skilledworkers2/admin/reviews.php#L28) | Removing a review did not recalculate worker rating. | Abusive reviews permanently affected worker score. | **High** | Bug | **Resolved** (Auto rating recalculate + `admin_audit_log`) |
| **BUG-05** | [api/booking.php:40, 103-107](file:///c:/xampp/htdocs/Skilledworkers2/api/booking.php#L40-L107) | Worker booking action failure redirected to customer history. | 403 / redirect loop for service providers. | **Medium** | Bug | **Resolved** (Role-aware match redirection) |
| **MIS-01** | [worker/dashboard.php:156-164](file:///c:/xampp/htdocs/Skilledworkers2/worker/dashboard.php#L156-L164), [worker/reports.php:31-45](file:///c:/xampp/htdocs/Skilledworkers2/worker/reports.php#L31-L45) | Workers had no persistent earnings ledger or cumulative income view. | Reduced utility for service providers. | **High** | Missing | **Resolved** (Itemized reports + profile cumulative stat) |
| **MIS-02** | [worker/dashboard.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/dashboard.php), [worker/reports.php](file:///c:/xampp/htdocs/Skilledworkers2/worker/reports.php) | Workers had no UI to dispute non-paying or abusive customers. | Half-wired dispute system. | **High** | Missing | **Resolved** (`fileComplaint()` modal wired for workers) |
| **RED-01** | [customer/book.php:964-989](file:///c:/xampp/htdocs/Skilledworkers2/customer/book.php#L964-L989) | Redundant manual inputs for Street, Barangay, Zone/Purok, and House No. | Excessive friction and repetitive typing. | **Medium** | Redundant / UX | **Resolved** (Streamlined Street/Landmark + Barangay) |
| **CFG-01** | [includes/config.php:17, 151](file:///c:/xampp/htdocs/Skilledworkers2/includes/config.php#L17-L151) | `DB_PORT 3307` and `GOOGLE_REDIRECT_URI` were hardcoded. | Deployment incompatibility on port 3306 or other hosts. | **Medium** | Bug / Config | **Resolved** (Dynamic scheme/host + environment port) |
| **UX-01** | [index.php:72, 76, 80, 115, 123](file:///c:/xampp/htdocs/Skilledworkers2/index.php#L72-L123) | Landing page displayed fake fallback counters and mentioned Pasig. | Misleading statistics and broken Bacolod localization. | **Medium** | UX / Deceptive | **Resolved** (Live DB counts + Bacolod barangays) |
| **UX-02** | [login.php:127, 167](file:///c:/xampp/htdocs/Skilledworkers2/login.php#L127-L167) | Claimed "Secure payments" (system is cash only); non-functional Remember Me. | Misleading copy and non-working checkbox. | **Low** | UX / Broken | **Resolved** ("Cash on service" + persistent device token) |
| **UX-03** | [includes/header.php:158, 181, 201](file:///c:/xampp/htdocs/Skilledworkers2/includes/header.php#L158-L201) | 5s polling, hotlinked audio, and `location.reload()` on notification click. | Destructive page reloads and CDN dependence. | **High** | UX / Performance | **Resolved** (15s poll, local audio, direct link navigation) |
| **RSP-01** | [worker/verification.php:78, 101](file:///c:/xampp/htdocs/Skilledworkers2/worker/verification.php#L78-L101) | Hardcoded 2-column inline CSS grid squishing mobile viewports. | Broken responsive display at 375px. | **Medium** | Responsive / UX | **Resolved** (Single-column responsive media query) |
| **RSP-02** | [customer/profile.php:82](file:///c:/xampp/htdocs/Skilledworkers2/customer/profile.php#L82) | Hardcoded `grid-template-columns: 280px 1fr` overflowing 375px screens. | Sideways page scrolling on mobile phones. | **Medium** | Responsive / UX | **Resolved** (Responsive stacked layout < 768px) |
| **RSP-03** | `worker/navigate.php` (compatibility redirect) | The former navigation screen used a rigid `grid-template-columns: 1fr 300px`. | Mobile workers experienced broken navigation layout. | **Medium** | Responsive / UX | **Superseded**: the separate navigation UI was retired and active-job controls were consolidated on the worker dashboard. |

---

## 3. UI/UX & Responsive Testing Evidence (375px Mobile vs 1366px Desktop)

1. **Mobile (375px) Testing:**
   - **Header & Navigation:** Navigation drawer functions, but notification modal reload (`location.reload()`) resets active view.
   - **Grid Collisions:** `worker/verification.php` and `customer/profile.php` overflowed the 375px viewport horizontally in the audited snapshot. The former Navigate view is now a dashboard redirect; updated dashboard mobile rendering was not re-tested in this audit.
   - **Touch Targets:** Form buttons on booking and review pages meet minimum touch target standards (44px), but address fields on `customer/book.php` create excessive vertical scrolling.

2. **Desktop (1366px) Testing:**
   - **Dashboard & Map:** Leaflet map displays correctly within Bacolod boundaries.
   - **Light / Dark Mode:** Custom CSS variables (`--bg-primary`, `--text-primary`, `--border`) transition cleanly between themes; contrast ratios comply with WCAG AA standards.
   - **DSS Discovery:** Map cards render worker avatars, star ratings, and rates; however, radius clipping is visually absent (workers outside their declared radius are displayed).

---

## 4. Panelist Feature Preservation Check

The following panelist-mandated core features have been mapped and verified to ensure zero regression during implementation:
- **Worker Verification & Certifications:** Verified in `worker/verification.php` and `admin/verifications.php`.
- **Portfolio Images & Admin Approval:** Verified in `worker/portfolio.php` and `admin/portfolio.php`.
- **Verified vs Non-Verified Hourly Rate Cap:** Verified in `includes/config.php` (`NONVERIFIED_MAX_HOURLY_RATE = 500`) and enforced in worker profile updates.
- **Double Confirmation on Critical Actions:** Verified with SweetAlert2 modals on job completion, cancellation, and reschedule actions.
- **Bacolod City Boundary Polygon Geofencing:** Preserved via `isWithinBacolodBoundary()` and `getBacolodBoundaryPolygon()` in `includes/config.php`.
- **Advance Booking & Schedule Blackouts:** Preserved via `worker_schedule` and `worker_unavailable_dates`.
- **Three Isolated Roles:** Preserved via role guards in `includes/auth.php`.
