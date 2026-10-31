# FixItPro Final Beta Workflow Check

**Review date:** 2026-04-04  
**Scope:** Current local PHP application and the isolated `skilledworkers_test` database. This is a workflow audit, not a penetration test or a production-readiness certification.

**Follow-up:** On 2026-10-27, the unrated-worker display issue in FB-04 was fixed in `assets/js/booking.js`. The audit findings below remain as the review record; FB-04's current status and verification are noted in that finding and section F.

## A. Executive summary

**Decision: NOT READY for an unrestricted beta.** The current build has working, tested booking, scheduling, tracking, proof-upload, and access-control paths, but a worker can approve their own manual arrival through the ordinary **Mark as Arrived** action. That conflicts with the required customer/administrator confirmation safeguard. Billing also has material beta risks: the final price uses the worker's current rate rather than reliably preserving the booking-time quote, and administrator overtime confirmation accepts unbounded submitted values without locking/rechecking the review state.

The source and focused tests confirm several safeguards: active-account checks on protected pages/APIs, assigned-participant checks for core booking and media routes, transactional scheduling validation, GPS freshness/accuracy checks, status history and notifications on core transitions, and private proof/job-media access through an authorized endpoint. Those checks do not prove all flows secure or robust under production concurrency.

The only browser-observed UI was the public/login experience, at desktop and mobile widths. Authenticated customer, worker, and admin screens were not visually rehearsed. No real registration email, Google provider exchange, mobile background-GPS session, or production-like admin action was exercised.

### Prioritized blockers and limitations

1. **High — self-confirmed manual arrival:** `mark_arrived` immediately sets `arrived`; customer/admin approval is not required.
2. **High — overtime billing controls:** administrator-submitted hours and price have no server-side bounds or row-locked state recheck.
3. **Medium — quote integrity:** completion recalculates from the worker's current profile rate, replacing the booking-time amount.
4. **Medium — location privacy and job targeting:** the dashboard selects one active job with an unordered `LIMIT 1`; live location is stored once per worker, not per booking.
5. **High — public worker location privacy:** DSS returns the exact saved service-base pin, which may be a worker's home location.
6. **Resolved follow-up — DSS trust signal:** unrated workers now display “No reviews”; see FB-04.
7. **Medium — tracking-session lifetime:** the inspected live-tracking path has freshness/eligibility checks but no booking travel-session maximum duration or extension flow.
8. **Deployment limits:** several schema scripts coexist; only `db/install.sql` is documented as the supported fresh installer. Nginx upload protection was not verified and no Nginx guidance was found.

Do not treat a successful test suite as resolution of the remaining findings. The original audit made no application or database changes; the follow-up change was limited to the FB-04 display issue.

## B. Build, environment, and verification scope

| Item | Observed |
|---|---|
| Workspace/build identity | Windows workspace at `C:\xampp\htdocs\Skilledworkers2`. No Git repository metadata or usable Git executable was available, so commit/build hash is **unavailable**. |
| PHP | PHP CLI 8.0.30 (`C:\xampp\php\php.exe`). |
| Database | MariaDB 10.4.32; test scripts were guarded and run with `DB_NAME=skilledworkers_test`. No production database was accessed. |
| Test inventory | 32 PHP test/helper files were present under `tests\`. Selected focused tests are listed in section F; unrun tests are not assumed to pass. |
| Browser | Local FixItPro login page. Inspected at 1365×844 and 390×844; the observed login layout had no horizontal overflow and email/password/remember-me controls had labels. A guest GET to `customer/book.php` redirected to login with a booking sign-in notice. |
| Browser limitations | No authenticated synthetic browser sessions were prepared; customer, worker, and admin screens and their mobile layouts were not browser-verified. No Google Maps backgrounding, denied GPS prompt, upload-failure interaction, or slow-network rehearsal was performed. |
| Email/external services | No real email was sent and no provider OAuth exchange was performed. Test-only OAuth/reset regressions used their configured test paths. |
| Protected data | `storage/mail_log.txt` was not inspected. No production secrets were copied into this report. |
| Schema/setup | README directs fresh installs to `db/install.sql`; source inspection found other schema scripts/migrations, described under FB-10. No schema was changed. |

### Evidence labels

- **Confirmed by execution:** directly exercised by a test or browser action in this review.
- **Confirmed by source inspection:** follows from the current request/UI/service/schema code, but was not reproduced in a live role-specific browser session.
- **Suspected—needs verification:** conditional risk or absence that needs a deployment/runtime scenario to establish impact.
- **Policy decision required:** observable behavior whose intended product rule must be decided.

## C. Core workflow maps

### Request contracts and authorization checkpoints

| Request | Contract observed in source | Authorization/state check |
|---|---|---|
| `GET api/dss.php?lat=...&lng=...` | JSON response; date-agnostic discovery. | Public eligible-worker filtering; does not establish a date-specific slot or booking. |
| `GET api/worker_slots.php?worker_id=...&date=YYYY-MM-DD` | JSON response with slots; worker identifier is `users.id`. | Slot generation uses shared scheduling validation; booking submission revalidates server-side. |
| `POST api/booking.php` | Form fields (including multipart for completion proof); hidden `csrf_token`; `action` and `id` select the operation. | `requireLogin()`, active account, role-specific action allowlist, CSRF, participant ownership, and service-level current-state checks. |
| `POST api/geofence.php` | JSON body with `lat`, `lng`, `accuracy`, `timestamp`, `csrf_token`, and optional `booking_id`. | Active worker session, worker role, CSRF, coordinate/boundary/accuracy/freshness checks, and worker-owned accepted traveling booking when booking-scoped. |
| `GET api/geofence.php?action=get&booking_id=...` | JSON location state; no-store/private response. | Customer role, booking customer ownership, active accounts, accepted status, travel start, no open proposal; returns fresh/stale/waiting/ended state. |
| `GET api/booking_status.php?id=...` | JSON status/timestamps. | Login and customer/assigned-worker/admin participant authorization. |
| `GET api/chat.php?action=fetch&booking_id=...` / `POST ...?action=send` | JSON fetch; JSON send body, CSRF token in header or body. | Booking participant check. Message fetch is booking-scoped; send rejects empty content. |
| `POST api/complaints.php` | Form/multipart body, CSRF token, complaint action and booking ID. | Login, CSRF, booking participant check; worker-no-show and GPS ghosting paths add type-specific prerequisites. |
| Registration/reset/verification forms | Server-rendered PHP form posts and one-time URLs; test-only mail behavior is distinct from real provider delivery. | Current test scope did not exercise a real email or provider exchange. |

Core booking endpoints use prepared statements and explicit role/ownership checks. This source review did not execute every action with every cross-account combination; the HTTP tests cover selected unauthenticated, unassigned-worker, customer, worker, and admin cases only.

### Customer

| Workflow | UI → handler/service | Data and resulting state | Verification |
|---|---|---|---|
| Registration and email verification | `register.php` → verification record/token and mail helper → `verify-email.php`; login via `login.php`; password reset via `forgot-password.php` and `reset-password.php`; Google OAuth start and callback are both handled by `google_login.php`. | `users`, `email_verifications`, `password_resets`, sessions/trusted-device records. `requireLogin()` reloads the account and denies inactive accounts. A guest booking selection is held in session and redirected back through `customer/includes/book_helpers.php`. | Password-login, configured-reset-URL, and OAuth-state tests passed. No real email or provider exchange was attempted. |
| Discovery and recommendation | `customer/book.php` + `assets/js/booking.js` → `api/dss.php`; available appointment slots use `api/worker_slots.php`. | DSS reads users, worker profiles/services, reviews, and service-area coordinates. It returns date-agnostic recommendations; slot/booking validation is separate. | DSS API and sorting test passed against the isolated test database. No date-specific booking guarantee is implied by a DSS match. |
| Booking request | Booking form → POST in `customer/includes/book_helpers.php` → `BookingService::createBooking()` and `AppointmentValidator`. | `bookings` row begins `pending`; a booking-status-history entry and notifications are created. Booking stores worker **user ID** in `bookings.worker_id`; schedule/service rows use worker-profile ID. The service locks the worker profile and runs shared conflict validation in its transaction. | MariaDB scheduling/reschedule suite passed; HTTP API flow and duplicate/eligibility cases passed. No simultaneous two-client slot race was run. |
| Status, reschedule, cancellation | Customer Booking History (`customer/history.php`) → `api/booking.php` → `BookingService` methods. | Ownership is checked against `customer_id`; only listed actions are available to customer role. Proposal is stored separately in `proposed_time`; acceptance revalidates before moving `scheduled_at`. History and notifications are written by service paths. | Scheduling/reschedule and HTTP flow tests passed. |
| Tracking and chat | `customer/tracking.php` polls `api/booking_status.php`; live map polls `api/geofence.php?action=get`; chat is `chat.php` + `api/chat.php`. | Status-only progress covers accepted/arrived/in-progress/completed; live GPS requires accepted booking with explicit travel start and matching customer ownership. Chat fetch/send checks booking participation; POST uses CSRF. | Tracking policy, HTTP flow, and private-media tests passed; role-authenticated visual behavior was not browser-run. |
| Completion, review, complaint | Worker completes via `api/booking.php`; customer review is `customer/reviews.php`; complaints use `api/complaints.php`. | Completion requires `in_progress`, actual `started_at`, and proof; records `completed_at`, billing fields, history, and notifications. Reviews require completed booking and unique booking constraint. Complaints are participant-scoped and have admin adjudication paths. | Completion, upload, duplicate-transition, and complaint-path tests passed. Cash receipt/payment confirmation is not recorded by job completion. |

### Worker

| Workflow | UI → handler/service | Data and resulting state | Verification |
|---|---|---|---|
| Registration, verification, profile | `register.php`; worker verification/profile pages; admin review pages. | Worker account is in `users`; `worker_profiles.user_id` maps profile to account; service, schedule, certification, ID, and portfolio tables reference profile IDs. Availability can only be enabled after email and admin verification. | Source-only for role pages; no live worker browser walkthrough. |
| Service/rates/location/schedule | `worker/profile.php`, `worker/calendar.php`, availability toggle on `worker/dashboard.php`; slots via `api/worker_slots.php`. | Profile and schedule state drive DSS and the shared appointment validator. Offline workers may receive future advance-booking requests if enabled. | Scheduling tests covered representative constraints; no exhaustive schedule-edit displacement or timezone test. |
| Respond and perform work | Dashboard forms → `api/booking.php` → `BookingService::accept/decline/startTravel/arrived/start/complete`. | Pending → accepted/declined; accepted → arrived; arrived → in_progress; in_progress → completed. Booking history and notifications are written. GPS writes go to `worker_locations`; arrival evidence is on `bookings`. | API flow and timing tests passed. **The direct manual-arrival action is a confirmed policy bypass (FB-01).** |
| Reports and dispute response | Worker report/review pages and `api/complaints.php`. | Reviews and complaints use the worker account ID, not profile ID; private complaint evidence is served through authorization checks. | Source-only, except complaint API scenarios covered in HTTP tests. |

### Administrator

| Workflow | UI → handler/service | Data and resulting state | Verification |
|---|---|---|---|
| Accounts/categories | `admin/users.php`, `admin/categories.php`; role guard via `requireLogin(ROLE_ADMIN)`. | User active state and category state are updated; audit entries exist on account actions. Suspension/restoration has no operator-entered reason or participant notice in the reviewed form. | Source-only. |
| Worker document moderation | `admin/verifications.php`, `admin/portfolio.php`. | Review state, reviewer, timestamp, admin notes and audit event are stored. Certification approval shares a handler with identity verification and can produce an incorrect “Account Verified!” notification (FB-06). | Source-only. |
| Booking/billing | `admin/bookings.php`; overtime review updates booking amount/duration and emits history, notifications, and an audit record. | Review flag is cleared after the submitted adjustment. The POST path lacks server-side value bounds and an atomic locked state recheck (FB-02). | Source-only; no billing adjustment executed. |
| Complaints/review moderation | `admin/complaints.php`. | Complaint outcome can cause account booking restriction changes; reports/reviews have status and visibility updates and audit entries. Stale moderation actions and partial multi-write paths are not consistently guarded/transactional (FB-07). | Source-only; admin agent performed read-only inspection. |
| Manual-arrival approval/audit | Customer/admin can resolve a pending request through `api/booking.php`; admin page requires rationale/evidence. | Approved requests set manual arrival and write history/notifications. This approval route has meaningful safeguards, but the separate worker `mark_arrived` action bypasses it. The manual-arrival service path does not record a separate admin audit-log entry; whether booking history is sufficient requires policy decision. | Admin path source-only; HTTP tests cover approval scenarios and separately assert that a direct worker self-report succeeds (FB-01). |

## D. Status-transition table

| Current state | Actor/action | Prerequisites | Result and side effects |
|---|---|---|---|
| none | Customer submits booking | Active customer, email verified, CSRF, valid category/address/time/worker, schedule/availability/conflict checks | `pending`; saves booking-time hourly rate into `total_price`, history and notifications. |
| `pending` | Assigned worker accepts | Active/verified worker; request unexpired; shared appointment validation | `accepted`; history and customer notice. |
| `pending` | Assigned worker declines | Worker owns booking; nonempty reason | `declined`; reason in notes/history; customer notified. |
| `pending` / `accepted` | Customer or permitted actor cancels | Action/role/state rules in `BookingService::cancel()` | `cancelled`; clears proposal/travel fields; history and notifications; reservation no longer blocks. |
| `pending` / `accepted` | Worker proposes time | Valid proposed slot and current booking state | `reschedule_requested`; original schedule remains the reservation pending customer decision. |
| `reschedule_requested` | Customer accepts/rejects or proposal expires | Proposal still pending; acceptance rechecks the proposed slot | Acceptance sets `scheduled_at=proposed_time` and returns to `accepted`; rejection/expiry retains original slot or transitions according to expiry path. |
| `accepted` | Assigned worker starts travel | No open proposal; explicit action; one-time check | Remains `accepted`; actual travel timestamp/history/notification; enables location sharing. |
| `accepted` | GPS arrival | Assigned worker, active travel, eligible booking, fresh accurate GPS within configured geofence | `arrived`; actual server arrival timestamp and GPS evidence, history/notification. |
| `accepted` | Worker `mark_arrived` | Assigned worker, active travel, no open proposal | **`arrived` immediately with `arrival_method=manual`; customer/admin approval is not required** (FB-01). |
| `accepted` | Manual-arrival request + customer/admin approval | Active travel; request pending; customer ownership or admin; admin approval needs rationale/evidence | `arrived` with manual method, history and notifications. Rejection leaves booking accepted. |
| `arrived` | Assigned worker starts service | Active account, assigned worker, arrived state | `in_progress`; actual server `started_at`, history/notification. |
| `in_progress` | Assigned worker completes | Actual valid `started_at`, required image proof, active assigned worker, billing limits/review rules | `completed`; actual `completed_at`, elapsed duration from `started_at`, final billing fields/history/notifications. No cash receipt is set. |
| `accepted` | Customer files eligible worker-no-show allegation | At least 30 minutes after scheduled time; no arrival evidence/pending request/recent qualifying location; one allegation per complainant | Allegation is open for admin review **and booking is cancelled**; this is documented behavior but requires product confirmation (FB-09). It is not automatically upheld. |
| `completed` | Customer submits review | Booking belongs to customer; completed; one review per booking | Review inserted; worker aggregate recalculated; worker notified. |

## E. Findings

### FB-01 — Worker can self-approve manual arrival

- **Priority:** High
- **Classification:** Confirmed by source inspection and test execution.
- **Evidence:** `worker/dashboard.php` renders `action=mark_arrived`; `api/booking.php` allows that action to worker role; `BookingService::arrived()` (`includes/classes/BookingService.php`, around lines 986–1016) directly changes `accepted` to `arrived`, sets `arrival_method='manual'`, and records a server timestamp without requiring a pending request or customer/admin decision.
- **Reproduction:** Assigned worker starts travel and submits **Mark as Arrived**. The test `tests/test_install_api_flows.php` executed this sequence and asserts the booking becomes `arrived`.
- **Expected vs actual:** Expected manual arrival to require approved customer/admin confirmation. Actual direct worker action transitions immediately; the API flow test currently codifies that behavior.
- **Impact:** A worker can assert arrival without independent confirmation, and the customer progress state advances to “Arrived”; the resulting state is not GPS-verified.
- **Proposed fix:** Remove/replace the direct transition with the existing manual-arrival request flow; ensure only GPS validation or a customer/admin-approved request can transition to `arrived`. Update the dashboard and regression tests.

### FB-02 — Administrator overtime confirmation accepts unbounded billing values

- **Priority:** High
- **Classification:** Confirmed by source inspection.
- **Evidence:** `admin/bookings.php` around lines 13–50 casts `confirmed_price` and `confirmed_hours`, checks only that a booking exists and `requires_admin_review` is truthy, then updates by booking ID. It does not lock/recheck the booking inside the transaction, enforce a nonnegative/capped range, or condition the update on the review flag still being set. The form permits up to 24 hours while describing an 8-hour standard cap; price is independently editable.
- **Reproduction:** As admin, POST `confirm_overtime_price` with an eligible review booking and arbitrary submitted price/hours; repeat concurrently while both requests observe the review flag. This path was not executed in this audit.
- **Expected vs actual:** Expected validated limits, documented reason, current-state lock, and one adjustment. Actual server trusts numeric casts and can race/replay before the review flag is cleared.
- **Impact:** Incorrect billing/payout values or duplicate history, notification, and audit side effects.
- **Proposed fix:** Define the allowed pricing policy, lock the booking, validate finite positive values and the policy caps, conditionally transition the review flag once, and test concurrent admin submissions.

### FB-03 — Final bill can use a rate different from the booking-time quote

- **Priority:** Medium
- **Classification:** Confirmed by source inspection.
- **Evidence:** `BookingService::createBooking()` saves the worker's locked `hourly_rate` in `bookings.total_price` at booking time (around lines 279–332). `BookingService::complete()` later reads the worker's current `worker_profiles.hourly_rate` and overwrites `total_price` (around lines 1217–1227). `customer/history.php` labels the field only “Amount”; booking UI shows the listed hourly rate.
- **Reproduction:** Create/accept a booking at one rate, change the worker profile rate, then complete the booking. Completion uses the later rate. No such profile-rate mutation was executed.
- **Expected vs actual:** Expected final billing to honor a rate clearly agreed at booking time (or explicit re-quote/consent). Actual saved value is not a stable rate snapshot and is overwritten at completion.
- **Impact:** Customer's final amount can change after booking without a confirmation step; the stored booking-time amount is ambiguous between hourly quote and final bill.
- **Proposed fix:** Persist an explicit booking-time rate/estimate field and use it in final calculation; label estimate, final amount, review status, and payment receipt separately.

### FB-04 — Unrated worker cards can display 5.0 stars

- **Priority:** Medium
- **Classification:** Confirmed by source inspection; fixed in follow-up on 2026-10-27 and verified with targeted formatter checks plus JavaScript syntax validation.
- **Evidence before fix:** `api/dss.php` returns numeric zero and `review_count=0` when a worker has no reviews. The prior `assets/js/booking.js` display code formatted `Number(w.avg_rating || w.rating || 5)`. JavaScript treats a legitimate zero as false and fell back to 5.
- **Reproduction:** Return an eligible worker with `avg_rating=0`, `rating=0`, and `review_count=0`; render the recommendation card.
- **Expected vs actual:** Expected an unrated/new-worker label or “No reviews”. Before the fix, cards showed 5.0 with zero reviews; now the affected display surfaces show “No reviews”.
- **Impact:** The previous behavior could mislead customer comparisons and trust in recommendation rankings.
- **Resolution:** `assets/js/booking.js` now renders “No reviews” without a star for zero-review workers across the selection summary, map popup, and recommendation card. Rated workers keep their numeric rating and review count; the 5.0 fallback was removed.

### FB-05 — Worker dashboard selects one active booking nondeterministically; GPS storage is worker-wide

- **Priority:** Medium
- **Classification:** Confirmed by source inspection; cross-booking disclosure scenario not separately reproduced.
- **Evidence:** `worker/dashboard.php` selects `accepted`, `arrived`, or `in_progress` using `LIMIT 1` without ordering (around lines 51–63) and derives one `activeTravelBookingId`. Its GPS loop includes that booking ID only for the selected traveling row (around lines 400–418). `api/geofence.php` stores a single `worker_locations` row keyed by worker ID; customer tracking reads that worker-wide row after checking only that it is newer than the booking's travel start.
- **Reproduction:** Give one worker multiple accepted bookings, start travel on more than one or arrange the selected row to differ from the intended job, then inspect dashboard actions and each authorized customer's tracking endpoint. This multi-booking case was not executed.
- **Expected vs actual:** Expected deterministic per-booking actions and location authorization/isolation. Actual dashboard picks an arbitrary row, and location storage/query is per worker rather than per booking.
- **Impact:** Dashboard actions may target an unexpected booking; overlapping travel sessions can expose the same precise location to participants on separate bookings.
- **Proposed fix:** Enforce one active travel session per worker or persist/query location by booking/session ID, and select the intended active booking deterministically. Add two-booking cross-account tests.

### FB-06 — Certification approval sends a false account-verification notice

- **Priority:** Medium
- **Classification:** Confirmed by source inspection.
- **Evidence:** `admin/verifications.php` updates `users.is_verified` only when `type === 'verification'`, but the shared post-approval notification around lines 120–128 uses the title “Account Verified!” and says the worker can go online for every approved submission, including a certification.
- **Reproduction:** Approve a worker certification while the account remains unverified; inspect the notification.
- **Expected vs actual:** Expected a certificate-specific notice and account availability guidance. Actual message asserts account verification even though that state is unchanged.
- **Impact:** Worker receives inaccurate instructions and may believe account-level approval is complete.
- **Proposed fix:** Choose notification text based on submission type and account state; write tests for identity and certification approval separately.

### FB-07 — Review-report moderation can replay stale decisions and leave partial state

- **Priority:** Medium
- **Classification:** Confirmed by source inspection.
- **Evidence:** `admin/complaints.php` report-dismiss/remove actions update without requiring `status='pending'`; review removal, average recalculation, and audit writes are not in a single transaction. The direct visibility toggle also reads then writes without transaction/conditional state update. Audit “before” state in the remove path is hard-coded visible.
- **Reproduction:** Replay a stale dismiss/remove request or force failure after the report/review write but before rating/audit writes. No admin moderation action was executed.
- **Expected vs actual:** Expected idempotent current-state transitions and consistent review, aggregate, report, and audit state. Actual stale actions can overwrite a decision; an intermediate failure can leave partial moderation.
- **Impact:** Incorrect public visibility/ratings and unreliable moderation/audit records.
- **Proposed fix:** Lock report and review rows, require current pending/visible state, group related updates and audit entry in one transaction, and derive the audit before-state from locked rows.

### FB-08 — Ordinary complaint replies overwrite earlier participant statements

- **Priority:** Medium
- **Classification:** Confirmed by source inspection.
- **Evidence:** `api/complaints.php` locks and makes worker-no-show `respondent_reply` single-use, but the other complaint reply branch updates `customer_reply` for either participant without a lock, prior-reply check, or status gate (around lines 102–115).
- **Reproduction:** A participant posts a valid reply to a non-worker-no-show complaint, then posts a second reply; the second replaces the first. Not executed.
- **Expected vs actual:** Expected an attributable, durable participant statement or an explicit edit/revision history. Actual last reply overwrites the same field.
- **Impact:** The complaint record can lose evidence and does not reliably preserve who made the current statement.
- **Proposed fix:** Use role-specific immutable replies/revisions with author and timestamp, or enforce a one-time reply rule consistently.

### FB-09 — Filing a worker-no-show allegation cancels the booking before adjudication

- **Priority:** Medium
- **Classification:** Policy decision required; behavior is confirmed by source and documented in README.
- **Evidence:** `api/complaints.php` calls `BookingService::fileWorkerNoShowComplaint()` for a permitted customer allegation. The service cancels the accepted booking while recording the open complaint. The response explicitly says the allegation is not upheld by filing.
- **Reproduction:** Customer files an eligible worker-no-show report; booking becomes cancelled while complaint status is open.
- **Expected vs actual:** The audit requirement says complaint filing should not unexpectedly alter booking status. Actual special-case no-show filing does alter it; README describes the cancellation as intended reservation release.
- **Impact:** A customer may perceive cancellation as an adjudicated outcome or lose a booking before review, even though no-show claims remain unproven.
- **Proposed fix:** Confirm the intended policy and make the consequence prominent before submission; if retaining, preserve an explicit cancellation reason and test that only eligible accepted bookings are affected. Do not equate cancellation with complaint uphold.

### FB-10 — Multiple fresh-schema scripts create ambiguous deployment paths

- **Priority:** Medium
- **Classification:** Confirmed by source inspection; behavior on a clean production install not executed.
- **Evidence:** README identifies `db/install.sql` as the fresh-install source of truth and system check parses it. `db/skilledworkers.sql` also creates and selects a database, while `db/schema_reconciled.sql` creates/selects `skilledworkers`; migration files separately modify schema. Their setup assumptions and column/table definitions are not identical.
- **Reproduction:** Follow different schema files on separate empty databases, then compare required columns against current PHP/system-check expectations. No schema was imported or modified during this audit.
- **Expected vs actual:** Expected one unambiguous supported fresh-install path and a separate documented upgrade path. Actual repository contains competing SQL entry points with differing database-selection behavior.
- **Impact:** Operator may provision a schema that does not match the current code, or apply fresh-install scripts to an existing database.
- **Proposed fix:** Keep one canonical installer, clearly mark legacy snapshots as non-installable, and document/test an explicit migration path for upgrades.

### FB-11 — Tracking freshness exists, but no travel-session maximum/extension rule was found

- **Priority:** Medium
- **Classification:** Confirmed by source inspection; expected product policy needs confirmation.
- **Evidence:** `api/geofence.php` limits location-fix freshness to 60 seconds and ends eligibility on booking/account state changes. `BookingService::startTravel()` sets travel start; inspected handlers/config expose no session expiry or extension mechanism. A watchdog cleanup of old location rows is not a live-session expiry rule.
- **Reproduction:** Keep a booking accepted with `travel_started_at` set and keep submitting fresh locations; the inspected eligibility logic has no elapsed-session cutoff.
- **Expected vs actual:** The audit brief asks to verify approved timeout/extension behavior. Actual inspected runtime logic enforces fresh fixes and terminal-state endings, but no travel-session max duration or extension workflow was found.
- **Impact:** Precise location access can continue for an indefinitely long accepted travel state if the worker keeps sending fresh fixes.
- **Proposed fix:** Confirm whether a maximum duration/extension policy exists. If required, implement a server-enforced booking-scoped expiry with explicit extension and audit—not merely a client timer.

### FB-12 — No cash receipt/payment-confirmation path is implemented

- **Priority:** Medium
- **Classification:** Policy decision required; confirmed by source inspection.
- **Evidence:** Booking completion updates status and billing fields in `BookingService::complete()`; the inspected bookings schema has no payment-received/receipt field and no completion action records cash collection. `assets/js/booking.js` describes “Cash upon completion”.
- **Reproduction:** Complete a job and inspect its row/history; completion creates a bill but no cash-received record.
- **Expected vs actual:** A payment label might imply the cash has been collected. Actual code calculates a final amount but does not confirm settlement.
- **Impact:** Customer, worker, and admin may confuse an invoice/final amount with paid cash.
- **Proposed fix:** Keep billing status and payment receipt distinct; clarify the copy and define who records cash receipt and what evidence/audit is required.

### FB-13 — Apache upload protections have no verified Nginx equivalent

- **Priority:** Medium
- **Classification:** Suspected—needs verification on any Nginx deployment.
- **Evidence:** Private upload directories contain Apache `.htaccess` rules; no Nginx configuration or equivalent deployment instructions were found. The release builder includes `.htaccess` files, which Nginx does not interpret. The authorized `api/serve_document.php` route has participant/admin checks, and direct proof/job URLs were denied in the tested Apache environment.
- **Reproduction:** On an Nginx deployment, request a private proof/document URL directly from `assets/uploads`; this deployment was not available.
- **Expected vs actual:** Expected direct access protection on every supported web server. Actual Apache behavior is tested; Nginx behavior is unknown.
- **Impact:** Private identity documents, complaint evidence, or job media may be directly retrievable if Nginx serves the upload path without equivalent deny rules.
- **Proposed fix:** Keep private files outside the web root where practical or provide and test equivalent Nginx deny rules as part of deployment acceptance.

### FB-14 — Public DSS exposes a precise saved worker service pin

- **Priority:** High
- **Classification:** Confirmed by source inspection; privacy impact depends on whether the saved pin is a residence.
- **Evidence:** `api/dss.php` returns the worker's saved `map_lat`/`map_lng` as public `lat`/`lng` fields and labels them `location_type='saved'`; the source comment explicitly says current GPS is not exposed. The worker dashboard describes the pin as a worker's “home or shop location”. The API sets public `phone` to `null`.
- **Reproduction:** Request public DSS results and inspect the worker's `lat`/`lng`; no authentication is required for discovery.
- **Expected vs actual:** Expected no precise live GPS/private contact details; current GPS and phone are not returned, but an exact saved home-or-shop coordinate is returned publicly.
- **Impact:** When a worker uses a home address as their service base, discovery can disclose their residence coordinates even while offline.
- **Proposed fix:** Confirm worker consent and intended disclosure; expose an approximate/service-area point or city-level location publicly, and keep precise coordinates limited to authorized booking operations.

## F. Tests executed and untested scenarios

### Executed tests

| Test/check | Result | Scope limitation |
|---|---|---|
| `tests/test_booking_tracking_policies.php` | Passed | SQLite in-memory ranking/policy checks; does not prove MariaDB locking. |
| `tests/test_scheduling_and_rescheduling.php` | Passed, 12 cases | MariaDB 10.4 test DB; fixtures rolled back. Does not prove simultaneous double-submit behavior. |
| `tests/test_install_api_flows.php` | Passed | Local HTTP API scenarios on synthetic accounts/records, including GPS validation, authorization, manual approval and arrival; importantly, it also expects direct worker self-arrival to succeed (FB-01). |
| `tests/test_early_check.php` | Passed | Test DB timing/proof/completion/billing and duplicate checks; does not cover every role/UI path. |
| `tests/test_booking_watchdog.php` | Passed | Includes two-connection MariaDB advisory-lock exclusion; does not establish travel-session expiry behavior. |
| `tests/test_private_booking_media.php` | Passed | Direct proof/job URLs denied; authorized customer retrieval and unrelated-customer denial tested. |
| `tests/test_password_login_regression.php` | Passed, 6 cases | Regression test; no user registration/email delivery. |
| `tests/test_google_oauth_state.php` | Passed, 173 assertions | Test integration/state path; no live Google provider exchange. |
| `tests/test_configured_reset_url.php` | Passed, 14 assertions | Configured URL regression; no real reset email sent. |
| `tests/test_dss.php` | Passed | DSS API and sort modes against `skilledworkers_test`; this did not include a displayed unrated-worker card regression. |
| Worker rating display formatter check | Passed | Executed formatter logic for zero reviews, a rated worker, and a zero-valued rating with a review; not a full browser-rendered booking-card test. |
| PHP syntax checks | Passed | 19 core workflow/auth/admin PHP files linted. |
| `node --check assets/js/booking.js` | Passed, including follow-up | Syntax only, not full browser behavior. |
| Browser login check | Passed for observed checks | Login rendered at 1365×844 and 390×844 with no horizontal overflow; only public/login UI. Guest booking redirected to login as expected. |

### Not tested / unavailable

- Real SMTP/email delivery, resend/retry limits under mail-provider failure, real Google OAuth identity exchange, and production secrets/configuration.
- Concurrent customer booking submissions on separate connections, concurrent worker accept/reschedule collisions, and concurrent admin overtime submissions.
- Authenticated role-by-role desktop/mobile visual rehearsal, keyboard-only flows, failed proof upload recovery, denied GPS permission, network loss/reconnect, and mobile browser behavior while Google Maps backgrounds the worker dashboard.
- Live tracking privacy with two simultaneous bookings for one worker and actual timeout/extension behavior.
- All admin moderation, suspension/restoration, account deletion, category, certificate, portfolio, and billing actions in a browser.
- Nginx deployment, release archive contents on a real release run, and production-scale query/polling behavior.
- No production account, database, mail log, or real user record was used or inspected.

## G. Recommended beta exclusions and known limitations

Until blockers are resolved, exclude or gate:

1. **Manual arrival without independent confirmation.** Do not treat the worker self-report action as verified arrival.
2. **Overtime billing finalization.** Keep the administrator billing review path out of customer-facing settlement until limits, locking, reason, and retry behavior are validated.
3. **Multi-booking live tracking for one worker.** Avoid concurrent tracking sessions until job selection and location isolation are made deterministic.
4. **Cash settlement claims.** Present amounts as estimates/final bills, not payment received, until a receipt/settlement state is defined.
5. **Nginx deployment.** Use only a deployment where private upload denial is verified, or add equivalent Nginx protections before beta.
6. **Public worker location.** Do not expose home-based saved pins until the disclosure policy is confirmed or coordinates are generalized.
7. **No-show complaints.** Confirm and disclose that filing the special worker-no-show allegation cancels the accepted booking before administrator adjudication.

Other supported features—verification, schedules, booking history, complaints, reviews, and audit records—should be preserved. Consolidation should focus on a canonical schema installer and clearer state/notification behavior, not removal of these features.

## H. Manual beta rehearsal checklist

- [ ] Use synthetic customer, worker, and admin accounts; confirm distinct `users.id` and `worker_profiles.id` values are handled correctly.
- [ ] Verify login, logout, suspended-account rejection, guest booking-context return, and password reset without real email delivery.
- [ ] As customer, compare rated and unrated worker cards; confirm rating, review count, rate, distance, and DSS wording.
- [ ] Select an available slot; submit twice and verify a single booking, worker notification, customer confirmation, and visible pending-acceptance wording.
- [ ] As worker, accept/decline and attempt stale/repeated actions; verify correct booking IDs and customer feedback.
- [ ] Propose a reschedule, verify the original slot remains reserved, and test accept/reject/expired/unavailable proposal behavior.
- [ ] Verify no location is shared before explicit Start Travelling; use two bookings to check selection and participant isolation.
- [ ] Exercise valid and invalid GPS fixes, denied permission, stale fix, manual request, and customer/admin approval. Confirm worker self-report cannot bypass approval.
- [ ] Start service only after confirmed arrival; verify actual server timestamps and duplicate protection.
- [ ] Complete with valid/invalid proof, verify preview/retry, actual elapsed duration, final billing state, and no implied cash receipt.
- [ ] Test customer review once, participant chat/evidence authorization, complaint reply persistence, no-show cancellation disclosure, and admin adjudication.
- [ ] As admin, test account status, verification/certificate notices, booking billing review boundaries, complaint/review moderation retries, audit entries, and notification failure recovery.
- [ ] Repeat key pages at desktop and mobile sizes; check focus order, persistent errors, confirmation dialogs, fixed controls, and network retry behavior.

**Conclusion: NOT READY** for an unrestricted beta until at least FB-01, FB-02, and FB-14 are resolved and FB-03/FB-05 are addressed or explicitly gated. The tests establish a useful isolated baseline, not complete end-to-end coverage or a claim that the system is secure or production-ready.
