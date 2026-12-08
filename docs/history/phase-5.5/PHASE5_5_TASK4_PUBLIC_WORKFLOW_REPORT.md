# Task 5.5.4 — Homepage search continuity and truthful public copy

Completed 2026-11-02 on `phase6-uiux-performance`, HEAD `0f71588`. No commits, branch changes, database access, migrations, emails, or external OAuth requests.

## Findings and approach

The homepage submitted category and free-text location by GET. The anonymous booking handoff retained worker/category IDs, discarded location, and showed only a one-time login flash. Keeping private address text would require changing the public search to POST plus additional address-state handling. This task uses the explicitly permitted safer alternative: **remove pre-login location entry and collect the actual location in the existing authenticated booking flow**.

No location hint, address, latitude or longitude is manufactured or stored. Legacy `location` query values are ignored and never copied into session state, redirect URLs or page content. A caller can still manually construct an incoming URL; the application cannot erase that URL from the caller's browser/proxy history. The new homepage no longer generates such URLs or solicits address text.

## Workflow changes

- Homepage guidance explains that a customer must sign in before continuing the search/submitting a request, and that location is chosen after sign-in.
- Pending intent contains only bounded integer worker/category IDs and a server timestamp. Both selected-worker links and category links retain their context; an empty category means browse all services.
- Intent expires after 30 minutes, at the boundary. Invalid timestamps, malformed IDs and legacy unbounded intent are discarded. The timestamp applies only to search context, not booking request deadlines.
- Login and registration display a persistent labelled search notice. It explains that the service/worker selection is retained, location and availability will be checked, and no request has been submitted. It displays no untrusted search text, private worker information or raw identifiers.
- A CSRF-protected POST action cancels the intent and returns home. Failed login does not consume the intent. Expired/invalid intent arriving at login/registration gets an explanation. A new search replaces older selections.
- Successful sign-in and dashboard navigation revalidate the ephemeral intent. Customer returns stay within the existing safe redirect rules; worker/admin sign-in clears customer intent. This also covers the existing OAuth direct-return path without editing OAuth code. Authentication/session-security decisions are unchanged.
- Existing customer booking code still reloads active categories, verifies preselected worker/service eligibility, and validates schedules, pricing and service locations. Retaining intent does not authorize a booking or submit one.
- Removed the redundant one-time handoff flash because the persistent notice now provides that guidance.

Ordinary logout still destroys the session. Intent is not copied between sessions or users. Shared-browser account changes that follow the existing logout flow discard the prior session's context.

## Truthful copy

Removed instant/under-two-minute booking promises, universal background-check claims, unsupported worker-count promises, the AI characterization, encrypted-chat/document claims, and automatic-arrival wording from homepage/registration. Copy describes weighted DSS factors, administrator document review, separate worker approval, authorized booking-specific GPS updates, verified/manual arrival and cash paid directly to workers upon completion. Online labels now distinguish online presence from appointment availability. Public counts/ratings remain database-derived; no new statistics, categories, affiliations or capabilities were invented.

No broad CSS or visual redesign was performed. Existing Phase 5 decorative styling remains; no gradients or new decorative components were added. A new notice uses existing alert/button styles with local stacking/wrapping to keep its content readable.

## Exact files changed or added

1. `index.php` — remove location field and its JavaScript reference; explain sign-in; correct public wording. Original leading blank line preserved.
2. `login.php` — read intent, handle CSRF-protected abandonment, show persistent/stale notice.
3. `register.php` — same intent entry guidance and corrected copy; Task 5.5.3 role/upload JavaScript preserved.
4. `customer/includes/book_helpers.php` — validated, timestamped IDs-only guest handoff; stale-intent check; remove duplicate flash. Task 5.5.2 error handling preserved.
5. `includes/auth.php` — load intent helper; revalidate/clear only search intent during successful sign-in and dashboard routing. Role restrictions, safe redirect policy, credentials, OTP, session regeneration and authorization are unchanged.
6. `includes/booking_intent.php` — pure ID/session-intent validation, expiry, target construction and clearing.
7. `includes/booking_intent_notice.php` — shared escaped/static guidance and cancel form.
8. `tests/public554_preview.php` — loopback-only, DB-free synthetic fixture using actual public template bodies, anonymous handoff and dashboard redirect code. Account decisions and booking destination are explicit stubs.
9. `tests/public554_browser.js` — Playwright CLI workflow/screenshots.
10. `tests/test_public_workflow554.php` — pure intent and real redirect-function checks.
11. `tests/registration553_preview.php` — two-line compatibility update for the new notice include and empty intent variable; no production behavior.
12. `docs/history/phase-5.5/PHASE5_5_TASK4_PUBLIC_WORKFLOW_REPORT.md` — this report.

`customer/book.php`, booking lifecycle/pricing/eligibility classes, DSS/geofence/GPS, OAuth, OTP policies, upload protections, service categories, release security and cleanup protections were not modified.

## Executed verification

Used the installed Playwright skill and cached Playwright CLI in isolated session `public554`. The PHP view/session fixture served only loopback port 8054, with synthetic categories/accounts and no application configuration, DB or mail bootstrap.

| Check | Actual result |
| --- | --- |
| Final Playwright workflow matrix | **96 passed**; **18 screenshots**. Widths 375/768/1280, light/dark; service choice, pre-login guidance, guest handoff, persistent context, fixture wrong-password state, registration navigation, Task 5.5.3 Google role behavior, fixture customer return, worker selection, abandonment, stale/invalid intent, script-like legacy location text, direct login, fixture role separation and notice-content fit. |
| Pure intent/actual redirect-function tests | **46 passed**. ID bounds/types, expiry immediately before/at boundary, invalid timestamps, replacing intent, independent session arrays, clearing only customer-booking redirects, actual dashboard routing for all roles, OTP challenge cleanup retaining intent, and successful-sign-in hook wiring. |
| Task 5.5.3 registration/upload tests | **13 passed**. |
| Booking error safety tests | **479 passed**. |
| Retired cleanup safety tests | **65 passed**. |
| Release filter tests | **491 passed**. |
| Pure DSS scoring/sorting tests | **1,170 passed**. |
| JavaScript boundary tests | **562 passed**. |
| DSS explanation-rendering tests | **12 passed**. |
| Syntax | All 10 affected PHP files passed lint; browser script and rendered homepage inline JS passed Node syntax checks. |
| `git diff --check` | Passed with LF/CRLF normalization warnings. |
| Preservation | 95 previously inventoried non-application-edit files checked: 94 unchanged, one intentional preview-fixture compatibility update listed above. Original index prefix and Task 5.5.3 role/upload JS verified preserved. SYSTEM instructions, local tools and earlier security implementations retained. |

Screenshots and results: `output/playwright/public554/`.

- `{375|768|1280}-{light|dark}-home.png`
- `{375|768|1280}-{light|dark}-login-intent.png`
- `{375|768|1280}-{light|dark}-register-intent.png`
- Final assertion log: `browser-results-final-clean.txt`.

Inspected actual desktop homepage, mobile dark login and tablet light registration images. Initial screenshot review found that the new notice inherited horizontal flex from shared alerts, squeezing its mobile text. Added local block layout and wrapping, added notice overflow assertions, reran the matrix and inspected corrected images. The initial synthetic homepage data also omitted category descriptions and produced PHP warnings; corrected those fixture fields before the workflow matrix. Earlier result logs remain as evidence of the iterations; the final count is 96. A fixture favicon 404 is unrelated to page script behavior; final matrix recorded no page JavaScript exceptions.

## Limits and preservation

**Browser login success/failure and role accounts are fixture simulations, not verified production authentication.** The test uses the real intent/redirect functions and public template bodies, but substitutes account/password decisions, excludes normal header/footer, and replaces the authenticated booking destination with a non-writing stub. Actual password verification, customer/worker/admin DB records, complete OTP registration, Google provider authentication, database-backed eligibility, real booking UI after login and concurrency were not exercised. No claim is made that these end-to-end scenarios passed. Unit checks confirm the existing OTP cleanup does not discard intent; actual email verification across requests remains unverified.

Legacy free-text location is tested as synthetic script-like input and is deliberately discarded. There is no pre-login address field to populate with or without text. Actual address/GPS entry after login continues to use existing validation and remains outside this task's runtime checks. Screen-reader operation, physical mobile devices and production deployment were not tested.

Source backups/status/hash inventory: `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/homepage554-20261102-181859/`. No credentials, user uploads or private-storage contents were read/copied. Synthetic PHP session files were created separately in the OS temporary directory, never the application's storage. Existing files/artifacts were not deleted. Impeccable hooks remain disabled and all local tool configurations were preserved.

No schema change, migration or special deployment step is required. Deploy both new runtime includes with the changed application files; continue excluding tests/evidence through the release policy.

## Final Git status

```text
## phase6-uiux-performance...origin/phase6-uiux-performance
 M README.md
 M "SYSTEM AGENTS.md"
 M api/booking.php
 M api/job_action.php
 M api/worker_slots.php
 M customer/includes/book_helpers.php
 M forgot-password.php
 M includes/auth.php
 M includes/classes/BookingService.php
 M index.php
 M login.php
 M register.php
 M reset-password.php
 M tests/execute_cleanup.php
 M tools/make_release.php
?? .agents/
?? .codex/
?? .impeccable/
?? PRODUCT.md
?? docs/PHASE5_5_TASK1_RELEASE_SECURITY_REPORT.md
?? docs/PHASE5_5_TASK2_SAFETY_REPORT.md
?? docs/PHASE5_5_TASK3_REGISTRATION_REPORT.md
?? docs/PHASE5_5_TASK4_PUBLIC_WORKFLOW_REPORT.md
?? docs/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_UIUX_AUDIT.md
?? docs/PHASE6_UIUX_IMPROVEMENT_PLAN.md
?? includes/booking_errors.php
?? includes/booking_intent.php
?? includes/booking_intent_notice.php
?? tests/public554_browser.js
?? tests/public554_preview.php
?? tests/registration553_auth_views.js
?? tests/registration553_browser.js
?? tests/registration553_preview.php
?? tests/test_booking_error_safety.php
?? tests/test_legacy_cleanup_retired.php
?? tests/test_public_workflow554.php
?? tests/test_registration553.php
?? tests/test_release_filter.php
?? tests/test_release_packaging.php
?? tools/release_filter.php
```

Task 5.5.4 complete. Stop before any further workflow, optimization or redesign task.
