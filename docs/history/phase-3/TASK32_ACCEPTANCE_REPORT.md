# Task 3.2 — Acceptance and lead-time consistency

Completed on phase2-booking-pricing. No Task 3.3 work, live SQL, application schema
change, Git branch change, commit or push. Existing uncommitted work was preserved.

Root cause: acceptance called AppointmentValidator with creation policy, so an
existing unexpired request was rejected once the one-hour creation window passed.
Offline same-day creation restrictions also applied to existing advance requests.
The pre-edit diagnosis is in TASK32_ACCEPTANCE_AUDIT.md.

## Changes and exact files

Modified:

- includes/classes/AppointmentValidator.php — explicit server-selected acceptance
  context. Creation/rescheduling defaults stay unchanged. Acceptance bypasses only
  creation lead time and offline today/tomorrow creation restrictions. Current
  availability opt-in, approval, offered service, working hours, blackout dates,
  saved duration, conflicts and geofence checks remain. Its clock can be supplied
  by trusted server-side test code; no HTTP input controls it.
- includes/classes/BookingService.php — actor and database ownership precheck;
  existing profile -> booking row locking order; locked ownership/state reload;
  shared account lock with approval/active-role revalidation; unexpired deadline
  and future scheduled start checked before validation and immediately before
  status update. Business errors are DomainExceptions. Status/history/notification
  remain in the existing atomic transaction. No pricing/deadline fields are updated.
- api/job_action.php — expected acceptance errors remain clear; unexpected failures
  get a generic HTTP 500 response and server-side logging, not raw exception text.
- api/booking.php — form acceptance uses the existing flash/redirect convention;
  unexpected acceptance failures are logged and replaced with a generic message.

Added:

- tests/test_acceptance_lead_time.php
- docs/history/phase-3/TASK32_ACCEPTANCE_AUDIT.md
- docs/history/phase-3/TASK32_ACCEPTANCE_REPORT.md

Original affected files were copied before editing to the private artifact directory
`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task32-before/`.

## Policy and transaction behavior

The stored pending_expires_at remains authoritative, including Task 3.1's existing
legacy NULL fallback. It is never extended. At or after expiry, reject. At or after
scheduled start, reject, even if an inconsistent stored deadline is later. If both
boundaries coincide, the expiry error takes precedence. Scheduling interpretation
uses the existing Asia/Manila application timezone. Browser time cannot authorize
acceptance.

Offline workers still need accepts_advance_booking enabled; this task does not
relax a current opt-out. Already submitted advance requests can be accepted on
their scheduled day before start. Reschedule proposals and customer acceptance of
those proposals retain their existing validation rules; this task addresses worker
acceptance of pending requests only.

Snapshots hourly_rate_snapshot, minimum_billable_hours_snapshot,
estimated_duration_hours, estimated_labor_cost and pricing_method are preserved,
as are deadline and scheduled time. Profile price changes do not recalculate them.
Repeated/concurrent acceptance yields one accepted transition and one notification.
Dependent-write failures roll back status and history together.

## Database safety and actual tests

Created a fresh synthetic-only fixitpro_accept32_test using the existing installer.
The test verifies SELECT DATABASE() matches the guarded _test environment before
writes. No live database was queried or modified and no application migration was
introduced. Synthetic fixtures were retained; transactional scenarios roll back.

Passed:

- test_acceptance_lead_time.php: **48 checks**, using controlled server-side time.
  Creation lead time, acceptance at two hours/30 minutes/one second before start,
  at/after start, one second before/exactly at/after expiry, state errors, inactive
  and revoked approval, service removal, duration conflicts/shift changes, offline
  opt-in/out, unauthorized/forged ownership, unchanged snapshots/deadline, boundary
  crossing during validation, history-write rollback, concurrent acceptance,
  single history event and notification.
- test_worker_dispatch.php: **31 checks**.
- test_dispatch_frontend.js: **8 scenario groups**.
- test_phase2_pricing.php: **48 checks**, including rate/minimum changes after
  creation, preserved pricing at acceptance/completion, and concurrent reservations.
- test_scheduling_and_rescheduling.php with assertions enabled: **12 sections**.
- test_phase1_security.php: **100 checks**.
- PHP syntax for all five affected/new PHP files and JavaScript syntax for the
  dispatch script: passed. Task file diff whitespace checks: passed.

The first acceptance test run failed an authorization-message assertion: a forged
caller worker ID reached a missing-profile error. The database ownership precheck
was added, and the complete subsequent run passed. Unexpected history storage
failure was injected at the service layer to verify rollback. Public generic-error
handlers were inspected; a production outage was not induced.

## Result and limits

Task 3.2 acceptance criteria are met by the automated checks. Existing active-account,
role, ownership, CSRF, approval, service, duration/schedule, expiry, pricing and
dispatch safeguards remain. No UI screen or JavaScript was modified, so no new
screenshots were required or claimed. Live deployment was not tested. As usual,
unexpected transaction/database failures require refreshing and retrying; no new
automatic mutation retries were added. Travel restrictions (Task 3.3) were not changed.
