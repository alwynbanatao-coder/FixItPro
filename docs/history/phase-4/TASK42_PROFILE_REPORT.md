# Task 4.2 profile consistency report

Implemented on `phase4-workflow-onboarding`. Task 4.1 uncommitted changes were preserved. No commit, push, branch change, live database query, migration or production schema change was performed. Task 4.3 was not started.

## Confirmed root causes and fixes

- Profile/user fields and services were saved before password validation, without a transaction. Portfolio batches could partially save, and partial upload errors were skipped. The complete request/batch is now validated first; profile, user, password/trusted-token expiry, current service memberships and portfolio records commit or roll back together. Existing numeric bounds, rate caps, minimum billing and city boundary remain enforced.
- Uploads could leave untracked files after database failure. A protected, append-only recovery journal records the intended path before moving a file. Backing files are checked before linking. SQL failure rolls back records and inventories retained files for manual review; it does not delete files or assume filesystem rollback.
- Registration ignored non-OK upload errors and did not recheck its session-held ID at verification. New worker registration now enforces the existing UI's required ID upload on the server; OTP-backed creation rechecks any pending ID before linking it. Existing Task 4.1 atomic account/profile/document creation remains.
- Successful forms could be refreshed/retried into duplicates; concurrent profile edits silently overwrote each other. Successful writes now redirect, profile forms carry an opaque revision, and stale edits receive a reload message. Under common worker locks, identical pending/approved document content and metadata reuse the existing submission. Historical/rejected/archived submissions remain intact.
- Category selections, scalar inputs, lengths and coordinate strings lacked consistent validation. Active categories are validated/locked; malformed and oversized fields fail before writes. Profile password minimum now matches Task 4.1's eight characters. The initiating session receives its updated credential stamp after a successful password change; other stamped sessions remain subject to Task 4.1 invalidation.
- ID/certification review committed before notification creation. Review, account verification, document pointer, audit and notification now form one transaction. Explicit user -> profile -> submission locking serializes reviews and archival. Repeated/concurrent review cannot emit duplicate transitions or notifications. Missing files cannot be approved.
- Rejecting a separate ID cleared prior approval; replacement approval left the profile's ID pointer stale. Account verification now reflects whether an approved identity submission remains, and the profile points at an approved document. Earlier approved records/files are retained. Certification notifications describe certification approval, rather than claiming account approval.
- Forged portfolio archival previously reported success. Ownership is now revalidated and unauthorized archival is rejected. Existing document-serving ownership checks and private directory restrictions were preserved.

Current service-selection links are changed only inside the profile transaction, including targeted removal of deselected memberships. No historical document, approval/audit record, account, uploaded file or schema object was deleted. Pricing snapshots, booking lifecycle, scheduling, DSS, geofencing and GPS implementation were not changed.

## Exact Task 4.2 files

Modified production files:

- `worker/profile.php`
- `worker/verification.php`
- `admin/verifications.php`
- `includes/upload_helper.php`
- `includes/auth_workflows.php` (preserved and extended the uncommitted Task 4.1 helper)
- `register.php`

Added production helpers:

- `includes/profile_uploads.php`
- `includes/worker_profile_workflows.php`

Modified regression harnesses:

- `tests/auth41_bootstrap.php`
- `tests/auth41_http.php`
- `tests/test_auth_workflows.php`
- `tests/test_google_oauth_state.php`

The first three retain their original isolated database while also allowing the exact new `fixitpro_profile42_test`; actual connection identity checks remain. The mocked Google fixture now copies the shared upload-helper dependencies.

Added tests/support:

- `tests/profile42_bootstrap.php`
- `tests/profile42_fixture.php`
- `tests/profile42_router.php`
- `tests/profile42_playwright.js`
- `tests/run_profile42_playwright.js`
- `tests/test_profile_workflows.php`

Added reports: `docs/history/phase-4/TASK42_PROFILE_AUDIT.md`, `docs/history/phase-4/TASK42_PROFILE_REPORT.md`.

## Actual test results

All MariaDB-writing tests used the newly created `fixitpro_profile42_test`, initialized from `db/install.sql`; actual database identity and MariaDB 10.4.32 were verified. No production schema changes or migrations were necessary. Synthetic records/files were retained. Email was captured through a private test transport; no real mail was sent.

| Executed test | Actual result |
| --- | --- |
| `test_profile_workflows.php` | 76 passed: validation, ownership, stale saves, dependent profile/service/document/notification/audit failures, second-file batch rollback, retained-file recovery, password save, missing files, duplicate and concurrent uploads/reviews, prior approval and approved ID pointer |
| Installed Playwright CLI, real Edge/Chromium | Final run: 89 checks, 48 screenshots, zero page errors; one deliberately aborted POST was the expected network failure |
| `profile42_fixture.php verify` | 29 read-only checks passed: single linked profile, fields/services, file references, final statuses/reviewer metadata, four notifications and four audit records |
| Task 4.1 auth workflow / password login / real verification-reset controllers | 49 / 24 / 15 checks passed |
| Mocked Google OAuth / canonical reset URL | 173 / 14 checks passed |
| Phase 1 security / Phase 2 pricing | 100 / 48 checks passed |
| Scheduling and rescheduling / booking lifecycle | All 12 / six test sections passed |
| Dispatch PHP / JavaScript | 31 checks / eight groups passed |
| Acceptance / scheduled travel / arrival | 48 / 37 / 96 checks passed |
| Tracking isolation / real-time tracking PHP | 68 / 25 checks passed |
| Real-time tracking JS / worker GPS JS / Phase 2 estimate renderer | 23 groups / five groups / pricing and rounding checks passed |
| SQLite booking/tracking policy checks | Passed |
| System-check diagnostic | 25 tables present; restricted diagnostic output absent |
| Syntax and whitespace | All 29 affected PHP files passed syntax checks; both new JavaScript files passed `node --check`; `git diff --check` passed |

Browser coverage used actual registration/onboarding and profile/document/certificate/portfolio forms, duplicate submissions, wrong-password and numeric failures, invalid/valid uploads, customer/other-worker/guest restrictions, empty CSRF, administrative approval and two-stage rejection confirmation, archival, and recovery after a deliberately failed POST. Each captured state was checked at 1280px and 375px in light/dark themes, without horizontal page overflow. OTP/password inputs were masked. Actual database failures were tested through PDO fault injection against MariaDB; a full database outage was not forced through the browser.

An initial backend run hit sandbox permission errors in XAMPP session storage; it was not counted as a pass and the authorized rerun succeeded. The first successful browser replay passed 83 checks/44 screenshots. Screenshot inspection found that the isolated router blocked the existing public logo along with private uploads; only that exact brand asset was allowed, and the final fresh-account replay above passed. Application private-upload restrictions were not relaxed.

## Evidence and repeat runs

Final screenshot directory:

`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/output/playwright/task42/run-1793506799913/`

Examples: `profile-recovered-375-dark.png`, `verification-submitted-375-light.png`, `admin-approved-1280-dark.png`, `admin-rejected-375-light.png`. Sanitized CLI results are alongside them. Backend logs are in the same artifact root's `task42-logs/`; baseline copies are in `task42-before/`. Private synthetic credentials/mail are separate and must not be published.

For a repeat run, set `DB_NAME=fixitpro_profile42_test` and `AUTH42_PRIVATE_DIR` to a new existing directory outside the web root. The `init` fixture command refuses to overwrite an existing database; use it only when this exact test database does not exist. Run `php tests/profile42_fixture.php prepare`, `php tests/test_profile_workflows.php`, then the installed-CLI launcher `node tests/run_profile42_playwright.js` with `PLAYWRIGHT41_CLI` pointing at its entry point. Finish with `php tests/profile42_fixture.php verify`. Authentication controller regressions also need `AUTH41_PRIVATE_DIR` set to that external directory. Never run test fixtures/routers under normal production Apache.

## Recovery, deployment requirements and limits

1. Deploy the PHP files together. Ensure the existing private upload directories and `storage/private/upload_recovery` are writable by PHP, while their inherited Apache access restrictions remain effective. No database migration is required. Existing open profile forms must be reloaded to receive a revision.
2. Recovery inventory lives at `storage/private/upload_recovery/<random-id>.jsonl`. `prepared` records name intended destinations; later events describe awaiting registration, commit or failure. For failed/abandoned/unfinished entries, manually compare every path with account/profile/document/certificate/portfolio references before proposing cleanup. Journal state alone is not proof of commit outcome, especially after a lost database response. Never remove an approved/referenced file. No cleanup was performed or authorized here.
3. PHP 8.0 flushes journal writes before file moves; filesystem and SQL remain separate resources. Power-loss behavior, disk exhaustion and arbitrary external file removal were not tested. Failed journal finalization logs a reconciliation identifier. Keep adequate disk space and retain/review inventories; no background cleanup or new storage infrastructure was introduced.
4. Real SMTP, live Google provider flow, physical mobile devices and production Apache deployment were not exercised. The isolated loopback router reproduced private-path denial; existing `.htaccess` rules were inspected and preserved. Test browser/server processes were stopped afterward.
5. Existing primary-skill priority has no dedicated stored field; selected services remain consistent, but persistent ordering is not introduced. The existing administration `All` query lists IDs/certifications; the separate portfolio tab remains necessary. Neither display behavior was redesigned in this transaction-focused task.
6. No live data audit/repair was performed. Pre-existing missing profiles, missing legacy files or noncanonical paths require administrator review; the new flow fails safely instead of inventing ownership or deleting evidence. Task 4.1's pre-deployment unstamped-session limitation remains.

Task 4.2's transaction, upload and approval fixes are implemented and verified within these limits. Review the change set and retained recovery inventory before deployment. Stop here; wait for the user's next instruction.
