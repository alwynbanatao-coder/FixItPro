# Phase 5.5 Task 5.5.3 — Registration correctness and accessibility

Completed 2026-11-02 on `phase6-uiux-performance`, HEAD `0f71588`.

## Root causes and fixes

The registration page showed a Google alternative for both roles, although new Google accounts are customers. Clickable divs did not provide keyboard role selection or native selection semantics. The worker file input used `display:none` and lacked an associated label, preventing keyboard access and reliable native required-field focus. Upload copy advertised 10 MB while the authoritative helper enforces 5 MB.

Changes are limited to the registration view and its tests:

- Google and its OR divider share a wrapper hidden by server-rendered HTML for Worker, including direct `?role=worker` links. Role changes update it immediately. Customer Google registration and linked-account login continue using the untouched OAuth handler.
- Native customer/worker radios use the existing `role=customer` / `role=worker` values and associate with `registerForm`. A fieldset/legend, accessible names, native checked state, large clickable card labels and visible focus rings support keyboard and mouse. No duplicate hidden role value is submitted.
- The actual native file input is visible, labelled, associated with format/size guidance and enabled/required only for workers. Enter/Space invoke its picker. Selection previews remain, the remove button has an accessible name and 44 px minimum target, and removal returns focus to the input. Existing drag/drop behavior remains.
- Upload guidance derives its displayed size from `MAX_UPLOAD_BYTES`, currently 5 MB. Upload, MIME, extension and size policies are unchanged.

Existing composition, authentication rules and visual styling were preserved; no redesign or new gradient was introduced. The registration controller before `$pageTitle` remains byte-identical to its saved original. Password hashing, OTP generation/expiry/resend, account approval, sessions and authorization were not changed.

## Exact files changed/created

1. `register.php` — the only application file changed; role controls, customer-only Google wrapper, document controls, guidance, and narrowly scoped focus/input CSS.
2. `tests/registration553_preview.php` — loopback PHP CLI-server view fixture; renders the actual registration/login/OTP template sections with synthetic view variables and real local CSS/icons. Never loads application configuration, controllers, authentication or mail; all POST requests and OAuth routes are denied.
3. `tests/registration553_browser.js` — Playwright CLI registration interaction/screenshot checks.
4. `tests/registration553_auth_views.js` — Playwright CLI presentation checks for unchanged login and registration/admin-login OTP views.
5. `tests/test_registration553.php` — database-free upload, registration guidance and authentication-boundary checks.
6. `docs/history/phase-5.5/PHASE5_5_TASK3_REGISTRATION_REPORT.md` — this report.

## Actual testing

Read and used the installed Playwright skill at `C:/Users/empoy/.codex/skills/playwright/SKILL.md`. Used Playwright CLI with a separate `registration553` browser session against `127.0.0.1:8053`, never the application's live database-backed routes. Initial sandbox npm access failed; authorized execution outside the sandbox used the installed/cached CLI. No dependency was added to this project.

| Check | Actual result |
| --- | --- |
| Registration Playwright matrix | **165 passed**. Customer/worker direct URLs; checked states; Google/divider visibility; keyboard arrows; native required/enabled file state; policy-driven limit; one role in FormData; file preview/removal/focus; synthetic drag/drop; server HTML before JS; POST refusal; no page overflow or JS exceptions. |
| Native file picker | Initial browser pass activated native pickers with Enter and Space across the matrix. CLI retained 12 chooser events; these were handled with a synthetic document. Final deterministic matrix used `setInputFiles` to avoid pending chooser events and returned the 165-check result. |
| Login/OTP presentation matrix | **48 passed**, with **18 screenshots**: login, registration OTP, and administrator-login OTP at each size/theme. Headings, six OTP boxes, page width and script execution checked. Initial test used an incorrect `.otp-input` selector; corrected the harness to existing `.otp-box`, then reran successfully without application changes. |
| Registration/upload/auth-boundary tests | **13 passed**. Backend 5 MB constant, invalid upload statuses and malformed input, valid synthetic PDF, extension mismatch, oversized synthetic file, guidance, retained registration OTP and administrator login OTP conditions. Only PHP-owned temporary fixtures used; no project upload was written. |
| PHP syntax | `register.php` and both new PHP test/preview files passed. |
| JavaScript syntax | Extracted registration inline script and both new browser scripts passed `node --check`. |
| Task 5.5.2 error-safety regression | **479 passed**. |
| Retired cleanup regression | **65 passed**; only the retired refusal stub executed. |
| Release filter regression | **491 passed**. |
| Protected-source comparison | `login.php`, `google_login.php`, `verify_otp.php`, shared auth/workflows and upload helper have no diff from the current Phase 5 checkpoint. |
| Preservation inventory | **92 pre-existing files unchanged**, including previous safety work and local tooling. |
| `git diff --check` | Passed, with LF/CRLF normalization warnings. |

All browser matrices used widths **375, 768 and 1280 px**, each in **light and dark** themes. The initial preview favicon request returned 404; it was a fixture-only missing resource, not a registration JavaScript exception. Registration, login and OTP matrices reported no page-script exceptions.

## Screenshot evidence and inspection

All 30 real browser screenshots and captured result text are under:

`output/playwright/registration553/`

Registration screenshot names: `{375|768|1280}-{light|dark}-{customer|worker}.png` (12 files).

Login/OTP screenshot names: `{375|768|1280}-{light|dark}-{login|registration-otp|admin-login-otp}.png` (18 files).

Result logs: `browser-results.txt` and `auth-view-results-final.txt`. Initial failed selector output is retained separately in `auth-view-results.txt`.

Representative images inspected directly:

- `375-dark-worker.png` and `375-light-worker.png`: visible native picker, readable format/limit instruction, selected worker and focus ring, Google absent.
- `768-dark-worker.png`: both role cards, visible focus, required document control, no horizontal clipping.
- `1280-light-customer.png`: customer Google/divider visible and document fields absent.
- `1280-dark-worker.png`: worker Google/divider absent, document control available.
- `375-dark-admin-login-otp.png`: six OTP boxes fit the narrow view.

## Preservation, limitations and deployment

Original registration source, Git status and preservation hashes are saved outside the project at:

`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/registration-task3-20261102-175449/`

Impeccable/Codex installations and configurations remain untouched; automatic Impeccable hooks remain disabled. No credential values, real identity documents or private account data were used. No database was queried or modified; no migration, email or external OAuth request was performed. No commit, push, branch change, stash, reset or destructive cleanup occurred.

Browser evidence is from the actual template bodies with synthetic state and local styling, excluding the normal shared header/footer and authentication controllers. It does not establish full registration/account creation, OTP delivery/expiry/resend, login success, administrator authorization, Google linking or HTTP upload persistence. Those require separately authorized isolated database workflows. Mobile width was tested in desktop Chromium; physical mobile OS picker behavior, assistive-technology announcements and a complete screen-reader audit were not tested. Native controls provide the expected browser semantics; no broader accessibility certification is claimed.

Known unrelated copy and design issues from earlier audits remain outside this task. No database or special deployment setup is required for these view changes. Keep the preview and test scripts excluded from deployment through the existing release filter.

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
 M includes/classes/BookingService.php
 M index.php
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
?? docs/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_UIUX_AUDIT.md
?? docs/PHASE6_UIUX_IMPROVEMENT_PLAN.md
?? includes/booking_errors.php
?? tests/registration553_auth_views.js
?? tests/registration553_browser.js
?? tests/registration553_preview.php
?? tests/test_booking_error_safety.php
?? tests/test_legacy_cleanup_retired.php
?? tests/test_registration553.php
?? tests/test_release_filter.php
?? tests/test_release_packaging.php
?? tools/release_filter.php
```

All entries predating this task were preserved. Task 5.5.3 complete; stop here.
