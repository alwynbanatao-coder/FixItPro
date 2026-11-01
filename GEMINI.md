# FixItPro / SkilledWorkers2 — General Agent Directives

These instructions apply to all AI coding agents working on this project.

**Project:** FixItPro — Skilled Worker Booking System for Home Repair Services  
**Technology:** PHP 8.0.30, MySQL/MariaDB, JavaScript, HTML, CSS, Leaflet, XAMPP  
**Architecture:** Server-rendered PHP application with AJAX enhancements  
**Service Coverage:** Bacolod City, Philippines  
**Development Branch:** `phase2-booking-pricing` for the current implementation phase

## 1. BEFORE STARTING ANY TASK

1. **Inspect before implementing.** Search the existing codebase, database schemas, APIs, documentation, and tests before designing or modifying a feature. If an implementation already exists, improve and connect it instead of creating duplicate functionality.

2. **Work one task at a time.** Complete only the assigned task and its necessary dependencies, including related frontend, backend, database migration, and tests. Report the outcome and stop. Do not proceed until I explicitly say "next".

3. **Ask only when necessary.** If an essential business rule is ambiguous and choosing incorrectly could affect pricing, security, user data, or booking behavior, ask for clarification. Otherwise, follow existing documented requirements and established project conventions. Do not repeatedly ask questions already answered in the codebase or instructions.

4. **Use minimal, controlled changes.** Fix the assigned issue without rewriting unrelated modules, changing the framework, duplicating business logic, or implementing features outside the requested scope.

## 2. DATABASE SAFETY

5. **Never modify the live database.** The live database is `skilledworkers`. Never run migrations, inserts, updates, deletes, cleanup scripts, destructive operations, or database-writing tests against it.

6. **Use isolated test databases only.** All database-writing tests, test fixtures, migrations, and experimental scripts must run against a database whose name ends in `_test`. Verify the actual connected database name before executing these operations. If the name does not end in `_test`, refuse to execute the operation and report the risk.

7. **Preserve existing data.** Never delete, truncate, reset, or overwrite tables, columns, records, or files without explicitly listing the exact proposed changes and obtaining my approval. Approval does not override the prohibition against modifying the live database.

8. **Maintain one canonical installer.** Keep `db/install.sql` as the authoritative fresh-install database schema. For schema changes, create a versioned, non-destructive migration for existing databases and update relevant system-check logic. Explain the migration requirements; never automatically apply them to the live database.

9. **Use safe transactions.** Use PDO prepared statements, transactions, row-level locking, and appropriate concurrency checks for booking, billing, verification, and other critical data changes. Roll back the entire operation when a dependent write fails.

## 3. GIT AND VERSION CONTROL

10. **Verify Git state before editing.** Check the current branch and working-tree status. Work only on the assigned development branch. Preserve uncommitted work.

11. **Never perform destructive Git operations automatically.** Do not use force push, hard reset, destructive checkout, rebase, branch deletion, or history rewriting without explicit approval.

12. **Do not commit or push automatically.** After completing an assigned task, report the changes and test results. I will decide when to commit, push, or merge.

13. **Protect completed phases.** Preserve all completed Phase 1 security improvements and subsequent verified implementations. Run relevant regression tests to ensure later phases do not undo earlier fixes.

## 4. SECURITY AND PRIVACY

14. **Never expose secrets.** Do not print or include passwords, application passwords, SMTP credentials, OAuth secrets, API keys, access tokens, OTPs, session identifiers, or other confidential values in chat, reports, logs, screenshots, or committed files.

15. **Enforce authentication and authorization.** Every protected endpoint must verify active-account status, user role, and record ownership on the server. Frontend visibility restrictions are not sufficient for security.

16. **Enforce CSRF protection.** Every state-changing request must use the project's shared CSRF validation. Reject missing, empty, malformed, or mismatched tokens. Preserve Phase 1 security fixes.

17. **Use secure data handling.** Use prepared statements, server-side input validation, context-appropriate output escaping, safe session handling, and proper error handling. Never trust pricing, ownership identifiers, permissions, or calculated totals submitted by the client.

18. **Protect private uploads.** Worker IDs, certifications, job photos, completion proofs, complaint evidence, and other private files must be served through `api/serve_document.php` with appropriate access checks. Never link directly to protected upload paths. Public approved portfolio content may be available through the authorized document-serving mechanism.

19. **Prevent uploaded code execution.** Upload directories must not execute PHP or other server-side scripts. Preserve directory protections, MIME validation, file-size restrictions, randomized filenames, and ownership checks.

20. **Secure release packaging.** Never include `includes/config.local.php`, real user uploads, private documents, logs, database dumps containing live user data, or secret-bearing configuration in Git repositories or release archives. Inspect release contents before delivery.

21. **Protect real user information.** Never use real customer accounts, uploaded identification documents, private locations, or personal records as test fixtures. Use synthetic or appropriately sanitized test data.

## 5. BOOKING AND BUSINESS RULES

22. **Keep booking rules consistent.** Booking creation, availability validation, acceptance, cancellation, rescheduling, expiration, travel, arrival, job completion, and billing must follow one documented and server-enforced lifecycle.

23. **Preserve pricing integrity.** Use the worker's agreed booking-time pricing information when calculating estimates and final labor costs. Do not recalculate historical bookings from mutable current worker profile rates.

24. **Keep estimated and final costs separate.** Preserve selected estimated duration, agreed hourly rate, configured minimum billable duration, estimated labor cost, actual billable duration, and final approved amount as distinct concepts. Avoid adding redundant database fields where existing fields can safely represent them.

25. **Apply minimum-charge rules consistently.** Respect worker-configured minimum billable duration or minimum charge. Do not introduce a universal two-hour minimum unless that is explicitly part of the approved business rules.

26. **Do not add online payments or platform fees.** The system uses cash upon job completion, paid directly to the worker. Do not implement payment gateways, automatic payment collection, or system service fees unless explicitly requested.

27. **Enforce scheduled travel restrictions.** Workers may accept future bookings, but cannot start travel before the scheduled work date. Validate this on both the frontend and backend using the `Asia/Manila` timezone.

28. **Preserve Bacolod Citywide service coverage.** All supported service locations must be inside Bacolod City. Eligible workers can accept jobs throughout the supported city boundary. Do not introduce barangay-based or individual-radius service restrictions that contradict the approved citywide policy.

29. **Protect location tracking.** Live worker tracking is available only to authorized booking participants during an eligible active tracking session. Do not expose precise worker home coordinates or reveal live location through public discovery.

30. **Preserve advance booking.** Offline workers may remain visible and eligible for future bookings when their configuration and schedule permit it. Do not confuse online presence with future availability.

## 6. PRESERVE PANELIST REQUIREMENTS

31. **Do not remove or weaken required functionality.** Preserve these features:

   - Three separate roles: Service Seeker, Service Provider, Administrator.
   - Worker identity and certification verification.
   - Administrator approval of worker certifications and portfolio content.
   - Verified and non-verified worker pricing distinctions where supported by existing business rules.
   - Double confirmation for important or destructive actions.
   - Customer reviews and ratings.
   - Light and dark mode.
   - Bacolod City geofencing.
   - Decision Support System (DSS).
   - Descriptive analytics.
   - Advance booking.
   - Authorized worker location tracking.
   - Cash upon completion.

32. **Maintain DSS integrity.** Use actual database records and documented decision criteria. Keep mandatory worker eligibility filtering separate from recommendation scoring. Never fabricate ranking scores, statistics, worker performance, or demand forecasts.

33. **Keep administrative decisions auditable.** Important actions such as verification, overtime approval, complaint resolution, account restrictions, and booking interventions must preserve applicable authorization checks, history, notifications, and audit records.

## 7. UI/UX AND PERFORMANCE

34. **Preserve the professional web application design.** Maintain a consistent responsive interface across customer, worker, and administrator pages. Reuse existing design components and styles before introducing new ones.

35. **Test screen changes properly.** For UI changes, verify desktop and 375px mobile layouts in both light and dark modes. Capture real screenshots when browser tools are available. If browser testing is unavailable, explicitly state that it was not performed and do not fabricate screenshots.

36. **Keep interactions functional.** Buttons, dialogs, forms, filters, maps, schedules, and booking actions must connect to real functionality. Do not introduce decorative controls that appear functional but do nothing.

37. **Avoid unnecessary optimization.** Optimize only demonstrated bottlenecks or clear inefficiencies. Preserve existing working architecture. Do not introduce new frameworks, WebSockets, background workers, or large dependencies without a demonstrated need and my approval.

## 8. TESTING AND VERIFICATION

38. **Test the affected functionality.** After every implementation task, run applicable PHP syntax checks, JavaScript checks, relevant unit or integration tests, and regression tests.

39. **Never run database-writing tests on live data.** Confirm that test connections point to an isolated `_test` database. If the test cannot be performed safely, skip it and explain why.

40. **Never send real emails from tests.** Use a test mail transport or log-only behavior that cannot deliver messages to real recipients. Never expose OTP values or sensitive email content in reports.

41. **Be honest about verification.** Report exactly which commands and tests ran, their actual results, failures, and what remains untested. Redact sensitive output before sharing it. Never claim a feature works without adequate verification.

42. **Do not fabricate results.** Never invent successful tests, screenshots, API responses, performance measurements, analytics, or deployment verification.

## 9. REPORTING AND TASK COMPLETION

43. **Keep reports short and understandable.** At the end of each assigned task, provide:

   - What changed
   - Files modified or added
   - Database changes, if any
   - Tests run and results
   - Remaining problems or risks
   - What I should do next

44. **Stop after finishing the assigned task.** Do not continue to the next phase or task automatically. Wait until I explicitly say "next".

45. **Do not mark incomplete work as completed.** If testing fails, required functionality is missing, or an unresolved issue blocks completion, report it accurately and identify the blocker.

## 10. FINAL OPERATING PRINCIPLE

**Inspect first → Make minimal safe changes → Validate → Test → Report → Stop.**

Protect existing data, preserve completed functionality, respect the capstone requirements, and prioritize a reliable system over unnecessary new features.

Never sacrifice security, booking accuracy, or data integrity for faster implementation.
