# Phase 5.5 Project Cleanup Audit

Date: 2026-11-02. Branch: `phase6-uiux-performance`; HEAD: `0f71588`. Audit only: no cleanup performed or approved.

## Inventory and method

Read project directives, README, ignore/release policy and relevant source/test dependencies. Enumerated paths, file counts and logical lengths, including hidden directories. Searched application/support source for references. SHA-256 compared 485 nonprivate files (code, docs and local tooling). No application bootstrap, destructive scripts, package installs, archive creation or database connections were executed.

Credentials/local config, uploads and storage were counted by metadata only and excluded from hashing. Historical archives and generated evidence were also excluded from hashing. Source SQL files were hashed as opaque bytes alongside source files; their contents were not parsed, displayed or executed. Sizes are logical bytes, not allocated disk space; compression and directory overhead affect actual recovery.

Baseline before these reports: **3,219 files; 177,046,553 bytes (168.84 MiB)**. Output accounts for **71.83%**. No file reparse points were found in the file enumeration; this is not a full directory-junction or permissions audit.

| Area | Files | Bytes | MiB |
| --- | ---: | ---: | ---: |
| `output/` | 1256 | 127,173,606 | 121.28 |
| `.agents/` | 66 | 22,694,993 | 21.64 |
| `.git/` | 993 | 16,889,839 | 16.11 |
| `assets/` | 345 | 4,087,922 | 3.90 |
| `dist/` | 11 | 2,847,459 | 2.72 |
| `tests/` | 139 | 989,700 | 0.94 |
| `docs/` | 55 | 632,405 | 0.60 |
| `vendor/` | 85 | 518,401 | 0.49 |
| `includes/` | 38 | 277,802 | 0.26 |
| `.playwright-cli/` | 30 | 95,360 | 0.09 |
| `db/` | 14 | 95,068 | 0.09 |
| `storage/` | 113 | 44,559 | 0.04 |
| `scratch/` | 1 | 19 | 0.00 |

Remaining space is role directories, root entrypoints and small configuration directories. The three requested reports increase final file count/docs size beyond this baseline.

## Dependencies verified

- Runtime PHP entrypoints, role pages and APIs connect through includes, URLs, forms and fetch requests. Direct entrypoints do not need an incoming include reference to be necessary. Keep all.
- includes/header.php loads main/enhancements and role dashboard styles; customer/book.php loads booking.css. Keep all **five CSS files, 155,937 bytes**. Similar names are not duplicate coverage.
- Header loads app/notification center; booking/tracking/worker pages load their respective scripts. Keep all **eight JS files, 178,646 bytes**.
- includes/service_area.php and geofence tests read **assets/data/bacolod-boundary.geojson, 74,269 bytes**. Preserve source/provenance importer too. Keep the notification sound (5,088 bytes).
- composer.json requires PHPMailer; includes/mailer.php loads vendor/autoload.php; Composer PSR-4 points to PHPMailer source. Preserve vendor, manifests, lock, licenses and autoloader internals. No dependency prune/install was attempted.
- README names db/install.sql as canonical. admin/system_check.php reads it during normal operation; fresh test fixtures also import it. Migrations preserve upgrade history. Alternate SQL snapshots have historical documentation references. Demo seed is explicitly optional synthetic development data. None is authorized for removal.
- All .htaccess files are operational protections, including byte-identical copies.
- Impeccable/Codex configuration, binaries, font index and skills are installed development dependencies, explicitly protected. The 20,435,344-byte Impeccable executable is the largest skill file; it is not a cleanup candidate.
- Phase-specific test wrappers, routers, bootstraps, fixture generators and browser scripts are interdependent. Preserve required regressions and their support files.

No application dependency on generated screenshots/report bodies or release ZIPs was identified in the source examined. However tests and reports produce/link to evidence. “Not needed at runtime” does not mean “safe to delete.”

## Ranked candidates

1. **Six historical Phase 6/design evidence groups: 779 files, 70,143,099 bytes (66.89 MiB).** These concern rolled-back work and public design reviews. Archive candidate, medium historical risk. Retain a verified external copy and report links before considering approved local removal.
2. **Other output runs:** scoring has four run directories, explanations six, discovery three, eligibility two, Phase 5 final three. Distinct runs are not proven duplicates. Reconcile pass/fail history and retain final accepted proof before proposing exact older files.
3. **Five old ZIPs and five manifests: 2,847,440 bytes (2.72 MiB)** excluding dist/.htaccess. They predate packaging hardening; contents were not opened. Treat as potentially sensitive historical recovery material, not safe public examples.
4. **Historical docs: 55 files, 632,405 bytes (0.60 MiB).** High value, small space gain. The four retained Phase 6 reports total 114,851 bytes. Distinguish historical/rolled-back descriptions from current state; preserve rather than delete or rewrite.
5. **Diagnostic helpers:** small space, uncertain external/manual usage. Root test_env.php is 240 bytes, blocked by root Apache policy and excluded by release filter. Other helpers need ownership/coverage review; source-reference absence alone does not establish obsolescence.
6. **Playwright CLI scratch evidence: 30 files, 95,360 bytes**, including 17 zero-byte snapshots. Lower runtime risk, but require inactive-session/evidence-retention checks. scratch/ holds only a 19-byte protection file: keep it.

The manifest specifies exact groups, sizes and actions. Estimates are possible working-copy reduction only after separately approved archive verification/removal. Copying an archive alone frees no project space. No reclaim is claimed as already achieved.

## Exact duplicate findings

Nonempty byte-identical groups among the 485 scanned nonprivate files:

- docs/.htaccess and tools/.htaccess: 150 bytes each.
- cron/.htaccess, customer/includes/.htaccess, scratch/.htaccess and vendor/.htaccess: 19 bytes each.

These are intentional directory-specific protections: **keep every copy**. No byte-identical application code/report groups were found in the scanned set. Generated screenshots, private uploads, database snapshots and archives were excluded from hashing; their duplication is unverified.

## Legacy helper review

No runtime filename references were found for test_env.php, inspect_bookings.php, inspect_test_data.php, setup_worker_session.php, snap_helper.php, snap_runner.php, snap_teardown_helper.js, test_server_port.php or test_why_redirect.php. They may still be invoked manually or by external automation.

Some scripts connect to DBs, create sessions or write fixtures. tests/test_login_worker.php has its own test-name check rather than a direct shared guard include; it mentions the test suffix and loads config/db. Do not infer it is unguarded, safe, or obsolete from filename searches. Actual connected database and filesystem/session isolation need separate review before execution.

tests/execute_cleanup.php is the deliberately retired refusal stub, referenced by the cleanup safety regression. Keep it; never restore or run its original destructive implementation. No helper was executed during this audit.

Static searches cannot establish external scheduler commands, bookmarks, personal workflows or dynamic paths. No blanket “unused PHP” designation is justified.

## Protected areas and boundaries

Preserve all application code, canonical schema/migrations, required tests, current Phase 1–5.5 evidence/reports, Git history and dirty work, original SYSTEM AGENTS.md/index.php changes, .agents/.codex/.impeccable, credentials, all backups, uploads and private storage.

Uploads: **330 files, 3,673,982 bytes**. Storage: **113 files, 44,559 bytes**. No private filenames or contents appear in the manifest. No orphaned-upload claim is possible without ownership/database reconciliation, which is outside scope.

Local config exists, is ignored and untracked. output and .playwright-cli are ignored; generated dist contents are excluded while its access protection is retained. Git ignore behavior and release filtering are independent; neither was changed.

## Verification and limits

Final preservation check: all 485 files in the allowed hash inventory matched the pre-report aggregate SHA-256 (`7FC291187D72B8AA348F95B6542E2B9A43A5FB22D47C47EF3E1FA7B138DE216A`). File count increased from 3,219 to 3,222, exactly the three reports. Git status gained only those three untracked report paths; existing work, branch and HEAD were preserved. `git diff --check` passed with LF/CRLF normalization warnings.

Performed metadata inventory, allowed-set content hashing, static dependency/reference searches and Git/policy inspection. No source modification meant no browser/database workflow regression was needed or run. No backup restore test, archive-content/secret scan, live usage trace, exact screenshot deduplication or database access occurred.

Companions: PHASE5_5_CLEANUP_MANIFEST.md and PHASE5_5_CLEANUP_EXECUTION_PLAN.md. Only these three requested Markdown reports are new. Stop for owner approval before deleting, moving, renaming or archiving anything.

