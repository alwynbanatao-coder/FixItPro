# Task 4.2 profile data audit

Inspected on `phase4-workflow-onboarding` before editing. Task 4.1 has uncommitted changes; they are preserved, with affected baseline copies and its tracked diff saved outside the web root. The current user's assigned branch supersedes GEMINI.md's old branch reference. Only the fresh `fixitpro_profile42_test` is authorized for database tests; no live database queries are needed.

## Confirmed defects

1. `worker/profile.php` writes user and profile data before validating the password change. An incorrect password can therefore show an error after persisting other fields; services are replaced even on password error. These writes, password/trusted-token expiry, services and portfolio inserts have no enclosing transaction.
2. Portfolio uploads are moved and inserted one at a time. A later invalid/partial upload or failed insert leaves a partially saved profile/batch. Non-OK upload errors are silently skipped. Document/certificate uploads likewise move files before an unprotected insert and display raw exceptions.
3. Filesystem moves cannot roll back with SQL. Registration already atomically creates account/profile/document records (Task 4.1), but does not recheck whether its earlier session-held document still exists. Non-OK registration upload errors are ignored. Failed or abandoned operations have no durable file recovery inventory.
4. Profile/verification POSTs lack successful POST/redirect/GET and upload deduplication. Refresh, retries and simultaneous sessions can duplicate documents. Concurrent profile edits have no stale-form check and can silently overwrite each other.
5. Profile fields assume scalar input, selected categories are not checked against active categories, and coordinate strings are cast before validation. Oversized strings and malformed arrays can produce database/type errors instead of validation. The existing full-name, numeric, rate-cap and minimum-billing policies must remain intact.
6. `admin/verifications.php` commits ID/certificate review and audit before creating its notification. Notification failure leaves a committed review with no matching notification. Portfolio already wraps all three writes but leaks unexpected exception messages. Certification approval incorrectly sends an account-verification notification despite not approving the account.
7. Reviewing separate ID submissions locks rows through a join rather than explicitly serializing their common worker. Rejecting one pending ID unconditionally clears `users.is_verified`, even when another approved ID still exists. Approval also accepts missing backing files. Existing approved documents and review history must be retained.
8. Portfolio archival checks ownership in SQL but always reports success even for another worker's ID. It should revalidate ownership and serialize against moderation, without deleting a record or file.
9. `worker_profiles.id_document` is populated only at registration; approving a replacement ID never updates that pointer. The account can therefore be verified while its profile still points at an earlier rejected ID. Point the profile at an approved ID within the same review transaction, retaining every historical document record and file.

## Existing mechanisms to preserve

- Authenticated worker/user ownership comes from the session, not POSTed IDs; shared active-account, role and CSRF guards remain.
- Worker registration creates one profile per user and keeps identity approval independent of email verification.
- Uploads already enforce real MIME, extensions, randomized names and size limits. Private subdirectories deny direct Apache access; `api/serve_document.php` checks ownership/admin access. Approved portfolio samples remain publicly viewable through that controller only.
- Weekly schedule changes already use a profile lock, transaction and duration-aware booking checks. Profile advance-booking preference must not overwrite online availability or schedule rows. No scheduling policy changes are planned.
- Existing category rate clamps, nonverified cap, numeric bounds, minimum billing, city boundary and pricing snapshots remain unchanged. The UI's primary-skill selection has no dedicated schema field; do not invent one in this task.

## Planned minimal implementation and validation

Move the affected writes into a shared profile workflow helper with user -> profile -> submission locking. Validate the whole request and all uploads before changing data. Use a profile revision to reject stale forms; serialize/deduplicate identical pending/approved uploads for the same worker and metadata. Keep successful POST/redirect/GET. Preserve approved/history records. Service membership updates should change only current selection links inside the transaction, not delete document/history records.

Before each file move, persist a protected recovery journal intent. Verify file readability before linking/approval. On SQL failure, roll back all related records and mark newly retained files for manual review; never delete them automatically. A crash may leave a prepared journal; reconcile its paths against database references before any cleanup. Account/profile/token logic must not treat the filesystem as transactional.

Use synthetic users/files and an exact database-identity guard. Test validation, dependent-write failures, file failures, ownership, duplicate/concurrent requests, stale forms, approval/audit/notification rollback and prior approval preservation. Use installed Playwright CLI for real registration/onboarding, profile, verification/certification/portfolio and administration at 1280/375 in both themes, plus applicable Task 4.1 and Phase 1–3 regressions. No schema change is currently necessary.

## Final disposition

The transaction/upload/approval defects above were fixed without production schema changes. Final verification passed 76 profile backend checks, 89 browser checks with 48 masked screenshots, and 29 read-only browser/database checks. Task 4.1 and applicable Phase 1–3 regressions passed. Exact files, recovery instructions, policy impacts and unverified deployment conditions are recorded in `docs/history/phase-4/TASK42_PROFILE_REPORT.md`. Existing primary-skill ordering and the administration All filter's portfolio omission were not redesigned. No live database query or cleanup was performed; Task 4.3 was not started.
