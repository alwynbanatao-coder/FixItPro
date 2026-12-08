# Phase 1 — Security and Data Integrity

Implemented 2026-10-31. Phase 2 has not started.

## Rollback and database safety

The workspace is not a Git repository: both `git status` and `git rev-parse`
reported no repository. No Git initialization/reset or existing-file cleanup was
performed. The entire original project was archived before implementation.

Rollback directory (outside the web root):
`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/phase1-rollback-20261031/`

- `project-before.zip`: original project, including local configuration and uploads;
  opened successfully, 350 entries.
- `skilledworkers-before.sql`: consistent single-transaction dump including triggers,
  routines, and events. Restored successfully into a newly created database named
  `fixitpro_phase1_20261031_test`. Original and initial restored databases each had
  25 tables. Existing databases were not overwritten.
- `SHA256.txt`, `ROLLBACK.txt`, `file-changes.txt`: integrity and recovery records.

Production database/schema were not modified. No migrations were introduced.
An after-verification live dump matched the original dump byte-for-byte after
excluding the dump completion timestamp.
Test data was inserted only into the isolated restored database; focused test
fixtures remain there. Existing lifecycle tests roll back their database writes.
For recovery, extract the project archive into a separate directory and compare
before selectively restoring files. Restore SQL into a new empty database first;
do not import it over the live database as a routine rollback step.

## Changes

- One shared CSRF predicate rejects absent, empty, non-string, and mismatched
  session/request tokens, including malformed array submissions. Existing form,
  JSON/header, and GET helper call sites use this predicate.
- Chat and reverse geocoding now use the existing active-account guard. Protected
  request authorization refreshes the role from the current database account.
  Suspension and archival both use `users.is_active=0` in the existing model.
- Worker profile numeric inputs are validated before casting or writes. Rates
  accept 0 through the existing DECIMAL(10,2) storage maximum, at most two decimal
  places; experience accepts integers 0–50; radius accepts integers 1–50.
  Negative, malformed, nonfinite, exponent, array, fractional-integer and
  out-of-range inputs are rejected. Existing unverified-worker rate caps remain.
- Overtime approval is extracted into one transaction: active administrator
  revalidation, booking `FOR UPDATE`, completed/pending-review revalidation,
  conditional update, history, participant notifications, and audit event.
  Competing or repeated approvals cannot both commit. Any failure rolls back all
  effects. Confirmed price is 0–99,999,999.99; hours are 0.5–24 in half-hour
  increments; nonempty audit notes are limited to 2000 characters. These retain
  the existing form ranges, administrator override, and manual-price behavior.
- Root/private-directory Apache rules deny configuration, logs, SQL, archives,
  dependencies, helpers, diagnostics, dot paths, and development artifacts.
  Existing private upload rules and existing protected-directory rules remain.
- Portfolio files now require the document controller. Approved work remains
  public; pending/rejected/archived work is restricted to owner/admin. Customer,
  worker, administrator and discovery URLs were updated to preserve delivery.
- Document paths require an actual file below the uploads directory boundary.
  Document responses use `private, no-store` rather than a one-hour browser cache.
- Release packaging now retains `db/.htaccess` alongside the installer.

No separate worker minimum-charge field exists. No field, minimum-price rule,
agreed-rate snapshot, or pricing formula was added. Normal booking creation,
dispatch expiry, arrival policy, DSS ranking, UI layout, authentication mechanisms,
and database schema are otherwise unchanged.

## Exact application files changed or added

Modified:

- `admin/bookings.php`
- `admin/verifications.php`
- `api/booking.php`
- `api/chat.php`
- `api/dss.php` (portfolio delivery URLs only)
- `api/geofence.php`
- `api/job_action.php`
- `api/reverse_geocode.php`
- `api/serve_document.php`
- `customer/worker_profile.php`
- `includes/auth.php`
- `tools/make_release.php`
- `worker/profile.php`

Added:

- `.htaccess`
- `assets/uploads/portfolio/.htaccess`
- `cron/.htaccess`
- `customer/includes/.htaccess`
- `dist/.htaccess`
- `includes/.htaccess`
- `includes/numeric_validation.php`
- `includes/overtime_approval.php`
- `scratch/.htaccess`
- `vendor/.htaccess`
- `tests/test_phase1_security.php`
- `docs/history/phase-1/PHASE1_SECURITY_IMPLEMENTATION.md`

## Verification

Using PHP 8.0.30 and MariaDB on the local XAMPP installation:

1. New `test_phase1_security.php`: **100 checks passed**, including malformed
   CSRF, numeric bounds, invalid-profile POST nonmutation, inactive preexisting
   sessions across ten protected API endpoints for all three roles, concurrent
   billing approvals, eligibility, atomic rollback after audit-write failure,
   and public portfolio moderation rules.
2. Existing `test_private_booking_media.php`: **passed**. Apache denies direct
   proof/job URLs; the authorized customer can retrieve files through the media
   controller; an unrelated customer is denied.
3. Existing `test_booking_lifecycle.php`, assertions enabled: **all six sections
   passed**, including creation, decline, terminal-state rejection, rescheduling,
   completion, and double-booking prevention. Transaction rolled back.
4. All **114** project PHP files outside vendor passed `php -l`.
5. Apache `httpd -t`: **Syntax OK**. Actual localhost requests returned **403**
   for sampled configuration, includes, SQL, release ZIP, mail log, documentation,
   tests, tools, dot paths, identity documents, proofs, and portfolio files.
   Public logo and CSS returned **200**.

Run the new suite with `DB_NAME` explicitly naming an isolated restored database
ending in `_test`. It starts a local PHP HTTP server and approval subprocesses;
the environment must permit local processes and PHP session-file access. Initial
test-harness failures due to restricted session-file access and output-before-
session headers were corrected before the final successful run.

## Remaining risks / limits

- Production still uses local development configuration and default root/empty-
  password DB credentials. Production credentials, HTTPS/session deployment
  settings, SMTP delivery, and external OAuth providers were not changed/tested.
- Apache access restrictions were verified locally. Other deployments must honor
  these rules; Nginx/PHP built-in servers require equivalent server restrictions.
- Existing SQL snapshots and old release archives remain on disk, now denied over
  HTTP; previous downloaded copies are outside this change's control.
- Minimum charges do not exist as a separate stored concept. Booking-rate
  snapshots, dispatch deadlines, acceptance lead-time behavior and arrival-policy
  consistency remain later work; no schema changes were made for them.
- Existing profile/password updates can still partially save on unrelated
  validation failures. This phase prevents invalid numeric inputs from writing;
  it does not restructure the entire profile workflow.
- No browser visual redesign, production load test, or live-provider authentication
  test was performed. Public discovery/slots deliberately remain public.
- Backups and the restored test database contain a copy of application data and
  must remain protected. No production restore or destructive operation was run.
