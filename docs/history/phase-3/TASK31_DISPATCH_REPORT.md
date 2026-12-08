# Task 3.1 — Booking dispatch and pending request reliability

Scope: Task 3.1 only. No Task 3.2 work, commit, push, branch switch, live SQL,
application schema change, reassignment, or new booking status.

## Root causes

The API selected the oldest pending row before applying a separate five-minute
popup window. This starved newer requests. The popup stopped polling, used a local
decrementing timer, and auto-declined on timeout; the dashboard still listed expired
rows. Decline trusted stale data and its frontend ignored unsuccessful responses.
Active-job layout hid the request list. Shared alert-to-toast initialization removed
the dispatch error panel and converted the request count into another notification.
The pre-edit findings are recorded in TASK31_DISPATCH_AUDIT.md.

## Changes

- Shared, read-only queue retrieval for API and dashboard. Filter worker ownership,
  pending status, deadline, active customer/category, and worker approval/profile
  eligibility before ordering by deadline then booking ID. No LIMIT or automatic
  reassignment. Online presence does not exclude advance requests.
- `pending_expires_at` is authoritative. Existing NULL legacy values use the earlier
  of creation plus configured request hours and the scheduled appointment. The
  existing 24-hour policy and maintenance/cron behavior are unchanged.
- API exposes the deadline in ISO 8601 with +08:00, server milliseconds, explicit
  Asia/Manila timezone, all eligible requests, and the shared request-list markup.
- Countdown uses that deadline and a monotonic clock anchored to server time, with
  a half-round-trip estimate for transport delay. No separate browser expiry rule.
- Polling continues with an open popup. In-flight and generation guards prevent
  old responses from undoing newer actions. Polling and action timeouts expose
  understandable errors without automatically retrying mutation requests.
- Closing/Escape only dismisses the popup locally. Other unseen requests can be
  highlighted; a View request button reopens any eligible entry. Per-tab session
  state prevents repeat chimes for the same request.
- Expiry disables actions and refreshes; it never POSTs a decline. API and service
  reject expired actions. Decline locks and rereads the booking, checks ownership,
  role and expiry, and commits history/notification changes atomically.
- Successful popup actions reload authoritative dashboard forms and both interfaces.
  Errors do not claim success. The request list is outside the hidden idle-widget
  wrapper, so an accepted active job does not conceal other requests.
- A confirmation stays tied to its original booking ID. If polling replaces that
  request while the dialog is open, confirming cannot act on a different request.
- Existing persistent-alert styling keeps the status/count panels in the DOM.
  Popup header wrapping and Close-button contrast are the only visual adjustments.

Phase 1 authentication, CSRF and ownership checks remain. Phase 2 snapshots,
pricing, duration-aware scheduling and final billing were not changed.

## Exact files changed for this task

Modified:

- `api/worker_dispatch.php`
- `api/job_action.php`
- `assets/js/worker_dashboard.js`
- `worker/dashboard.php`
- `includes/classes/BookingService.php`
- `includes/classes/AppointmentValidator.php`
- `tests/test_worker_dispatch.php`

Added:

- `includes/worker_pending_requests.php`
- `includes/worker_request_list.php`
- `tests/test_dispatch_frontend.js`
- `tests/test_dispatch_browser.js`
- `docs/history/phase-3/TASK31_DISPATCH_AUDIT.md`
- `docs/history/phase-3/TASK31_DISPATCH_REPORT.md`

Existing uncommitted Phase 2 work and GEMINI.md edits were preserved. Before editing,
the affected original files and Git status were copied outside the web root to:
`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task31-before/`.

## Database and tests

A new `fixitpro_dispatch31_test` database was created using the existing canonical
installer. Its actual connection name and seven booking columns covering the
deadline and Phase 2 pricing were checked before fixtures. It contains only installer
categories and synthetic test accounts/requests. No live database was queried or
modified; no application migration was needed. Fixtures and generated artifacts
were retained rather than deleted.

Actual results:

- `test_worker_dispatch.php`: **31 backend checks passed**. Covers empty/single/
  multiple queues, old ineligible rows, deadline/ID ordering, legacy deadlines,
  expired and nonpending exclusions, server timezone/countdown, read-only polling,
  dashboard parity, accepted/declined refresh, stale/expired actions, inactive and
  unauthorized access, verification, ownership, CSRF, and maintenance idempotency.
- `test_dispatch_frontend.js`: **8 scenario groups passed**. Includes 12-hour
  client clock skew, duplicate-alert prevention, close/reopen/newer requests, expiry
  with disabled buttons and no POST, failures/timeouts/recovery, unsuccessful decline,
  confirmation target changes, and accept/decline with a stale poll response in flight.
- `test_dispatch_browser.js`: real Edge/guarded PHP-server checks passed for queue,
  deadline, close/reopen, duplicate alerts, polling failure, accept/decline during
  polling, reload synchronization, and expiry without auto-decline. Desktop 1280px
  and mobile 375px popup/list layouts in both themes fit without horizontal overflow;
  eight real screenshots were captured.
- `test_phase1_security.php`: **all 100 checks passed** against the same isolated DB.
- `test_phase2_pricing.php`: **all 48 checks passed** against the isolated DB.
- `test_booking_lifecycle.php` with assertions: **all six sections passed**.
- PHP syntax checks passed for all eight affected/new PHP files. JavaScript syntax
  and focused dispatch tests passed. Diff whitespace checks passed for task files.

The first new fixture run had an unused invalid INSERT preparation; that test setup
error was corrected, then the suite passed. The first browser run exposed removal
of the status panel by shared alert initialization; the persistent marker corrected
the product issue and subsequent browser checks passed. No failing run is reported
as a success.

Screenshots (synthetic accounts only):
`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/dispatch31-screenshots/`

To rerun, set DB_NAME to a synthetic-only database ending in `_test` with the Phase 2
schema. Optional DISPATCH31_FIXTURE_FILE must point to a private path outside the
web root; backend tests create the session fixture consumed by browser tests.
Set DISPATCH31_ARTIFACT_DIR for screenshots. Never print the private fixture contents.

## Limits and next task

Polling provides eventual refresh, normally within four seconds; there is no
WebSocket/push delivery or automatic reassignment. Existing scheduling and lead-time
validation still governs acceptance. This task does not relax those business rules.
Action timeouts require checking server state before retrying; the backend guards
against stale actions. Existing lazy maintenance/cron remains responsible for
persisting expiry; dispatch itself is read-only and immediately excludes expired
requests even before maintenance runs.

Live deployment/schema state was not inspected. The application still requires the
completed Phase 2 schema. Recommended next task: audit acceptance/reschedule
eligibility and lead-time consistency as Task 3.2, after explicit instruction.
