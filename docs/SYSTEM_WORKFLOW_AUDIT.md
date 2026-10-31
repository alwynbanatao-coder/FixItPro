# FixItPro / Skilledworkers — System Workflow Audit

> Historical source audit. Follow-up changes are described in the current source and README; findings below retain their original audit context.

**Audit type:** Source-only workflow and integrity audit; no application fixes made  
**Workspace:** `C:\xampp\htdocs\Skilledworkers2`  
**Inspected version:** Local workspace snapshot. The directory was not a Git repository, so no commit, branch, or reproducible revision could be identified.  

## A. Scope, assumptions, and limitations

### Scope

The review traced representative end-to-end paths through PHP entry pages, `api/` handlers, shared classes/helpers, JavaScript callers, SQL schemas/migrations, upload access-control files, and configuration examples. Relevant paths include:

- Authentication and account verification: `register.php`, `verify_otp.php`, `verify-email.php`, `resend-verification.php`, `login.php`, `google_login.php`, `forgot-password.php`, `reset-password.php`, `includes/auth.php`, `includes/mailer.php`.
- Discovery and booking: `index.php`, `customer/worker_profile.php`, `customer/book.php`, `customer/includes/book_helpers.php`, `assets/js/booking.js`, `api/dss.php`, `api/worker_slots.php`, `api/booking.php`, `includes/classes/BookingService.php`, `includes/classes/AppointmentValidator.php`.
- Worker and administrator paths: `worker/profile.php`, `worker/verification.php`, `worker/calendar.php`, `worker/dashboard.php` (canonical job controls; `worker/navigate.php` is a compatibility redirect), `worker/reports.php`, `admin/users.php`, `admin/categories.php`, `admin/verifications.php`, `admin/bookings.php`, `admin/complaints.php`, `admin/dashboard.php`.
- Supporting state and infrastructure: `api/geofence.php`, `api/complaints.php`, `api/chat.php`, `api/serve_document.php`, `customer/history.php`, `customer/tracking.php`, `customer/reviews.php`, `db/schema_reconciled.sql`, `db/skilledworkers.sql`, `db/migration_*.sql`, `.htaccess` files, upload helper, and tests inspected as source.

Line references below refer to the inspected workspace snapshot; they may move if files change.

### Assumptions and boundaries

- Source behavior is described as implemented, not as intended by comments, product prose, or UI labels. Where current behavior depends on production server configuration, actual database version, mail delivery, external OAuth responses, or business policy, that dependency is stated.
- No database was connected or inspected. The active database schema, contents, role assignments, persisted booking states, and production values are unknown.
- No HTTP requests, browsers, PHP scripts, migrations, tests, cron jobs, cleanup utilities, or SQL statements were executed. This honors the audit-only restriction against running potentially write-capable code. No test is claimed to have passed.
- Runtime behavior of SMTP, Google OAuth, Apache/Nginx, filesystem permissions, and external map services was not verified. No deployment-specific Nginx configuration was found in the reviewed paths.
- Seed data in a SQL file is discussed only in redacted form; credentials, tokens, OTPs, and personal data are intentionally omitted.

## B. Actual workflows from the implementation

### Customer

| Workflow | Entry/UI | Handler/service and data path | Resulting state / observed behavior |
|---|---|---|---|
| Register and verify | `register.php` | POST validates CSRF and a minimum eight-character password, stores a pending registration in session and sends a short-lived OTP. `verify_otp.php` checks the session OTP and creates `users`; for workers it also creates `worker_profiles` and a pending government-ID row. It then creates a separate 24-hour email-verification token. | OTP completion creates and logs in the account; it does **not** finish email verification. Email verification is a second link-based step (`verify-email.php`). Registration record/profile/document writes are not shown as one transaction. |
| Login and reset | `login.php`, `google_login.php` | Password login checks the password and account, uses login-attempt tracking and usually a session OTP; trusted-device behavior is available for non-admin roles. Reset emails use one-time hashed tokens with a 30-minute expiry; reset consumes unused tokens after password update. | Reset returns the user to login. No session-revocation step on password reset was found. Registration requires 8 characters while reset form/server validation permits a shorter minimum (6); review `register.php:35-53`, `reset-password.php:17-42,84-90`. |
| Discover workers | `index.php`, `customer/book.php`, `customer/worker_profile.php` | Public `api/dss.php` filters active, verified, email-verified workers and categories; computes quality, distance, availability; returns worker cards, phone only for logged-in users, and map coordinates. | Guest discovery is supported and worker selection can be preserved across sign-in. The API returns a precise live GPS location when one is fresh and the worker is online; exact-location access is not booking-specific there. |
| Select slot and submit booking | `customer/book.php`, `customer/includes/book_helpers.php`, `assets/js/booking.js` | Slot listing calls `api/worker_slots.php`; submission posts `confirm_booking` to the PHP helper, which calls `BookingService::createBooking()`. The service checks customer restriction, worker eligibility, offline/advance policy, city boundary, category, schedule, radius, and conflicts using `AppointmentValidator`; it stores `bookings`, history and notifications. | A new request is `pending`; worker and customer IDs in `bookings` are `users.id`. `worker_services`, schedules, unavailable dates, verifications, certificates and portfolio use `worker_profiles.id`. Service code does translate between these ID domains in the traced validator and profile paths; keep that distinction explicit. |
| Reschedule, cancel, tracking, chat | `customer/history.php`, `customer/tracking.php`, `chat.php` | `api/booking.php` permits an owning customer to cancel or accept/reject a worker proposal. `api/geofence.php` checks booking participant authorization for location GET; `api/chat.php` checks booking participation. | Reschedule acceptance changes the appointment to the proposed time and `accepted`; rejection cancels. Tracking is limited by booking/time and fresh-location checks in its dedicated path. Chat is booking-participant scoped. |
| Completion, billing, review, complaint | `customer/history.php`, `customer/reviews.php`, complaint UI | Worker completion is handled by `BookingService::complete()`. Customer review checks an owned completed booking and the schema has one review per booking. Complaints post to `api/complaints.php`; admin resolves them in `admin/complaints.php`. | The booking total is an invoice/calculated value, not evidence of collected cash. No payment-confirmation or cash-settlement record/state was found. Complaint filing creates a case; worker ghosting reports also cancel the booking immediately before adjudication (finding F-05). |

### Worker

| Workflow | Entry/UI | Handler/service and data path | Resulting state / observed behavior |
|---|---|---|---|
| Registration and vetting | `register.php`, `worker/verification.php`, `admin/verifications.php` | Registration may create a basic profile and initial ID row. Worker verification page submits government ID and category certificates through `handleSecureUpload()`, storing pending rows keyed by profile ID. Admin queue approves/rejects rows and updates verification/account indicators. | Worker has separate email verification and administrator verification gates. Secure upload helper checks MIME, extension, size, and randomizes filenames. Pending status and ownership are enforced for document display through the serving endpoint; direct web-root paths remain a separate concern (F-04). |
| Services, rate, location, schedule, availability | `worker/profile.php`, `worker/calendar.php` | Profile saves skills, rate, radius, experience and coverage coordinates; calendar updates weekly `worker_schedule`, availability, and bio. | Offline advance booking is governed by `accepts_advance_booking`, and offline bookings must be for tomorrow or later. Schedule is profile-ID keyed. The profile handler performs some writes before optional password validation and replaces the services list without a wrapping transaction (F-12). |
| Accept, decline, propose | `worker/dashboard.php`, `api/booking.php`, `BookingService` | Owner check uses `bookings.worker_id = users.id`; accepted/declined/proposed actions are status-checked by service methods and record history/notifications. Proposal validation reuses the shared appointment validator. | Accept => `accepted`; decline => `declined`; propose => `reschedule_requested` with original `scheduled_at` retained as a reservation until accepted or expired. |
| Travel, arrival, start, finish | `worker/dashboard.php`, `api/geofence.php`, `api/booking.php` | Dashboard handles job controls, external Maps route links, booking-scoped GPS updates, and manual arrival/start/complete actions. `BookingService::arrived()` checks assigned worker, active travel, eligible status, and open-proposal state; no appointment-time window or distance check is applied to an explicitly manual arrival. Completion requires proof photo and computes billable duration. `worker/navigate.php` is a compatibility redirect to the dashboard. | GPS location writes remain CSRF-protected and booking-scoped. Normal and approved manual arrivals record the server time and remain explicitly non-GPS-verified. GPS freshness/accuracy and separate no-show complaint rules remain in force. |
| Reports and disputes | `worker/reports.php`, `api/complaints.php`, admin complaint center | Worker sees completed work, may reply to customer reviews, report reviews, and file a complaint/no-show case. | Review replies are public when populated; complaint participant access is checked. Complaint reply storage is a single mutable field, and ghosting status/evidence handling needs correction (F-05, F-11). |

### Administrator

| Workflow | Entry/UI | Handler/service and data path | Resulting state / observed behavior |
|---|---|---|---|
| Account and category management | `admin/users.php`, `admin/categories.php` | Account enable/disable/archive and category create/edit/archive are admin-gated. Account actions write audit records; category management has no corresponding `recordAdminAudit()` call in the traced handler. | Inactive users are excluded by user lookup, but API routes that only check whether a session exists may still process actions for a pre-existing suspended session (F-03). |
| Verification and moderation | `admin/verifications.php`, `admin/complaints.php` | Verification and certification decisions are persisted; complaint outcomes and review visibility changes are audited. Complaint adjudication recalculates upheld-complaint restrictions and can reverse them after an outcome change. | Preserve moderation history and review recalculation; do not replace these flows with client-only gates. |
| Booking oversight and billing | `admin/bookings.php`, `admin/dashboard.php` | Overtime review updates completed booking amount and hours, creates status history, notifications, and an audit event. Dashboard sums completed booking `total_price` under a revenue/volume label. | Admin billing fields are cast but no server-side range/consistency checks or conditional row lock were found; no settlement collection is recorded (F-09). |
| Metrics, audit, analytics | `admin/dashboard.php`, `includes/audit.php` | Dashboard metrics derive from booking rows and the audit table; the unused `api/analytics.php` 404 stub was removed after a source search found no application callers. | `admin/analytics.php` and legacy admin pages remain separate compatibility routes to canonical hubs. `admin_audit_log` records selected actions; the source does not establish database-level immutability or whether every consequential admin action is audited. |

## C. Booking state transitions

The following reflects traced transitions, not a normative state machine. The canonical schema enumerates `pending`, `accepted`, `arrived`, `in_progress`, `completed`, `cancelled`, `reschedule_requested`, and `declined` (`db/schema_reconciled.sql:78-105`).

| From | Action/actor | To | Notes |
|---|---|---|---|
| none | Customer submits | `pending` | Creates history, notifications and request; request may be marked advance booking. |
| `pending` | Worker accepts | `accepted` | Slot is reserved. |
| `pending` | Worker declines | `declined` | Request ends. |
| `pending` | Worker proposes another time | `reschedule_requested` | `proposed_time` set; original `scheduled_at` remains reserved. |
| `reschedule_requested` | Customer accepts | `accepted` | Revalidates proposal, then replaces `scheduled_at` with proposal. |
| `reschedule_requested` | Customer rejects | `cancelled` | Request is cancelled rather than restored to original pending slot. |
| `pending` | Expiry process | `cancelled` | Expired at request horizon or scheduled time, if expiry process runs. |
| `reschedule_requested` | Expiry process | `cancelled` | Proposal timeout, original time, or one hour before proposed time. Error text in the manual accept path instead says original booking remains active. |
| `accepted` | Worker geofence or manual arrival | `arrived` | Geofence and manual routes have inconsistent evidence requirements (F-06). |
| `arrived` | Worker starts | `in_progress` | Requires arrived status and time window. |
| `in_progress` | Worker completes with required proof | `completed` | Stores time, proof, duration/price or admin-review flag. |
| Eligible nonterminal states | Customer/admin cancel | `cancelled` | Service guards apply; admin API action set differs from normal user action set. |
| Any status accepted by ghosting complaint endpoint | Worker files ghosting | `cancelled` | Direct status write is not limited to eligible states and occurs before admin outcome (F-05). |

## D. Existing strengths worth preserving

- `AppointmentValidator` centralizes standard slot, full two-hour reserved duration, working-hours boundary, blackout-date, radius, category, lead-time and overlap checks; it translates worker user ID to profile ID for profile-keyed tables.
- `BookingService` provides transactions for core status changes and booking creation, uses worker row locking in booking paths, checks record ownership in the controller, records status history, and sends deduplicated notifications.
- Booking status history and admin audit helpers provide an important evidentiary trail. Preserve them while making each update atomic and consistently audited.
- Most HTML form actions include CSRF tokens; uploads use `handleSecureUpload()` with real MIME, extension, size, and random filename checks.
- Chat and document-serving paths include participant/role checks. Review document-serving authorization before moving or broadening file access.
- Review eligibility is tied to the customer's own completed booking, the schema enforces unique booking review, and rating bounds are represented in the reconciled schema (`customer/reviews.php:17,48`; `db/schema_reconciled.sql:233-253`).
- Worker review replies are displayed publicly and only offered when no prior reply exists in the worker UI. Admin review moderation recalculates rating.
- Existing user/profile ID separation is correctly implemented in several core areas. Continue to treat `users.id` and `worker_profiles.id` as distinct, never interchangeable identifiers.

## E. Prioritized findings

### F-01 — Password reset email URL trusts the request Host header

- **Severity / classification:** High — confirmed defect
- **Affected role/workflow:** All users; password reset
- **Evidence:** `forgot-password.php`, request URL construction in `forgot-password.php:28-37`; token persistence and validation in `reset-password.php:12,31,39-42`.
- **Expected vs actual:** Reset links should use a configured canonical HTTPS origin. The email URL is currently built from `$_SERVER['HTTP_HOST']` and request-derived protocol.
- **Trigger/reproduction:** Submit a reset request through a deployment that accepts an attacker-controlled `Host` header; the generated link in the email can point at that host while containing the valid reset token.
- **Impact:** A recipient following the poisoned URL may disclose a valid reset token and permit account takeover. Exploitability depends on deployment/proxy host validation and victim interaction.
- **Root cause:** Untrusted request metadata is treated as the application's trusted public origin.
- **Smallest practical fix:** Use a configured, validated canonical base URL for all security-sensitive emailed links; enforce allowed hosts at the edge as defense in depth.
- **Regression tests:** Assert reset URL host/scheme comes only from trusted configuration under hostile `Host`/forwarded-host headers; verify token remains single-use, expires, and all prior reset tokens are invalidated after success.

### F-02 — Public discovery returns precise current worker coordinates

- **Severity / classification:** High — policy ambiguity with confirmed exposure
- **Affected role/workflow:** Worker privacy; guest/customer discovery and map
- **Evidence:** Public route and wildcard CORS in `api/dss.php:17-20`; live GPS selection at `api/dss.php:136-147`; output coordinates and guest phone masking at `api/dss.php:257-258,395-396,436`.
- **Expected vs actual:** Public worker discovery may show a service-area pin, but precise live GPS should only be shared with a booking participant during an authorized tracking window unless the worker explicitly consents. The DSS endpoint is public and returns exact live coordinates when fresh; the booking-authorized check exists on the separate `api/geofence.php` GET path.
- **Trigger/reproduction:** Request DSS for a location/category while a verified worker is online with a fresh GPS record; inspect the returned `map_lat`/`map_lng` without a booking.
- **Impact:** Enables location inference/tracking of a worker beyond an active service interaction. Whether a public live pin is intended is a product/privacy decision not established by source.
- **Root cause:** Public discovery and booking-specific tracking share live worker coordinates without a privacy-preserving location policy.
- **Smallest practical fix:** Return only an intentionally coarse/saved service-area point from public DSS; reserve precise live location for authenticated booking participants after server-side authorization.
- **Regression tests:** Guest DSS has no precise live location or personal phone; active booking participants can fetch fresh live GPS; nonparticipants cannot; stale GPS never appears as live.

### F-03 — Suspended accounts can still use APIs that only check session presence

- **Severity / classification:** High — confirmed defect
- **Affected role/workflow:** Customer, worker; booking/chat/complaint and other API actions
- **Evidence:** `includes/auth.php:20-50,99` checks active state via `getCurrentUser()` when `requireLogin()` is used. `api/booking.php:9,25-63` checks `isLoggedIn()` and obtains `$currentUser`, but does not reject a null current user before session-role/ownership checks. `api/complaints.php:10-26` and `api/chat.php:4` also use session presence as their initial guard.
- **Expected vs actual:** Suspension should invalidate authorization for every authenticated route, including sessions established before suspension. The APIs identified above do not consistently call the active-account guard.
- **Trigger/reproduction:** Sign in, have an administrator suspend the account, then use an endpoint in the identified route set without replacing the session.
- **Impact:** Suspended users may continue some actions until the session expires, depending on each endpoint's downstream checks. This finding does not assert every API is affected.
- **Root cause:** Authentication semantics differ between `requireLogin()` and direct `isLoggedIn()` use.
- **Smallest practical fix:** Apply one active-account/session guard to all authenticated handlers before role and ownership processing; fail closed if current user lookup returns null.
- **Regression tests:** For customer, worker, and admin sessions, suspend after login and assert each protected read/write route rejects the session, destroys or invalidates it, and makes no database/upload change.

### F-04 — Proof, job, and portfolio uploads lack equivalent direct-access denial

- **Severity / classification:** High — likely defect; web-server dependent
- **Affected role/workflow:** Customer/worker privacy; completion proof, job evidence, portfolio moderation
- **Evidence:** Root upload rules only disable indexing/executable CGI (`assets/uploads/.htaccess:7`). Explicit denies exist for `verifications`, `complaints`, and `certifications`, but not reviewed `proofs`, `jobs`, or `portfolio` directories. Upload helper places files beneath `assets/uploads/` (`includes/upload_helper.php:84-122`); proof/job/portfolio handlers use those destinations.
- **Expected vs actual:** Sensitive completion and job evidence should be served only after authorization; pending/unapproved portfolio content should not be directly retrievable by guessing or obtaining a path. Under ordinary Apache document-root behavior, the missing directory denies leave those files web-addressable. Actual access depends on server config; `.htaccess` is not effective on Nginx.
- **Trigger/reproduction:** On a deployment serving the project directory, request a known or disclosed path under one of those upload folders directly, without going through an authorization endpoint.
- **Impact:** Unauthorized disclosure of customer/worker photos, job details, or unmoderated portfolio images.
- **Root cause:** Uploads are stored in the public document tree and protection is inconsistent by subdirectory/server.
- **Smallest practical fix:** Store private evidence outside document root or deny direct access and serve via an authorization-checking endpoint; explicitly distinguish publicly approved portfolio images from private pending content. Supply matching Nginx guidance.
- **Regression tests:** Direct requests for private files are denied on Apache and Nginx; authorized participants/admins can retrieve permitted files; unapproved portfolio items remain hidden.

### F-05 — Ghosting complaint auto-cancels booking on filing using weak/stale evidence

- **Severity / classification:** High — confirmed defect
- **Affected role/workflow:** Worker/customer; no-show complaints and booking integrity
- **Evidence:** `api/complaints.php:130-169` checks a worker location without freshness/accuracy; if the location is absent, `arrived`/`in_progress` status alone can set geofence verified. At `api/complaints.php:215-258`, the complaint is inserted, then booking is directly marked `cancelled` and history/notification written without a surrounding transaction or admin outcome.
- **Expected vs actual:** Filing should open an allegation for neutral review; it should not itself establish a no-show, alter a completed/ineligible booking, or cancel an active booking. Evidence should be booking-specific, fresh, and accuracy-qualified. Actual endpoint does not constrain complaint-eligible booking state; a worker's ghosting submission cancels immediately.
- **Trigger/reproduction:** As a worker participant, file `ghosting` after the 20-minute threshold for a booking whose state is `arrived` or `in_progress` while location is missing (fallback accepts status), or whose stored location is stale; observe complaint insertion and immediate cancellation before admin review.
- **Impact:** A disputed allegation can cancel work, alter booking history/state, free a worker slot, and misrepresent evidence. Partial writes are possible if later history/notification operations fail.
- **Root cause:** Filing, evidence determination, and adjudication side effects are combined in one non-atomic endpoint.
- **Smallest practical fix:** Keep filing side-effect limited to a complaint; validate eligible state and fresh booking-specific location/accuracy; perform any admin decision and resulting transition in a transaction with an audit record.
- **Regression tests:** Missing, stale, inaccurate, or unrelated GPS cannot qualify; filing never changes booking status; only allowed states accept complaints; admin uphold/dismiss drives reversible, audited state changes.

### F-06 — Manual arrival bypasses geofence verification

- **Severity / classification:** High — confirmed defect
- **Affected role/workflow:** Worker arrival and customer tracking
- **Evidence:** `api/geofence.php:78-83` requires CSRF and `api/geofence.php:107-155` accepts booking-scoped GPS for eligible travel. `worker/navigate.php` is a compatibility redirect. Manual arrival is available from the dashboard and calls `BookingService::arrived()`, which checks worker assignment, active travel, status, and proposal state, but does not establish GPS distance.
- **Expected vs actual:** Booking-scoped GPS updates meet the API request contract and retain GPS validation. Explicit manual arrival is recorded as manual, without GPS evidence; appointment-relative timing no longer prevents eligible arrival or approval.
- **Trigger/reproduction:** Submit the dashboard's explicit "Mark as Arrived" action for an assigned worker's accepted booking with active travel. Status advances regardless of scheduled time, and the server timestamp is recorded; no geofence verification is implied.
- **Impact:** Manual arrival claims can be treated as verified even though the application did not establish the worker's distance from the customer.
- **Root cause:** Manual arrival intentionally supports an explicit self-report and does not require GPS distance evidence.
- **Smallest practical fix:** Preserve the explicit manual label, authorization, active-travel/state guards, timestamps, and history; keep GPS checks distinct from a manual report.
- **Regression tests:** Integration checks for valid/invalid CSRF, stale/low-accuracy GPS writes, wrong booking ownership, manual arrival/request approval, and status history; verify manual arrival does not create GPS evidence.

### F-07 — First-time Google sign-up inserts an account then looks it up with an undefined ID

- **Severity / classification:** High — confirmed defect
- **Affected role/workflow:** Customer; Google OAuth first-time registration
- **Evidence:** `google_login.php:89-94` inserts the new customer but calls `execute([$userId])` without assigning `$userId` from the insert result. The subsequent OTP flow receives the failed/empty user result.
- **Expected vs actual:** Successful first-time OAuth should retrieve the inserted account by its generated primary key and complete the intended login flow. As written, the insert can persist while account lookup/OTP setup fails.
- **Trigger/reproduction:** Complete the Google callback with an email that is not already in `users`.
- **Impact:** New customer may be left with a created account but no usable sign-in; retry may take a different existing-user path.
- **Root cause:** Inserted primary key is not captured or used.
- **Smallest practical fix:** Capture `lastInsertId()` immediately and verify the row before starting OTP; make account insert/profile/session steps transactional where practical.
- **Regression tests:** First-time account creation reaches the existing OTP step with the correct account; duplicate callback is idempotent; failure between insert and OTP does not leave an unusable partial account.
- **Implementation status (2026-10-23):** Fixed in `google_login.php`: the insert ID is read immediately, the account is fetched and checked within a transaction, and OTP starts only after commit and a valid fetched account. Synthetic handler tests cover first-time registration, OTP-delivery recovery, duplicate identities, and a simulated competing insert. MySQL/MariaDB integration was not run.

### F-08 — OAuth flow has no state validation and does not enforce provider email verification

- **Severity / classification:** Medium — confirmed defect
- **Affected role/workflow:** Customer; Google sign-in and account linking
- **Evidence:** Authorization request and callback in `google_login.php:35-44,105-115` contain no generated or checked `state`; callback trusts the email field at `:45-51` and does not check `email_verified`.
- **Expected vs actual:** OAuth callback should bind to the initiating browser session and use a verified provider identity. The flow accepts a code without state correlation and bases account lookup/creation on returned email without checking verification claim.
- **Trigger/reproduction:** Initiate/complete cross-site OAuth callback without a session-bound state; separately return a profile whose email is present but not provider-verified.
- **Impact:** Login-CSRF/account-confusion risk and possible identity mismatch; exact exploitability depends on provider response and deployment.
- **Root cause:** Minimal OAuth code exchange lacks CSRF correlation and identity-claim validation.
- **Smallest practical fix:** Generate unpredictable session-bound state, compare with constant-time check and consume it once; verify provider issuer/audience/subject/email verification using a supported identity flow before linking.
- **Regression tests:** Missing, mismatched, replayed state rejected; unverified email rejected; verified existing/new account works; identity cannot be changed by supplied callback fields.
- **Implementation status (2026-10-23):** State validation was added in the preceding URL-hardening change. This follow-up validates the authenticated userinfo response's strictly boolean verified-email claim and stable numeric-string Google ID, stores the ID in a unique nullable `users.google_subject`, and refuses email-only account linking. New/existing provider-identity cases pass synthetic HTTP/SQLite tests. The migration must be applied before deploying this code; no legacy IDs are backfilled, and MySQL/MariaDB integration or a real Google round trip was not run. F-08 is implemented in source but is not asserted as deployment-verified.

### F-09 — Overtime billing adjustments accept unchecked amount/hours

- **Severity / classification:** High — confirmed validation defect
- **Affected role/workflow:** Administrator; completed-booking billing
- **Evidence:** `admin/bookings.php:13-48` casts submitted price/hours to float, checks only that the booking requires review, then updates amount and duration. No server-side minimum/maximum, rate/hour consistency check, or conditional update locking the reviewed row was found. A note is optional (`:16-18,37-48`).
- **Expected vs actual:** Admin adjustment should validate a nonnegative, bounded amount and duration, ensure the row is still pending review, require a reason, and audit the actual before/after values atomically. Browser input limits cannot enforce this.
- **Trigger/reproduction:** Submit crafted POST values (including negative, extreme, or inconsistent values) for a review-flagged booking; concurrent admin submissions can also overwrite each other.
- **Impact:** Incorrect invoice/worker earning values, inconsistent hours, loss of review-state protection, and weak rationale in audit history.
- **Root cause:** Input constraints and compare-and-set semantics exist only in UI/presentation or are absent.
- **Smallest practical fix:** Validate numeric range/precision and price formula server-side, require a reason, lock/recheck review state in transaction, update only where `requires_admin_review=1`, and record immutable adjustment details.
- **Regression tests:** Reject negative/over-cap/nonfinite/inconsistent inputs; second concurrent adjustment fails; valid adjustment clears flag and updates history/audit/notifications once.

### F-10 — Expired pending requests are ignored by availability checks but still block booking creation

- **Severity / classification:** Medium — confirmed defect
- **Affected role/workflow:** Customer/worker; slot discovery and booking
- **Evidence:** `AppointmentValidator.php:214-234` excludes expired pending requests from conflicts. `BookingService.php:322-331` performs a second `FOR UPDATE` conflict query including every `pending` booking without the same expiry predicate; expiration is separately applied by `expireStaleBookings()` (`BookingService.php:665-704`).
- **Expected vs actual:** A slot shown available should not fail solely because an expired pending row has not yet been processed. Current creation can reject it until expiry maintenance updates the row.
- **Trigger/reproduction:** Leave a pending request beyond its expiry horizon without running expiry maintenance; request the same slot. Availability validator treats it as expired, then creation's second check finds it and errors.
- **Impact:** False slot availability, failed submissions, confusing customer feedback, and reliance on operational cron timing.
- **Root cause:** Duplicated conflict queries encode different active-booking rules.
- **Smallest practical fix:** Reuse a single conflict predicate under lock, including expiry semantics; run expiry and booking writes with consistent locking/order.
- **Regression tests:** Slot listing and final submission agree for live/expired pending rows; overlapping submissions remain mutually exclusive under concurrent requests.

### F-11 — Billing is recalculated from the worker's current rate, and "cash" is not recorded

- **Severity / classification:** Medium — policy ambiguity / confirmed data-model gap
- **Affected role/workflow:** Customer/worker; booking price, completion, payment and admin metrics
- **Evidence:** Creation snapshots current rate and hardcodes `duration_hours=1.0` (`BookingService.php:306,352-370`); completion rereads current `worker_profiles.hourly_rate` and overwrites `bookings.total_price` (`BookingService.php:838-865`). Customer UI calls it cash on completion (`customer/book.php:65-66,117,491-497`), while admin dashboard sums completed `total_price` as “Gross Revenue / Volume” (`admin/dashboard.php:17,122-125`). No payment/collection state was found in the reconciled `bookings` schema (`db/schema_reconciled.sql:78-105`).
- **Expected vs actual:** Rate/estimate presented and agreed at booking should have explicit semantics and be immutable or explicitly re-consented; final bill should reconcile reserved estimate, actual time, minimum, rounding, cap and overtime review. Payment due and payment collected are separate facts. Current completion uses the then-current profile rate, bills rounded actual duration (one-hour minimum, half-hour increments, eight-hour cap, >12-hour review), and records no cash collection confirmation.
- **Trigger/reproduction:** Change worker rate after booking and before completion; complete the job and compare amount. Completed amount may change from booking-time snapshot. Any completed row is counted as revenue even though cash may not have been paid.
- **Impact:** Dispute over agreed rate/amount; dashboard can overstate realized revenue and cannot distinguish due, paid, waived, or disputed amounts.
- **Root cause:** `total_price` is used for estimate/invoice and revenue-like reporting without a booking-time price snapshot contract or payment ledger/state.
- **Smallest practical fix:** Persist agreed rate and estimate at booking time; explicitly define recalculation/consent rules; separate invoice amount from payment status/settlement confirmation; rename metrics to completed billable value until collections are tracked.
- **Regression tests:** Profile rate change does not silently alter an agreed booking; verify minimum/rounding/cap/overtime formula; ensure completed-but-unpaid is not reported as collected cash.

### F-12 — Worker profile update can partially succeed before a password error

- **Severity / classification:** Medium — confirmed defect
- **Affected role/workflow:** Worker; profile and services update
- **Evidence:** `worker/profile.php:105-140` updates profile fields before optional current-password validation and then deletes/reinserts worker services without a transaction.
- **Expected vs actual:** A failed password confirmation should leave all submitted profile and service data unchanged; a multi-table update should succeed or roll back as a unit. Current request can write profile and service changes, then display a password error; service replacement can also partially apply after a DB error.
- **Trigger/reproduction:** Submit valid profile/service changes and an invalid current password when changing password; separately simulate an insert failure after service deletion.
- **Impact:** Misleading failure message and unintended partial account changes.
- **Root cause:** Validation and atomicity occur after/during writes rather than before and around the complete operation.
- **Smallest practical fix:** Validate all fields/password before the first write and wrap related profile/service updates in one transaction.
- **Regression tests:** Invalid password leaves profile/services unchanged; injected DB failure rolls back all related writes.

### F-13 — Complaint replies overwrite the sole response field

- **Severity / classification:** Medium — confirmed defect
- **Affected role/workflow:** Customer/worker; dispute response and evidence history
- **Evidence:** Either participant can submit a reply (`api/complaints.php:34-55`); every submission overwrites `complaints.customer_reply` and timestamp (`:58-59`). Schema has one reply field (`db/schema_reconciled.sql:270-288`).
- **Expected vs actual:** Each party's statement should remain attributable and append-only for case review. A later reply overwrites the earlier text with no separate author or history.
- **Trigger/reproduction:** Both parties, or one participant repeatedly, submit replies to the same complaint.
- **Impact:** Loss of evidence/context and ambiguity over who said what; weakens dispute fairness and auditability.
- **Root cause:** A single denormalized reply column is used for a multi-party conversation.
- **Smallest practical fix:** Add a complaint-message table with author, timestamp, content and optional evidence; render all entries in order.
- **Regression tests:** Multiple replies persist; authorship and chronology display correctly; only complaint participants/admin can view or add entries.

### F-14 — Baseline SQL contains demo accounts and does not match the complete runtime schema

- **Severity / classification:** High if deployed from the baseline — confirmed setup risk
- **Affected role/workflow:** Deployment; account security and booking/complaint operations
- **Evidence:** `db/skilledworkers.sql:316-326` inserts default/demo accounts (credentials redacted here). The legacy complaints status enum is narrower (`:278-285`) than the current outcome set added by `db/migration_complaints.sql:13`; `schema_reconciled.sql` includes additional fields such as `booking_restricted_until`, `is_advance_booking`, `requires_admin_review` and complaint evidence (`schema_reconciled.sql:36,78-105,270-288`). Multiple migration paths exist.
- **Expected vs actual:** A fresh installation should have one documented, safe schema path, with no active default credentials in a production-ready seed and all required current enums/columns. The repository has both legacy and reconciled schema paths; a baseline-only installation can be incompatible with current code.
- **Trigger/reproduction:** Deploy by importing the older SQL without all required migrations, or leave seeded demo accounts active in an exposed environment.
- **Impact:** Incompatible runtime SQL/state transitions; if default accounts remain enabled and passwords are known to operators, unauthorized access risk.
- **Root cause:** Setup artifacts have drifted and do not clearly enforce a single install/migration sequence.
- **Smallest practical fix:** Make `schema_reconciled.sql` plus an ordered migration chain the only supported setup path; remove default credentials or force safe initial admin provisioning; clearly mark old dump as historical/non-production.
- **Regression tests:** Fresh install can start and execute representative current queries; migration from legacy schema reaches reconciled schema; no default login succeeds in production setup.

### F-15 — Schema mutation helpers include a destructive drop and are not an explicit migration path

- **Severity / classification:** Medium — confirmed latent risk; current runtime invocation not found
- **Affected role/workflow:** Operations/deployment; authentication and reviews schema
- **Evidence:** `includes/db.php:4-114` defines `ensure*Schema()` helpers using runtime `ALTER`/`CREATE`; `ensureSecuritySchema()` includes `DROP TABLE password_resets` at line 57. Search of reviewed paths found definitions but no callers.
- **Expected vs actual:** Schema changes should run as explicit, reviewed, ordered migrations with backups and operator confirmation, not as latent request-time helpers that could drop reset state.
- **Trigger/reproduction:** A future caller or deployment script invokes `ensureSecuritySchema()` with a table containing active reset records.
- **Impact:** Destructive schema drift and loss of live password-reset records. This is not evidence that requests currently execute the helper.
- **Root cause:** Legacy schema repair logic remains in an application include and is not clearly isolated or removed.
- **Smallest practical fix:** Verify no external caller, remove or quarantine unused helpers, and translate required non-destructive changes into versioned migrations.
- **Regression tests:** Static check that request paths do not invoke schema DDL; migration tests apply forward changes without dropping unrelated/live state.

### F-16 — Documentation describes automatic behavior that source does not implement

- **Severity / classification:** Medium — confirmed documentation defect
- **Affected role/workflow:** All roles; onboarding, booking, GPS, payments, dispute procedures
- **Evidence:** `docs/WORKFLOW.md:85` says OTP activates the account, but source uses OTP account creation followed by a separate email verification (`verify_otp.php:139-150`). It states accept => `confirmed` (`docs/WORKFLOW.md:109`), while current booking state is `accepted`. It claims automatic 100m verified arrival, cash settlement, and geofence-based objective dispute review (`docs/WORKFLOW.md:117-122,127-145`), which conflict with the GPS contract and absent payment confirmation described in F-06/F-11. `docs/SYSTEM_WORKFLOW.md:18,165-182,197-205,223-234` likewise asserts concurrency controls, auto-expiry, geofence, append-only audit, and settlement semantics beyond what source establishes.
- **Expected vs actual:** Operational docs should distinguish verified source behavior from target intent and manual process.
- **Trigger/reproduction:** Use either workflow document as an operator/customer explanation and compare claims with code paths in this report.
- **Impact:** Users, administrators and auditors may rely on protections or outcomes that are not actually enforced.
- **Root cause:** Architecture prose and walkthroughs are not maintained against current controllers/services.
- **Smallest practical fix:** Revise canonical workflow documentation after implementation; mark not-yet-implemented goals as target behavior and document actual state names and operational prerequisites.
- **Regression tests:** Documentation review checklist maps each normative claim to a route/test; CI or release checklist flags stale state names and unimplemented guarantees.

## F. Unnecessary complexity and safe consolidation

1. **Schema/setup paths:** The older SQL dump, reconciled schema, incremental migrations and unused runtime schema helpers overlap. Do not simply delete tables or migrations: identify their deployed use, then establish one supported baseline and an ordered, tested upgrade path. Keep historical files labeled for provenance.
2. **Booking validation:** Shared validation exists, but booking creation repeats conflict SQL and differs on pending-expiry treatment (F-10). Consolidate the rule into one reusable conflict query/service method; preserve row locking and full interval checks.
3. **Arrival implementations:** There is a manual arrival form, a GPS path from navigation, and a dashboard GPS updater. Keep both automated evidence and a clearly labeled manual exception if policy requires it, but route them through one server-side transition/evidence service.
4. **Admin navigation:** `api/analytics.php` was an unused 404 stub and has been removed after checking for application callers. `admin/analytics.php` remains a separate legacy route; `admin/portfolio.php` redirects to `admin/verifications.php`; `admin/reviews.php` redirects to `admin/complaints.php`; `worker/reviews.php` redirects to `worker/reports.php`. Preserve functioning hubs and other compatibility routes until their dependencies are checked.
5. **Metrics:** The dashboard's completed booking sum is a billable-value proxy, not proven cash received. Do not remove the metric; rename it accurately now and add a distinct settlement measure only after settlement data exists.
6. **Moderation and complaint history:** The current single reply field and automatic ghosting cancellation compress a multi-party adjudication into mutable state. Consolidate around append-only statements/evidence and explicit admin outcome, preserving existing review reports, restriction reversals, booking history, and audit records.
7. **Polling and query load:** The dashboard GPS sender uses an in-flight guard, bounded retry backoff, and visible status/errors. Consider pausing polling while the dashboard is hidden and checking stale asynchronous responses before increasing frequency. This is an operational improvement, not evidence by itself of a production outage.
8. **Audit coverage:** Continue using the existing audit helper for consequential admin actions; add coverage for category changes and any administrative booking cancellation/override as policy requires. Do not claim the underlying audit table is append-only absent DB privilege/trigger review.

## G. Recommended target workflow (not current behavior)

1. **Account lifecycle:** Registration creates an explicitly pending account. OTP and email verification have distinct names, expiry, resend/retry limits and messaging. Login and every protected API use the same active-account guard. OAuth uses session-bound `state` and verified provider identity; reset URLs use configured origin and reset revokes sessions.
2. **Discovery:** Public results expose a worker-approved service-area pin and public profile only. Precise live GPS, private contact, verification files and job evidence require booking/role authorization.
3. **Booking:** One server-side validator governs display, submission, worker acceptance, proposal, and proposal acceptance. Persist the agreed rate, estimate, duration/rules version, service address, and acceptance time. Booking writes, history, notifications and evidence references are consistent/atomic; expired requests are treated identically in display and submission.
4. **Schedule changes:** Explicitly decide whether the old slot remains reserved while a proposal is pending. Display that rule, apply it in all conflict queries, and use consistent transaction/lock ordering when bookings and worker schedules change.
5. **Arrival and work:** Worker may share location only during an eligible travel event; location timestamps, accuracy, and booking ownership are verified. GPS updates never auto-mark arrival. Manual arrival remains an explicit action or customer/admin-approved request, and arrival is not limited by appointment-relative timing. Active jobs remain trackable even if a worker changes future availability settings.
6. **Completion and settlement:** Completion proof and actual bill are stored as an invoice. The invoice uses the booking-time agreed pricing policy, with defined minimum, rounding, cap and overtime review. Cash due and cash acknowledged/settled are separate states and are never inferred from completion.
7. **Reviews and complaints:** Only eligible participants file/reply; statements/evidence are append-only. Complaint filing does not decide the case or silently alter completed/active bookings. Admin outcomes, restrictions and reversals are transactional, reasoned, audited and visible to both parties.
8. **Operations:** One canonical schema/migration procedure; private files are outside web root or served by authorization endpoints on all supported web servers; logs and backups exclude secrets/tokens/private evidence; expiry and notification jobs are monitored and idempotent.

## H. Phased improvement plan

### P0 — Exposure containment and critical integrity

- Replace request-derived reset origin; validate OAuth state/provider identity and repair first-time OAuth account retrieval.
- Prevent suspended sessions from reaching any protected API.
- Remove or disable production default/demo accounts and verify current deployment uses reconciled schema.
- Restrict public precise GPS and direct access to private evidence/uploads; establish Apache and Nginx rules.
- Stop ghosting complaint filing from cancelling bookings; make evidence and complaint updates atomic and auditable.

### P1 — Broken core workflows

- Fix GPS request contract and surface failures; unify auto-arrival and manual override semantics.
- Align expired-request availability and creation conflict rules; keep transaction and lock ordering consistent.
- Validate and lock administrator billing adjustments.
- Snapshot/define agreed rate and calculation policy at booking; distinguish invoice from collected cash.
- Make profile/service writes atomic and validate before mutation.

### P2 — Consistency, usability, and operational clarity

- Preserve complaint replies as authored history; define complaint state eligibility and evidence access.
- Update customer/worker/admin messaging and docs to reflect real states, OTP/email steps, arrival evidence, billing and settlement.
- Rename dashboard value metrics and display unpaid/unconfirmed amounts accurately.
- Add complete audit coverage for privileged state changes and notifications with explicit failure visibility.
- Document schedule blackout-date management and policy for online/offline toggles during active work.

### P3 — Optional maintainability and performance

- Consolidate migration/setup pathways and retire unused runtime schema DDL after checking external callers.
- Consolidate the canonical admin/worker navigation hubs without removing feature semantics.
- Reduce poll overlap and stale async responses; pause background location polling when inactive and measure query cost before optimization.
- Add focused tests for user/profile ID separation, database migration compatibility and browser/API payload contracts.

## I. Acceptance and regression-test checklist

### Authentication

- Registration OTP, resend, expiry, retry limits, duplicate account and email-link verification are consistent and independently tested.
- Password policy matches registration, reset and change-password endpoints.
- Reset links use configured origin under hostile host headers; token is hashed, expires, single-use, invalidates older tokens, and revokes/rotates sessions.
- Suspended account's existing session fails page/API access; no protected write occurs.
- OAuth rejects absent/replayed/mismatched state and unverified provider email; first-time and returning account paths succeed.
- Mail delivery failure is visible to operator and never places OTP/reset URLs in a web-accessible log.

### Discovery and booking

- Guest discovery returns only approved public fields; exact live GPS and phone are not exposed outside authorization policy.
- Worker selection persists through login/OTP without unsafe redirect.
- Slot listing and final submission agree on lead time, horizon, full duration, schedule, blackout dates, radius, category and overlapping intervals.
- Online and advance-booking paths honor their separate policy; active bookings are not displaced by schedule changes.
- Booking-time rate/estimate is persisted and later rate edits do not silently alter it.
- Concurrent booking requests produce at most one reservation and leave no orphaned upload/history/notification.
- Expired pending request behavior is identical in slot listing and submit; expiry job is idempotent and monitored.
- Proposal original-slot reservation, acceptance, rejection, and expiry behavior matches an explicit policy and displayed UI.

### Work delivery, location and billing

- GPS payload includes CSRF token and booking ID; server validates role, booking ownership, schedule window, freshness, accuracy and distance.
- Manual arrival is explicitly distinguished from verified geofence arrival; all actions have history entries.
- Online/offline changes do not unexpectedly disable location for an active job.
- GPS/network/API errors are visible and stale responses do not overwrite newer status.
- Completion proof upload is authorized and private; failed status update does not orphan proof.
- Billing tests cover booking-time agreed rate, one-hour minimum, half-hour rounding, caps, overtime threshold, admin adjustments, and consistency of stored hours/price.
- Payment due, collected, waived, refunded/disputed are not conflated; dashboard reports only the measure actually stored.

### Reviews, complaints and administration

- Duplicate/non-completed/non-owner review submissions fail; hidden reviews recalculate ratings; worker response is visible and cannot erase prior response.
- Complaint filing requires an eligible booking/participant and does not resolve or cancel it; replies preserve author and chronology.
- Ghosting evidence requires fresh, accurate, booking-specific GPS; missing/stale evidence does not become verified from status alone.
- Admin uphold/not-upheld/dismiss/reversal and booking restriction logic is transactional, reasoned, audited and reversible.
- Overtime adjustments reject invalid ranges, stale review state and concurrent overwrite; audit contains exact before/after.
- Category and booking overrides have appropriate audit/history entries.

### Deployment and operations

- Fresh install and legacy migration tests land on the same canonical schema and support every current enum/column.
- Default demo credentials are absent/disabled in production provisioning.
- Private files are denied directly on supported Apache and Nginx configurations and accessible through authorized handlers only.
- Log fallback, backups and release packages exclude credentials, OTP/reset tokens and private content.
- Scheduled expiry is actually configured, monitored and safe to rerun; polling does not create uncontrolled overlapping requests.

## J. Unresolved business-policy questions

1. Is worker live location intentionally public during online availability, or should discovery use only approximate service-area pins?
2. Does OTP prove only mailbox control, while email link is a separate required step? Which is required before booking and worker visibility?
3. Should workers be allowed to manually mark arrival without GPS? If so, what evidence label, customer notice, and dispute treatment apply?
4. Does a worker reschedule proposal keep the original slot reserved? If the customer rejects/expires, should the original appointment remain pending, be cancelled, or require a new request?
5. What exactly is the agreed booking price: hourly rate snapshot, minimum estimate, fixed quote, or final price only after work? Are rate changes allowed after acceptance?
6. Define minimum billable time, rounding, maximum billable hours, overtime threshold, materials/fees, estimate variance notice and customer consent.
7. Is “cash upon completion” merely an instruction or does the platform need worker/customer acknowledgement, proof, reconciliation and dispute states?
8. Should a complaint ever cancel an active/completed booking before adjudication? Which complaint categories, states, evidence and restrictions are eligible?
9. What evidence freshness/accuracy, radius and wait duration are sufficient for a worker no-show/customer no-show decision?
10. Which admin actions must require a reason and audit record, and who can view audit/evidence? Is database-level append-only protection required?
11. Which schema file is the supported install source, and which upgrade paths are still deployed?
12. Should workers who set themselves offline remain trackable for an already accepted/in-progress booking?

## Five highest-priority findings and implementation order

1. **F-01:** Reset URL host-header poisoning — contain immediately.
2. **F-02 / F-04:** Public precise GPS and potentially directly retrievable private uploads — restrict exposure and verify deployment rules.
3. **F-03:** Suspended sessions accepted by API paths — centralize active-account enforcement.
4. **F-05:** Ghosting allegation cancels booking without adjudication and trusts weak evidence — remove filing side effects and make adjudication atomic.
5. **F-06:** GPS arrival contract is broken while manual arrival bypasses geofence — repair the API/client contract and define evidence semantics.

The audit itself made no application changes. A follow-up implementation on 2026-10-23 addressed F-07 and implemented the Google state/provider-identity protections for F-08; deployment still requires the Google identity migration and database/provider verification. Other findings, including billing adjustment validation and booking-time pricing/settlement semantics (F-09/F-11), conflict expiry, profile atomicity, complaint history, and remaining schema/setup issues, remain outside that follow-up.
