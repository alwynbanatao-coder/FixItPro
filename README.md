FixItPro
FixItPro (SkilledWorkers2) is a web-based, mobile-responsive booking system for home repair services in Bacolod City, Philippines. Customers can find suitable skilled workers and request services; workers manage their offerings and bookings; administrators oversee verification and system operations.

The application uses PHP 8.0.30, MySQL/MariaDB, JavaScript, HTML, CSS, Leaflet, and XAMPP. It is a server-rendered PHP application with AJAX enhancements, not a native mobile app.
Project status: This README documents existing setup procedures and established business rules; it is not evidence that every feature has passed end-to-end testing. Check the latest QA reports before making release-readiness claims.

Contents
1. Project structure and feature map
2. Getting started
3. Database installation and schema
4. Development sample data
5. Key system behavior
6. Booking maintenance and Windows scheduling
7. Privacy, account requests and legal pages
8. Testing safely
9. Building a release archive
10. Working with AI coding agents

## Project structure and feature map

### Folder guide

- `admin/`, `customer/`, `worker/`: server-rendered pages for the three system roles.
- `api/`: AJAX endpoints and server-side actions; authorization, ownership and CSRF checks remain server-enforced.
- `includes/`: shared authentication, configuration, layout, and domain services/classes.
- `assets/`: application CSS, JavaScript, maps, fonts, and images. Private uploads remain protected and are served through authorized endpoints.
- `db/`: canonical fresh-install schema in `install.sql`, plus reviewed migrations and historical snapshots. Do not treat snapshots as upgrade scripts.
- `cron/`: scheduled booking maintenance and worker-identity queue tasks.
- `tests/`: focused regression suites and generated evidence; read [the test guide](tests/README.md) before running tests.
- `docs/`: current guides, [historical reports](docs/history/), and [academic deliverables](docs/academic/). Apache access rules deny direct web access.
- `tools/`: release packaging and development utilities.
- `storage/`, `assets/uploads/`: private runtime data and uploads; preserve their access controls and never package real user data.
- `vendor/`: installed PHP dependencies required by the application.
- `dist/`: generated release archives; retain its access-control file and review a new archive before distribution.
- `.agents/`, `.codex/`, `.impeccable/`, `.playwright-cli/`, `output/`, `scratch/`, and `test-results/`: development, browser, evidence, and recovery material—not application routes. Preserve current evidence and recovery snapshots.

### Functionality-to-file guide

| Function | Main files |
|---|---|
| Sign-in and role authorization | `login.php`, `register.php`, `includes/auth.php`, `includes/auth_workflows.php` |
| Customer discovery and booking | `customer/discover.php`, `customer/book.php`, `api/worker_dispatch.php`, `api/job_action.php` |
| Booking validation, pricing, and quotations | `includes/classes/BookingService.php`, `AppointmentValidator.php`, `BookingPricing.php`, `QuotationRequestService.php` |
| Worker schedule and job actions | `worker/calendar.php`, `worker/dashboard.php`, `api/worker_slots.php`, `api/job_action.php` |
| Worker credential review | `worker/verification.php`, `admin/verifications.php`, `includes/classes/WorkerCredentialWatchdogService.php` |
| Travel, arrival, and location access | `includes/classes/TravelEligibility.php`, `ArrivalPolicy.php`, `api/booking_status.php`, `customer/tracking.php`, `worker/navigate.php` |
| Cash acknowledgment | `api/payment_acknowledgment.php`, `includes/classes/PaymentAcknowledgmentService.php` |
| Administrator oversight | `admin/dashboard.php`, `admin/bookings.php`, `admin/complaints.php`, `admin/reports.php` |
| Shared interface and booking behavior | `includes/header.php`, `includes/sidebar.php`, `assets/js/booking.js`, `assets/css/` |
| Database setup and scheduled maintenance | `db/install.sql`, `db/migration_*.sql`, `cron/expire_bookings.php` |
| Regression tests and release packaging | `tests/README.md`, `tools/make_release.php`, `tools/release_filter.php` |

These are navigation pointers, not a substitute for checking the current implementation and its tests.
This guide describes the source repository; release ZIPs intentionally omit developer-only folders such as `docs/`, `tests/`, and `tools/`.
Getting started
Requirements
- PHP 8.0.30 and the extensions required by the existing application
- MySQL or MariaDB
- Apache/XAMPP for the local web environment
- Existing project source and its runtime dependencies
Local development project directory used by this repository:
C:\xampp\htdocs\Skilledworkers2
Important: Never use a live or populated database for fresh-install commands, demo seeds, migrations or automated database-writing tests.

Fresh installation checklist
These steps are only for a new, empty database. They are not an upgrade procedure.
1. Create a new, empty MySQL/MariaDB database with the name that the application will be configured to use.
2. Select that empty database and import [`db/install.sql`](db/install.sql). This creates the application tables and initial service categories; it does not create the database or seed user accounts.
3. Copy includes/config.local.example.php to includes/config.local.php, then configure the required local database connection values. Keep config.local.php private.
4. From the project root, run:
   php create_first_admin.php
   The CLI bootstrap requests the first administrator's name, email, password and confirmation; it refuses to run if an administrator already exists. After successful setup, remove create_first_admin.php from the deployed webroot as directed by the original setup procedure. Preserve any tracked source/backup according to your repository policy.
5. Sign in as an administrator and open System check. It compares the connected database's tables and columns against the definitions in db/install.sql.
Do not re-import db/install.sql into an existing database with data. Application schema changes need both an updated canonical fresh installer and a separately reviewed migration path for existing installations.
Database installation and schema
- Canonical fresh-install schema: [`db/install.sql`](db/install.sql).
- Optional development-only fixtures: db/demo_seed.sql.
- Historical/alternate schema files: Treat these as references, not as live database upgrade scripts. Do not execute db/schema_reconciled.sql against an existing application database.
- System check: Reads expected table/column definitions from db/install.sql.
The observed older database contained four unused legacy users fields that were intentionally left out of the fresh installer:
Legacy users field	Current documented source of truth
avg_rating	worker_profiles.avg_rating or booking/review aggregates
total_reviews	Booking/review aggregates
email_verified	Email-verification workflow/records
verification_token	email_verifications.token_hash


Email-verification records store a SHA-256 token_hash. The original description states that the raw verification token is sent through the verification URL and is not stored in the database.
Schema differences in existing installations should be evaluated through migration and application-code review, never corrected by dropping production columns without a separate approved plan.

Development sample data
db/demo_seed.sql is optional and intended only for a disposable local development database after importing db/install.sql.

As documented, the seed adds:
- 5 worker accounts and 2 customer accounts.
- 3 completed sample bookings and sample reviews per worker to demonstrate rating and completed-job displays.
- A shared temporary demo password that must be changed or the accounts removed before any public exposure. Do not reuse demo credentials on a real deployment.
These are fabricated demonstrations, not evidence of actual customer activity. The DSS uses rating, proximity and availability to recommend workers; completed-job totals are displayed as context, not an extra ranking weight.
Key system behavior
Booking, pricing and service coverage
FixItPro supports service discovery and booking for locations within Bacolod City. Worker eligibility and booking validation follow the application's existing server-enforced rules; the service area is citywide, not restricted to individual barangays.

Established product rules to preserve during development include:
- Booking-time price agreements, minimum-charge settings, and separate estimated/final amounts.
- Cash paid directly to the worker on completion; no integrated online payment gateway.
- Eligible workers may offer advance bookings even when offline, according to their configuration and schedule.
- Workers cannot start authorized travel before the scheduled work date; booking and location timestamps must follow the established Asia/Manila handling.
- The worker's saved public service-location pin is separate from private device GPS and booking-authorized live travel location.
- DSS recommendation criteria include rating, distance and availability. Preserve the documented scoring, filtering and ranking rules; do not infer performance or real-world accuracy without verification.
Worker cancellation
An assigned worker may cancel a booking only when its status is accepted and before arrival. The worker must provide a reason through the dashboard's cancellation confirmation.

The existing flow:
1. Records the worker actor in booking status history.
2. Stores the cancellation actor in bookings.cancelled_by.
3. Notifies the customer with guidance to rebook.
4. Distinguishes worker-cancelled bookings in worker reports.
Worker cancellations within two hours of scheduled_at are marked in status-history reasons and described as late in customer notifications.
Worker availability note
The worker Schedule page stores an Availability Note in worker_profiles.availability_note, initially empty on a fresh install. The public worker profile displays that note separately from the biography; editing the note does not overwrite worker_profiles.bio.
Booking watchdog and worker no-show complaints
Watchdog: Its attention checks do not automatically cancel or change booking statuses. For this purpose, no arrival recorded means:
- The booking remains accepted.
- No booking_arrival_requests record for that booking has status approved.
- Stored booking arrival fields are also empty.
A pending or rejected arrival request does not count as an approved arrival.

The watchdog flags attention conditions when:
Booking condition	Threshold
accepted, without recorded arrival	At least 2 hours after scheduled_at
in_progress with non-null started_at	More than 8 hours after started_at


Lazy maintenance creates deduplicated administrator notifications for these conditions, without automatically cancelling the booking.

Customer no-show complaint: A customer can file one worker_no_show complaint for an accepted booking at least 30 minutes after its scheduled time, provided no arrival has been recorded.
- Filing records an allegation, not a proven finding.
- Filing cancels the booking, stores the submitted reason in status history, and offers a category-based rebooking link.
- Only an administrator can uphold the complaint. An upheld no-show appears in worker reports and does not automatically restrict the worker.
- Filing is blocked when a manual-arrival request is pending or when a recent qualifying worker GPS fix exists: 50 m accuracy or better, within 100 m of booking coordinates, recorded within the last 15 minutes.
- Workers receive notification and may submit one statement while the complaint is open or under review, for administrator consideration.
Booking maintenance and Windows scheduling
Booking expiry and watchdog maintenance are lazily triggered by authenticated notification polling. The documented implementation uses a MySQL/MariaDB advisory lock and system_jobs to throttle execution to once every five minutes. Failed runs must remain eligible for retry; consult current maintenance implementation and regression reports for exact success/failure handling.
Windows Task Scheduler
Schedule cron/expire_bookings.php in deployments so maintenance runs even when no one is polling notifications:
1. Open Task Scheduler and select Create Task.
2. Under General, use a name such as FixItPro booking maintenance, and select Run whether user is logged on or not.
3. Under Triggers, create a daily trigger and repeat the task every 5 minutes for 1 day.
4. Under Actions → Start a program, enter:
   Program/script: C:\xampp\php\php.exe
   Add arguments: "C:\xampp\htdocs\Skilledworkers2\cron\expire_bookings.php"
   Start in: C:\xampp\htdocs\Skilledworkers2
5. Save and run the task once to verify operation in an appropriately authorized environment. It shares the advisory lock and five-minute throttle with notification-driven maintenance, so a run may report that the interval has not elapsed.
Phase 5D reminders and review publication run as a stage of this CLI command. They are currently enabled only when `FIXITPRO_PHASE3B_TEST=1` and the connected database is exactly `skilledworker_backupdb_test` on port 3307. Run Phase 5D checks manually against that isolated test database; do not register or enable a scheduled task for testing.

A future development or deployment schedule requires separate approval and a reviewed change to the Phase 5D environment guard. Changing connection variables alone does not activate Phase 5D outside the test database.
Do not test the scheduler by creating or changing real bookings. Live database access and state-changing tests require their own operational approval.

Capture the CLI exit code and output. A run reports `ran`, `interval`, or `locked`; the last two are normal when another run was recent or is in progress. A nonzero exit needs investigation. Check the sanitized PHP diagnostic and the last successful `booking_maintenance` timestamp in `system_jobs`. Correct the failure and rerun the same command. Do not reset timestamps or manually edit booking statuses to force a retry. A repeated successful run deduplicates alerts.

Use the administrator dashboard's booking attention links for unresolved arrival and stalled work. The booking customer confirms manual arrival. Completed jobs with pending prices remain in the billing review queue; payment waits for the final amount. Failed in-app notification writes fail the related transaction or the watchdog run, so use the normal action or maintenance retry after the failure is resolved.

Privacy, account requests and legal pages
Account deletion requests
Active customer and worker accounts may submit one pending account-deletion request. This creates a record in account_deletion_requests and notifies active administrators. Administrators review requests under Account requests and record a handled/declined outcome and a required note. Marking a request handled does not delete the account automatically.

The documented handling approach, when separately approved, is anonymize rather than cascade-delete:
- Deactivate sign-in, revoke trusted-device credentials, and replace credentials and identifying personal fields.
- For workers, disable availability and clear identifying public profile fields, service-area coordinates and optional certifications as appropriate.
- Review ID documents, portfolio uploads and other private files for applicable legal, safety, complaint or verification holds before any removal.
- Preserve booking rows, status/billing history, complaints, reviews and administrator audit records linked to the anonymized account.
- Record which data was anonymized and which was retained.
Do not interpret this policy as authorization for an AI agent to delete or anonymize real accounts.
Worker location retention
The maintenance behavior documented here makes stale worker_locations rows eligible for cleanup after tracking ends or account suspension, subject to the 24-hour retention timing. Booking arrival evidence and booking history are not removed by this cleanup. Confirm exact retention execution and policy against the current implementation before deployment.
Legal pages
- [Privacy Policy](privacy.php)
- [Terms of Service](terms.php)
Set LEGAL_CONTACT_EMAIL in includes/config.local.php to a monitored address before publication. A .invalid value is only a placeholder.

The current policy documentation includes a legal-review note and states that automated account-data export and anonymization are not implemented. Legal text should be reviewed for accuracy before a public release.
Testing safely
The test suite contains both database-free regressions and database-dependent scripts.
Non-negotiable test rules
- Never run database-writing tests against the live skilledworkers database.
- A test database must be explicitly authorized, isolated and have an actual connected database name ending in _test. Verify the connection identity, not merely the environment variable.
- Do not create, seed, reset or drop a test database without task-specific authorization.
- Use synthetic accounts, bookings and documents; never copy real user data into fixtures.
- Prevent real email delivery, external notifications and webhooks.
- If an end-to-end scenario cannot be safely tested, report it as BLOCKED, not PASS.
The documented PHP test entrypoints require DB_NAME to end in _test. For example, only after preparing and authorizing an isolated database:
$env:DB_NAME = 'skilledworkers_test'
php -d zend.assertions=1 -d assert.exception=1 tests/test_booking_lifecycle.php
The test guard is documented to refuse missing/non-`_test` values. When DB_NAME ends in _test, sendAppEmail() is documented to log locally instead of sending via SMTP. These safeguards do not replace verification of the actual connection and transport configuration.
Selected database-free release checks
php tests/test_release_filter.php
For a synthetic-only release packaging check, provide a new external directory whose parent already exists outside the project:
php tests/test_release_packaging.php ABSOLUTE_PATH_TO_NEW_EXTERNAL_DIRECTORY
This checks real project filenames without opening private source data and retains a synthetic ZIP and verification evidence in the external directory.
Test organization
Reuse existing regression tests before adding new test files. Keep important booking, security, authentication, DSS, geofencing, worker readiness and maintenance coverage. Avoid root-level one-off PHP debugging scripts and do not remove historical tests without checking dependencies and getting explicit approval.
Building a release archive
From the project root:
php tools/make_release.php
The builder is documented to produce a timestamped archive and matching .manifest.txt in dist/. The centralized filtering logic lives in tools/release_filter.php.

Intended release exclusions include:
- Local secrets, includes/config.local.php, .env and .env.* variants, credentials and backups.
- Real user uploads/private documents and storage data/logs, while preserving necessary access-control files and public logo.
- Tests, development tools, audit reports, scratch files, output/, browser evidence, caches and prior releases.
- Local agent/editor folders such as .agents/, .codex/, .impeccable/ and .playwright-cli/.
- Demo seeds, migrations, alternate schema snapshots, and historical ERD/export references.
The release retains the setup configuration template, PHP runtime dependencies, required application assets, authoritative Bacolod boundary, and db/install.sql as its fresh-install schema.

Filtering is documented to operate across path depths and both slash styles, case-insensitively, rejecting ambiguous paths and symlinks. The packaging process does not delete local development files.
Before distributing any release: Review the actual manifest and archive contents through the approved security procedure. A path-based filter cannot detect secrets embedded in otherwise allowed source files. Historical releases may predate filter hardening; do not redistribute them without review.

Working with AI coding agents
Read [`GEMINI.md`](GEMINI.md) and SYSTEM AGENTS.md before using Codex, Gemini or another coding agent. GEMINI.md defines the current agent workflow and safety rules; resolve conflicting or older instructions before implementation.

For substantial work, follow:

READ → PLAN → APPROVE → ISOLATED IMPLEMENTATION → TEST → REVIEW → STOP
1. Read: Understand existing code, reports, constraints and Git state without edits.
2. Plan: Present 3–5 focused steps, expected files, risks and validation.
3. Approve: Wait for explicit owner approval for significant or destructive work.
4. Isolate: Propose a Git worktree outside the active project for sensitive/cross-module changes. Verify how approved uncommitted work will be carried into the baseline before creating it.
5. Test: Reuse existing tests and an authorized isolated test database; verify UI changes with Playwright.
6. Review: Report exact changes, checks and remaining limitations; never automatically commit, push, merge, delete or advance tasks.
For Phase 6 UI/UX work, preserve the orange/slate identity, light/dark modes, solid colors (no gradients), and current business logic. Use Impeccable for design improvements and Playwright for browser verification. Address one approved page or component group at a time.
