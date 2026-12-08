# Task 3.3 — Scheduled-date travel restriction

Completed on phase2-booking-pricing. No live SQL, schema migration, branch switch,
commit, push, or Task 3.4/3.5 implementation. Prior uncommitted work was preserved.
Pre-edit source copies are in the private `task33-before` artifact directory.

## Root cause and implementation

startTravel validated accepted state/ownership/proposal/duplicate markers but did
not check the scheduled Manila date. The dashboard enabled Mark En Route for every
accepted booking, including future and overdue bookings. Direct POSTs could enable
tracking early. The pre-edit audit is TASK33_TRAVEL_AUDIT.md.

TravelEligibility now interprets stored scheduled_at strictly in Asia/Manila and
allows a NEW travel start only on that calendar date. It does not require the exact
appointment hour. Future and overdue starts have distinct explanatory errors.

BookingService enforces worker role, profile -> booking locking order, locked
ownership/status reload, active/approved/email-verified account under a shared lock,
unresolved proposal and duplicate checks, and the server date policy. Travel
timestamps use the same trusted server millisecond clock as authorization, in
Manila wall time plus epoch milliseconds. A conditional update and existing atomic
history/notification transaction prevent duplicate transitions and partial writes.
Direct endpoint requests cannot supply the schedule or clock. Unexpected travel
failures receive the existing generic flash/redirect pattern rather than internals.

Dashboard renders Continue Travel disabled for future/overdue bookings, with the
required explanation and scheduled date. It enables the button on the work date,
retains two confirmations, adds processing feedback and submission guarding, and
uses the existing status poll to reload when server eligibility changes. GPS polling
intervals were not changed. Already-started travel is prioritized in active-job
selection and is not blocked at midnight; existing arrival/completion continues.

No new single-active-travel restriction was invented: the prior startTravel method
had no such restriction. New starts still require accepted state; pending or expired/
terminated requests cannot start travel. Customer GPS endpoints retain ownership,
active-account, explicit-start, location freshness, accuracy and proposal checks.
The geofence/tracking endpoints were inspected, not rewritten. Acceptance alone does
not expose booking-specific live location. Existing worker online-presence location
collection remains unchanged.

## Exact files

Modified:

- includes/classes/BookingService.php
- api/booking.php
- api/booking_status.php
- worker/dashboard.php
- assets/js/worker_dashboard.js
- tests/test_phase2_pricing.php (only moves its synthetic accepted appointment to
  today before travel; original pricing assertions remain)

Added:

- includes/classes/TravelEligibility.php
- tests/test_scheduled_travel.php
- tests/test_travel_browser.js
- docs/history/phase-3/TASK33_TRAVEL_AUDIT.md
- docs/history/phase-3/TASK33_TRAVEL_REPORT.md

## Database and actual tests

Created fresh synthetic-only fixitpro_travel33_test from the existing canonical
installer. Test code checks the actual connected database matches the guarded _test
name before writes. No application fields, tables or statuses were added, and the
live skilledworkers database was neither queried nor modified. Synthetic fixtures,
private session fixture and screenshots were retained; no real email was sent.

Passed:

- test_scheduled_travel.php: **37 checks**, with controlled server milliseconds.
  Covers one/several days early, scheduled day before appointment hour, overdue,
  midnight boundaries, timestamp consistency, all nonaccepted states, unresolved
  proposals, worker role/ownership, inactive/revoked approval, duplicate starts,
  existing-session progression after midnight, dependent-write rollback, concurrent
  starts, single history/notification, and direct POST with forged client dates.
- test_travel_browser.js: future/today/overdue button states and explanations at
  **1280px and 375px, light and dark**; **12 real screenshots**. Real early HTTP
  POST rejection, two confirmations, loading text, one submission on repeated submit,
  no customer coordinates before authorized start, fresh authorized live location
  afterward, and unchanged tracking eligibility when the stored date is past.
- Phase 1 test_phase1_security.php: **100 checks passed**.
- Phase 2 test_phase2_pricing.php: **48 checks passed**.
- test_scheduling_and_rescheduling.php with assertions: **12 sections passed**.
- Task 3.1 test_worker_dispatch.php: **31 checks passed**.
- Task 3.1 test_dispatch_frontend.js: **8 scenario groups passed**.
- Task 3.2 test_acceptance_lead_time.php: **48 checks passed**.
- test_booking_lifecycle.php with assertions: **6 sections passed**.
- Relevant PHP syntax, dispatch/browser JavaScript syntax and task-file whitespace
  checks passed.

Screenshots were visually inspected and are located at:
`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/travel33-screenshots/`

Files use `future`, `today`, or `overdue`, followed by `1280` or `375` and `light`
or `dark`, for example `future-375-dark.png` and `overdue-1280-light.png`.

## Limits

Full end-to-end GPS/navigation, real-device permission behavior and location accuracy
testing remain Task 3.6. Browser GPS-gate tests use synthetic stored fixes, not real
worker locations. Existing status polling may take up to its unchanged 30-second
interval to refresh an open page across a date boundary; server authorization is
immediate. There is no production deployment test. No unrelated pricing, minimum
billing, scheduling, DSS, geofence, payment, certification, review, or dispatch policy
was changed. Task 3.4 has not started.
