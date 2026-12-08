# Phase 5.5 Task 5.5.5 — Readiness and maintenance recovery

Date: 2026-11-02. Branch: `phase6-uiux-performance`. HEAD: `0f71588867482af295b5d71885957025ef87ff7d`.

## Outcome and scope

Implemented the two targeted corrections. No database connection, migration, database test, email delivery, cleanup script, or deletion was performed. No DSS, geofence, pricing, authentication, tracking, arrival, or booking-lifecycle policy changed. Database-backed integration and real MariaDB concurrency remain unverified.

## Confirmed root causes

### Worker readiness

`workerOnboardingSummary()` required an active, email-verified, administrator-approved account, a profile, active-category services, and at least one valid working day. It ignored the saved public `service_lat` / `service_lng`. The dashboard described the service pin as merely recommended, while `api/dss.php` excludes missing or outside-boundary pins. Consequently, an undiscoverable worker could see a heading claiming readiness for booking requests.

The existing account approval gate is `users.is_verified`. Document submissions have review states, including pending/approved/rejected/archived. No separate verification-expiration rule was found in the inspected implementation; none was invented. Document and certification checklist information remains advisory under the existing account approval rules.

### Maintenance

Notification GET polling calls `runNotificationPollMaintenance()`. The CLI/admin-protected `cron/expire_bookings.php` also calls lazy maintenance. Actual operating-system scheduler installation was not verified.

Previously, lazy maintenance acquired a nonblocking advisory lock, checked the five-minute interval under a `system_jobs` row lock, wrote `last_run_at`, committed, and only then ran expiry and the watchdog. A failure in either task left a new timestamp suppressing retries. Notification polling caught the exception but logged its raw message; the cron entry point lacked a safe failure boundary.

Expiry uses individual booking transactions with locked status rechecks and notification deduplication. The watchdog inserts notifications with dedupe keys and runs conditional stale-location cleanup. Earlier committed work can survive a later failure. These existing task bodies and business rules were preserved.

## Readiness behavior after the fix

- Reuses `isWithinBacolodBoundary()` from the existing authoritative service-area helper. Missing, invalid, nonfinite, or outside-boundary saved pins prevent complete setup.
- Adds a required checklist item linking to `/worker/profile.php#location-section`; explains that saving this public pin does not start live tracking.
- Reads only the saved public service fields. Private home/device/travel GPS is never a fallback; the summary does not return coordinates or generate defaults.
- Changes the completed heading to “Your worker setup is complete” and explicitly distinguishes setup from online preferences and appointment eligibility.
- Preserves offline advance booking. A legacy NULL advance preference is interpreted as enabled, matching existing validator/discovery behavior. Offline with advance booking disabled can still have complete setup, with truthful availability text explaining the separate restriction.
- Services, working hours, approval, email verification, appointment conflicts and booking eligibility remain independently enforced. No new certification or document-approval gate was introduced.

## Maintenance behavior after the fix

1. Reject a caller-owned active transaction without touching it; prevent recursive execution on the same PDO connection.
2. Acquire the existing global nonblocking advisory lock. Contention returns `locked`; a NULL/error lock result raises a failure.
3. Keep the existing short `system_jobs` row-lock/throttle transaction. Commit without advancing the completion timestamp.
4. Keep the advisory lock while expiry and watchdog execute using their existing transaction boundaries. Both must return successful array results.
5. Only then update `last_run_at=NOW()`. The five-minute interval now starts at successful completion. Exactly five minutes remains eligible, as before.
6. On failure, roll back an open task transaction and propagate the failure. Previous committed effects remain; the old completion timestamp permits the next invocation to retry. There is no internal retry loop.
7. Attempt lock release in `finally`. A release failure cannot replace an earlier task failure. If tasks completed but only release failed, the completion timestamp remains valid and the failure is reported.

Failure logs now contain only a fixed event, bounded phase, database/internal category and source line number—no exception message, SQL, trace, identity, or request data. Poll failures remain isolated so notification retrieval can proceed. Cron failures return a generic HTTP 500 JSON error or CLI stderr plus exit code 1.

The existing per-booking atomic status checks and unique notification dedupe keys support replay after partial completion. Their SQL was inspected; real database effects were not exercised. Advisory locks are connection-scoped; recovery following a real connection loss was modeled, not tested against MariaDB. A still-connected hung operation retains its lock under existing server/connection timeout behavior.

## Exact task files

Modified:

- `includes/worker_onboarding.php`
- `worker/dashboard.php`
- `includes/booking_maintenance.php`
- `cron/expire_bookings.php`
- `tests/test_phase4_integration.php` — adjusts the existing isolated integration fixture to require a public pin; syntax-checked, not executed.

Added:

- `tests/readiness555_doubles.php`
- `tests/test_worker_readiness555.php`
- `tests/test_maintenance_recovery555.php`
- `tests/readiness555_preview.php`
- `tests/readiness555_browser.js`
- `docs/history/phase-5.5/PHASE5_5_TASK5_READINESS_MAINTENANCE_REPORT.md`

Generated evidence is confined to new `output/playwright/readiness555/` artifacts and Playwright CLI metadata. The loopback-only preview renders the actual dashboard checklist section with production styles and disconnected synthetic PDO doubles; Apache access is refused. It does not bootstrap authentication, local configuration, or a database.

## Executed verification

| Check | Actual result |
|---|---|
| `php tests/test_worker_readiness555.php` | 40 passed: missing/invalid/outside pin, private-GPS fallback refusal, active/email/approval gates, services/hours, setup updates, offline advance and immediate appointment distinctions through the actual validator with doubles |
| `php tests/test_maintenance_recovery555.php` | 33 passed: success, pre-task/partial/completion-write failures, retries, modeled deduplication and two-connection contention, same-connection reentry, caller transaction preservation, throttle boundaries, lock errors, rollback, confidential diagnostics, poll isolation and cron source boundary |
| Playwright CLI `run-code --filename tests/readiness555_browser.js` | 187 assertions passed; 30 real screenshots; zero page-script exceptions |
| PHP syntax | All 9 touched/added PHP files passed, including the existing integration test |
| `node --check tests/readiness555_browser.js` | Passed |
| `php tests/test_public_workflow554.php` | 46 passed |
| `php tests/test_registration553.php` | 13 passed |
| `php tests/test_booking_error_safety.php` | 479 passed |
| `php tests/test_release_filter.php` | 491 passed |
| `php tests/test_dss_scoring54.php` | 1,170 passed |
| `node tests/test_geofence51.js` | 562 passed |
| `node tests/test_dss_explanations55.js` | 12 passed |
| `node tests/test_lifecycle_frontend.js` | Passed script-load order, toast delegation and provider terms/schedule checks |
| `node tests/test_phase2_frontend.js` | Passed duration/minimum-aware estimate and cent-rounding checks |
| `git diff --check` | Passed; existing Git LF/CRLF conversion warnings only |

No test doubles create a database connection. Simulated partial effects and concurrency prove orchestration behavior only, not MariaDB transactional correctness or real notification deduplication. Cron error handling was syntax/source-checked; its authenticated HTTP and CLI database execution were not run.

### Browser evidence

Matrix: 375px, 768px and 1280px; light/dark; missing pin, outside pin, valid ready setup, pending approval, offline/advance-disabled setup. Assertions include truthful heading, actionable public-pin link, absence of fixture coordinates, settled theme colors, and no horizontal overflow. The first capture pass caught theme-transition frames; the final pass waits for settled colors and replaces this task's screenshots. Initial preview navigation emitted a harmless favicon 404; no page-script exception occurred.

Representative files visually inspected:

- `output/playwright/readiness555/375-dark-missing.png`
- `output/playwright/readiness555/375-light-outside.png`
- `output/playwright/readiness555/768-dark-outside.png`
- `output/playwright/readiness555/1280-light-ready.png`
- Matrix results: `output/playwright/readiness555/browser-results.txt`

This verifies the rendered checklist, not a complete authenticated dashboard, profile-save flow, screen-reader audit, or browser booking workflow. Existing small text links were not redesigned.

## Preservation and remaining limits

- Before editing, recorded Git state and backed up the three existing task-target application files outside the project. Original cron/integration-test HEAD copies were also retained. Checkpoint: `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/readiness555-20261102-201803/`.
- All 109 files in the unrelated pre-existing dirty/untracked-work hash inventory remain byte-identical. Existing Task 5.5.1–5.5.4 changes, `SYSTEM AGENTS.md`, `index.php`, and installed tooling are preserved.
- Watchdog and stale-location cleanup function bodies are byte-identical to the task-start backup. No such cleanup was executed.
- All six archived historical Phase 6 evidence directories still contain zero files. No historical evidence or external archive was recreated or modified.
- Impeccable hooks remain disabled. No commits, pushes, stashes, resets, branch switches, source deletions, schema changes or credential/upload/storage changes occurred.
- No isolated database was provisioned or authorized for this run. Full SQL expiry/watchdog effects, genuine parallel connections/process termination, unique-index behavior, and authenticated authorization flows require a separately verified `_test` environment. The existing Phase 4 integration test was updated but not run.
- Old timestamps written by the previous implementation are not rewritten: a previous failed attempt may still cause the remainder of its original five-minute delay once after deployment.
- Persistent failures remain retryable on later triggers and may generate repeated safe diagnostic events. No new scheduler, retry loop or backoff policy was introduced. Production log routing/permissions and external scheduler operation were not verified.

## Final Git state

The branch remains `phase6-uiux-performance` at the original HEAD, with no staged changes. The complete short status is recorded below. Pre-existing changes are deliberately included; they were not introduced by this task.

```text
## phase6-uiux-performance...origin/phase6-uiux-performance
 M README.md
 M "SYSTEM AGENTS.md"
 M api/booking.php
 M api/job_action.php
 M api/worker_slots.php
 M cron/expire_bookings.php
 M customer/includes/book_helpers.php
 M forgot-password.php
 M includes/auth.php
 M includes/booking_maintenance.php
 M includes/classes/BookingService.php
 M includes/worker_onboarding.php
 M index.php
 M login.php
 M register.php
 M reset-password.php
 M tests/execute_cleanup.php
 M tests/test_phase4_integration.php
 M tools/make_release.php
 M worker/dashboard.php
?? .agents/
?? .codex/
?? .impeccable/
?? PRODUCT.md
?? docs/PHASE5_5_CLEANUP_EXECUTION_PLAN.md
?? docs/PHASE5_5_CLEANUP_MANIFEST.md
?? docs/PHASE5_5_PROJECT_CLEANUP_AUDIT.md
?? docs/PHASE5_5_TASK1_RELEASE_SECURITY_REPORT.md
?? docs/PHASE5_5_TASK2_SAFETY_REPORT.md
?? docs/PHASE5_5_TASK3_REGISTRATION_REPORT.md
?? docs/PHASE5_5_TASK4_PUBLIC_WORKFLOW_REPORT.md
?? docs/PHASE5_5_TASK5_READINESS_MAINTENANCE_REPORT.md
?? docs/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_UIUX_AUDIT.md
?? docs/PHASE6_UIUX_IMPROVEMENT_PLAN.md
?? includes/booking_errors.php
?? includes/booking_intent.php
?? includes/booking_intent_notice.php
?? tests/public554_browser.js
?? tests/public554_preview.php
?? tests/readiness555_browser.js
?? tests/readiness555_doubles.php
?? tests/readiness555_preview.php
?? tests/registration553_auth_views.js
?? tests/registration553_browser.js
?? tests/registration553_preview.php
?? tests/test_booking_error_safety.php
?? tests/test_legacy_cleanup_retired.php
?? tests/test_maintenance_recovery555.php
?? tests/test_public_workflow554.php
?? tests/test_registration553.php
?? tests/test_release_filter.php
?? tests/test_release_packaging.php
?? tests/test_worker_readiness555.php
?? tools/release_filter.php
```

Task 5.5.5 implementation and database-free verification are complete within the limits above. Stop here; no Task 5.5.6 or Phase 6 redesign work was started.
