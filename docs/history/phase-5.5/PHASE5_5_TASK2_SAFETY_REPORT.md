# Phase 5.5 Task 5.5.2 — Booking error safety and destructive-test isolation

Completed 2026-11-02 on `phase6-uiux-performance`; Phase 5 reference `0f71588`.

## Root causes and risk

Customer booking creation displayed any caught Exception message, including PDO diagnostics. Slot lookup similarly returned raw exceptions and classified unexpected failures as 404. The booking action endpoint filtered some exceptions but still trusted broad exception types for other actions. Worker dispatch could log raw exception text. BookingService also converted every job-photo upload Throwable into InvalidArgumentException, obscuring the original failure category.

The legacy cleanup script guarded the database name with `_test` but used fixed database record IDs and upload paths under the normal project. Database isolation did not isolate its filesystem operations. A junction or symlink in a parent path could also redirect those operations. The original destructive script was inspected but never executed.

Read the repository directives, existing controller conventions, booking validation/pricing policies, upload/recovery helpers, and test guard. No application bootstrap or database connection was executed during verification.

## Exact files modified or added

1. `customer/includes/book_helpers.php` — catch Throwable and present the shared safe response for booking submission failures.
2. `api/booking.php` — apply the same error policy and include booking lookup in the exception boundary.
3. `api/job_action.php` — preserve JSON shape while replacing broad exception trust and raw exception logging.
4. `api/worker_slots.php` — preserve expected validation/not-found responses; unexpected failures now produce safe HTTP 500 responses.
5. `includes/classes/BookingService.php` — preserve original upload exceptions rather than reclassifying every failure as validation.
6. `includes/booking_errors.php` — new database-free, explicit public-message policy and sanitized diagnostic formatter.
7. `tests/execute_cleanup.php` — replace unsafe execution with an unconditional retirement/refusal stub; retain the file.
8. `tests/test_booking_error_safety.php` — synthetic exception and controller-integration checks.
9. `tests/test_legacy_cleanup_retired.php` — refusal and dependency-free boundary checks.
10. `docs/history/phase-5.5/PHASE5_5_TASK2_SAFETY_REPORT.md` — this report.

No authorization, CSRF, lifecycle, pricing, transaction SQL, ranking, geofencing, OAuth, OTP, database schema, or UI layout rules were changed.

## Booking behavior before and after

Previously, an unexpected SQL or filesystem error could be treated like a validation error and displayed or logged verbatim. Now only explicitly reviewed fixed messages and tightly bounded server-generated date/time/number templates may reach the user. Acceptance/rescheduling prefixes do not authorize arbitrary text; their inner reason must also be approved. Unknown messages, custom exception classes, PDO exceptions, PHP Errors, and chained exceptions fail closed.

Known ownership, expired-request, unavailable-worker, schedule-conflict, duration, arrival and upload-size messages remain meaningful. Invalid image MIME errors are mapped to a fixed JPG/PNG/WebP instruction. Filesystem failure details are not exposed.

Unexpected creation failures tell customers to check Booking History before retrying, avoiding a false assurance that a request definitely failed. Unexpected action failures ask users to refresh and review the current booking state. JSON responses retain `success` and `error`; form actions retain their existing flash/redirect behavior. Slot validation retains 400 and expected not-found retains 404; unexpected slot failures correctly use 500.

The existing PHP server error-log mechanism receives only event, approved operation name, failure category, source location, and line. It receives no exception message, SQL, stack trace, arguments, booking/account IDs, request values, credentials, or personal data. Logging failures cannot replace the safe response. Tests inject an in-memory logger and do not write real logs. Server log access/retention configuration was not changed or independently verified.

The public-message catalog is deliberately explicit because existing business checks use several exception classes. New or changed validation messages require review and a corresponding test; otherwise they produce a safe generic response.

## Legacy cleanup boundaries

The original script could:

- Update `bookings.id = 5`, setting `proof_image` to NULL.
- Delete `messages.id IN (7, 8)`.
- Delete `worker_verifications.id = 3`.
- Unlink these eight fixed paths relative to the project, regardless of the selected database:

```text
assets/uploads/verifications/45d9a689a103d2eb46f58641e5635ab3.png
assets/uploads/verifications/b7cb5dcb6406e37039191dbb962fb66b.png
assets/uploads/verifications/test_id.png
assets/uploads/portfolio/52943049e7c8cd9011d713e4e2a176e5.png
assets/uploads/portfolio/7e40ca1f32ca476b795a30ea1df00657.png
assets/uploads/proofs/01f5e1811a152b35ce846fb1e5e70064.png
assets/uploads/proofs/1312d0c61475fa00252b767cd1b0d7cc.png
assets/uploads/proofs/test_proof.png
```

These are paths taken from source, not evidence that files currently exist. Their contents were not accessed. The script did not recursively delete directories, but its fixed paths were not reliably attributable to the selected test database.

**After this task the permitted mutation boundary is empty.** The retained script loads no dependencies, connects to no database, reads no fixture paths, and performs no filesystem operations. CLI invocations always exit 2; HTTP invocations are refused with 403. There is no force flag, environment override, authorized root, or active deletion path.

Because cleanup is fully retired, no target is resolved or accepted: absolute paths, traversal, symlink/junction paths, streams, and shared application paths cannot reach a deletion operation. Canonical containment is therefore not implemented as a permission to delete anything. Any future replacement requires separate review: explicit authorization of a dedicated synthetic root and exact fixture manifest, canonical containment checks, and rejection of traversal and symlink/junction components before any operation. Do not re-enable this historical script. Archival or permanent retirement is recommended; no file was deleted to achieve this.

## Tests actually executed

All tests were database-free and used PHP 8.0.30 / installed Node. No real bookings, uploads, private-storage changes, existing test-database operations, or emails were generated.

| Check | Result |
| --- | --- |
| `php tests/test_booking_error_safety.php` | **479 passed**: expected validation, bounded dynamic messages, upload guidance, synthetic SQL/filesystem/secret-bearing errors, PHP Errors, previous exceptions, logging failure, and policy use in four controllers. |
| `php tests/test_legacy_cleanup_retired.php` | **65 passed**: token checks run before any subprocess and reject dependencies/path variables or calls beyond refusal output; 12 argument variants all refused. Only the inspected retired stub was executed. |
| PHP lint on all nine changed/new PHP files | **Passed**. |
| `php tests/test_release_filter.php` | **491 passed**. |
| `php tests/test_dss_scoring54.php` | **1,170 passed**. |
| `node tests/test_geofence51.js` | **562 passed**. |
| `node tests/test_dss_explanations55.js` | **12 passed**. |
| Release inclusion check | New runtime error helper included; retired test cleanup excluded. |
| `git diff --check` | Passed; Git emitted LF/CRLF normalization warnings. |
| Preservation hashes | **81 inventoried pre-existing files unchanged**, including Task 5.5.1 and local tool configurations. |

The cleanup test checks refusal of path arguments, not deletion inside a disposable root. No symlink/junction fixtures were created, no files were deleted, and no operational canonical-path deletion implementation is claimed. HTTP browser behavior, database concurrency, SQL failure injection against a real connection, and complete booking lifecycle runs were not executed.

## Preservation and remaining limitations

Original source copies, initial Git status and preservation hashes are outside the project:

`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/safety-task2-20261102-174429/`

No credential file, user upload, or private-storage content was copied. Task 5.5.1 release work, original user edits, Impeccable/Codex configurations and historical reports remain intact. The earlier password-page status entries predate this task.

This fixes immediate booking submission/action/slot exception boundaries, not all errors throughout the application or PHP/web-server error display configuration. Sanitized metadata intentionally omits raw SQL and exception text; operators may need controlled synthetic reproduction for diagnosis. Other historical test scripts were not retired or executed. Future cleanup tooling must not infer file ownership from a `_test` database name.

No database/schema/deployment migration is required. No Git commit, push, branch switch, reset, stash, bulk cleanup, or unrelated workflow change was performed.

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
 M reset-password.php
 M tests/execute_cleanup.php
 M tools/make_release.php
?? .agents/
?? .codex/
?? .impeccable/
?? PRODUCT.md
?? docs/PHASE5_5_TASK1_RELEASE_SECURITY_REPORT.md
?? docs/PHASE5_5_TASK2_SAFETY_REPORT.md
?? docs/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_UIUX_AUDIT.md
?? docs/PHASE6_UIUX_IMPROVEMENT_PLAN.md
?? includes/booking_errors.php
?? tests/test_booking_error_safety.php
?? tests/test_legacy_cleanup_retired.php
?? tests/test_release_filter.php
?? tests/test_release_packaging.php
?? tools/release_filter.php
```

Task 5.5.2 complete. Stop before registration, optimization, cleanup, or redesign work.
