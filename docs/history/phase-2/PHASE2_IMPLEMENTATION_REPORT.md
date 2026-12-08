#Phase 2 — Booking and pricing consistency

Implemented and tested on `phase2-booking-pricing`, 2026-10-31.
Live database migration is **pending at the user's request**. Phase 3 was not started.
No commit or push was performed. The working tree was clean initially at commit
`1393a7df1148398cd524ed8178773af489e0835e`. Subsequent user edits to `GEMINI.md`
were preserved and are not part of this implementation.

## Safety and deployment

A consistent SQL backup was made before migration and restored successfully into
the new `fixitpro_phase2_test` database. Backup and SHA-256 record:
`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/phase2-rollback/`.
The directory contains application data and must remain private.

Only isolated `_test` databases were migrated or used for writing tests. The live
`skilledworkers` database was not migrated or written to. A metadata check confirms
the new pricing columns are present in the test databases and absent from live.

**Apply `db/migration_phase2_pricing.sql` before using this updated code against an
existing live database. Until then, affected live pages can report missing columns.**
The agent will not run this live migration. For the manual deployment, use
phpMyAdmin to select the intended existing database and import only that migration
file after verifying the backup. Do not import `db/install.sql` into an existing
database. The SQL uses MariaDB's repeatable `ADD ... IF NOT EXISTS`; a MySQL server
without that syntax requires an equivalent metadata-checked migration first.

The migration adds:

| Table | Column/index | Meaning |
|---|---|---|
| worker_profiles | minimum_billable_hours DECIMAL(3,1), default 1.0 | Worker billing minimum |
| bookings | hourly_rate_snapshot DECIMAL(10,2), nullable | Rate agreed when booking |
| bookings | minimum_billable_hours_snapshot DECIMAL(3,1), nullable | Agreed billing minimum |
| bookings | estimated_duration_hours TINYINT UNSIGNED, nullable | Selected expected working hours |
| bookings | estimated_labor_cost DECIMAL(10,2), nullable | Original labor estimate |
| bookings | pricing_method VARCHAR(16), nullable | `hourly` for new bookings |
| bookings | actual_duration_hours DECIMAL(12,6), nullable | Elapsed working time |
| bookings | idx_booking_worker_status_schedule | Worker/status/time overlap lookup |

No tables, columns, records, or existing amounts were deleted or replaced. Existing
workers default to the prior **one-hour** billing minimum. Historical booking
snapshots remain NULL; no historical rates or estimates are fabricated. The fresh
installer includes these fields. System check already derives its expected columns
from the installer, so no duplicate manifest was added.

## Pricing and scheduling

- Customer estimated duration: whole hours 1–8, default two hours. Fractional,
  malformed, absent form values, negative values, and arrays are rejected.
- Worker minimum: 1–8 hours in half-hour increments. It is a billing minimum,
  not a promise of actual work time or an extra scheduling reservation.
- Minimum labor charge = agreed hourly rate × agreed minimum hours.
- Estimated labor = agreed rate × MAX(selected duration, agreed minimum hours).
  The total estimate equals labor: no platform fee or online payment was added.
- Rate and minimum are read from the locked worker profile. Client-submitted rates
  and totals are ignored. Monetary calculations use integer cents and half-up
  rounding; amounts exceeding the existing DECIMAL limit are not truncated.
- New bookings snapshot pricing and reserve exactly their selected duration.
  Every overlap check uses each existing booking's saved duration. Historical
  reservations without that field keep their former two-hour interval.
- Acceptance, rescheduling, available slots, calendar events and weekly-hours
  protection use the same interval. Transactional checks run under worker-profile
  locks. Crossing midnight cannot bypass a worker's closing time.
- Backward wizard navigation retains the selection. Changing duration rechecks
  slots, clears an incompatible selection, and blocks submission while checking.
- Existing standard start times, lead times, availability policy, boundary/radius
  validation and DSS ranking were preserved.

Example at ₱350/hour with a two-hour minimum: 1h → ₱700; 2h → ₱700;
3h → ₱1,050; 4h → ₱1,400.

## Completion and administrator review

Normal final billable hours = MIN(8, MAX(snapshot minimum,
actual hours rounded UP to the next half-hour)). Final labor uses the snapshot rate.
The estimate is never copied automatically to final billing. Later worker rate or
minimum changes affect only new bookings.

`duration_hours` remains billable hours and `total_price` remains the final amount;
both are NULL for newly pending bookings. Actual elapsed hours are stored separately,
and original estimated hours and price remain unchanged through completion and
administrator approval.

Over twelve actual hours still requires administrator review. An unfinished legacy
booking without a trustworthy pricing snapshot also requires manual billing review
instead of silently applying today's rate. Monetary overflow likewise requires
review. Existing completed historical amounts remain untouched. The Phase 1
administrator row lock, eligibility checks, audit, notifications, atomic rollback,
manual override ranges and single-approval safeguards are preserved. Historical
review UI labels an unknown agreed rate and does not prefill today's profile rate.

The browser walkthrough also found and fixed a relevant preselection bug: the
worker-service lookup used `users.id` instead of `worker_profiles.id`. Fixtures with
different identifiers now remain selectable.

## Exact files modified

- `admin/bookings.php`
- `api/job_action.php`
- `api/worker_dispatch.php`
- `api/worker_slots.php`
- `assets/js/booking.js`
- `assets/js/worker_dashboard.js`
- `customer/book.php`
- `customer/dashboard.php`
- `customer/history.php`
- `customer/includes/book_helpers.php`
- `customer/tracking.php`
- `db/install.sql`
- `includes/classes/AppointmentValidator.php`
- `includes/classes/BookingService.php`
- `worker/calendar.php`
- `worker/dashboard.php`
- `worker/profile.php`

Added:

- `db/migration_phase2_pricing.sql`
- `docs/history/phase-2/PHASE2_PRICING_AUDIT.md` (written before changing pricing functions)
- `docs/history/phase-2/PHASE2_IMPLEMENTATION_REPORT.md`
- `includes/classes/BookingPricing.php`
- `tests/test_phase2_pricing.php`
- `tests/test_phase2_frontend.js`
- `tests/test_phase2_browser.js`

## Tests actually performed

| Test | Actual result |
|---|---|
| Backup restore into newly created fixitpro_phase2_test | Passed before migration |
| Additive migration, including a second run | Passed; repeatable |
| Updated installer into fixitpro_phase2_install_test | Passed; 25 tables |
| test_phase2_pricing.php | **48 checks passed** |
| test_phase2_frontend.js | Passed rendering 1/2/3/4-hour estimates and cent rounding |
| test_phase2_browser.js | Passed real PHP controllers, minimum validation/save, duration-aware calendar guard, full booking lifecycle and screenshots |
| test_phase1_security.php, final rerun | **All 100 checks passed** |
| test_booking_lifecycle.php with assertions | All 6 sections passed |
| test_scheduling_and_rescheduling.php with assertions, final rerun | All 12 sections passed |
| test_private_booking_media.php | Passed |
| PHP syntax checks | All 116 project PHP files outside vendor passed |
| JavaScript syntax checks | Booking, dispatch and browser test scripts passed |
| Diff whitespace check | Passed for implementation files; separate GEMINI.md edits excluded |

Pricing coverage includes minimum-aware estimates, different workers/rates/minima,
bad durations, forged prices, rate/minimum changes, NULL historical snapshots,
overlapping intervals, independent concurrent requests, final billing, rounding,
automatic cap, overflow review, overtime approval, preserved estimates, and a
customer request → worker acceptance → travel → arrival → start → proof/completion.

The first browser run failed because of the preselection identifier bug described
above. After fixing it, both the basic and expanded browser runs passed. Screenshots
were visually inspected at 375px in dark mode; neither pricing screen horizontally
overflowed. They use synthetic isolated test accounts, not production data:

- `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/phase2-screenshots/customer-estimate-mobile-dark.png`
- `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/phase2-screenshots/worker-pricing-mobile-dark.png`

To rerun, explicitly set `DB_NAME=fixitpro_phase2_test`. Browser tests also require
`PHASE2_ARTIFACT_DIR` outside public uploads, Node with native WebSocket support,
headless Edge, PHP sessions and permission to launch local subprocesses. Run the
pricing suite before the browser suite to create its synthetic fixtures. Test
database rows and generated synthetic proof files were retained; live user records
were not removed. No real emails were sent.

## Remaining limits

Live deployment is deliberately pending the user's migration. Legacy agreements
with unknown rates require administrator evidence and manual price approval. The
existing administrator adjustment mechanism remains a manual override rather than
automatically enforcing the normal labor formula. Extra materials/charges are still
outside the stored hourly-labor estimate; no new fee or payment system was added.
Unrelated dispatch expiry, lead-time policy, travel restrictions, citywide/radius
policy reconciliation, and profile/password partial-save behavior were not changed.
Only the requested pricing screens were adjusted; there was no UI redesign or DSS
enhancement. Other database/server versions were not tested.
