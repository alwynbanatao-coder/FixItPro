# FixItPro Booking, DSS, and Tracking Review

> Follow-up MariaDB regression tests subsequently covered the watchdog, no-show, late-cancellation, availability-note, scheduling, and expiry changes; this review retains its original point-in-time scope and limitations.

## Scope and evidence

This review traces the current PHP, JavaScript, SQL, and expiry-task implementation for customer discovery/booking, worker scheduling/actions, tracking/arrival, and complaint submission. It is not a claim that the production deployment or the whole authentication system is secure.

The source was inspected directly. One focused PHP test ran against an in-memory SQLite database. PHP lint was run on the changed PHP files. No configured application database, production record, real GPS device, browser session, or third-party service was used. The SQLite test does not verify MySQL/MariaDB SQL syntax, transaction isolation, `FOR UPDATE`, deadlock behavior, or concurrent requests.

The code distinguishes `bookings.customer_id` and `bookings.worker_id` as `users.id`. In contrast, `worker_services.worker_id`, `worker_schedule.worker_id`, and `worker_unavailable_dates.worker_id` reference `worker_profiles.id`. `AppointmentValidator::getWorkerContext()` performs the user-to-profile lookup; do not substitute one identifier for the other.

## Current end-to-end workflow

| User action | Entry/UI and request | Handler/service | Data and resulting state |
|---|---|---|---|
| Search workers by service/location | `customer/book.php`, `assets/js/booking.js`; GET `api/dss.php` with category and search coordinates | `api/dss.php` queries eligible verified worker accounts, active categories, services, saved service-area pins, reviews, and current job status; `WorkerRecommendationRanker` scores/sorts | Read-only discovery response. `users.id` is returned as the worker identifier. Public results now use saved service-area coordinates, not current GPS; phone is not returned. |
| Select worker and view slots | Booking page calls GET `api/worker_slots.php?worker_id=…&date=…` | `BookingService::getAvailableSlots()` calls `AppointmentValidator::validateAppointment()` for each standard start time | Returns available/unavailable slots and reasons. Full estimated duration, current eligibility, category, working hours, blackout date, radius, and active interval conflicts are checked. |
| Submit booking | `customer/includes/book_helpers.php` handles a CSRF-protected form POST (`confirm_booking`); the UI also supplies an idempotency token | `BookingService::createBooking()` reloads/locks the worker profile, revalidates through `AppointmentValidator`, creates the booking, history and notifications in one transaction | New `bookings` row is `pending`, with `pending_expires_at`; worker/customer IDs are `users.id`; assigned service/rate and booking details are saved. An optional job-photo upload is deleted if the database transaction fails. |
| Accept, decline, or propose another time | Worker dashboard/navigation forms POST `api/booking.php` with CSRF; server checks current account, role, and booking ownership | `BookingService::accept()`, `decline()`, or `reschedule()` | `pending → accepted`, `pending → declined`, or `pending → reschedule_requested`; accepted/declined/proposed actions write `booking_status_history` and notifications transactionally. Acceptance revalidates availability. |
| Respond to a proposal | Customer booking history POSTs `accept_reschedule` or `reject_reschedule` to `api/booking.php` with CSRF | `BookingService::acceptReschedule()` / `rejectReschedule()`; `cron/expire_bookings.php` invokes `expireStaleBookings()` | Acceptance rechecks the proposed slot under the worker-profile lock, changes `scheduled_at`, and moves to `accepted`. Rejection/expiry clears the proposal and retains the original appointment as `pending`, with a refreshed pending deadline; if the original time has passed, it becomes `overdue`. |
| Start travel and submit GPS | Worker chooses **Start Travelling** via POST `api/booking.php`; navigation obtains browser geolocation and POSTs JSON to `api/geofence.php` with booking ID, coordinates, accuracy, fix timestamp, and CSRF token | `BookingService::startTravel()` records the travel timestamp/history and notifies the customer. `api/geofence.php` derives worker identity from the active worker session and stores valid fixes only; GPS writes do not change booking status | Travel is an event while booking status remains `accepted`. `worker_locations` stores the latest fix; `travel_started_at_ms` prevents exposing fixes from before the tracking start. Fixes must be valid, fresh, accurate, in the service area, and newer than the prior fix. |
| View worker location | Customer-owned `customer/tracking.php` polls GET `api/geofence.php?action=get&booking_id=…` with session-cookie authorization; booking status is refreshed through GET `api/booking_status.php` | `api/geofence.php` checks booking ownership, status, travel start, proposal state, and both accounts’ active status on each location read | Only the booking customer sees precise location while the booking remains `accepted`, the explicit travel event is active, and no proposal is open. Responses distinguish waiting, live, stale/last-known, and ended tracking. |
| Arrive and start work | Worker explicitly submits **Mark as Arrived** and then **Start Service** through `api/booking.php`; manual arrival can instead be requested and confirmed by the customer or administrator | `BookingService::arrived()` checks assigned worker, active travel, eligible booking state, and no open proposal; it does not compare arrival time with the appointment. `BookingService::start()` requires `arrived` and also has no appointment-relative time restriction. Both timestamps use actual server time. | `accepted → arrived → in_progress`; arrival method and actor are retained in history. GPS proximity never changes booking status, and arrival does not automatically start service. |
| Complete or cancel | Worker submits completion proof using POST `api/booking.php`; customer/worker cancellation uses the same CSRF-protected endpoint; administrator can resolve overdue records | `BookingService::complete()` / `cancel()` | Completion requires proof and records `completed`, history, price/duration, and notifications transactionally. Cancellation clears proposal/travel state and closes pending manual-arrival requests. Tracking reads end when the booking leaves the authorized accepted-travel state. Current billing values are not proof that cash was collected. |
| Report a problem | Participant submits a CSRF-protected POST to `api/complaints.php` | Complaint handler checks participation; a ghosting report uses recorded GPS arrival evidence, not current or missing location fallback | A complaint is inserted as an open allegation and notifies the other participant. Filing no longer cancels or otherwise changes the booking. The administrator separately resolves the case. |
| Chat | Customer/worker chat UI uses `api/chat.php` | Chat handler checks booking participation | Messages are associated with the booking/participants. This review did not retest the chat endpoint’s broader account-suspension behavior. |

### Status-transition table

| Current state | Action / actor | Prerequisites and validation | Result | Side effects |
|---|---|---|---|---|
| — | Customer submits booking | Authenticated active customer; verified/active eligible worker; service/category, location, time and schedule pass shared validator; CSRF | `pending` | Booking row, explicit pending deadline, initial status history, deduplicated notifications |
| `pending` | Worker accepts | Own booking; pending request unexpired; worker lock; full schedule/conflict validation rerun | `accepted` | Status history and customer notification |
| `pending` | Worker declines | Own booking; non-empty reason; compare-and-set status update | `declined` | Reason retained in notes/history; customer notification |
| `pending` | Worker proposes | Own pending booking unexpired; proposed appointment passes shared rules; proposal deadline is no later than original appointment | `reschedule_requested` | Original `scheduled_at` remains the reservation; proposal and expiry fields saved; history/notification |
| `reschedule_requested` | Customer accepts | Matching open proposal; before expiry; worker lock; availability rechecked | `accepted` at proposed time | New schedule, proposal/travel/old arrival evidence cleared; history/notification |
| `reschedule_requested` | Customer rejects or expiry job expires proposal | Proposal is current and matches the booking; original appointment has not passed | `pending` on original time | Proposal cleared; refreshed pending expiry; history/notifications |
| `reschedule_requested` | Original time passes before proposal closure | Expiry/reject/accept path detects original time has passed | `overdue` | Proposal cleared; booking remains for explicit follow-up; visible to administrator |
| `accepted` | Worker explicitly starts travel | Worker owns booking; no open proposal; not already started | `accepted` with travel event | `travel_started_at` and millisecond timestamp; same-status history event; customer notification |
| `accepted` | Worker explicitly marks arrived | Assigned worker; travel active; no open proposal; no appointment-relative arrival window | `arrived` (`arrival_method='manual'`) | Worker-attributed history, actual server arrival timestamp, customer notification; GPS coordinates remain empty; pending arrival request is closed |
| `accepted` | Manual arrival approved | Worker request exists; customer confirms, or administrator provides required rationale/evidence; no appointment-relative arrival window | `arrived` (`arrival_method='manual'`) | Decision and evidence retained; actual server arrival timestamp, history and notifications; explicitly not GPS-verified |
| `accepted` | Manual arrival rejected | Participant/admin authorization and pending request | Remains `accepted` | Request decision retained; worker notified |
| `arrived` | Assigned worker explicitly starts service | Active authorized worker; confirmed arrival; locked eligible booking; no appointment-relative start restriction | `in_progress` | Actual server `started_at`, status history, and customer notification |
| `in_progress` | Worker completes | Assigned worker or existing administrator action; active worker account; valid actual `started_at`; valid completion proof; start timestamp is not in the future | `completed` | Actual server `completed_at`; duration uses actual elapsed time from `started_at`; proof, billing fields, history and notifications |
| `pending`, `accepted`, `reschedule_requested` | Customer/worker cancels | Participant owns booking; status is cancellable | `cancelled` | Proposal/travel/manual-request state closed, history and notification |
| `overdue` or another state | Administrator cancels | Admin route/action; service transition rules permit administrator override | `cancelled` | History and participant notifications |

`declined`, `cancelled`, and `completed` are terminal for ordinary participant transitions. Administrator override behavior remains broader and should continue to be reviewed/audited as a separate policy.

## DSS eligibility and ranking

### Eligibility filters

The API filters to active worker accounts with worker role, verified identity, verified email, a worker profile, and (when a category is requested) a matching active category. A worker must have a valid saved service-area coordinate inside the configured Bacolod boundary. A positive service radius excludes search points beyond that radius; `NULL`/zero means no worker-specific limit. Missing or invalid saved coordinates exclude a worker. Live GPS freshness is no longer an eligibility input for public discovery.

Offline workers who do not accept advance bookings are now excluded from results and from the preselected-worker booking path. Offline workers who accept advance bookings remain discoverable, with same-day/offline constraints enforced by the appointment validator. Workers currently `arrived` or `in_progress` are marked busy and cannot be booked immediately, but may still be selected for a different eligible time.

DSS does not receive a proposed appointment date/time, so it cannot filter against that exact slot’s working hours, blackout date, pending request, or interval conflicts. It is therefore a recommendation list, not an availability guarantee. The slot API and final booking/acceptance validation remain authoritative and cannot be overridden by a high ranking score.

### Ranking inputs and formula

Default implementation values are rating/proximity/availability weights `0.40/0.40/0.20`, Bayesian `m=3`, prior `3.5`, and a `25 km` linear proximity normalization. The weighted score is:

```text
rating score       = clamp(((review_count * raw_average) + (m * prior)) / (review_count + m) / 5, 0, 1)
proximity score    = 1 - min(straight_line_km / 25, 1)
availability score= 1.0 for online and not busy; 0.3 for online but busy; 0 for offline
final score        = rating_score * 0.40 + proximity_score * 0.40 + availability_score * 0.20
```

The first/default sort orders descending final score then ascending `users.id`; rating, distance, and price sorts also use deterministic ID tie-breaks. Distance uses Haversine straight-line kilometers, not road distance or travel time. New workers with no reviews receive the Bayesian prior for ranking and a “New Verified Provider” explanation. Stale GPS does not change their public ranking because only saved service-area coordinates are used. Score explanations and proximity text say “straight-line”.

The DSS implementation batches secondary skills/review/portfolio/certification reads for selected workers, although the initial query still has correlated aggregate subqueries. Public responses keep the saved service-area pin for map display. That pin can be precise and its provenance is uncertain for legacy records because `migration_advance_booking.sql` backfilled some saved pins from profile coordinates. Decide whether the saved pin is intentionally public and whether old backfilled pins need worker reconfirmation. This patch does not expose a worker’s current GPS or phone through DSS.

## Location, arrival, and tracking behavior

- Worker identity is derived from `getCurrentUser()` after a role-specific active-account guard; the GPS API does not trust a submitted worker ID.
- Cookie-authenticated GPS writes require a JSON CSRF token. Worker GPS updates are sent from `worker/dashboard.php` with CSRF, coordinates, browser fix timestamp, and accuracy; when travel has started, the sender also includes the active booking ID for booking-specific customer tracking. `worker/navigate.php` now redirects to the dashboard.
- GPS input requires finite latitude/longitude in range, accuracy greater than zero and at most `MAX_ARRIVAL_ACCURACY_METERS` (currently 50 m), a fix no more than 60 seconds old, no future timestamp, Bacolod boundary compliance, and monotonically newer timestamp than the stored fix.
- GPS upload remains validated for location sharing (freshness, accuracy and service boundary), but neither GPS updates nor appointment-relative arrival timing automatically change booking status. Normal and customer/admin-confirmed manual arrivals are not restricted by how early or late they are. GPS freshness and accuracy requirements still apply to location updates. Starting work and completion retain their separate early-start checks. The existing appointment-relative check in the worker no-show complaint path remains solely a GPS-evidence eligibility rule; no-show filing timing and adjudication are unchanged.
- Tracking starts only when the assigned worker explicitly starts travel for an accepted booking. The API checks customer ownership, booking state, travel timestamp, proposal state, and both account-active flags on every read. Arrival, service start, cancellation, rescheduling, completion, or account suspension ends access. If the worker goes offline or a fix is stale/inaccurate, an authorized customer receives a timestamped “Last known location”, not a “Live” label.
- Customer polling serializes location/status requests, uses timeouts and bounded exponential backoff, stops after repeated failures or page exit, and explicitly labels stale markers. Worker navigation throttles location POSTs, avoids overlapping requests, surfaces API/GPS errors, and bounds booking-status polling.
- No location history is retained by `worker_locations`; it is a latest-fix row. A worker's explicit arrival report is stored as manual with the actual server timestamp and is never represented as GPS-verified. No-show allegations use recorded GPS arrival evidence, not a present or missing-location fallback; the complaint's own eligibility timing remains separate from arrival recording.
- Without booking destination coordinates, workers can still explicitly report arrival; the UI labels that report as manual, not GPS-verified. GPS failures, timeout, permission denial, low accuracy, and server rejection remain visible non-GPS outcomes.

## Confirmed defects and implementation changes

1. **Public live-location/contact leakage in discovery paths (F-02).** DSS previously preferred live/current GPS. A separate preselected-worker payload and public profile query also inspected live/current coordinates. Public discovery now uses saved service-area coordinates only, preselection no longer serializes live coordinates, and the public profile no longer queries or labels live GPS. DSS no longer selects/returns a worker phone number. Offline workers who disallow advance booking are no longer offered as eligible discoveries. Exact saved pins remain visible; this is a separate privacy-policy decision.
2. **Ghosting allegations previously affected booking state and relied on weak evidence (F-05).** Filing now stores an allegation and notification transactionally without cancelling the booking. Ghosting qualification requires an `arrived` booking with a recorded GPS arrival, valid arrival time, accuracy, and saved arrival distance within the shared radius; manual arrival does not qualify as GPS evidence.
3. **GPS arrival request contract and manual reporting (F-06).** Dashboard GPS writes include JSON/CSRF/booking fields and only save location. Arrival requires an explicit worker action or customer/admin approval of a manual-arrival request; appointment-relative timing does not restrict those arrivals. The booking stores the server-side arrival timestamp and labels the method as manual, with no GPS coordinates.
4. **Availability and booking creation disagreed for expired pending rows (F-10).** Creation’s duplicated conflict query was removed. Slot display, creation, acceptance, and proposal acceptance use the shared validator; explicit `pending_expires_at` is honored with a legacy fallback for rows predating the migration. The expiry job handles the explicit deadline and restoring a pending request after proposal rejection/expiry refreshes its deadline.
5. **Schedule edits could race booking creation.** Weekly schedule edits now lock the worker-profile row before checking reservations and writing the schedule, matching booking writers’ serialization lock. Active, unexpired pending and other reservation states are checked in that same transaction; expired pending requests do not unnecessarily prevent a schedule change.
6. **DSS eligibility and score logic were difficult to test independently.** Availability eligibility is shared with `AppointmentValidator`; scoring and deterministic sort logic are extracted to `WorkerRecommendationRanker` and used by the endpoint. This preserves the configured weights/formula; it does not add or change ranking policy.
7. **Navigation/status polling and API errors were not consistently recoverable.** Navigation avoids overlapping GPS writes, throttles them, cancels its GPS watch/request on page exit, reports location failures, and uses bounded backoff for booking status. The geofence API distinguishes client/business validation errors from database failures.
8. **Expiry-job web invocation was a state-changing GET guarded only by session presence.** The browser path now requires an active administrator and CSRF-protected POST; CLI execution remains available for scheduled operation. No in-repository browser caller was found.

## Remaining defects, policy questions, and assumptions

- Public discovery still emits precise worker-selected `service_lat`/`service_lng` pins for the map. They are not live GPS, but public precision and legacy backfill provenance need a product/privacy decision.
- DSS has no intended appointment date/time input. It cannot promise a conflict-free or schedule-valid slot; that guarantee belongs to the slot and booking endpoints.
- An accepted/pending booking is revalidated against current worker availability when accepted. A worker changing offline/advance settings after the customer submits may cause acceptance to fail. Confirm that is intended, or persist the submission-time eligibility policy.
- `migration_advance_booking.sql` historically copies profile GPS into saved service coordinates. Existing values may therefore not have the same provenance as new worker-selected pins.
- Existing authentication guard coverage elsewhere is not globally resolved. In-scope booking, complaint, geofence, status, and the web expiry-job paths use `requireLogin()`/active-account checks, but other APIs such as chat/notification paths still require a separate F-03 audit.
- Billing remains outside this change: slot conflicts reserve the configured two-hour estimated interval while booking creation writes `duration_hours=1.0`; completion later recalculates from the worker’s current rate, stores an invoice-like amount, and has no payment-collection confirmation. Do not describe `total_price` as cash collected. Resolve the reservation/estimate/final-billing contract separately (F-09/F-11).
- Admin cancellation/overdue decisions and complaint adjudication/reversals need continued audit-policy review. Complaint replies still use the existing single mutable response field.
- Existing upload paths may remain directly addressable depending on Apache/Nginx configuration. This task did not change upload serving or deployment web-server rules.
- No evidence was gathered that the expiry cron is actually scheduled or monitored in a deployed environment.
- Server/PHP/DB timezone agreement, migration compatibility with the deployed MySQL/MariaDB version, row-lock behavior, and all external-browser GPS behaviors remain unverified.

## Database and deployment requirements

No migration was run. Existing deployments must back up the database and apply `db/migration_booking_tracking_arrival.sql` before deploying the new booking/tracking code. It adds proposal and pending expiry timestamps, travel and arrival evidence columns, location fix accuracy/timestamps, the `overdue` status value, and `booking_arrival_requests`; it does not rewrite existing booking/location data. Fresh baseline schemas `db/skilledworkers.sql` and `db/schema_reconciled.sql` were aligned with these fields.

The new migration expects the existing `bookings.proposed_time` and `worker_locations` table. For installations starting from older schemas, apply the project’s required preceding schema migrations (including `db/migration_advance_booking.sql`) in the deployment’s established order, then apply this migration. Verify the resulting enum/columns/table in a non-production clone first, confirm the database engine accepts the migration’s `ADD COLUMN IF NOT EXISTS` syntax, and only then schedule production deployment with an operator-approved backup/rollback plan.

No new runtime configuration value is required. Existing policy constants remain: estimated duration, pending/proposal expiry, arrival radius, maximum arrival accuracy, overtime-review threshold, and maximum billable hours. Arrival, starting service after confirmed arrival, and completion after service start have no appointment-relative time window. Completion still requires an in-progress booking, an actual valid start timestamp, and proof; it records actual server completion time and uses elapsed time from start for the existing billing rules. Worker no-show complaint timing and its appointment-relative GPS-evidence eligibility check remain separate complaint rules and were not changed. A recurring CLI invocation of `cron/expire_bookings.php` is still required for timely state cleanup; validators also treat expired pending requests as non-reservations if the cron is delayed.

There is no `DEPLOYMENT.md` in the inspected workspace. Deployment guidance is recorded here rather than inventing a second deployment document.

## Tests and verification

### Executed

- `C:\xampp\php\php.exe tests\test_booking_tracking_policies.php` — passed. The test uses an in-memory SQLite schema and synthetic IDs/accounts. It exercises the real `AppointmentValidator` for category and full-duration eligibility, active versus expired pending conflicts (including legacy null deadlines), accepted reservations, offline advance-booking policy, unrated-worker Bayesian prior, configured weighted scoring, and deterministic sorting.
- PHP lint — passed for all changed PHP files, including the endpoint/service/UI files, expiry job, and focused tests.
- `node --check assets\js\booking.js` — passed. PHP-templated inline scripts in customer tracking and worker navigation/dashboard were extracted with PHP expressions neutralized, then parsed with `node --check`; this is syntax checking, not browser behavior testing.

### Not run

- `tests/test_booking_lifecycle.php` was run against `skilledworkers_demo_test`; the lifecycle passed with an explicit worker arrival report. `tests/test_install_api_flows.php` also passed against that isolated database, including a real HTTP GPS update that left booking status accepted followed by an explicit manual arrival transition. No production database was modified.
- No MySQL/MariaDB integration or concurrency/locking test was run. SQLite does not implement this code’s MySQL `FOR UPDATE`, `NOW()`, `DATE_ADD/DATE_SUB`, InnoDB lock, or enum behavior.
- No end-to-end browser/API tests were run for forged/cross-participant booking IDs, suspended sessions, CSRF failures, GPS denial/timeouts, stale/replayed fixes, direct public DSS payloads, arrival bypass, duplicate state transitions, cancellation/completion tracking cutoff, complaint submission, or the real cron schedule.
- No migration was applied. No real worker/customer accounts, email, Google, or production services were contacted.

The synthetic test is not a substitute for an isolated MySQL/MariaDB integration suite. Add and run that suite against a dedicated disposable database before treating transaction, concurrency, and migration behavior as verified.

## Audit finding status

| Finding | Status in this scope |
|---|---|
| **F-02 — Public precise live GPS** | **Addressed in source for DSS and related customer discovery/profile paths.** Public DSS uses saved service-area pins and does not return phone. Precise saved-pin exposure and legacy pin provenance remain a policy/privacy question; no deployment runtime test was run. |
| **F-03 — Suspended sessions on APIs** | **Partially addressed for booking/tracking/complaint and expiry-job paths** through active-account guards. It is not a global authentication fix; direct-session checks remain in out-of-scope endpoints and need a separate audit. |
| **F-05 — Ghosting complaint changes booking state / weak evidence** | **Addressed in source for filing.** Filing is allegation-only and transactional; GPS evidence is recorded and booking-specific. Administrator adjudication/reversal and mutable complaint replies were not redesigned or integration-tested. |
| **F-06 — GPS contract/manual arrival bypass** | **Updated for the selected manual-arrival policy.** GPS writes only update location; GPS proximity never changes booking status. The assigned worker can explicitly report arrival, recorded as manual with no GPS coordinates or verification timestamp. The separate customer/admin approval path remains available for manual-arrival requests. The isolated HTTP integration flow and lifecycle test passed; physical-device GPS behavior was not tested. |
| **F-10 — Expired pending availability mismatch** | **Addressed in source.** Shared validator semantics now drive slot display and booking writes, restored requests receive an explicit deadline, and expiry maintenance honors it. Concurrent InnoDB verification remains outstanding. |
