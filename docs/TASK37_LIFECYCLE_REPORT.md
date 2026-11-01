# Task 3.7 — Booking lifecycle regression report

Completed the integration audit, seven focused fixes and isolated software verification on November 1, 2026 (UTC+8). No Phase 4 work, live database access, application configuration changes, commits, pushes or branch changes were performed. Existing uncommitted work and persisted synthetic fixtures are retained.

## Changes and impact

- Renamed the booking toast adapter to avoid a global declaration collision with the deferred shared script. It delegates to the shared toast provider when available.
- Kept dynamic booking validation hints under their existing controller using `alert-persistent`; hidden hints no longer become false toast warnings or disappear from the DOM.
- Provider terms show the worker's configured billing minimum. The selected work duration remains the reserved interval; pricing calculations are unchanged.
- Booking time choices come from the existing backend STANDARD_SLOTS. Removed UI choices the validator already rejects (ASAP and unsupported start times); an explicit slot is required. Backend lead time and scheduling policy are unchanged.
- Review, rating-cache update and notification now commit or roll back together. Profile → booking → active customer locks revalidate ownership/completion; repeated/concurrent submissions return safely. Strict 1–5 whole scores retain the original rounded three-score average. Public storage errors are generic.
- Restored the proof filename element required by the worker preview handler. Proof removal/reselection works, and Complete Job uses the existing two-confirmation convention. Protected proof delivery and server billing are unchanged.
- Rescheduling wording preserves the original duration rather than promising a fixed two-hour interval. Backend rescheduling validation is unchanged.
- Strengthened the existing lifecycle overlap test with a genuine pending reservation and an assertion.

Source audit and root causes: `C:/xampp/htdocs/Skilledworkers2/docs/TASK37_LIFECYCLE_AUDIT.md`.

## Exact files changed by Task 3.7

Modified existing files:

1. `C:/xampp/htdocs/Skilledworkers2/assets/js/booking.js`
2. `C:/xampp/htdocs/Skilledworkers2/customer/book.php`
3. `C:/xampp/htdocs/Skilledworkers2/customer/reviews.php`
4. `C:/xampp/htdocs/Skilledworkers2/worker/dashboard.php`
5. `C:/xampp/htdocs/Skilledworkers2/tests/test_booking_lifecycle.php`

Added:

6. `C:/xampp/htdocs/Skilledworkers2/includes/booking_reviews.php`
7. `C:/xampp/htdocs/Skilledworkers2/tests/lifecycle37_fixture.php`
8. `C:/xampp/htdocs/Skilledworkers2/tests/lifecycle37_playwright.js`
9. `C:/xampp/htdocs/Skilledworkers2/tests/run_lifecycle37_playwright.js`
10. `C:/xampp/htdocs/Skilledworkers2/tests/test_lifecycle_integration.php`
11. `C:/xampp/htdocs/Skilledworkers2/tests/test_lifecycle_frontend.js`
12. `C:/xampp/htdocs/Skilledworkers2/docs/TASK37_LIFECYCLE_AUDIT.md`
13. `C:/xampp/htdocs/Skilledworkers2/docs/TASK37_LIFECYCLE_REPORT.md`

The CLI also generated an empty retained artifact: `C:/xampp/htdocs/Skilledworkers2/.playwright-cli/page-2026-10-31T16-06-46-252Z.yml`. Actual screenshots, fixture/session state, tool configuration, logs and pre-edit production copies are outside the web root under `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98`. These private artifacts are not release source. No earlier-phase dirty files outside this inventory were edited.

## Playwright skill and actual browser results

Read and used `C:/Users/empoy/.codex/skills/playwright/SKILL.md` and its CLI/workflow references. Checked npx, obtained the skill's `@playwright/cli`, launched a named headless Edge session and used snapshot plus CLI `run-code --filename`. There are no `@playwright/test` specs or replacement browser framework. The launcher uses the installed CLI path through PLAYWRIGHT37_CLI, the existing PHP HTTP test guard, phase fixtures and backend suites.

Each browser stage uses independent customer, worker, administrator and unrelated-customer BrowserContexts with private synthetic session state. It targets a separate PHP server at `127.0.0.1:8037`, locked to `fixitpro_lifecycle37_test`, rather than the normal XAMPP application. Role login/OTP screens themselves were not automated.

The clean lifecycle passes real form navigation/submission, validation toast, service preservation, minimum-aware estimate, duplicate receipt, dispatch countdown/dismiss/reopen/accept, disabled future travel, explicit same-day double-confirmed travel, native browser Geolocation with two synthetic positions, one moving Leaflet marker/map, other-customer GPS denial, offline and native permission denial/recovery, deliberately stale stored coordinates, independent customer arrival, Start Work, proof upload/removal/reselection, double-confirmed completion, history and review. Invalid review CSRF returns 403 and another customer cannot obtain a review form. The browser booking used an unconfirmed address fallback, so arrival correctly uses independent confirmation. GPS arrival policy itself passes the existing 96-check arrival suite.

Alternate browser flows pass decline with reason, typed customer cancellation, expired-request exclusion, worker proposal/customer acceptance without changing duration/pricing, future accepted travel blocking and administrator manual arrival with reason/evidence. The database verifies the effects, rather than relying on success toasts. Final pages have no uncaught JavaScript exceptions.

## Actual final regression results

| Suite | Result |
|---|---|
| Phase 1 security | 100 passed |
| Phase 2 pricing | 48 passed |
| Scheduling/rescheduling | 12 sections passed, assertions enabled |
| Existing booking lifecycle | 6 sections passed, assertions enabled |
| Task 3.1 dispatch backend / JavaScript | 31 checks / 8 groups passed |
| Task 3.2 acceptance | 48 passed |
| Task 3.3 scheduled travel | 37 passed |
| Task 3.4 arrival | 96 passed |
| Task 3.5 active-job isolation | 68 passed |
| Task 3.6 tracking HTTP/database / JavaScript | 25 checks / 23 groups passed |
| Existing worker GPS JavaScript | 5 groups passed |
| New review integrity/rollback/concurrency | 33 passed |
| New script interoperation/terms/selection JavaScript | 3 groups passed |
| Existing JavaScript pricing renderer | Passed |
| SQLite booking/tracking policy checks | Passed |
| Administrator system check | 25 tables present; sensitive diagnostics absent |
| Final browser/database consistency | 19 read-only assertions passed |
| Affected PHP/JavaScript syntax and whitespace | Passed; pre-existing GEMINI.md trailing spaces retained |

The explicitly counted backend suites total 586 checks, in addition to scheduling/lifecycle sections and final read-only assertions. Existing tests exercise real overlapping HTTP travel starts, duplicate acceptance, competing arrival approvals, single Start Work and billing-review concurrency. New review tests use independent connections for same-booking and distinct-booking races, force a dependent notification failure and prove review/cache rollback plus safe retry.

Final PHP logs are in the external `task37-logs/final-*.log` files. Commands use `DB_NAME=fixitpro_lifecycle37_test` and PHP `-d zend.assertions=1 -d assert.exception=1`; Node runs the existing pricing/dispatch/worker/tracking suites plus `tests/test_lifecycle_frontend.js`. Legacy tests with persisted DELETE/unlink cleanup were inspected and not run unchanged.

## Screenshots and failure evidence

80 screenshots from the final successful runs cover 1280px/375px and light/dark. Paths relative to external `output/playwright/task37/`:

- `booking-1793464583248/` — 24 (terms, estimate, confirmation, dispatch, future acceptance, admin monitor).
- `travel-1793464710168/` — 12 (live GPS, disconnection, permission denial).
- `finish-1793464843023/` — 28 (stale GPS, customer arrival confirmation, arrival, work, completion proof, history, review).
- `alternates-1793465211960/` — 8 (cancellation/history, reschedule dialog).
- `admin-arrival-1793465240209/` — 8 (correct booking's evidence form and approved worker view).

Each folder includes `cli-result.txt` with actual results and request/console observations. Screenshots were visually inspected, including the mobile map/marker, minimum-hours terms, completion button and scoped administrator form. No horizontal overflow was reported in the tested stages.

Earlier failed runs remain retained: the browser found the toast declaration error and missing proof-preview element; it also exposed test assumptions about offline wording, permissions targeting the default context, an unconfirmed destination being eligible for GPS arrival, pending popups covering controls, and a screenshot selecting another synthetic admin request. These were corrected; failed runs are not counted as successful final scenarios. The new VM interoperation test initially needed a missing window event-listener stub, then passed.

Network logs include intentional offline failures, aborted polls/tiles during navigation/viewport changes, and 409/console resource errors for duplicate/out-of-order synthetic GPS readings. These are distinguished from uncaught application errors: the server preserves the latest fix and the browser recovers. External tiles can still be delayed or unavailable. No unexpected application 5xx was recorded in final successful browser stages.

## Database, readiness and remaining limits

Created only the requested fresh `fixitpro_lifecycle37_test`, using the current canonical installer. Explicit target selection, actual database identity, MariaDB 10.4.32 and pricing/arrival columns were verified before fixture testing; helper and HTTP guards refuse other database names. All test accounts, addresses and locations are synthetic. Test-only schedule placement avoids waiting overnight; explicit travel and arrival authorization still run through real endpoints. Test-only aging exercises stale GPS and request expiry. No live queries, migrations, schema edits, persisted record/file deletion or real emails were performed. Test database/fixtures remain retained.

The tested lifecycle and Phase 1–3.6 regressions pass. Task 3.7's software audit/test work is complete. **Unconditional Phase 3/capstone sign-off is not established:** the earlier Phase 2 report already deferred citywide/radius policy reconciliation, and the validator still enforces a configured worker radius. This can conflict with GEMINI.md's citywide coverage requirement; geofencing/DSS policy was preserved as requested, and citywide edge cases were not certified. Resolve that policy issue explicitly.

Physical Android GPS, screen locking/background operation, real device/network handoff and live deployment were not tested. Desktop Edge mobile emulation does not prove them. Browser GPS still needs a trustworthy secure origin on phones and is not spoof-proof. Administrator exceptional billing remains an evidence-based manual override, covered by backend tests rather than a full browser overtime-modal test. No production schema/deployment assertion is made.

Next: review the changes/evidence, reconcile the documented radius policy, and perform a secure-origin physical-device check before broad readiness sign-off. Stop here; Phase 4 has not begun.
