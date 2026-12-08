# Task 4.1 authentication report

Status: implemented and verified on `phase4-workflow-onboarding`. Task 4.2 was not started. No commit, push, branch switch, configuration change, live database query, or live migration was performed.

## Root causes and fixes

- Registration OTP proved email possession but did not populate `email_verified_at`, triggering another verification email. OTP-backed account creation now sets the timestamp and creates the account, worker profile and pending document record atomically. Worker identity/certification approval remains separate.
- Verified customer/worker password and Google sign-in unnecessarily repeated email OTP. They now sign in directly after credential/provider and current-account validation. Administrator OTP remains required; historical unverified accounts must verify before receiving a signed-in session. Obsolete remember/trust controls were removed because they only bypassed the redundant OTP, rather than providing persistent login.
- OTP handling accepted normalized malformed input, could recreate missing state on GET, and had inconsistent retry/resend/delivery behavior. It now requires six digits, rejects expiration at five minutes, permits three incorrect attempts, and never mints a challenge on GET. Successful resends rotate the code, enforce a 60-second cooldown and allow five resends. A purpose-separated persistent delivery limit permits six attempts per email per 15 minutes across restarted challenges; failed delivery attempts count toward this limit. Failed resends preserve the previous code. Pending duplicate registration submissions preserve challenge attempts and do not send another message.
- Stale login challenges and token consumption were insufficiently revalidated. Current identity, credential, role and active status are rechecked; email/reset tokens are consumed under account-then-token row locks. Dependent failures roll back, and reused/expired links are rejected. Reset minimum length now matches registration's eight characters. Reset revokes trusted-device tokens by expiry, without deleting records.
- Newly created authenticated sessions carry a credential fingerprint and lose protected access after a password change. Unsafe/cross-role redirects are rejected. Session regeneration, CSRF, password lockout and active-account guards remain enforced.
- Sensitive authentication email no longer falls back to code-bearing application logs. Tests use a synthetic private transport. Legacy temporary-file deletion on registration page load was removed. Six OTP inputs now fit the existing card at 375px in both themes.

These changes intentionally remove routine non-admin email OTP, tighten resend/recovery limits, and require sign-in again after a password change for stamped sessions. Booking, pricing, DSS, GPS and geofencing implementation files were unchanged.

## Exact source, test and documentation files

Modified existing production files:

1. `login.php`
2. `register.php`
3. `verify_otp.php`
4. `verify-email.php`
5. `resend-verification.php`
6. `forgot-password.php`
7. `reset-password.php`
8. `google_login.php`
9. `includes/auth.php`
10. `includes/mailer.php`

Added production helper: `includes/auth_workflows.php`.

Modified existing regression harnesses:

- `tests/test_password_login_regression.php`
- `tests/test_auth_url_integration.php`
- `tests/test_google_oauth_state.php`

The password/link harnesses now exercise the actual controllers against guarded MariaDB/PHP instead of reproducing the old OTP implementation. Google provider/state tests retain their mocked-provider coverage and follow regenerated session cookies. Harness cleanup no longer deletes fixtures.

Added test files:

- `tests/auth41_bootstrap.php`
- `tests/auth41_fixture.php`
- `tests/auth41_http.php`
- `tests/auth41_router.php`
- `tests/auth41_playwright.js`
- `tests/run_auth41_playwright.js`
- `tests/test_auth_workflows.php`

Added documentation: `docs/history/phase-4/TASK41_AUTH_AUDIT.md` and `docs/history/phase-4/TASK41_AUTH_REPORT.md`.

## Database and execution safety

No schema, installer or migration changes. A fresh isolated `fixitpro_auth41_test` was initialized from the canonical installer; its actual database identity and MariaDB 10.4.32 connection were verified before fixtures. All database-writing checks used this database. SQLite policy/OAuth tests used isolated synthetic databases. Synthetic records and protected test upload fixtures were retained; no cleanup deletion was performed. No real email was sent.

Baseline copies were preserved outside the web root in the private artifact directory. The original working tree was clean, and the assigned branch remains unchanged.

MariaDB was initially unavailable during continuation. Its configured service was restarted and completed normal engine recovery. An early database-error HTML response with exit code zero was rejected as test evidence; the suites were rerun after a successful isolated connection. No manual database repair was performed.

## Actual validation results

| Check | Result |
| --- | --- |
| `test_auth_workflows.php` | 49 checks passed; exact OTP/token boundaries, resend limits/failures, stale accounts, duplicate/concurrent registration and reset, transaction rollback, redirects and challenge-restart limits |
| `test_password_login_regression.php` | 24 checks passed; real controller login/logout, both roles, admin/unverified OTP, lockout, CSRF, inactive accounts and reset session invalidation |
| `test_auth_url_integration.php` | 15 checks passed; actual verification/recovery controllers, trusted canonical links, single use, expiry and no repeat verification |
| `test_google_oauth_state.php` | 173 mocked-provider/state/identity checks passed |
| `test_configured_reset_url.php` | 14 checks passed |
| Playwright CLI, installed skill, real Edge/Chromium | Final full run: 114 checks passed, 52 screenshots, zero page errors and zero failed requests |
| Post-browser database verification | 22 read-only checks passed; single account/profile/document creation, verified email state, worker approval/offline state and recovery credential persistence |
| `test_phase1_security.php` | 100 passed |
| `test_phase2_pricing.php` | 48 passed |
| `test_scheduling_and_rescheduling.php` | All 12 sections passed |
| `test_booking_lifecycle.php` | All six lifecycle sections passed |
| `test_worker_dispatch.php` / `test_dispatch_frontend.js` | 31 backend checks / eight frontend groups passed |
| `test_acceptance_lead_time.php` | 48 passed |
| `test_scheduled_travel.php` | 37 passed |
| `test_arrival_verification.php` | 96 passed |
| `test_tracking_isolation.php` | 68 passed |
| `test_realtime_tracking.php` / `.js` | 25 backend checks / 23 frontend groups passed |
| `test_worker_location.js` | Five groups passed |
| `test_phase2_frontend.js` | Minimum-aware pricing and rounding passed |
| `test_booking_tracking_policies.php` | Isolated SQLite policy checks passed |
| `test_system_check.php` | Existing 25-table schema check passed |
| Syntax and whitespace | All 19 changed/added PHP files passed `php -l`; both new JavaScript files passed `node --check`; `git diff --check` passed |

Browser coverage includes both registration roles; wrong/correct/expired OTP and resend; duplicate submissions; CSRF/unauthorized/malformed requests; already-verified and legacy-unverified accounts; customer/worker role redirects; login/logout; administrator OTP; inactive and newly suspended accounts; and password recovery, short-password rejection and token reuse. Each captured state was checked at 1280px and 375px in light/dark modes, including document overflow and OTP input/card bounds. Password inputs and OTP boxes are masked in screenshots.

The first partial browser run found a missing required synthetic worker upload in the test script. That fixture was supplied and the complete workflow rerun. Browser inspection also found the mobile OTP input overflow; it was fixed and the final run above passed. An invocation without `DB_NAME` was correctly refused by the existing test guard; the isolated invocation passed. These refusals/partial runs are not counted as successful suites.

## Browser evidence and reproducibility

Final screenshots and sanitized CLI results:

`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/output/playwright/task41/run-1793504949271/`

Examples: `registration-otp-375-dark.png`, `login-1280-light.png`, `worker-onboarding-375-light.png`, `expired-otp-375-light.png`, `password-reset-1280-dark.png`. Backend results are retained under the same artifact root's `task41-logs/` directory. Private synthetic mail/credentials are separate and must not be published.

For a repeat run, use only a fresh installer-compatible isolated `fixitpro_auth41_test`, set `DB_NAME` accordingly, set `AUTH41_PRIVATE_DIR` to a new existing directory outside the web root, and set `PLAYWRIGHT41_CLI` to the installed CLI entry point. Run `php tests/auth41_fixture.php prepare`, `node tests/run_auth41_playwright.js`, then `php tests/auth41_fixture.php verify`. The dedicated loopback router checks its exact test database; the launcher closes its own browser/server. Do not run the fixture or test router under normal Apache or point it at production. Other regression files can be run individually with their guarded test environment; authentication mail tests also require the private bootstrap transport. Keep their synthetic output private.

## Remaining limits and deployment notes

- Real SMTP delivery and live Google OAuth were not exercised. SMTP was replaced by a private synthetic transport; provider requests were mocked. Canonical mail URLs were verified, then mapped to the isolated server only for browser interaction.
- Sessions established before deployment lack the new credential fingerprint and retain normal expiry/logout behavior. Reset-driven revocation is verified for sessions created by the updated sign-in. No existing session files were deleted or globally revoked.
- Screenshots use desktop Edge with mobile viewport emulation, rather than a physical mobile device. Full booking/tracking browser workflows were not replayed in this task; their relevant automated regressions passed.
- Abandoned protected upload cleanup and unrelated profile partial-save behavior remain outside scope. Worker approval/certification requirements remain unchanged.
- Mail delivery occurs during the existing synchronous flow. A rare successful delivery followed by transaction/connection failure may send an unusable link; a later permitted resend is required. No outbox infrastructure was introduced.
- Preserve existing web-server restrictions on `/tests`, configuration, private uploads and logs when deploying. The test server is loopback-only and was stopped after testing. The normal MariaDB service remains available.

Task 4.1 meets its implemented workflow and isolated regression criteria. Review this change set before deployment; no live action is required from this agent. Stop here and wait for the user's next instruction.
