# FixItPro

FixItPro is a PHP application backed by MySQL/MariaDB.

## Fresh database installation

This setup is for a **new, empty database**. It is not an upgrade procedure.

1. Create a blank database in MySQL/MariaDB using the name configured by the application.
2. Select that database and import [`db/install.sql`](./db/install.sql). The installer creates the application tables and initial service categories; it does not create a database or seed user accounts.
3. Copy `includes/config.local.example.php` to `includes/config.local.php` and set the database connection values there.
4. From a terminal, run `php create_first_admin.php`. The CLI script prompts for the administrator name, email, password, and confirmation. It refuses to run after an administrator already exists. **Delete `create_first_admin.php` after setup.**
5. Sign in as the administrator and open **System check**. It compares the connected database to the table/column definitions in `db/install.sql`.

Every application schema change for fresh installations belongs in `db/install.sql`. The System check page reads its expected tables and columns from that file, so adding a schema change there updates the check manifest as well. Do not import the installer into a database containing data.

The observed live database had four legacy `users` columns that are not referenced by application PHP: `avg_rating`, `total_reviews`, `email_verified`, and `verification_token`. They are intentionally omitted from the fresh installer. Ratings use `worker_profiles.avg_rating` or booking/review aggregates. Email-verification records store only a SHA-256 `token_hash` in `email_verifications`; the raw token is sent in the verification URL but is not persisted.

`db/demo_seed.sql` is optional development-only sample data. Do not use it in production; import it only after `db/install.sql` into a disposable local database. It creates 5 worker accounts and 2 customer accounts, with 3 completed sample bookings and visible sample reviews per worker so DSS displays rating and completed-job history. These bookings and reviews are fabricated demo data, not real customer activity. All seven accounts use the temporary demo password `FixItDemo2026!`; change or remove them before exposing a demo instance publicly. DSS uses ratings, proximity, and availability for its score; completed-job totals are displayed as context and are not an additional ranking weight.

## Worker cancellation

An assigned worker can cancel a booking only while it is `accepted` and before arrival. The worker must provide a reason through the cancellation confirmation on the dashboard. The operation records the `worker` actor in booking status history, stores `bookings.cancelled_by`, and notifies the customer to rebook. Worker reports distinguish worker-cancelled bookings from other cancellation causes.

## Booking watchdog and worker no-show complaints

The watchdog is read-only with respect to booking statuses. “No arrival recorded” means the booking status is still `accepted` and there is no `booking_arrival_requests` row for that booking with status `approved`; pending and rejected requests do not count as arrival. Stored booking arrival fields must also be empty. An accepted booking needs attention when it is at least two hours past `scheduled_at`; an `in_progress` booking needs attention when non-null `started_at` is more than eight hours old. The lazy maintenance job adds deduplicated administrator notifications and does not auto-cancel these bookings.

Customers may file one `worker_no_show` complaint for an accepted booking at least 30 minutes after its scheduled time, provided no arrival is recorded under the definition above. Filing records the allegation, cancels the booking with the submitted reason in status history, and sends the customer a category-based rebooking link. Filing is not an upheld outcome. Only an administrator can uphold the complaint; an upheld worker no-show is counted in worker reports and never automatically restricts the worker.

Worker no-show filing is blocked while a manual-arrival request is pending or when the worker has an accurate GPS fix (50 m accuracy or better) within 100 m of the booking coordinates, recorded within the last 15 minutes. The worker is notified and can submit one statement while the complaint is open or under review; the statement is shown to administrators before adjudication. Worker cancellations within two hours of `scheduled_at` are marked in the status-history reason and identified as late in the customer notification.

The expiry task and watchdog are lazily triggered by the authenticated notification poll, serialized by a MySQL/MariaDB advisory lock, and rate-limited to one run per five minutes using `system_jobs`. For an optional Windows Task Scheduler fallback:

1. Open **Task Scheduler** and select **Create Task**.
2. On **General**, set a name such as `FixItPro booking maintenance` and select **Run whether user is logged on or not**.
3. On **Triggers**, add a daily trigger and set **Repeat task every** to `5 minutes` for **1 day**.
4. On **Actions**, choose **Start a program** and enter:

```text
Program/script: C:\xampp\php\php.exe
Add arguments: "C:\xampp\htdocs\Skilledworkers2\cron\expire_bookings.php"
Start in: C:\xampp\htdocs\Skilledworkers2
```

5. Save the task and use **Run** once to verify it. The task and notification poll share the advisory lock and five-minute interval; a scheduled run may report that the interval has not elapsed.

## Worker availability notes

The worker Schedule page saves its Availability Note to `worker_profiles.availability_note`, initially empty on a fresh install. The public worker profile shows this note separately from the public biography; saving a schedule note never overwrites `worker_profiles.bio`.

## Account deletion requests

Customer and worker profile pages let an active account submit one pending account-deletion request. The request is stored in `account_deletion_requests` and notifies active administrators. Administrators review requests on **Account requests**, recording a handled or declined outcome and a required note. Marking a request handled does not delete an account automatically.

Use an anonymize-not-delete approach when approved: deactivate sign-in, revoke trusted-device credentials, and replace the password with a random unrecoverable hash; replace the name and email with non-identifying unique values and clear phone, address, avatar, and Google provider identity where applicable. For workers, disable availability and clear public biography, availability note, saved service-area coordinates, optional certifications, and other identifying profile fields. Remove identity documents and private uploads only after checking for legal, safety, complaint, or verification holds; approved portfolio images should also be reviewed for identifying content. Keep booking rows, status history, billing, complaints, reviews, and admin audit records connected to the anonymized account so operational history and referential integrity remain intact. Record what was anonymized and what was retained in the request note. Do not delete the user row or cascade-delete its history.

The booking watchdog also removes stale `worker_locations` rows after they are no longer needed: location rows older than 24 hours are retained for 24 hours after a recorded tracking-ending booking transition or account suspension, and are then eligible for cleanup. Arrival evidence and booking history are not removed by this cleanup.

## Legal pages

The public [Privacy Policy](./privacy.php) and [Terms of Service](./terms.php) describe current application behavior. Set `LEGAL_CONTACT_EMAIL` in `includes/config.local.php` to a monitored contact address before publishing; the default `.invalid` address is only a placeholder. Worker location points are eligible for cleanup 24 hours after tracking ends; arrival evidence is retained. Account requests are administrator-reviewed and handled through anonymization rather than deletion of booking-linked rows. The policy retains a legal-review note and documents that there is no automated account-data export or anonymization.

## Release archive

Run `php tools/make_release.php` from the project root to create a timestamped archive and a matching `.manifest.txt` under `dist/`. The release excludes local configuration and storage logs/data (retaining only `storage/.htaccess` and `storage/index.php`), user-uploaded documents and photos (retaining the public FixItPro logo and upload access-control files), tests, audit/docs, tools, scratch data, demo seeds, migrations, alternate schema snapshots, and `database_schema_and_erd.txt`. Only `db/install.sql` is packaged as the fresh-install schema. Extra root Markdown files are also excluded.

## Tests

PHP test entrypoints require `DB_NAME` to name an isolated database ending in `_test`. For example, in PowerShell:

```powershell
$env:DB_NAME = 'skilledworkers_test'
php -d zend.assertions=1 -d assert.exception=1 tests/test_booking_lifecycle.php
```

The test guard refuses execution if the variable is missing or does not end in `_test`. Never point these tests at a production database.
When `DB_NAME` ends in `_test`, `sendAppEmail()` is forced to local logging and never attempts SMTP delivery.
