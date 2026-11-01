# Task 3.5 — Active jobs and tracking isolation

Completed and verified with synthetic data on `fixitpro_tracking35_test`, created from the current canonical installer. No live database queries/writes, migrations, branch changes, commits or pushes. Existing working-tree changes were preserved; pre-edit copies of the ten modified files are in `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task35-before`.

## Root causes and implementation

Travel starts held a profile lock but never checked other bookings, so two serialized requests could both start. Dashboard LIMIT 1 could prefer an unstarted appointment over arrived/working jobs, hide future appointments, and reselect another booking after a transition. Independent browser GPS loops could compete. Customer reads already checked Task 3.4 booking provenance, but used separate state/location queries and returned stale or inaccurate coordinates. No-show evidence still queried GPS by worker alone. The pre-edit audit is `C:/xampp/htdocs/Skilledworkers2/docs/TASK35_TRACKING_ISOLATION_AUDIT.md`.

The shared policy treats accepted travel and arrived/in_progress states as occupying the worker. Unstarted accepted bookings remain supported. A locking current read under the existing worker-profile mutex rejects competing travel, arrival and work transitions. The target is reloaded and revalidated, conditional writes prevent duplicate starts, and history/notifications retain their transaction. Incomplete or conflicting legacy sessions fail closed and require review; no automatic cancellation, reassignment or repair occurs. Normal cancellation/completion frees eligibility.

GPS writes require the authenticated worker, assigned booking, sole eligible travel session and exact stored travel_started_at_ms. Presence remains unbound and cannot replace an active booking's GPS. The existing transactional UPSERT replaces booking ID, coordinates, accuracy and timestamp together. Freshness is rechecked after lock waits. No-show evidence also requires the matching booking/session; its existing 15-minute evidence period is preserved, and the complaints controller supplies the required fields.

Customer GPS is authorized through one coherent SQL read of booking, current accounts, occupancy and a worker_id + booking_id location join. Only fresh, accurate, session-valid coordinates are returned. Other bookings, NULL legacy bindings, invalid fixes and terminated sessions return no coordinates. Conflicting legacy sessions return a safe unavailable response without a reload loop. Existing live sharing still ends at arrival. Public DSS discovery continues using saved service coordinates, not private live GPS; ranking is unchanged.

Dashboard selection prioritizes active lifecycle states and can be explicitly bound to an owned booking. Navigation, polling and action redirects preserve that selection. Ended pages stop sharing and require an explicit navigation choice for another job. Appointment lists remain visible. GPS configuration is immutable, pagehide suppresses late callbacks, and per-worker Web Locks coordinate browser tabs with a storage-lease fallback. Existing GPS interval/backoff is unchanged. Customer maps remove invalid/stale markers and do not animate unavailable coordinates. Appointment action rows wrap at mobile widths.

## Exact file inventory

Modified:

- `C:/xampp/htdocs/Skilledworkers2/includes/classes/BookingService.php`
- `C:/xampp/htdocs/Skilledworkers2/api/geofence.php`
- `C:/xampp/htdocs/Skilledworkers2/api/booking.php`
- `C:/xampp/htdocs/Skilledworkers2/api/booking_status.php`
- `C:/xampp/htdocs/Skilledworkers2/api/complaints.php`
- `C:/xampp/htdocs/Skilledworkers2/worker/dashboard.php`
- `C:/xampp/htdocs/Skilledworkers2/worker/navigate.php`
- `C:/xampp/htdocs/Skilledworkers2/assets/js/worker_dashboard.js`
- `C:/xampp/htdocs/Skilledworkers2/customer/tracking.php`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_arrival_verification.php`

Added:

- `C:/xampp/htdocs/Skilledworkers2/includes/classes/ActiveJobPolicy.php`
- `C:/xampp/htdocs/Skilledworkers2/assets/js/worker_location.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_tracking_isolation.php`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_worker_location.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_tracking_isolation_browser.js`
- `C:/xampp/htdocs/Skilledworkers2/docs/TASK35_TRACKING_ISOLATION_AUDIT.md`
- `C:/xampp/htdocs/Skilledworkers2/docs/TASK35_TRACKING_ISOLATION_REPORT.md`

The arrival regression fixture now closes earlier independent cases under its own uniquely generated synthetic worker so those cases do not conflict with later cases. Their rows are retained; unrelated fixtures are untouched.

## Database

No application schema changes or migration needed. The Task 3.4 migration was not reapplied. Only the new synthetic `_test` database received installer/fixture/test writes. Retained location rows are protected by provenance/state checks; this task did not run cleanup or delete existing databases/fixtures.

## Actual test results

| Verification | Final result |
|---|---|
| Tracking isolation integration | 68 checks passed |
| Real travel-start concurrency | Two PHP HTTP servers and independent worker sessions simultaneously reached a held profile-lock barrier; exactly one travel start/history/notification, both bookings still accepted |
| Browser GPS coordination unit tests | All five groups passed: Web Locks, immutable identity, late callback/termination, storage fallback, disabled/presence behavior |
| Phase 1 security | 100 checks passed |
| Phase 2 pricing | 48 checks passed |
| Scheduling/rescheduling | All 12 sections passed |
| Booking lifecycle (assertions enabled) | Passed |
| Task 3.1 dispatch | 31 backend checks and all eight JavaScript groups passed |
| Task 3.2 acceptance | 48 checks passed |
| Task 3.3 travel | 37 checks and real-browser regression passed |
| Task 3.4 arrival | 96 checks and real-browser regression passed |
| SQLite policy and JavaScript pricing regressions | Passed |
| PHP/JavaScript syntax and task-file whitespace checks | Passed; unrelated GEMINI.md trailing spaces preserved |

The focused suite verifies ownership/role/privacy, legacy NULL bindings, stale receipt/fix times, poor accuracy, mismatched/terminated browser sessions, atomic GPS handoff, inactive accounts, conflicting legacy records, unchanged losing bookings, exact action-redirect binding, preserved no-show evidence, and actual verified-arrival → work → completion releasing the worker. Initial test expectations for stale pre-session evidence and suspended-session HTTP status were corrected to the existing safe responses; final tests pass.

## Screenshots and limits

Real Edge automation captured 24 Task 3.5 screenshots at 1280/375px in light/dark themes, covering active job, conflicting selection, customer live/idle/unavailable and ended selection. Theme transitions were allowed to finish; screenshots were inspected and appointment controls now wrap without horizontal overflow. Directory: `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task35-screenshots`.

Arrival regression captured 24 screenshots in the sibling `task35-arrival-screenshots` directory; travel regression captured 12 in `task35-travel-screenshots`. Browser tests additionally verified a single GPS leader across two tabs, revoked A stopping without retargeting to B, and explicit B selection sharing only B. All accounts and coordinates were synthetic.

Physical-device GPS and resistance to deliberate location spoofing were not verified. Browser storage-lease coordination is a fallback; server ownership, session, locking and provenance checks are authoritative. Existing conflicting/incomplete legacy sessions need operator review and were not rewritten automatically. Full Task 3.6 tracking reliability/optimization was not implemented.

Task 3.5 acceptance criteria pass in the isolated environment. Stop here; Tasks 3.6 and 3.7 have not begun.
