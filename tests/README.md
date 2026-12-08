# FixItPro test guide

This is an index, **not permission to run all scripts**. Preserve current application behavior and follow [GEMINI](../GEMINI.md), [project README](../README.md), [system rules](../SYSTEM%20AGENTS.md), and the [final QA report](../docs/history/phase-5.5/PHASE5_5_TASK7_FINAL_QA_REPORT.md) / [matrix](../docs/history/phase-5.5/PHASE5_5_TASK7_TEST_MATRIX.md). Those reports distinguish executed checks from BLOCKED cases. Historical filenames and PASS text do not establish current coverage or safety.

## Start safely

- **Never use a wildcard runner for PHP tests.** This directory includes fixtures, database initializers, manual diagnostics and a retired cleanup stub.
- **PURE** entries do not connect to a database. Some create synthetic temporary files or evidence; read their notes. Run explicit commands from the project root, e.g. `php tests/test_public_workflow554.php` or `node tests/test_playwright_launchers.js`.
- **DB** entries need separate task-specific authorization, actual `SELECT DATABASE()` identity verification, synthetic data, private filesystem/session roots and a non-delivering mail transport. An environment name ending in `_test` is not sufficient isolation.
- This task does **not** authorize access, new fixtures, initialization, reset or deletion in `fixitpro_phase557_final_test`. Preserve that retained database and its external private QA copy.
- **BROWSER**, **SUPPORT**, **SPECIAL**, **HISTORICAL** and **RETIRED** entries are not automatically runnable test cases. Check their launcher/fixture/origin dependencies first.
- Application uploads/private storage, local credentials, real sessions and the normal localhost application must never become test fixtures. Do not send real email/SMS/webhooks or print OTPs/cookies/passwords.

## Booking roadmap regressions

Use these entry points for current booking work. The inventory below also records older suites and their setup requirements.

| Area | Entry points | Isolation |
|---|---|---|
| Reliability and billing | [Watchdog](test_priority1_watchdog.php), [reschedule acceptance](test_priority1_reschedule.php), [complaint replies](test_priority1_complaints.php), [location retention](test_priority1_location.php), [billing policy](test_priority1_billing_policy.php), [worker totals and proof uploads](test_priority1_worker_totals.php) | Dedicated isolated database checked by [the booking bootstrap](priority1_bootstrap.php). Run proof uploads from the staged app copy required by the suite. |
| Customer and worker journeys | [Booking browser scenarios](ui_plan_browser.js), [synthetic UI preview](ui_plan_preview.php), [tracking client regression](test_realtime_tracking.js) | The browser scenarios require a browser harness and the appropriate synthetic preview or authenticated isolated fixture. The tracking client regression uses a simulated clock and network. |
| Performance and conflicts | [Batched availability](test_batched_slot_preview.php), [query-count and equivalence checks](test_performance556.php), [pricing and concurrent booking](test_phase2_pricing.php) | Batched availability uses in-memory SQLite; query-count checks use doubles. Concurrent booking needs isolated MariaDB and staged filesystem effects. |
| Security and operations | [Installer API flows](test_install_api_flows.php), [arrival authorization](test_arrival_verification.php), [private booking media](test_private_booking_media.php), [error safety](test_booking_error_safety.php), [maintenance recovery](test_maintenance_recovery555.php) | Run integration cases with isolated accounts and data; run upload and private media cases in a staged copy. The error and maintenance suites use synthetic failures. |

Browser and server tests do not establish physical-phone GPS behavior or production scheduler configuration. See the [deployment guide](../docs/DEPLOYMENT.md) for deployment checks.

## Database-free regressions

The PURE PHP entries below cover booking-error sanitization, scoring, readiness, maintenance orchestration with doubles, search intent, registration/upload inspection, release filtering and nullable public rendering. The PURE JavaScript entries cover pricing, dispatch, notification races, geofence/explanation parity, GPS collector leadership/freshness and launcher infrastructure. They exercise distinct layers; PHP/JS parity and doubles/native SQL tests are not duplicates.

`test_legacy_cleanup_retired.php` checks that the inspected refusal stub stays dependency-free before its subprocess checks. Never execute or restore the original destructive cleanup implementation. `test_release_packaging.php` is SPECIAL: it needs an explicitly selected new external directory and retains a synthetic-only archive; it is not a normal zero-argument smoke test.

`test_configured_reset_url.php`, `test_google_callback_config.php` and `test_booking_tracking_policies.php` include the shared environment guard even where some cases are pure. Keep them in SPECIAL until their complete setup is reviewed; do not infer that a name containing “config” makes every path safe.

## Database integration and domain coverage

- Security/authentication: Phase 1, authentication workflows/links, password login, OAuth state/configuration and private media suites.
- Booking/pricing: lifecycle, scheduling/rescheduling, acceptance, dispatch, scheduled travel, billing/overtime and watchdog suites.
- Worker/profile/admin: profile transactions/uploads, document/portfolio moderation, reviews, complaints and account-request suites.
- Discovery/DSS/geofencing: geofence51, discovery52, eligibility53, scoring54, explanation55 and final Phase 5 suites.
- GPS: arrival verification, tracking isolation and real-time tracking suites, alongside independent client regressions.
- Phase 5.5: readiness/maintenance doubles and guarded QA557 native reliability, admin/review and performance tests.

Many integration scripts have `init`, `fixture`, race or browser-session modes. None is permission to create/drop/reset a database. The canonical installer is `db/install.sql`; historical SQL snapshots are not test setup commands. SQL rollback does not undo uploads, renamed configuration or shared sessions. Use a fully synthetic filesystem/application copy when a suite has such effects.

## Playwright launchers and browser modules

Keep the existing launcher names. The nine server-owning launchers delegate common artifact/config creation, loopback port probing, PHP startup, readiness retries, CLI invocation/result handling and finalization to [`support/playwright_launcher.js`](support/playwright_launcher.js).

Suite-specific exact database names, private-directory variables, bootstrap/router, port, readiness-tag requirements, code options, error messages and artifact destinations remain in each wrapper. PHP bootstraps still own connected-DB validation and test mail behavior. The helper is infrastructure, not a database-authorization mechanism or an automatic suite-discovery runner.

| Launcher | Exact expected database | Private environment | Loopback port |
|---|---|---|---:|
| `run_auth41_playwright.js` | `fixitpro_auth41_test` | `AUTH41_PRIVATE_DIR` | 8041 |
| `run_profile42_playwright.js` | `fixitpro_profile42_test` | `AUTH42_PRIVATE_DIR` | 8042 |
| `run_phase4_playwright.js` | `fixitpro_phase4_integration_test` | `PHASE4_PRIVATE_DIR` | 8046 |
| `run_geofence51_playwright.js` | `fixitpro_geofence51_test` | `GEOFENCE51_PRIVATE_DIR` | 8051 |
| `run_discovery52_playwright.js` | `fixitpro_discovery52_test` | `DISCOVERY52_PRIVATE_DIR` | 8052 |
| `run_eligibility53_playwright.js` | `fixitpro_eligibility53_test` | `ELIGIBILITY53_PRIVATE_DIR` | 8053 |
| `run_scoring54_playwright.js` | `fixitpro_scoring54_test` | `SCORING54_PRIVATE_DIR` | 8054 |
| `run_explanation55_playwright.js` | `fixitpro_explanation55_test` | `EXPLANATION55_PRIVATE_DIR` | 8055 |
| `run_phase5_final_playwright.js` | `fixitpro_phase5_final_run_test` | `PHASE5_FINAL_PRIVATE_DIR` | 8056 |

These historical databases are configuration contracts, not authorization to access them. The launchers do not accept the retained QA557 target automatically. Do not change their guards just to reuse that database. Auth41/profile42/phase4 readiness also checks the fixture tag and records CLI failure output; the other six propagate CLI failure to their existing outer handler. These differences are intentional and retained.

`run_lifecycle37_playwright.js` is unchanged: it requires `fixitpro_lifecycle37_test`, `PLAYWRIGHT37_CLI`, an external `LIFECYCLE37_FIXTURE_FILE`, the fixture bridge and an already-managed browser session. It does not own the common PHP-server/open/snapshot/close lifecycle. It remains separate rather than being forced through a different lifecycle.

Browser scenario modules (`*_playwright.js`, `*_browser.js` and historical browser-expression files) generally require a launcher/CLI page and fixtures; do not run every `.js` with Node. The public554, registration553 and readiness555 previews are loopback synthetic views/doubles, not full authenticated/database integration evidence. QA557 native templates refuse execution in the normal project and require their explicitly staged bootstrap.

## Launcher regression verification

`node tests/test_playwright_launchers.js` executes the real wrapper/helper source in a Node VM with filesystem, network, PHP process and browser CLI calls intercepted. It checks guards, modes, commands, readiness/failure branches and finalization without creating artifacts or connecting to anything.

For the original/new trace comparison, optionally set `LAUNCHER558_BASELINE_DIR` to the external directory of preserved pre-refactor launchers, then run the same test. Without that baseline, the test reports that historical equivalence was not rerun; contract checks still run. This is infrastructure verification, not an actual PHP/Playwright workflow pass.

## Historical/manual and special tools

The six legacy suites are mapped in [the coverage comparison](../docs/history/phase-5.5/PHASE5_5_TASK8_LEGACY_COVERAGE_MAP.md). They retain useful assertions and obsolete assumptions; no PHP suite was merged or removed. In particular, `comprehensive_batch1_test.php` renames local configuration, writes upload probes/shared sessions and calls the normal localhost site. **Never run it in the working project.**

`snap_*`, session setup/login bridges, inspect scripts, server-port and redirect diagnostics remain HISTORICAL/manual. Several hard-code localhost or fixture IDs. They are not safe bulk tests even with `DB_NAME` set. The former root diagnostic `test_env.php` is absent; the web and release safeguards still cover that name. Boundary importer `import_bacolod_boundary.js` is a provenance/reproduction tool that writes a selected output file, not a regression to auto-run.

Keep `.htaccess`, retired cleanup refusal and security tests. Keep current evidence in `output/playwright/qa557/`, Phase 5/5.5 reports and all installed tooling. Do not recreate the 779 removed Phase 6 files or alter the external archive. Historical source/evidence archival and removal are **not approved** by this organization task.

## Complete file index

The inventory below records execution requirements from the earlier test organization pass. Use the booking roadmap table above for newer suites. Anything unclear defaults to guarded/manual review rather than automatic execution.

### Database-free regressions

| File | Type | Execution requirement |
|---|---|---|
| [test_booking_error_safety.php](test_booking_error_safety.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_dispatch_frontend.js](test_dispatch_frontend.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_dss_explanations55.js](test_dss_explanations55.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_dss_scoring54.php](test_dss_scoring54.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_geofence51.js](test_geofence51.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_legacy_cleanup_retired.php](test_legacy_cleanup_retired.php) | PURE | Tests only source-checked refusal stub; never original cleanup. |
| [test_lifecycle_frontend.js](test_lifecycle_frontend.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_maintenance_recovery555.php](test_maintenance_recovery555.php) | PURE | Disconnected doubles; writes synthetic diagnostic evidence. |
| [test_performance556.php](test_performance556.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_phase2_frontend.js](test_phase2_frontend.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_phase4_notifications.js](test_phase4_notifications.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_playwright_launchers.js](test_playwright_launchers.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_public_workflow554.php](test_public_workflow554.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_qa557_public_render.php](test_qa557_public_render.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_realtime_tracking.js](test_realtime_tracking.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_registration553.php](test_registration553.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_release_filter.php](test_release_filter.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_worker_location.js](test_worker_location.js) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |
| [test_worker_readiness555.php](test_worker_readiness555.php) | PURE | Database-free scoped regression; no whole-suite auto-discovery. |

### Database integration suites

| File | Type | Execution requirement |
|---|---|---|
| [test_4_kpi_consolidation.php](test_4_kpi_consolidation.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_acceptance_lead_time.php](test_acceptance_lead_time.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_account_deletion_admin.php](test_account_deletion_admin.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_account_deletion_request.php](test_account_deletion_request.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_arrival_migration.php](test_arrival_migration.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_arrival_verification.php](test_arrival_verification.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_audit_log_formalization.php](test_audit_log_formalization.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_audit_phase1_fixes.php](test_audit_phase1_fixes.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_auth_url_integration.php](test_auth_url_integration.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_auth_workflows.php](test_auth_workflows.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_booking_lifecycle.php](test_booking_lifecycle.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_booking_watchdog.php](test_booking_watchdog.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_discovery52.php](test_discovery52.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_eligibility53.php](test_eligibility53.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_explanation55.php](test_explanation55.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_geofence51.php](test_geofence51.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_google_oauth_state.php](test_google_oauth_state.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_install_api_flows.php](test_install_api_flows.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_lifecycle_integration.php](test_lifecycle_integration.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_password_login_regression.php](test_password_login_regression.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_phase1_security.php](test_phase1_security.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_phase2_pricing.php](test_phase2_pricing.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_phase4_integration.php](test_phase4_integration.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_phase5_final.php](test_phase5_final.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_portfolio_nesting.php](test_portfolio_nesting.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_private_booking_media.php](test_private_booking_media.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_profile_workflows.php](test_profile_workflows.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_qa557_admin_reviews.php](test_qa557_admin_reviews.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_qa557_performance.php](test_qa557_performance.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_qa557_reliability.php](test_qa557_reliability.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_realtime_tracking.php](test_realtime_tracking.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_reviews_complaints_merge.php](test_reviews_complaints_merge.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_scheduled_travel.php](test_scheduled_travel.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_scheduling_and_rescheduling.php](test_scheduling_and_rescheduling.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_scoring54.php](test_scoring54.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_system_check.php](test_system_check.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_tracking_isolation.php](test_tracking_isolation.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |
| [test_worker_dispatch.php](test_worker_dispatch.php) | DB | Needs separately authorized isolated DB and filesystem/mail/session review. |

### Browser launchers and scenarios

| File | Type | Execution requirement |
|---|---|---|
| [auth41_playwright.js](auth41_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [discovery52_playwright.js](discovery52_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [eligibility53_playwright.js](eligibility53_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [explanation55_playwright.js](explanation55_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [geofence51_playwright.js](geofence51_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [lifecycle37_playwright.js](lifecycle37_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [phase4_playwright.js](phase4_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [phase5_final_playwright.js](phase5_final_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [profile42_playwright.js](profile42_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [public554_browser.js](public554_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [qa557_public_browser.js](qa557_public_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [readiness555_browser.js](readiness555_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [registration553_auth_views.js](registration553_auth_views.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [registration553_browser.js](registration553_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_auth41_playwright.js](run_auth41_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_discovery52_playwright.js](run_discovery52_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_eligibility53_playwright.js](run_eligibility53_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_explanation55_playwright.js](run_explanation55_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_geofence51_playwright.js](run_geofence51_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_lifecycle37_playwright.js](run_lifecycle37_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_phase4_playwright.js](run_phase4_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_phase5_final_playwright.js](run_phase5_final_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_profile42_playwright.js](run_profile42_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [run_scoring54_playwright.js](run_scoring54_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [scoring54_playwright.js](scoring54_playwright.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [test_arrival_browser.js](test_arrival_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [test_dispatch_browser.js](test_dispatch_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [test_phase2_browser.js](test_phase2_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [test_realtime_tracking_browser.js](test_realtime_tracking_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [test_tracking_isolation_browser.js](test_tracking_isolation_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |
| [test_travel_browser.js](test_travel_browser.js) | BROWSER | Requires appropriate guarded launcher/CLI, synthetic fixtures and authorization. |

### Shared helpers, previews and fixtures

| File | Type | Execution requirement |
|---|---|---|
| [arrival_fixture.php](arrival_fixture.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [auth41_bootstrap.php](auth41_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [auth41_fixture.php](auth41_fixture.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [auth41_http.php](auth41_http.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [auth41_router.php](auth41_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [discovery52_bootstrap.php](discovery52_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [discovery52_router.php](discovery52_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [eligibility53_bootstrap.php](eligibility53_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [eligibility53_router.php](eligibility53_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [explanation55_bootstrap.php](explanation55_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [explanation55_router.php](explanation55_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [geofence51_bootstrap.php](geofence51_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [geofence51_router.php](geofence51_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [lifecycle37_fixture.php](lifecycle37_fixture.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [phase4_bootstrap.php](phase4_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [phase4_fixture.php](phase4_fixture.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [phase4_router.php](phase4_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [phase5_controlled_dss.php](phase5_controlled_dss.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [phase5_final_bootstrap.php](phase5_final_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [phase5_final_router.php](phase5_final_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [profile42_bootstrap.php](profile42_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [profile42_fixture.php](profile42_fixture.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [profile42_router.php](profile42_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [public554_preview.php](public554_preview.php) | SUPPORT | Loopback synthetic view fixture; not production E2E proof. |
| [qa557_bootstrap.php](qa557_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [readiness555_doubles.php](readiness555_doubles.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [readiness555_preview.php](readiness555_preview.php) | SUPPORT | Loopback synthetic view fixture; not production E2E proof. |
| [registration553_preview.php](registration553_preview.php) | SUPPORT | Loopback synthetic view fixture; not production E2E proof. |
| [scoring54_bootstrap.php](scoring54_bootstrap.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [scoring54_router.php](scoring54_router.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [support/playwright_launcher.js](support/playwright_launcher.js) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [test_guard.php](test_guard.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |
| [test_http_guard.php](test_http_guard.php) | SUPPORT | Shared guard/fixture/infrastructure; not an independent test command. |

### Special setup and provenance tools

| File | Type | Execution requirement |
|---|---|---|
| [import_bacolod_boundary.js](import_bacolod_boundary.js) | SPECIAL | Offline boundary conversion writes output; not a test. |
| [qa557_prepare.php](qa557_prepare.php) | SPECIAL | Historical explicit initializer/stager; do not rerun against retained QA557 DB. |
| [test_booking_tracking_policies.php](test_booking_tracking_policies.php) | SPECIAL | Explicit guarded environment / external fixture setup; review before running. |
| [test_configured_reset_url.php](test_configured_reset_url.php) | SPECIAL | Explicit guarded environment / external fixture setup; review before running. |
| [test_google_callback_config.php](test_google_callback_config.php) | SPECIAL | Explicit guarded environment / external fixture setup; review before running. |
| [test_release_packaging.php](test_release_packaging.php) | SPECIAL | Explicit guarded environment / external fixture setup; review before running. |

### Historical/manual diagnostics

| File | Type | Execution requirement |
|---|---|---|
| [comprehensive_batch1_test.php](comprehensive_batch1_test.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [inspect_bookings.php](inspect_bookings.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [inspect_test_data.php](inspect_test_data.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [setup_worker_session.php](setup_worker_session.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_batch4.js](snap_batch4.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_batch4_followup.js](snap_batch4_followup.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_batch5.js](snap_batch5.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_booking_mobile.js](snap_booking_mobile.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_booking_refined.js](snap_booking_refined.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_helper.php](snap_helper.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_modal.js](snap_modal.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_remaining.js](snap_remaining.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_runner.php](snap_runner.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_sections.js](snap_sections.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_teardown_helper.js](snap_teardown_helper.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_ui.js](snap_ui.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [snap_worker_dispatch.js](snap_worker_dispatch.js) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_batch3.php](test_batch3.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_batch4.php](test_batch4.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_dss.php](test_dss.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_early_check.php](test_early_check.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_login_worker.php](test_login_worker.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_real_flows.php](test_real_flows.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_server_port.php](test_server_port.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |
| [test_why_redirect.php](test_why_redirect.php) | HISTORICAL | Manual/source review required; isolate DB, HTTP origin, files and sessions. |

### Retired refusal entrypoint

| File | Type | Execution requirement |
|---|---|---|
| [execute_cleanup.php](execute_cleanup.php) | RETIRED | Refusal stub; keep, never revive or invoke as cleanup. |

### Access controls

| File | Type | Execution requirement |
|---|---|---|
| [.htaccess](.htaccess) | KEEP | Directory access protection; never remove as duplicate. |

### Guide

| File | Type | Execution requirement |
|---|---|---|
| [README.md](README.md) | GUIDE | This index; no execution. |
