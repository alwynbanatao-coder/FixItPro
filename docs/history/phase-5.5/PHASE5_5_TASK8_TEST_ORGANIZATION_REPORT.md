# Phase 5.5.8 — Approved test organization

Completed 2026-11-03. Branch `phase6-uiux-performance`; HEAD `0f71588867482af295b5d71885957025ef87ff7d`. Scope: approved Steps 1–3 only.

## Baseline and isolation

Reviewed the revised GEMINI/README and system directives, Task 5.5.7 evidence, all ten launchers, guards and relevant regression/fixture source. Git showed one existing worktree and uncommitted Phase 5.5 changes; a checkout from HEAD alone would omit them. An accurate isolated baseline needs current tracked **and** untracked source, not a checkpoint commit or stash.

Used a separate source copy, not a Git worktree, under `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/organization558-20261102-230028/`. It contains 350 selected source files, verified against their source hashes; local credential files, real uploads/storage, generated evidence and installed tooling were excluded. The preservation inventory covers 419 existing repository/tool files outside those private runtime paths. This copy was only for source edits and database-free checks, not a deployable application or a running test server. Original launchers were retained in `before-launchers/` for exact comparison. No Git branch/index/history changes were required.

The source-copy filter also included tracked historical `db/skilledworkers.sql`, which contains row inserts. I restricted access to that staged copy to the owner and sandbox account and verified the ACL; the project original was not changed. No SQL records were displayed, executed or shared. Keep this local copy private; future launcher-only copies should omit historical SQL.

## What changed

The [test guide](../../../tests/README.md) indexes all **155** current test-directory files, including the original 152. It separates database-free regressions, database integrations, browser launchers/scenarios, support files, special tools, historical diagnostics and access controls. It does not add an automatic discovery runner or authorize any database access.

Nine server-owning wrappers now use one shared helper for artifact creation, loopback probe, guarded PHP startup, readiness checks, Playwright CLI calls, result collection and close/kill cleanup. Each wrapper retains its existing exact DB/environment preconditions, artifact location, private fixture inputs, bootstrap/router, port, CLI session, modes and error behavior. The three tag-checking/captured-CLI-error variants retain those differences. The helper does not open a database or replace PHP guard logic.

`run_lifecycle37_playwright.js` remains byte-identical. It uses an externally managed browser session and PHP fixture bridge rather than owning the common server/browser lifecycle. Migration was not justified or exercised. PHP guards, application routes, fixture implementation, mail transport, session handling and browser scenario bodies are unchanged.

The [legacy coverage map](PHASE5_5_TASK8_LEGACY_COVERAGE_MAP.md) compares all six selected PHP suites. It identifies topic overlap without claiming interchangeable assertions. Important retained scenarios include Apache upload execution prevention, document-role access, missing-config handling, trusted-device compatibility, customer restriction reversal and address disambiguation. Historical routine-OTP and worker-reported-arrival assumptions must not drive changes to current policy. No legacy PHP file was edited, merged, run or removed.

## Exact files

Modified existing wrappers:

1. `tests/run_auth41_playwright.js`
2. `tests/run_profile42_playwright.js`
3. `tests/run_phase4_playwright.js`
4. `tests/run_geofence51_playwright.js`
5. `tests/run_discovery52_playwright.js`
6. `tests/run_eligibility53_playwright.js`
7. `tests/run_scoring54_playwright.js`
8. `tests/run_explanation55_playwright.js`
9. `tests/run_phase5_final_playwright.js`

Added:

1. `tests/README.md`
2. `tests/support/playwright_launcher.js`
3. `tests/test_playwright_launchers.js`
4. `docs/history/phase-5.5/PHASE5_5_TASK8_LEGACY_COVERAGE_MAP.md`
5. `docs/history/phase-5.5/PHASE5_5_TASK8_TEST_ORGANIZATION_REPORT.md`

## Verification actually run

- **2,781 launcher contract assertions and 225 old/new comparisons** passed: nine launchers × 25 cases. Real wrapper/helper JavaScript ran in a Node VM; filesystem mutations, sockets, PHP processes, HTTP and CLI calls were intercepted. Comparisons cover artifact payloads/order, command arguments/options, loopback probing, missing/mismatched configuration, review/context/stage modes, tag readiness and retries, failures/timeouts, stdout/exit codes, browser close and server kill. Both the isolated copy and the applied source passed. These are behavior traces of the infrastructure, not a real browser/PHP integration run.
- Node syntax checks passed for all ten launcher files, the shared helper and its test.
- **Nine existing PHP database-free suites** passed in the isolated copy: booking errors (479), DSS scoring (1,170), maintenance doubles (33), performance/equivalence (346), public intent (46), public rendering (6), registration (13), release filter (491), readiness (40).
- **Eight existing JS database-free suites** passed: dispatch, DSS explanations, geofence, lifecycle, pricing, notifications, real-time tracking and worker location. No existing PHP test source was changed. The retired cleanup script was not executed.
- Index validation matched every one of the 155 files. Link/path, whitespace and preservation checks are recorded below. No synthetic evidence was written into the project's historical directories; maintenance/test logs from the isolated execution remain outside the project.

Full database-backed browser journeys remain **not rerun** under this task's no-database restriction. No PHP server or real Playwright browser was started by the launcher verification. OS-level process behavior, live session/mail isolation and application workflows are not newly certified; their original commands/guards are preserved and prior QA evidence remains available.

## Remaining cleanup candidates and protections

Historical/manual diagnostics, overlapping assertions and generated investigation evidence remain in place. In particular, root `test_env.php`, `snap_*`/session helpers, legacy localhost scripts, and `output/playwright/qa557/debug-public.js` require a separate retirement/archival decision. Do not run `comprehensive_batch1_test.php` in the working tree: it renames local configuration, writes shared upload/session paths and calls the normal localhost site. The map distinguishes unique assertions from obsolete assumptions before any later action. No permanent PHP test has been established as safe to delete.

No database was created, connected to, modified, reset or deleted. `fixitpro_phase557_final_test` remains untouched. No historical evidence was removed or recreated; no archival operation was performed. Revised root README/GEMINI, Codex, Impeccable, application code, guards, uploads and private storage were preserved. No commit, push, merge, stash, reset or branch switch occurred. Phase 6 was not started.

Final verification: 410 original files remained byte-identical and all nine launcher files matched the isolated tested versions. All 165 local documentation links resolved, all 155 test files were indexed, and release policy excludes all five new files. Six historical evidence directories remain empty. Impeccable hooks remain disabled. git diff --check passed.

## Final Git status

```text
## phase6-uiux-performance...origin/phase6-uiux-performance
 M GEMINI.md
 M README.md
 M "SYSTEM AGENTS.md"
 M api/booking.php
 M api/dss.php
 M api/job_action.php
 M api/worker_slots.php
 M cron/expire_bookings.php
 M customer/includes/book_helpers.php
 M docs/DEPLOYMENT.md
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
 M tests/phase4_playwright.js
 M tests/phase4_router.php
 M tests/run_auth41_playwright.js
 M tests/run_discovery52_playwright.js
 M tests/run_eligibility53_playwright.js
 M tests/run_explanation55_playwright.js
 M tests/run_geofence51_playwright.js
 M tests/run_phase4_playwright.js
 M tests/run_phase5_final_playwright.js
 M tests/run_profile42_playwright.js
 M tests/run_scoring54_playwright.js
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
?? docs/PHASE5_5_TASK6_PERFORMANCE_MAINTAINABILITY_REPORT.md
?? docs/PHASE5_5_TASK7_FINAL_QA_REPORT.md
?? docs/PHASE5_5_TASK7_TEST_MATRIX.md
?? docs/PHASE5_5_TASK8_LEGACY_COVERAGE_MAP.md
?? docs/PHASE5_5_TASK8_TEST_ORGANIZATION_REPORT.md
?? docs/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_UIUX_AUDIT.md
?? docs/PHASE6_UIUX_IMPROVEMENT_PLAN.md
?? docs/README.md
?? includes/booking_errors.php
?? includes/booking_intent.php
?? includes/booking_intent_notice.php
?? tests/README.md
?? tests/public554_browser.js
?? tests/public554_preview.php
?? tests/qa557_bootstrap.php
?? tests/qa557_prepare.php
?? tests/qa557_public_browser.js
?? tests/readiness555_browser.js
?? tests/readiness555_doubles.php
?? tests/readiness555_preview.php
?? tests/registration553_auth_views.js
?? tests/registration553_browser.js
?? tests/registration553_preview.php
?? tests/support/
?? tests/test_booking_error_safety.php
?? tests/test_legacy_cleanup_retired.php
?? tests/test_maintenance_recovery555.php
?? tests/test_performance556.php
?? tests/test_playwright_launchers.js
?? tests/test_public_workflow554.php
?? tests/test_qa557_admin_reviews.php
?? tests/test_qa557_performance.php
?? tests/test_qa557_public_render.php
?? tests/test_qa557_reliability.php
?? tests/test_registration553.php
?? tests/test_release_filter.php
?? tests/test_release_packaging.php
?? tests/test_worker_readiness555.php
?? tools/release_filter.php
```

Approved Steps 1–3 complete. Stop here; further archival/removal or assertion migration requires separate approval.
