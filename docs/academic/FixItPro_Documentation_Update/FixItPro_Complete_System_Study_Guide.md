# FixItPro — Complete System Features & Definition of Terms Study Guide

> **Platform Scope & Verified Baseline:**
> **FixItPro** is a role-scoped web application for home-service discovery, itemized quotation booking, live travel monitoring, and cash-settlement accountability in **Bacolod City, Negros Occidental** (`PHP 8.x` / `Apache 2.4` / `MariaDB 3307` / `Leaflet.js` / `OpenStreetMap` / `SweetAlert2`).
> Under the active production cutover flag **`SPECIFIC_QUOTE_CUTOVER_ENABLED = true`** ([includes/config.local.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.local.php#L37)), legacy hourly booking creation is retired and all new requests use the **three-stage specific-service quotation workflow** (`specific_quote`).
> **Verified Schema Metrics** ([verified_schema.json](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/FixItPro_Figures_Source/verified_schema.json)): **47 InnoDB base tables** + **1 SQL view** (`worker_specific_service_eligibility`) = **48 objects**, **89 foreign-key constraints** (**10 composite foreign keys**), across **8 service categories** and **25 customer-bookable specific services** (`53` seeded catalog rows total).

---

## Table of Contents

1. [PART 1: Complete System Features Inventory (Organized by Module & Role)](#part-1-complete-system-features-inventory-organized-by-module--role)
   - [1.1 Public, Authentication & Security Layer](#11-public-authentication--security-layer)
   - [1.2 Customer Portal (`customer/*`)](#12-customer-portal-customer)
   - [1.3 Skilled Worker Portal (`worker/*`)](#13-skilled-worker-portal-worker)
   - [1.4 Administrator Portal (`admin/*`)](#14-administrator-portal-admin)
   - [1.5 Core Domain Engines & Background Workers (`includes/classes/`, `cron/`)](#15-core-domain-engines--background-workers-includesclasses-cron)
2. [PART 2: Comprehensive Definition of Terms (Capstone Defense & Study Glossary)](#part-2-comprehensive-definition-of-terms-capstone-defense--study-glossary)
   - [Section A — Domain, Academic & Business Workflow Terms (25 Terms)](#section-a--domain-academic--business-workflow-terms-25-terms)
   - [Section B — Software Architecture, Security & Database Terms (25 Terms)](#section-b--software-architecture-security--database-terms-25-terms)
3. [PART 3: Capstone Defense Quick-Reference Cheat Sheet](#part-3-capstone-defense-quick-reference-cheat-sheet)

---

## PART 1: Complete System Features Inventory (Organized by Module & Role)

### 1.1 Public, Authentication & Security Layer

| Feature Name | What It Does (Plain English) | Key Files / Endpoints / Database Tables |
| :--- | :--- | :--- |
| **Landing Page & Service Category Showcase** | Publicly introduces FixItPro, explains the Bacolod City service model, and displays the active home-service categories and bookable specific services with legal links (`privacy.php`, `terms.php`). | `index.php`, `privacy.php`, `terms.php`; `categories`, `service_catalog` |
| **User Registration & Role Selection** | Allows new users to register as a Customer or Skilled Worker with email uniqueness checks, hashed passwords, and role-appropriate onboarding state initialization. Also supports Google OAuth customer onboarding (`google_login.php`). | `register.php`, `google_login.php`, `includes/auth_workflows.php`; `users`, `worker_profiles` |
| **Email Verification & Resend Flow** | Generates time-bound verification tokens sent via PHPMailer/SMTP so newly registered accounts must confirm ownership of their email address before full portal actions. | `verify-email.php`, `resend-verification.php`, `includes/mailer.php`; `email_verifications`, `users.email_verified_at` |
| **Login Rate-Limiting & Account Lockout** | Tracks failed authentication attempts per credential/IP and enforces an automatic lockout after `MAX_LOGIN_ATTEMPTS = 5` failed tries for `LOGIN_LOCKOUT_MINUTES = 10` to mitigate brute-force attacks. | `login.php`, `includes/auth.php`, `includes/config.php`; `login_attempts` |
| **Session RBAC & Context Guards** | Enforces authenticated identity (`requireLogin(?string $role = null)`), regenerates session IDs on login (`session_regenerate_id(true)`), and blocks cross-role URL navigation between Customer, Worker, and Admin portals. | `includes/auth.php`, `includes/context_navigation.php`, `logout.php`; `users` |
| **Synchronizer CSRF Protection** | Attaches per-session secret tokens to HTML forms, fetch headers, and sensitive GET actions, validating every state-changing POST (`verifyCsrf()`) or action GET (`verifyCsrfGet()`) before execution. | `includes/auth.php`, `api/*.php`, `assets/js/app.js` |
| **Password Reset Workflow** | Issues single-use, expiring password-reset tokens to verified emails and securely updates password hashes upon valid token submission. | `forgot-password.php`, `reset-password.php`, `includes/mailer.php`; `password_resets`, `users` |
| **Mandatory Administrator Email OTP** | Requires every Administrator sign-in to pass a second factor via a 6-digit time-limited One-Time Passcode sent by email before granting access to `/admin/*` pages. | `login.php`, `verify_otp.php`, `includes/auth.php`; `users` (`otp_*` columns / session challenge) |
| **Private Document Proxy Gateway** | Serves sensitive uploaded files (government IDs, TESDA/PRC credentials, completion proof photos, complaint attachments, and portfolio items) from `PRIVATE_STORAGE_PATH` only after verifying session ownership/role permissions (`401`/`403` when unauthorized). | `api/serve_document.php`, `includes/config.php`, `includes/upload_helper.php`; `worker_verifications`, `worker_certifications`, `worker_specific_service_credentials`, `bookings`, `complaints`, `portfolio_images` |

---

### 1.2 Customer Portal (`customer/*`)

| Feature Name | What It Does (Plain English) | Key Files / Endpoints / Database Tables |
| :--- | :--- | :--- |
| **Customer Dashboard & Lifecycle Notifications** | Displays active booking cards, pending quotation requests, quick-action shortcuts, and real-time in-app notification drawers synced with unread counts. | `customer/dashboard.php`, `api/notify.php`, `assets/js/notification_center.js`; `bookings`, `notifications` |
| **Bacolod City Geofence & Pin Reverse Geocoding** | Lets customers drop a map pin on Leaflet; validates client-side and server-side that the coordinate falls inside the Bacolod City GeoJSON polygon (`isWithinBacolodBoundary()`), rejecting outside cities (e.g., Talisay) and auto-filling Barangay/Street via Nominatim (`PrivateReverseGeocoder`). | `customer/discover.php`, `customer/profile.php`, `api/reverse_geocode.php`, `includes/service_area.php`, `includes/classes/PrivateReverseGeocoder.php`, `assets/js/service_area.js`, `assets/js/pin_autofill.js`, `assets/js/profile_address_lookup.js` |
| **Specific-Service Discovery (8 Categories / 25 Services)** | Guides customers through selecting one or more bookable specific services (`available_for_new_bookings = 1`) across 8 trade categories (`Plumbing`, `Electrical`, `House Cleaning`, `Carpentry`, `Painting`, `Refrigeration & Air Conditioning`, `Gardening`, `Moving`), showing approved scope limitations and reference price bounds. | `customer/discover.php`, `customer/book.php` (legacy redirect guard), `assets/js/specific_discovery.js`; `categories`, `service_catalog`, `worker_specific_service_eligibility` |
| **Multi-Criteria DSS Ranking & Sort Modes** | Filters eligible verified workers first and ranks them via Bayesian rating (40%), Haversine proximity (40%), and schedule/online availability (20%), supporting 5 sort keys (`recommended`, `rating`, `distance`, `price_low`, `price_high`). | `api/dss.php`, `includes/classes/SpecificServiceDiscovery.php`, `includes/classes/WorkerRecommendationRanker.php` |
| **Transparent Match Breakdown & Cold-Start Messaging** | Displays each ranked worker's weighted match components and starting price ranges, while showing `"No reviews yet"` without fabricated placeholder stars for unrated cold-start workers (`review_count = 0`). | `customer/discover.php`, `customer/worker_profile.php`, `assets/js/specific_discovery.js`, `assets/js/worker_profile_modal.js`; `reviews` |
| **Specific-Quote Request & Booking-for-Others** | Submits a quotation request (`quotation_pending`) with selected services, preferred scheduling mode (`Earliest Available / Same-Day Urgent`, `Flexible Schedule`, or `Specific Date & Time`), optional problem photo, and optional third-party recipient details (`recipient_name`, `recipient_phone`, relationship). | `customer/discover.php`, `api/booking.php`, `includes/classes/QuotationRequestService.php`, `includes/customer_declarations.php`; `bookings`, `booking_requested_services`, `booking_scheduling_preferences`, `customer_declarations` |
| **Itemized Quotation Review & Slot Acceptance** | Presents the worker's labor + materials breakdown and estimated duration on `quotation_requests.php`; accepting transitions the booking to `accepted` and reserves the worker's calendar slot against concurrent bookings. | `quotation_requests.php`, `includes/classes/QuotationRequestService.php`; `booking_quotations`, `booking_quotation_items`, `booking_quotation_services`, `bookings` |
| **On-Site Scope Variation Approval** | Allows customers to inspect, approve, or reject a worker's on-site revised quotation if actual site conditions differ from the pre-visit estimate, recording a versioned quotation trail. | `quotation_requests.php`, `includes/classes/ScopeReviewService.php`, `includes/classes/QuotationRequestService.php`; `booking_quotations`, `booking_quotation_services` |
| **Live GPS Tracking & Travel Authorization** | Authorizes worker departure on the appointment day (`confirm_travel_readiness`), renders the Leaflet tracking map with smooth `750 ms` `requestAnimationFrame` marker gliding (`3 s` location polling), and handles travel-delay remedies. | `customer/tracking.php`, `api/booking.php`, `api/booking_status.php`, `api/worker_dispatch.php`, `assets/js/customer_tracking.js`, `assets/js/map_controller.js`; `booking_travel_authorizations`, `worker_locations` |
| **Mutual Arrival, Safety & Completion / Dispute** | Lets the customer independently confirm physical arrival (GPS-backed or documented manual review), confirm on-site safety readiness, and either confirm the worker's itemized completion report (`completed`) or dispute defective work / file an accountability incident (`dispute_completion`, `report_no_show`, `report_false_arrival`). | `customer/tracking.php`, `api/booking.php`, `includes/classes/SpecificQuoteTravelService.php`, `includes/classes/SpecificQuoteAccountabilityService.php`; `booking_travel_authorizations`, `booking_arrival_requests`, `booking_accountability_incidents` |
| **Governed Cancellations, Cash Settlement & Dual-Blind Review** | Initiates or responds to governed cancellation/early-termination cases (`booking_cancellation_cases`), confirms cash paid via independent 4-state payment acknowledgments (`api/payment_acknowledgment.php`), chats in-app (`chat.php`), and submits a 7-day dual-blind post-completion review (`customer/reviews.php`). | `customer/tracking.php`, `customer/history.php`, `customer/reviews.php`, `chat.php`, `api/chat.php`, `api/complaints.php`, `api/payment_acknowledgment.php`; `booking_cancellation_cases`, `booking_settlements`, `booking_payment_acknowledgments`, `reviews`, `messages` |

---

### 1.3 Skilled Worker Portal (`worker/*`)

| Feature Name | What It Does (Plain English) | Key Files / Endpoints / Database Tables |
| :--- | :--- | :--- |
| **Worker Profile & Public Service-Area Pin** | Manages worker bio, profile photo, residential/private address, and the public Bacolod City `service_lat`/`service_lng` reference pin used for Haversine distance ranking without exposing exact home coordinates in public discovery. | `worker/profile.php`, `includes/worker_profile_workflows.php`, `includes/worker_setup_panel.php`; `worker_profiles` |
| **Government ID Upload & Local OCR Precheck** | Captures government ID + live selfie via browser camera or file upload (`identity_capture.js`) into private storage and runs local Tesseract OCR (`worker_identity_ocr.php`) to flag quality/name/number mismatches before admin inspection. | `worker/verification.php`, `api/validate_identity_precheck.php`, `assets/js/identity_capture.js`, `includes/worker_identity_precheck.php`, `includes/worker_identity_checks.php`; `worker_verifications`, `worker_identity_prechecks`, `worker_identity_precheck_events` |
| **Per-Category Trade Credentials & Service Opt-In** | Lets workers upload category-specific TESDA NC / PRC credentials and apply for eligible specific services from `service_catalog`, binding each service's quoted starting range cleanly inside admin catalog bounds. | `worker/verification.php`, `worker/profile.php`, `api/worker_credentials.php`, `includes/specific_service_worker_page.php`, `includes/classes/WorkerCategoryEligibilityService.php`, `includes/classes/WorkerSpecificServiceManagement.php`; `worker_certifications`, `worker_specific_services`, `worker_specific_service_credentials` |
| **Weekly Schedule, Blackout Dates & Partial Exceptions** | Configures weekly working hours (`08:00`–`22:00`, `worker_schedule`), full-day holiday/blackout blocks (`worker_unavailable_dates`), and custom date window overrides (`worker_schedule_exceptions`), plus `is_available` (online) and `accepts_advance_booking` toggles. | `worker/calendar.php`, `api/worker_slots.php`, `api/appointment_suggestions.php`, `includes/classes/AppointmentValidator.php`; `worker_schedule`, `worker_unavailable_dates`, `worker_schedule_exceptions`, `worker_profiles` |
| **Itemized Quotation Builder & On-Site Variations** | Lets workers submit versioned itemized quotes (labor per service bounded by `[reference_price_lower, reference_price_upper]`, optional itemized materials, and estimated duration) and propose on-site scope revisions when physical conditions change. | `quotation_requests.php`, `api/booking.php`, `includes/classes/QuotationRequestService.php`, `includes/classes/ScopeReviewService.php`; `booking_quotations`, `booking_quotation_items`, `booking_quotation_services` |
| **Travel Readiness, Departure & Live GPS Broadcasting** | Requests customer readiness (`request_travel_readiness`), starts departure (`start_travel`), and broadcasts browser geolocation fixes every `4 s` (`4000 ms`) to `api/geofence.php` using `navigator.locks` (Web Locks API) so only one visible tab uploads at a time with exponential backoff on errors. | `worker/dashboard.php`, `worker/navigate.php`, `api/geofence.php`, `api/booking.php`, `assets/js/worker_location.js`, `assets/js/worker_dashboard.js`; `booking_travel_authorizations`, `worker_locations` |
| **30m GPS Arrival & Manual Arrival Fallback** | Enforces physical arrival within `30.0 m` (accuracy `<= 50.0 m`, age `<= 60 s`) against the customer's pinned coordinates; if GPS is unavailable/denied, provides a documented manual arrival request (`request_manual_arrival`) requiring explicit customer approval. | `worker/dashboard.php`, `api/geofence.php`, `api/booking.php`, `includes/classes/SpecificQuoteTravelService.php`, `includes/classes/ArrivalPolicy.php`; `bookings`, `booking_arrival_requests` |
| **Mutual Safety, Itemized Completion w/ Proof & Settlement** | Requires mutual safety acknowledgment before `Start Work` (`in_progress`), enforces an itemized service-outcome report + uploaded proof photo (`submit_completion_report`), records cash receipt (`api/payment_acknowledgment.php`), proposes/approves cash settlements, and submits dual-blind customer reviews (`worker/reviews.php`). | `worker/dashboard.php`, `worker/reviews.php`, `worker/reports.php`, `api/booking.php`, `api/payment_acknowledgment.php`; `booking_travel_authorizations`, `booking_settlements`, `booking_payment_acknowledgments`, `reviews` |

---

### 1.4 Administrator Portal (`admin/*`)

| Feature Name | What It Does (Plain English) | Key Files / Endpoints / Database Tables |
| :--- | :--- | :--- |
| **Operations Dashboard & Live Queue Counters** | Displays consolidated operational KPI cards and live pending-review badge counts across identity verifications, trade credentials, service applications, complaints, cancellation cases, and deletion requests. | `admin/dashboard.php`, `includes/admin_queue_counts.php`, `includes/admin_section_nav.php`; `users`, `bookings`, `worker_verifications`, `complaints` |
| **Identity, OCR Precheck & Credential Vetting** | Reviews worker government IDs alongside advisory Tesseract OCR precheck findings (`worker_identity_prechecks`), approves/rejects identity (`is_verified`), vets TESDA/PRC credentials, and approves or revokes specific-service eligibility with mandatory reasons. | `admin/verifications.php`, `api/serve_document.php`, `includes/classes/WorkerSpecificServiceManagement.php`; `worker_verifications`, `worker_identity_prechecks`, `worker_certifications`, `worker_specific_services` |
| **Service Catalog & Reference Price-Range Governance** | Manages the 8 service categories and catalog items (`service_catalog`), allowing admins to configure and publish `[reference_price_lower, reference_price_upper]` bounds and quotation units enforced during worker quoting. | `admin/categories.php`, `includes/classes/BookingPricing.php`, `includes/specific_service_management_page.php`; `categories`, `service_catalog` |
| **Booking Lifecycle & Cancellation Case Adjudication** | Monitors all bookings end-to-end (`admin/bookings.php`), adjudicates `pending_admin` cancellation or early-termination cases (`resolve_cancellation` -> `cancelled` / `rejected` / `ended_early`), and processes cash settlement adjustments (`adminResolveSettlement`). | `admin/bookings.php`, `admin/complaints.php`, `api/booking.php`, `includes/booking_cancellation_view.php`; `bookings`, `booking_cancellation_cases`, `booking_cancellation_events`, `booking_settlements` |
| **Accountability Incidents, Moderation & Deletion Queue** | Investigates no-show, false-arrival, cash-discrepancy, and defective-work incidents (`admin/accountability.php`, `admin/complaints.php`), moderates reported reviews (`admin/reviews.php`) and portfolio items (`admin/portfolio.php`), exports summary reports (`admin/reports.php`), and fulfills GDPR-style account deletion requests (`admin/account_deletion_requests.php`). | `admin/accountability.php`, `admin/complaints.php`, `admin/reviews.php`, `admin/portfolio.php`, `admin/reports.php`, `admin/account_deletion_requests.php`, `includes/account_deletion.php`; `booking_accountability_incidents`, `complaints`, `review_reports`, `portfolio_images`, `account_deletion_requests` |
| **Explicit-Only Enforcement & Immutable Audit Log** | Provides manual admin enforcement actions (formal warning, suspension, customer 30-day booking restriction, worker forced offline, reinstatement) with **zero automated bans**, logging every privileged action atomically to `admin_audit_log`. | `admin/users.php`, `includes/admin_enforcement.php`, `includes/audit.php`; `users`, `admin_audit_log` |

---

### 1.5 Core Domain Engines & Background Workers (`includes/classes/`, `cron/`)

| Feature / Component Name | What It Does (Plain English) | Key Files / Endpoints / Database Tables |
| :--- | :--- | :--- |
| **`WorkerRecommendationRanker` & `SpecificServiceDiscovery`** | Separates strict eligibility filtering (online status, verified identity, approved specific service, open schedule, zero conflicting active bookings) from the deterministic `40% / 40% / 20%` Bayesian DSS ranking engine. | `includes/classes/WorkerRecommendationRanker.php`, `includes/classes/SpecificServiceDiscovery.php`; `worker_specific_service_eligibility`, `worker_profiles`, `reviews` |
| **`AppointmentValidator` & `ActiveJobPolicy`** | Enforces Bacolod service boundaries, `1-hour` same-day lead time (`BOOKING_MIN_LEAD_HOURS`), `30-minute` time slots, weekly/exception/blackout availability, `120-minute` default duration + buffer overlap checks, and one-active-travel/onsite job per worker. | `includes/classes/AppointmentValidator.php`, `includes/classes/ActiveJobPolicy.php`, `includes/classes/TravelEligibility.php`; `bookings`, `worker_schedule`, `worker_schedule_exceptions`, `worker_unavailable_dates` |
| **`QuotationRequestService` & `ScopeReviewService`** | Manages the transactional specific-quote lifecycle (`quotation_pending` -> `offered` -> `accepted`, plus revisions/expiry) under `system_jobs` & `worker_profiles` locks, enforcing catalog price bounds and single-quote acceptance exclusivity. | `includes/classes/QuotationRequestService.php`, `includes/classes/ScopeReviewService.php`, `includes/classes/BookingPricing.php`; `booking_quotations`, `booking_quotation_items`, `booking_quotation_services`, `booking_requested_services`, `system_jobs` |
| **`SpecificQuoteTravelService` & `ArrivalPolicy`** | Governs customer travel readiness authorization, worker departure timestamps (`travel_started_at_ms`), `30.0 m` GPS geofence validation (`<= 50 m` accuracy, `<= 60 s` age), delay remedies (`TravelDelayPolicy`), manual fallback requests, mutual arrival, safety locks, and itemized completion proof validation. | `includes/classes/SpecificQuoteTravelService.php`, `includes/classes/ArrivalPolicy.php`, `includes/classes/TravelDelayPolicy.php`; `booking_travel_authorizations`, `booking_arrival_requests`, `worker_locations` |
| **`BookingStateMachine`, `BookingCancellation` & `Settlement/Review/Accountability`** | Enforces allowed `13`-state booking transitions, governed `4`-state cancellation & early-termination cases, `4`-state cash acknowledgments (`PaymentAcknowledgmentService`), cash settlements (`SpecificQuoteSettlementService`), 7-day dual-blind reviews (`SpecificQuoteReviewService`), and accountability incident workflows (`SpecificQuoteAccountabilityService`). | `includes/classes/BookingStateMachine.php`, `includes/classes/BookingService.php`, `includes/classes/BookingCancellation.php`, `includes/classes/BookingCancellationActions.php`, `includes/classes/PaymentAcknowledgmentService.php`, `includes/classes/SpecificQuoteSettlementService.php`, `includes/classes/SpecificQuoteReviewService.php`, `includes/classes/SpecificQuoteAccountabilityService.php` |
| **`PrivateReverseGeocoder` & Background CLI Workers (`cron/*.php`)** | Translates GPS pins to Bacolod Barangay/Street via Nominatim (`PrivateReverseGeocoder`), expires overdue quotation requests & reschedule proposals idempotently (`cron/booking_sla.php`, `cron/expire_bookings.php` under `system_jobs` leases), runs queued local Tesseract OCR jobs (`cron/worker_identity_ocr.php`), and reports anonymized OCR queue health (`cron/monitor_identity_queue.php`). | `includes/classes/PrivateReverseGeocoder.php`, `includes/booking_maintenance.php`, `includes/cancellation_maintenance.php`, `cron/booking_sla.php`, `cron/expire_bookings.php`, `cron/worker_identity_ocr.php`, `cron/monitor_identity_queue.php`; `system_jobs`, `booking_notification_outbox` |

---

## PART 2: Comprehensive Definition of Terms (Capstone Defense & Study Glossary)

### Section A — Domain, Academic & Business Workflow Terms (25 Terms)

#### 1. Advance Booking
- **(a) Conceptual Definition:** A scheduling configuration indicating whether a service provider permits clients to reserve time slots on future calendar dates rather than only accepting immediate or same-day dispatches.
- **(b) Operational Definition in FixItPro:** A boolean flag on a worker's profile (`accepts_advance_booking`) that controls whether the worker appears eligible for future-dated customer quotation requests and whether schedule-based availability scoring applies for future dates.
- **(c) Code/Schema Reference:** `worker_profiles.accepts_advance_booking` (`db/install.sql`), `SpecificServiceDiscovery::discover()`, `AppointmentValidator::validate()`.

#### 2. Arrival Radius (30 m vs. 100 m)
- **(a) Conceptual Definition:** A maximum permissible Euclidean/great-circle tolerance distance between a mobile user's reported GPS position and a target destination coordinate used to certify physical presence on-site.
- **(b) Operational Definition in FixItPro:** For all active specific-service quotation bookings, FixItPro enforces a tightened **`30.0 m`** arrival radius (`ArrivalPolicy::specificQuoteRadiusMeters()`), paired with accuracy `<= 50.0 m` and age `<= 60 s`; legacy bookings historically used the `100.0 m` `SHARED_GEOFENCE_RADIUS_METERS` constant.
- **(c) Code/Schema Reference:** `includes/classes/ArrivalPolicy.php` (`specificQuoteRadiusMeters()` returning `30.0`, env `FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS`), `includes/config.php` (`SHARED_GEOFENCE_RADIUS_METERS = 100.0`, `MAX_ARRIVAL_ACCURACY_METERS = 50.0`).

#### 3. Bayesian Rating Adjustment
- **(a) Conceptual Definition:** A statistical shrinkage estimator that blends an item's observed sample average rating with a global prior mean weighted by a smoothing constant *m*, preventing small-sample items (e.g., a single 5-star review) from outranking well-established peers with dozens of high ratings.
- **(b) Operational Definition in FixItPro:** Worker review scores are smoothed using $R_b = \frac{v \cdot R + m \cdot C}{v + m}$ where $v$ is verified review count, $R$ is observed average rating, $m = 3$, and $C = 3.5$, then normalized to $[0, 1]$ via $\text{clamp}(R_b / 5.0, 0, 1)$.
- **(c) Code/Schema Reference:** `includes/config.php` (`DSS_BAYESIAN_M = 3`, `DSS_BAYESIAN_PRIOR = 3.5`), `includes/classes/WorkerRecommendationRanker.php:25-27`.

#### 4. Booking-for-Others (Third-Party Recipient)
- **(a) Conceptual Definition:** A service-commerce capability allowing an authenticated account holder to request, fund/settle, and coordinate home maintenance on behalf of another occupant (such as an elderly parent or tenant) at a distinct service destination.
- **(b) Operational Definition in FixItPro:** When `service_for` indicates another person during discovery/request creation, FixItPro captures recipient contact details (`recipient_name`, `recipient_phone`, relationship), pins the recipient's Bacolod City address, and requires false-arrival or no-show accountability reports to confirm `recipient_consulted`.
- **(c) Code/Schema Reference:** `customer/discover.php`, `includes/classes/QuotationRequestService.php`, `includes/classes/SpecificQuoteAccountabilityService.php` (`$recipientConsulted`), `bookings` recipient columns & `customer_declarations`.

#### 5. Cash Payment Acknowledgment
- **(a) Conceptual Definition:** A dual-party post-service verification mechanism for offline cash transactions in which payer and payee independently attest to the settled amount before a transaction is treated as undisputed.
- **(b) Operational Definition in FixItPro:** Because FixItPro does not process online card/wallet payments, cash paid directly on-site goes through `PaymentAcknowledgmentService` (`booking_payment_acknowledgments`), moving across `pending_customer`, `not_received`, `confirmed`, or `disputed` (`version`-guarded against stale updates) with an append-only `booking_payment_events` trail.
- **(c) Code/Schema Reference:** `api/payment_acknowledgment.php`, `includes/classes/PaymentAcknowledgmentService.php`, `includes/payment_acknowledgment_view.php`, `booking_payment_acknowledgments`, `booking_payment_events`.

#### 6. Catalog Reference Price Range
- **(a) Conceptual Definition:** Administrator-governed minimum and maximum labor fee boundaries defined per standardized service unit to protect consumers from price gouging and shield workers from unsustainable undercutting.
- **(b) Operational Definition in FixItPro:** Each `service_catalog` entry defines `[reference_price_lower, reference_price_upper]` and `reference_price_unit` (e.g., `Job` / Pakyawan). Workers cannot submit specific-service quotations or configure starting prices outside these catalog bounds (`CHECK` constraint + server validation).
- **(c) Code/Schema Reference:** `admin/categories.php`, `includes/classes/BookingPricing.php`, `includes/classes/QuotationRequestService.php`, `service_catalog` (`db/install.sql:896-918`).

#### 7. Cold-Start Problem (Zero-Review Baseline)
- **(a) Conceptual Definition:** A classic ranking and recommender-system challenge where newly onboarded entities lack historical user interaction or review data, causing either unfair exclusion or misleading placeholder scores.
- **(b) Operational Definition in FixItPro:** A newly approved worker with `review_count = 0` receives the Bayesian prior $R_b = C = 3.5$ (`3.5 / 5.0 = 0.70` normalized rating score) inside DSS ranking instead of `0.0`, while the UI explicitly displays `"No reviews yet"` without rendering synthetic star icons.
- **(c) Code/Schema Reference:** `includes/classes/WorkerRecommendationRanker.php:25`, `includes/classes/SpecificServiceDiscovery.php:70-80`, `customer/discover.php`, `api/dss.php`.

#### 8. Decision Support System (DSS)
- **(a) Conceptual Definition:** An interactive computer-based information system that combines domain rules, structured data, and quantitative scoring models to help decision-makers evaluate alternatives without replacing human choice.
- **(b) Operational Definition in FixItPro:** The multi-criteria worker recommendation engine that filters out unqualified or unavailable workers first (`SpecificServiceDiscovery`), scores remaining candidates transparently (`WorkerRecommendationRanker` weighted 40/40/20), and presents ranked results + component explanations so the customer chooses whom to request a quotation from.
- **(c) Code/Schema Reference:** `api/dss.php`, `includes/classes/SpecificServiceDiscovery.php`, `includes/classes/WorkerRecommendationRanker.php`, `tests/test_dss_scoring54.php`.

#### 9. Dual-Blind Review (7-Day Window)
- **(a) Conceptual Definition:** A mutual feedback protocol in two-sided marketplaces where neither party can view the other's rating or written critique until both submit within a bounded window or the window closes, reducing retaliatory bias.
- **(b) Operational Definition in FixItPro:** After a `specific_quote` booking reaches `completed`, both Customer and Worker have a strict **`7-day`** window (`SpecificQuoteReviewService`) to submit independent reviews; mutual reviews remain masked until both parties submit or the 7-day window expires, and only published non-hidden customer-to-worker reviews enter DSS ranking.
- **(c) Code/Schema Reference:** `includes/classes/SpecificQuoteReviewService.php:155`, `includes/specific_review_panel.php`, `customer/reviews.php`, `worker/reviews.php`, `reviews`.

#### 10. Eligibility-First Filtering
- **(a) Conceptual Definition:** A two-stage retrieval architecture in which hard business, safety, and compliance predicates eliminate ineligible candidates *before* any weighted preference ranking is computed.
- **(b) Operational Definition in FixItPro:** `SpecificServiceDiscovery` requires verified identity (`users.is_verified = 1`), active account (`is_active = 1`), approved specific-service qualification (`worker_specific_service_eligibility`), valid Bacolod service pin, and non-conflicting schedule availability before `WorkerRecommendationRanker::score()` ever runs—meaning ranking weights can never surface an unverified worker.
- **(c) Code/Schema Reference:** `includes/classes/SpecificServiceDiscovery.php`, `db/install.sql:970` (`worker_specific_service_eligibility` view).

#### 11. Geofencing (Point-in-Polygon)
- **(a) Conceptual Definition:** A spatial boundary enforcement technique that determines whether a geographic latitude/longitude point lies inside or outside a defined multi-vertex polygon representing an authorized operating territory.
- **(b) Operational Definition in FixItPro:** FixItPro enforces two geofences: (1) a citywide Bacolod City GeoJSON polygon boundary checked via `isWithinBacolodBoundary($lat, $lng)` on discovery, customer addresses, and worker service pins (blocking outside cities like Talisay), and (2) the `30.0 m` radial arrival geofence around the customer's booking pin.
- **(c) Code/Schema Reference:** `includes/service_area.php:27` (`isWithinBacolodBoundary()`), `assets/js/service_area.js`, `includes/classes/ArrivalPolicy.php`, `api/geofence.php`.

#### 12. Governed Cancellation Case
- **(a) Conceptual Definition:** A structured dispute and audit workflow used when a contract cancellation or mid-work termination occurs after commitment/travel, requiring evidence, counterparty reply opportunities, and formal resolution rather than silent one-click deletion.
- **(b) Operational Definition in FixItPro:** Post-travel cancellations and mid-job `request_early_termination` requests open a `booking_cancellation_cases` record (`pending_counterparty` with a 24-hour reply deadline, `pending_admin` upon dispute/escalation, `withdrawn`, or `resolved` as `cancelled` / `ended_early` / `rejected`), enforced by a unique generated column (`uq_booking_open_cancellation`) and immutable `booking_cancellation_events`.
- **(c) Code/Schema Reference:** `includes/classes/BookingCancellation.php`, `includes/classes/BookingCancellationActions.php`, `includes/booking_cancellation_view.php`, `api/booking.php`, `booking_cancellation_cases`, `booking_cancellation_events`.

#### 13. Haversine Great-Circle Distance
- **(a) Conceptual Definition:** A spherical trigonometry formula computing the shortest surface distance between two latitude/longitude points on a sphere of radius *R* (`R = 6,371 km` for Earth), avoiding flat-grid projection distortion.
- **(b) Operational Definition in FixItPro:** Used in two places: (1) `bacolodDistanceKm()` / `AppointmentValidator` compute kilometer distance (`earthRadiusKm = 6371.0`) between customer pin and worker `service_lat`/`service_lng` for DSS proximity scoring, and (2) `ArrivalPolicy::distance()` computes exact meter distance (`6,371,000 m`) between worker GPS fixes and booking coordinates for 30 m arrival checks.
- **(c) Code/Schema Reference:** `includes/classes/ArrivalPolicy.php:49`, `includes/classes/AppointmentValidator.php:152-156`, `includes/service_area.php`.

#### 14. Itemized Completion Report
- **(a) Conceptual Definition:** A structured close-out deliverable breaking down each contracted line item's execution status, actual charges, notes, and photographic verification before final customer sign-off.
- **(b) Operational Definition in FixItPro:** After starting work (`in_progress`), the worker must submit `submit_completion_report` via `worker/dashboard.php` specifying per-service outcomes (`service_outcomes`), completion notes, and a mandatory proof photo (`proof_image`), setting `booking_travel_authorizations.completion_status = 'submitted'` for customer confirmation (`confirmed`) or defect dispute (`disputed`).
- **(c) Code/Schema Reference:** `worker/dashboard.php`, `customer/tracking.php`, `api/booking.php`, `includes/classes/SpecificQuoteTravelService.php`, `booking_travel_authorizations`.

#### 15. Manual Arrival Fallback
- **(a) Conceptual Definition:** A documented contingency workflow allowing operational continuity when hardware sensors (such as browser GPS) fail or are denied, substituting human counterparty attestation and audit logging instead of fabricating telemetry.
- **(b) Operational Definition in FixItPro:** When browser geolocation returns an error (`GeolocationPositionError`) or inaccurate fix (`> 50 m`), the worker submits `request_manual_arrival` with GPS failure details stored in `booking_arrival_requests`; the booking reaches `arrived` (`arrival_method = 'manual'`) only after explicit customer confirmation, with zero fabricated coordinates written (`arrival_lat = NULL`).
- **(c) Code/Schema Reference:** `api/booking.php`, `worker/dashboard.php`, `customer/tracking.php`, `includes/classes/SpecificQuoteTravelService.php`, `booking_arrival_requests`.

#### 16. Mutual Safety Confirmation
- **(a) Conceptual Definition:** A bilateral pre-work checkpoint requiring both provider and client to independently confirm safe physical conditions before hazardous or in-home labor commences.
- **(b) Operational Definition in FixItPro:** After a booking reaches `arrived`, `SpecificQuoteTravelService` blocks transitioning to `in_progress` (`Start Work`) until both customer (`acknowledge_customer_safety`) and worker (`acknowledge_worker_safety`) submit independent acknowledgments, setting `safety_verified_at` on `booking_travel_authorizations`.
- **(c) Code/Schema Reference:** `worker/dashboard.php`, `customer/tracking.php`, `api/booking.php`, `includes/classes/SpecificQuoteTravelService.php:740-790`, `booking_travel_authorizations`.

#### 17. On-Site Variation
- **(a) Conceptual Definition:** A controlled change-order mechanism permitting price or scope adjustments when physical inspection at the job site reveals work materially different from the pre-visit estimate.
- **(b) Operational Definition in FixItPro:** Implemented via `QuotationRequestService::reviseOffer()` and `ScopeReviewService`, creating a newly numbered quotation version (`booking_quotations`) with updated labor/materials/notes that preserves earlier accepted or superseded versions and requires customer acceptance before taking effect.
- **(c) Code/Schema Reference:** `quotation_requests.php`, `includes/classes/QuotationRequestService.php:342`, `includes/classes/ScopeReviewService.php`, `booking_quotations`, `booking_quotation_services`.

#### 18. Pakyawan / Per-Job Pricing
- **(a) Conceptual Definition:** A Philippine labor contracting convention where a task is priced as a fixed total package (`per Job` / `Pakyawan`) or fixed unit rate agreed upfront rather than open-ended hourly billing.
- **(b) Operational Definition in FixItPro:** All active `specific_quote` services prohibit hourly timers in the UI and instead require workers to quote fixed itemized labor amounts (`per Job` or catalog unit) constrained within `[reference_price_lower, reference_price_upper]` plus itemized materials before acceptance (`tabular-nums` peso display).
- **(c) Code/Schema Reference:** `quotation_requests.php`, `includes/classes/QuotationRequestService.php`, `includes/classes/BookingPricing.php`, `service_catalog.reference_price_unit`, `booking_quotations`.

#### 19. Proximity Normalization Scale
- **(a) Conceptual Definition:** A linear scaling horizon mapping continuous spatial distances into a dimensionless $[0, 1]$ score so proximity can be combined mathematically with ratings and availability.
- **(b) Operational Definition in FixItPro:** `SpecificServiceDiscovery` passes `cityCoverageKm = 25.0` km into `WorkerRecommendationRanker::score()`, evaluating $P = 1.0 - \min(d_{\text{km}} / 25.0,\; 1.0)$, so `0 km` scores `1.0` and distances $\ge 25\text{ km}$ floor at `0.0`.
- **(c) Code/Schema Reference:** `includes/classes/SpecificServiceDiscovery.php:72`, `includes/classes/WorkerRecommendationRanker.php:28`, `tests/test_dss_scoring54.php:10`.

#### 20. Public Service-Area Pin
- **(a) Conceptual Definition:** A designated, publicly shareable coordinate representing a mobile provider's operating base or service hub, decoupled from their confidential residential street address.
- **(b) Operational Definition in FixItPro:** Stored as `worker_profiles.service_lat` and `service_lng` inside the Bacolod City boundary (`isWithinBacolodBoundary()`), used exclusively by Haversine distance calculation in `SpecificServiceDiscovery` and customer discovery maps so workers' private home locations are protected.
- **(c) Code/Schema Reference:** `worker/profile.php`, `includes/classes/AppointmentValidator.php:165`, `includes/classes/SpecificServiceDiscovery.php:71`, `worker_profiles` (`service_lat`, `service_lng`).

#### 21. Schedule Availability Scoring
- **(a) Conceptual Definition:** The quantitative encoding of a provider's readiness and calendar status into the DSS composite score so responsive, open-calendar workers rank above offline or conflicted peers.
- **(b) Operational Definition in FixItPro:** Inside `WorkerRecommendationRanker::score()`, `availabilityWeight = 0.20` multiplies an availability indicator $A$: for same-day requests (`!isFutureAppointment`), $A = 1.0$ if `is_available && !isBusy` else `0.0`; for future appointments, $A = 1.0$ if `!isBusy` else `0.0` (so an offline toggle today does not penalize future scheduled availability).
- **(c) Code/Schema Reference:** `includes/classes/WorkerRecommendationRanker.php:29-33`, `includes/classes/SpecificServiceDiscovery.php:72`, `tests/test_dss_scoring54.php:6-10`.

#### 22. Specific-Quote Workflow (Cutover Model)
- **(a) Conceptual Definition:** A platform operating mode in which a previously supported legacy transaction workflow is switched off in favor of a stricter, itemized pre-commitment quotation lifecycle enforced across database and API layers.
- **(b) Operational Definition in FixItPro:** Activated by `SPECIFIC_QUOTE_CUTOVER_ENABLED = true` in `includes/config.local.php`, blocking `legacy_hourly` booking creation (`BookingService::create` throws `403` / `customer/book.php` redirects) and routing all bookings through `quotation_pending` -> `offered` -> `accepted` -> travel -> mutual arrival -> mutual safety -> `in_progress` -> itemized completion -> settlement -> 7-day dual-blind review.
- **(c) Code/Schema Reference:** `includes/config.local.php:37`, `includes/classes/BookingService.php:371,514`, `includes/booking_model.php`, `api/booking.php`, `db/install.sql:1044` (`ck_3a_model`).

#### 23. TESDA National Certificate (NC) / PRC License
- **(a) Conceptual Definition:** Philippine government-issued competency credentials awarded by the Technical Education and Skills Development Authority (TESDA) for skilled trades or the Professional Regulation Commission (PRC) for regulated professions.
- **(b) Operational Definition in FixItPro:** Category-specific trade credentials (`worker_certifications` / `worker_specific_service_credentials`) required depending on `service_catalog.qualification_class`; uploaded privately by workers in `worker/verification.php` and audited by Administrators in `admin/verifications.php` before enabling regulated service categories. *(Optional `CAPSTONE_DEMO_TESDA_ELIGIBILITY_ENABLED` defaults to `false` in `includes/config.php`.)*
- **(c) Code/Schema Reference:** `worker/verification.php`, `admin/verifications.php`, `api/worker_credentials.php`, `includes/classes/WorkerCategoryEligibilityService.php`, `worker_certifications`, `worker_specific_service_credentials`, `service_catalog.qualification_class`.

#### 24. Travel Buffer & Lead Time
- **(a) Conceptual Definition:** Minimum temporal safeguards preventing overlapping dispatch commitments (`travel buffer`) and giving providers sufficient preparation notice before an appointment (`lead time`).
- **(b) Operational Definition in FixItPro:** `AppointmentValidator` enforces `BOOKING_MIN_LEAD_HOURS = 1` hour notice on same-day online bookings, defaults jobs to `BOOKING_ESTIMATED_DURATION_MINUTES = 120` minutes (`q.estimated_duration_minutes` when quoted), and checks interval overlap using `travel_buffer_minutes` (`BOOKING_TRAVEL_BUFFER_MINUTES = 0` default) around active `accepted`, `arrived`, and `in_progress` bookings.
- **(c) Code/Schema Reference:** `includes/config.php:188-191`, `includes/classes/AppointmentValidator.php:181,458-461,556-597`.

#### 25. Weighted Composite Score
- **(a) Conceptual Definition:** A linear multi-attribute utility function combining heterogeneous normalized criteria via fixed non-negative weights summing to 1.0 to yield a single comparable ranking index.
- **(b) Operational Definition in FixItPro:** Computed in `WorkerRecommendationRanker::score()` as:
  $$\text{Score} = (0.40 \times R_{\text{norm}}) + (0.40 \times P_{\text{norm}}) + (0.20 \times A)$$
  combining Bayesian rating (`40%`), Haversine proximity (`40%`), and schedule availability (`20%`).
- **(c) Code/Schema Reference:** `includes/config.php:104-106`, `includes/classes/WorkerRecommendationRanker.php:30-32`, `api/dss.php:7`.

---

### Section B — Software Architecture, Security & Database Terms (25 Terms)

#### 1. ACID Transaction
- **(a) Conceptual Definition:** A database execution guarantee ensuring **Atomicity** (all-or-nothing commit), **Consistency** (constraints remain valid), **Isolation** (concurrent transactions do not corrupt intermediate reads), and **Durability** (committed changes survive crashes).
- **(b) Operational Definition in FixItPro:** Booking creation, quotation acceptance, travel/arrival progression, cash acknowledgment, and admin adjudication run inside InnoDB explicit transactions (`$pdo->beginTransaction()` / `commit()` / `rollBack()`, wrapped via `atomically()` helpers) so status updates, history rows, and outbox notifications never commit partially.
- **(c) Code/Schema Reference:** `includes/classes/BookingService.php` (`atomically()`), `includes/classes/QuotationRequestService.php`, `includes/classes/SpecificQuoteTravelService.php`.

#### 2. Asynchronous Outbox Pattern (`booking_notification_outbox`)
- **(a) Conceptual Definition:** A distributed reliability pattern where outbound notifications or messages are written atomically into a local database outbox table alongside domain mutations and delivered asynchronously afterward, avoiding slow external SMTP latency inside DB locks.
- **(b) Operational Definition in FixItPro:** Governed cancellation events and admin actions enqueue email/notification payloads inside `booking_notification_outbox` within the active ACID transaction (`BookingCancellation::enqueue()`) and flush delivery afterward (`deliverBookingNotificationOutbox($pdo)`) without holding row locks across Google SMTP TLS handshakes.
- **(c) Code/Schema Reference:** `includes/classes/BookingService.php:70-71`, `includes/classes/BookingCancellation.php`, `api/booking.php:376-378`, `booking_notification_outbox`.

#### 3. CHECK Constraint (`ck_3a_model`)
- **(a) Conceptual Definition:** A declarative relational database integrity rule evaluated by the storage engine on every `INSERT` and `UPDATE` to reject logically invalid column combinations regardless of which application script wrote the row.
- **(b) Operational Definition in FixItPro:** `bookings` enforces `ck_3a_model` (`db/install.sql:1044`) ensuring `booking_model` is strictly `'legacy_hourly'` or `'specific_quote'` and tying `specific_quote` invariants (`accepted_quotation_id`, hourly column nulling), while `service_catalog` enforces `reference_status` / price-range consistency (`db/install.sql:915-918`).
- **(c) Code/Schema Reference:** `db/install.sql:915-918,1044,1077`, `bookings`, `service_catalog`, `booking_quotations`.

#### 4. Client-Server Four-Tier Architecture
- **(a) Conceptual Definition:** A modular separation of software responsibilities across distinct presentation, HTTP gateway/controller, domain business-logic, and persistence/external-infrastructure tiers to improve maintainability and security.
- **(b) Operational Definition in FixItPro:** Structured into: (1) Browser Presentation (`customer/`, `worker/`, `admin/`, `assets/js/`), (2) Apache + PHP API/Page Controllers (`api/*.php`, root/portal PHP), (3) Domain Services & CLI Workers (`includes/classes/*.php`, `cron/*.php`), and (4) Persistence & Local/External Services (`MariaDB :3307`, local Tesseract OCR CLI, OpenStreetMap/Nominatim, PHPMailer/SMTP).
- **(c) Code/Schema Reference:** Project directory hierarchy (`customer/`, `worker/`, `admin/`, `api/`, `includes/classes/`, `cron/`, `db/install.sql`).

#### 5. Composite Foreign Key
- **(a) Conceptual Definition:** A multi-column referential constraint where two or more columns together reference a matching unique/primary composite key in a parent table, proving not just row existence but cross-column relational consistency (e.g., matching both parent ID and tenant/booking ID).
- **(b) Operational Definition in FixItPro:** FixItPro defines **10 composite foreign-key constraints** (`verified_schema.json`), such as `fk_3a_accepted_quote (accepted_quotation_id, id -> booking_quotations)`, `fk_3a_quote_owner (booking_id, customer_id, worker_id, booking_model -> bookings)`, and `fk_3a_item_requested (booking_id, service_id -> booking_requested_services)`, preventing cross-booking quote spoofing at the DB engine level.
- **(c) Code/Schema Reference:** `docs/academic/FixItPro_Documentation_Update/FixItPro_Figures_Source/verified_schema.json`, `db/install.sql` (`bookings`, `booking_quotations`, `booking_quotation_items`, `booking_quotation_services`).

#### 6. Database Lease Lock (`system_jobs`)
- **(a) Conceptual Definition:** A lightweight coordination table mechanism using mutually exclusive row locks or expiring token leases (`lock_token`, `locked_until`) so concurrent cron runs or parallel API requests cannot double-execute singleton jobs or race during booking mutations.
- **(b) Operational Definition in FixItPro:** `system_jobs` is used both by `includes/booking_maintenance.php` (`lock_token`, `locked_until`, `last_run_at`) for cron lease coordination and by `BookingService`, `QuotationRequestService`, and `SpecificQuoteTravelService` via `SELECT job_key FROM system_jobs WHERE job_key=? FOR UPDATE` as a serialized mutex per operation class.
- **(c) Code/Schema Reference:** `includes/booking_maintenance.php:173-200`, `includes/classes/BookingService.php:108-110`, `includes/classes/QuotationRequestService.php:19-20`, `includes/classes/SpecificQuoteTravelService.php:128-129`, `system_jobs`.

#### 7. Derived SQL View (`worker_specific_service_eligibility`)
- **(a) Conceptual Definition:** A named virtual table defined by a stored `SELECT` query (`SQL SECURITY INVOKER`) that encapsulates complex multi-table eligibility joins so downstream queries consume a single verified source of truth.
- **(b) Operational Definition in FixItPro:** Defined in `db/install.sql:970` as `worker_specific_service_eligibility`, joining active verified workers, approved trade credentials (`worker_certifications` / category eligibility), and `worker_specific_services` with `service_catalog` so `SpecificServiceDiscovery` and quotation creation enforce identical qualification rules.
- **(c) Code/Schema Reference:** `db/install.sql:970`, `includes/classes/SpecificServiceDiscovery.php`, `verified_schema.json` (`views: ["worker_specific_service_eligibility"]`).

#### 8. Endpoint / RESTful JSON Polling
- **(a) Conceptual Definition:** HTTP-accessible server routes that exchange structured JSON state on a timed interval (`polling`) rather than requiring persistent WebSocket server infrastructure.
- **(b) Operational Definition in FixItPro:** FixItPro exposes dedicated JSON API endpoints under `api/`—including `api/dss.php`, `api/geofence.php`, `api/booking_status.php`, `api/worker_dispatch.php`, `api/chat.php`, `api/notify.php`, and `api/reverse_geocode.php`—polled on controlled intervals (`4 s` worker GPS upload, `3 s` customer location poll, `15 s` booking status poll) with exponential backoff on network failure up to `60 s`.
- **(c) Code/Schema Reference:** `api/*.php`, `assets/js/worker_location.js`, `assets/js/customer_tracking.js`.

#### 9. Entity-Relationship Diagram (ERD)
- **(a) Conceptual Definition:** A formal data-modeling schematic depicting database entities (tables), attributes (columns), primary/foreign keys, and cardinality relationships across a system's schema.
- **(b) Operational Definition in FixItPro:** Models the normalized relational schema across all **47 InnoDB base tables** (`users` <-> `worker_profiles` <-> `bookings` <-> `booking_quotations` / `booking_travel_authorizations` / `booking_settlements` / `booking_payment_acknowledgments` / `booking_cancellation_cases` / `reviews` / `admin_audit_log`) verified against live MySQL metadata in `verified_schema.json`.
- **(c) Code/Schema Reference:** `db/install.sql`, `docs/academic/FixItPro_Documentation_Update/FixItPro_Figures_Source/verified_schema.json`.

#### 10. Four-State Finite State Machine
- **(a) Conceptual Definition:** A behavioral model having exactly four mutually exclusive lifecycle states and deterministic transition rules governing how an entity progresses or resolves.
- **(b) Operational Definition in FixItPro:** Exemplified in two critical governance sub-machines alongside the 13-state `bookings.status` machine: (1) `booking_payment_acknowledgments.status` (`pending_customer`, `not_received`, `confirmed`, `disputed`), and (2) `booking_cancellation_cases.state` (`pending_counterparty`, `pending_admin`, `resolved`, `withdrawn`).
- **(c) Code/Schema Reference:** `db/install.sql:764,836`, `includes/classes/PaymentAcknowledgmentService.php`, `includes/classes/BookingCancellationActions.php`, `includes/classes/BookingStateMachine.php`.

#### 11. Idempotency
- **(a) Conceptual Definition:** An API and background-job property where repeating the exact same request or job execution multiple times produces the same final state as executing it once, preventing duplicate charges, notifications, or rows on network retries.
- **(b) Operational Definition in FixItPro:** Achieved via `request_key` + SHA-256 `fingerprint` replay verification in `booking_cancellation_events` (`BookingCancellationActions.php:49-58`), `notifications.dedupe_key` (`ON DUPLICATE KEY UPDATE id=id` / `INSERT IGNORE`), optimistic `version` tokens on payment acknowledgments, and repeatable cron expiration in `cron/expire_bookings.php` & `cron/booking_sla.php`.
- **(c) Code/Schema Reference:** `includes/classes/BookingCancellationActions.php:49-58`, `includes/classes/BookingService.php:63-75`, `includes/classes/PaymentAcknowledgmentService.php`, `cron/expire_bookings.php`.

#### 12. IEEE-754 Double-Precision Floating Point
- **(a) Conceptual Definition:** The standard 64-bit binary floating-point number representation used natively by PHP `float` and JavaScript `Number` (`~15–17` significant decimal digits), where exact equality checks require tolerances or fixed-precision decimal storage for currency.
- **(b) Operational Definition in FixItPro:** Used for geographic coordinates, Haversine distance (`6371.0`), GPS accuracy (`50.0`), and DSS composite scores (`WorkerRecommendationRanker::score()` tested across 1,170 cases in `test_dss_scoring54.php`), whereas all Philippine Peso prices and settlement amounts are persisted in MySQL as fixed-point `DECIMAL(10,2)` to prevent binary rounding drift.
- **(c) Code/Schema Reference:** `includes/classes/WorkerRecommendationRanker.php`, `tests/test_dss_scoring54.php`, `db/install.sql` (`DECIMAL(10,2)` monetary columns).

#### 13. InnoDB Referential Integrity (89 FKs)
- **(a) Conceptual Definition:** Storage-engine enforcement of parent-child foreign-key relationships (`ON DELETE` / `ON UPDATE`) guaranteeing no orphan child record can reference a nonexistent parent row.
- **(b) Operational Definition in FixItPro:** Across **47 InnoDB base tables** (`CHARSET=utf8mb4`), FixItPro enforces **89 foreign-key constraints** (`101` FK column rows in `verified_schema.json`) linking every booking, quotation item, travel log, payment event, review, and audit record back to verified users and parent transactions.
- **(c) Code/Schema Reference:** `db/install.sql`, `docs/academic/FixItPro_Documentation_Update/FixItPro_Figures_Source/verified_schema.json` (`summary.foreign_key_constraints = 89`).

#### 14. Multi-Page Application (MPA)
- **(a) Conceptual Definition:** A traditional web architecture where each URL route is rendered server-side as a distinct HTML document with full document navigation, augmented where needed by targeted AJAX/fetch widgets.
- **(b) Operational Definition in FixItPro:** Customer (`customer/*.php`), Worker (`worker/*.php`), and Admin (`admin/*.php`) portals are server-rendered PHP pages sharing `includes/header.php`, `includes/sidebar.php`, and `includes/footer.php`, enhanced progressively by `assets/js/shell_navigation.js`, `phase6_forms.js`, and JSON polling modules (`customer_tracking.js`, `worker_location.js`, `specific_discovery.js`).
- **(c) Code/Schema Reference:** `includes/header.php`, `includes/sidebar.php`, `assets/js/shell_navigation.js`, `assets/js/app.js`.

#### 15. On-Premise Optical Character Recognition (Tesseract OCR)
- **(a) Conceptual Definition:** Automated image-to-text extraction executed locally on the application host rather than uploading sensitive identity images to external third-party cloud APIs.
- **(b) Operational Definition in FixItPro:** When a worker uploads a government ID in `worker/verification.php`, `cron/worker_identity_ocr.php` and `includes/worker_identity_ocr.php` invoke the local Tesseract CLI binary (`--worker-id` targeted or batch queued), storing extracted precheck signals in `worker_identity_prechecks` as **advisory guidance** for human admin review—with zero third-party ID cloud transmission.
- **(c) Code/Schema Reference:** `cron/worker_identity_ocr.php`, `cron/monitor_identity_queue.php`, `includes/worker_identity_ocr.php`, `includes/worker_identity_precheck.php`, `worker_identity_prechecks`, `worker_identity_precheck_events`.

#### 16. PDO Prepared Statements
- **(a) Conceptual Definition:** Parameterized SQL execution via PHP Data Objects (PDO) where query structure and user-supplied values are transmitted separately to the database engine, structurally eliminating SQL injection vulnerabilities.
- **(b) Operational Definition in FixItPro:** All application database access in `includes/db.php`, `api/*.php`, and `includes/classes/*.php` uses `PDO` prepared statements (`$pdo->prepare(...)` + `execute([...])`) rather than string-interpolated user input.
- **(c) Code/Schema Reference:** `includes/db.php`, `includes/classes/BookingService.php`, `includes/classes/QuotationRequestService.php`, `api/*.php`.

#### 17. Pessimistic Row Locking (`SELECT ... FOR UPDATE`)
- **(a) Conceptual Definition:** A concurrency control strategy that acquires exclusive write locks on database rows at read time inside a transaction, forcing competing transactions to wait until commit/rollback so double-booking or race conditions cannot occur.
- **(b) Operational Definition in FixItPro:** `BookingService::lockBookingForUpdate()` acquires locks in a fixed deterministic order—first `worker_profiles WHERE user_id=? FOR UPDATE`, then `bookings WHERE id=? FOR UPDATE`—matching `AppointmentValidator` and `QuotationRequestService` so two concurrent quote acceptances or arrivals for the same worker serialize cleanly without deadlocks or double-booked slots.
- **(c) Code/Schema Reference:** `includes/classes/BookingService.php:1299-1316`, `includes/classes/ActiveJobPolicy.php:35-38`, `includes/classes/QuotationRequestService.php:456`.

#### 18. Private Document Proxy (`serve_document.php`)
- **(a) Conceptual Definition:** A server-side access-controlled file-streaming endpoint that stores sensitive user uploads outside the public webroot and streams them only after authenticating the requester's role and ownership.
- **(b) Operational Definition in FixItPro:** Sensitive documents reside in `PRIVATE_STORAGE_PATH` (`../fixitpro_private_storage` outside htdocs) or protected storage paths and are served exclusively via `GET /api/serve_document.php?type=verification|certification|proof|job|complaint|portfolio|worker_id_doc&id=X`, returning HTTP `401`/`302`/`403` to unauthenticated or unauthorized users.
- **(c) Code/Schema Reference:** `api/serve_document.php`, `includes/config.php:11`, `includes/upload_helper.php`.

#### 19. Ray-Casting Algorithm
- **(a) Conceptual Definition:** A computational geometry point-in-polygon test that counts how many times an imaginary horizontal ray extending from `(lat, lng)` intersects the edges of a closed polygon—an odd count indicates interior containment, even indicates exterior.
- **(b) Operational Definition in FixItPro:** Implemented identically in PHP (`isWithinBacolodBoundary()` in `includes/service_area.php`) and JavaScript (`assets/js/service_area.js`) against the official Bacolod City GeoJSON boundary coordinates so client UI validation and server booking/discovery guards agree identically.
- **(c) Code/Schema Reference:** `includes/service_area.php:27`, `assets/js/service_area.js`, `tests/test_geofence51.php`.

#### 20. Reverse Geocoding (Nominatim)
- **(a) Conceptual Definition:** Converting numeric latitude/longitude GPS coordinates into human-readable street, neighborhood/barangay, and municipality labels using geographic map indexes.
- **(b) Operational Definition in FixItPro:** Handled server-side via `api/reverse_geocode.php` and `PrivateReverseGeocoder` (wrapping OpenStreetMap Nominatim lookup with timeout/failure handling and Bacolod barangay normalization) so customer pin drops in `customer/discover.php` and `customer/profile.php` populate Barangay and Street inputs automatically while remaining user-editable.
- **(c) Code/Schema Reference:** `api/reverse_geocode.php`, `includes/classes/PrivateReverseGeocoder.php`, `assets/js/pin_autofill.js`, `assets/js/profile_address_lookup.js`.

#### 21. Role-Based Access Control (RBAC)
- **(a) Conceptual Definition:** An authorization paradigm restricting system pages, API endpoints, and operations according to a user's assigned functional role rather than ad-hoc per-user permissions.
- **(b) Operational Definition in FixItPro:** Every user holds a single enum role (`ROLE_CUSTOMER`, `ROLE_WORKER`, `ROLE_ADMIN`), verified on every protected page via `requireLogin(ROLE_*)` and enforced per booking action via the `$allowedActions` role map in `api/booking.php:73-78` alongside strict ownership (`customer_id` / `worker_id`) checks.
- **(c) Code/Schema Reference:** `includes/config.php:219-221`, `includes/auth.php:72`, `api/booking.php:73-91`.

#### 22. Schema Migration (`schema_migrations`)
- **(a) Conceptual Definition:** Versioned, forward-tracked database schema evolution records allowing structural updates to be applied reliably and auditable across staging, test, and production instances.
- **(b) Operational Definition in FixItPro:** Tracked in the `schema_migrations` table alongside phase-structured DDL in `db/install.sql` (Phases 2A–5D) so rehearsal scripts and isolated `skilledworker_backupdb_test` checks can verify every table, column, view, and constraint matches release expectations.
- **(c) Code/Schema Reference:** `db/install.sql`, `schema_migrations`, `tests/test_isolated_migration_rehearsal.php`, `tests/test_schema_readiness_validation.php`.

#### 23. Synchronizer CSRF Token
- **(a) Conceptual Definition:** A Cross-Site Request Forgery countermeasure that stores a cryptographically random secret inside the user's server-side session and requires matching submission on every state-mutating request, blocking forged third-party form posts.
- **(b) Operational Definition in FixItPro:** Generated per session in `includes/auth.php` (`csrf()`), embedded as `<input type="hidden" name="csrf_token">` or HTTP header/query parameter, and verified via `verifyCsrf()` (or `verifyCsrfGet()`) across `api/*.php` and portal POST handlers—returning HTTP `403 Invalid CSRF token.` on mismatch.
- **(c) Code/Schema Reference:** `includes/auth.php:294-306`, `api/booking.php:27-32`, `api/geofence.php`, `api/dss.php`.

#### 24. Two-Factor Administrator Email OTP
- **(a) Conceptual Definition:** Multi-factor authentication requiring possession of a second verified channel (temporary 6-digit One-Time Passcode delivered via email) in addition to knowledge of a password before elevating into high-privilege administrative controls.
- **(b) Operational Definition in FixItPro:** After `login.php` validates an Administrator's password (`role === ROLE_ADMIN`), session elevation pauses at `verify_otp.php`, dispatching a 6-digit numeric OTP (`#otp-0`..`#otp-5`) via PHPMailer/SMTP (`DEMO_OTP_OVERRIDE_EMAIL` empty in normal local config); `/admin/*` access remains blocked until verified.
- **(c) Code/Schema Reference:** `login.php`, `verify_otp.php`, `includes/auth.php`, `includes/config.php:213-216`.

#### 25. Web Locks API
- **(a) Conceptual Definition:** A browser concurrency API (`navigator.locks.request()`) enabling multiple tabs of the same origin to elect a single mutex holder so background tasks do not duplicate network uploads or race locally.
- **(b) Operational Definition in FixItPro:** Used in `assets/js/worker_location.js:179-181` with `{ ifAvailable: true }` so only **one visible worker tab** acquires the lock and acts as GPS upload leader every `4 s` (with a `localStorage` lease fallback for browsers without Web Locks), preventing duplicate concurrent `api/geofence.php` updates.
- **(c) Code/Schema Reference:** `assets/js/worker_location.js:1,179-208`.

---

## PART 3: Capstone Defense Quick-Reference Cheat Sheet

### 1. Mathematical DSS Ranking Formulas & Weights
- **Eligibility-First Rule:** Verified (`is_verified=1`), active (`is_active=1`), approved for requested specific services (`worker_specific_service_eligibility`), Bacolod City pin, valid schedule, and zero active conflicting bookings (`ActiveJobPolicy`).
- **Composite Weighted Score** ([WorkerRecommendationRanker.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L12-L33), [includes/config.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L104-L108)):
  $$\text{Score} = (0.40 \times R_{\text{norm}}) + (0.40 \times P_{\text{norm}}) + (0.20 \times A)$$
  - **Rating Weight (`40%`):** `DSS_WEIGHT_RATING = 0.40`
  - **Proximity Weight (`40%`):** `DSS_WEIGHT_PROXIMITY = 0.40`
  - **Availability Weight (`20%`):** `DSS_WEIGHT_AVAILABILITY = 0.20`
- **Bayesian Rating Adjustment:**
  $$R_b = \frac{(v \cdot R) + (m \cdot C)}{v + m}, \quad R_{\text{norm}} = \text{clamp}\!\left(\frac{R_b}{5.0},\; 0,\; 1\right)$$
  - **Smoothing Constant:** `DSS_BAYESIAN_M = 3`
  - **Prior Mean (Cold-Start Baseline):** `DSS_BAYESIAN_PRIOR = 3.5` (normalized `0.70`; UI shows `"No reviews yet"` when $v = 0$)
- **Haversine Distance & Proximity Normalization:**
  $$d = 2R \arcsin\!\sqrt{\sin^2\!\left(\frac{\Delta\phi}{2}\right) + \cos\phi_1\cos\phi_2\sin^2\!\left(\frac{\Delta\lambda}{2}\right)}, \quad P_{\text{norm}} = 1.0 - \min\!\left(\frac{d}{25.0},\; 1.0\right)$$
  - **Earth Radius:** $R = 6,371\text{ km}$ (`6,371,000 m` for arrival; `6371.0 km` for DSS/validation)
  - **City Normalization Scale:** `25.0 km` (`cityCoverageKm`)
- **Supported Discovery Sort Modes (`api/dss.php`):** `recommended`, `rating`, `distance`, `price_low`, `price_high` *(single-service vs. multi-service rules enforced in `SpecificServiceDiscovery`)*.

### 2. GPS, Arrival, Tracking & Scheduling Thresholds

| Parameter | Verified Value | Code / Config Source |
| :--- | :--- | :--- |
| **Specific-Quote Arrival Radius** | **`30.0 m`** | `ArrivalPolicy::specificQuoteRadiusMeters()` |
| **Legacy Geofence Radius** | `100.0 m` (`0.10 km`) | `SHARED_GEOFENCE_RADIUS_METERS` (`config.php`) |
| **Max GPS Accuracy for Arrival** | **`<= 50.0 m`** | `MAX_ARRIVAL_ACCURACY_METERS` (`config.php`) |
| **Max GPS Fix Age** | **`<= 60 s`** (`60,000 ms`) | `worker_location.js`, `customer_tracking.js`, `ArrivalPolicy` |
| **Worker GPS Upload Interval** | **`4 s`** (`4,000 ms`, Web Locks single-tab leader, backoff to `60 s`) | `assets/js/worker_location.js:16,171,181` |
| **Customer Map Poll Intervals** | **`3 s`** location (`3,000 ms`) / **`15 s`** status (`15,000 ms`) | `assets/js/customer_tracking.js:9,31` |
| **Map Marker Animation Glide** | **`750 ms`** (`requestAnimationFrame`, clamped `250–1200 ms`) | `assets/js/map_controller.js:143,157` |
| **Same-Day Minimum Lead Time** | **`1 hour`** | `BOOKING_MIN_LEAD_HOURS = 1` (`config.php`) |
| **Time Slot Granularity & Hours** | **`30-minute`** slots (`08:00`–`22:00` worker calendar support) | `AppointmentValidator::STANDARD_SLOTS` (`worker/calendar.php`) |
| **Default Job Duration / Request Expiry** | **`120 min`** (`2 hrs`) / **`24 hrs`** expiry (`BOOKING_REQUEST_EXPIRY_HOURS`) | `includes/config.php:188,192` |
| **Post-Completion Review Window** | **`7 days`** (dual-blind visibility) | `SpecificQuoteReviewService.php:155` |
| **Login Rate-Limit Lockout** | **`5` attempts / `10` minutes** | `MAX_LOGIN_ATTEMPTS = 5`, `LOGIN_LOCKOUT_MINUTES = 10` |
| **Admin Dispute Restriction Period** | **`30 days`** (explicit admin action upon 3 upheld complaints) | `CUSTOMER_DISPUTE_RESTRICTION_DAYS = 30` (`config.php`) |

### 3. Verified Database & Automated Test Metrics

| Metric | Verified Count / State | Verification Source |
| :--- | :--- | :--- |
| **Cutover Mode** | `SPECIFIC_QUOTE_CUTOVER_ENABLED = true` | `includes/config.local.php:37` |
| **Database Objects (`skilledworker_backupdb`)** | **`47`** InnoDB base tables + **`1`** SQL view (`worker_specific_service_eligibility`) = **`48`** total | `verified_schema.json` |
| **Foreign-Key Constraints** | **`89`** FK constraints (**`101`** FK column rows, **`10`** composite FKs) | `verified_schema.json` |
| **Booking Lifecycle Statuses** | **`13`** `bookings.status` ENUM states | `db/install.sql:1031` |
| **Service Catalog Scope** | **`8`** active categories; **`25`** bookable services (`53` catalog rows total) | `categories`, `service_catalog` |
| **Release-Filter Verification Suite** | **`506`** checks passing | `php tests/test_release_filter.php` |
| **Pure DSS Scoring & Sorting Suite** | **`1,170`** checks passing | `php tests/test_dss_scoring54.php` |
