# Phase 5.5 Cleanup Execution Plan

Status: **awaiting owner approval**. This document proposes future work; it is not an execution authorization or deletion script. Audit date: 2026-11-02. Project: C:/xampp/htdocs/Skilledworkers2, branch phase6-uiux-performance, reference 0f71588.

## Recommended decision

Approve an **archive-first review of only the six historical Phase 6/design evidence directories** listed as P1-A in PHASE5_5_CLEANUP_MANIFEST.md. Their current ceiling is 779 files / 70,143,099 bytes (66.89 MiB) of working-copy reduction, not guaranteed recovered physical space.

Keep all runtime, installed skills, existing user edits, credentials, private storage, uploads, backups, schemas, migrations, current regression tests and current acceptance evidence in place. Do not approve a blanket output/tests/docs purge. Defer old release ZIPs and ambiguous helpers to separate owner decisions.

## 1. Approval must name the action and exact scope

Before action, have the owner explicitly select:
- Which of the six P1-A directories, if any, may be archived.
- The private external archive destination, access restrictions and retention requirement.
- Whether approval is copy-only, or additionally permits removing a specific verified local file list after successful restore verification.
- Whether historical report/evidence links must remain resolvable through an archive index.
- Any distinct decision for old release ZIPs; do not bundle those with screenshots.

Archiving, moving, deleting and changing report links are separate actions. An approval for one does not imply the others. Current approval covers inventory/reports only.

## 2. Revalidate the working tree and file-specific manifest

At approved execution time:
1. Recheck branch, Git status and concurrent activity; preserve all dirty/untracked work.
2. Confirm no browser/test process is actively writing to the selected directories.
3. Resolve absolute candidate roots with native Windows/PHP canonical-path APIs. Verify containment within the explicitly approved project evidence directories.
4. Enumerate individual files, byte lengths and SHA-256 hashes; pin the list and approval timestamp. Newly appearing files are excluded from removal until separately approved.
5. Reject symlinks, junctions/reparse points, traversal, volume roots, sibling-prefix tricks and any target resolving outside the approved roots. Recheck before every mutation. Do not follow links into uploads, storage, credentials, .git or installed skills.
6. Exclude all access-control files and every protected manifest scope. If the approved scope has changed, stop for clarification.

Do not use git clean, reset, restore-all, shell wildcard deletion, string-built cross-shell deletion or a generic recursive “cleanup.” Do not run tests/execute_cleanup.php or revive its original source. It is retired and has no cleanup role.

## 3. Create and verify the archive first

Only after approval:
1. Copy the pinned artifact files to the approved private destination, preserving relative paths and timestamps where practical. Do not overwrite existing archives/backups. Never publish or upload them.
2. Use a separate unique archive name and keep the file manifest outside and/or inside it.
3. Check archive integrity and entry count; extract into a new isolated restore directory, then verify every restored file against its recorded hash/length.
4. Verify both archive and restore destinations are outside application runtime/private-data locations and cannot overlap the source.
5. Confirm required Phase 5/5.5 final evidence is still available locally and historical report links have a documented archive mapping.
6. Report archive verification to the owner. Copy-only work ends here and frees zero source-project bytes.

No archive/restore was created or tested during the current audit. A checksum identifies bytes; it does not establish that screenshot/log contents are public or safe to share.

## 4. Local removal, only under explicit additional authorization

If the owner separately approves removal:
- Remove only files in the pinned, restore-verified, approved list.
- Immediately before each operation, recheck canonical containment, link status and source hash. A changed/missing/new file triggers review; never widen the operation.
- Use one native shell/API end-to-end with literal paths. No cross-shell path pipelines or bulk directory wiping.
- Keep existing releases/backups and all protected paths. Do not remove empty directories merely for tidiness; retain .htaccess protections.
- Stop on an unexpected path, ownership uncertainty or archive mismatch. Do not treat a partial run as authorization to improvise.

No executable deletion commands are provided because no removal is approved yet.

## 5. Separate lower-priority reviews

**Repeated Phase 5 runs:** reconcile each run against reports and actual pass/fail logs. Retain accepted evidence and relevant failed-run diagnosis. Select exact obsolete files and obtain a new manifest approval. Do not select “all but the newest” by timestamps.

**Old release ZIPs:** potentially sensitive and historically useful. Owner must decide retention/quarantine and credential-exposure handling. Do not open or redistribute them as part of ordinary artifact cleanup. Deleting old archives does not rotate exposed credentials.

**Reports:** retain source history. If navigation is confusing, propose an index distinguishing current guidance from superseded/rolled-back reports. Any move/rename requires link updates and separate approval. Savings are small.

**Legacy scripts:** identify manual/external callers, DB connection identity and file/session mutation behavior. Compare unique coverage before proposing retirement. Keep required security/booking/auth/profile/geofence/tracking tests and fixtures. Root test_env.php is a small retirement candidate, not a pressing disk issue. Preserve the retired cleanup stub and its security regression.

**SQL/ERD history:** installer stays canonical. Alternate snapshots, migrations and demo data need separate history/deployment review; never execute them merely to check usage. No database object/data cleanup is part of this plan.

## 6. Verification after an approved cleanup

- Compare application source, configs and installed tooling against pre-execution hashes: no unintended changes.
- Recheck all referenced PHP/JS/CSS/boundary/Composer paths and Apache protections.
- Run database-free release-filter and relevant focused regressions if any test/tool paths were intentionally changed; inspect planned release filenames without creating a private-data archive.
- If future changes require DB-writing tests, use a newly authorized isolated _test database and verify actual connection identity first. Never connect to skilledworkers.
- Confirm current evidence/report links, branch and Git status.
- Record exact archived/removed paths, archive/checksum/restore results, actual reclaimed logical bytes and all deviations.

Disk allocated-space reduction must be measured rather than inferred from logical lengths. No performance or correctness gain should be claimed merely from reducing file count.

## Recovery

Keep the verified archive and file manifest. Restore approved files into a new review directory first; validate hashes. Restore missing source paths individually only after confirming they do not overwrite newer user work. Keep original backups and archives immutable. No database restoration, schema change, branch reset or destructive Git operation is involved.

## Current task completion

Created only:
1. docs/history/phase-5.5/PHASE5_5_PROJECT_CLEANUP_AUDIT.md
2. docs/history/phase-5.5/PHASE5_5_CLEANUP_MANIFEST.md
3. docs/history/phase-5.5/PHASE5_5_CLEANUP_EXECUTION_PLAN.md

No existing files were deleted, moved, renamed or edited. No archives, fixture runs, database queries or destructive scripts were executed. All execution steps above remain pending explicit approval. **STOP here.**

