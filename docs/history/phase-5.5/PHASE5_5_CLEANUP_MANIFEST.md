# Phase 5.5 Cleanup Manifest

Snapshot: 2026-11-02; branch phase6-uiux-performance; HEAD 0f71588. **PROPOSAL ONLY — no path below is authorized for removal.** Sizes precede the three new audit reports.

## Priority and action definitions

- P1-A: highest useful space opportunity; propose external archive first, medium historical/evidence risk.
- P1-H: sensitive recovery material; hold until owner retention/security decision.
- P2-R: review-only; current use or coverage is uncertain.
- KEEP: protected or necessary; not in an execution allowlist.

“Archive candidate” is not permission to move or delete. Directory rows describe bounded review scopes, not recursive deletion commands. A future approved execution manifest must enumerate individual files/checksums, exclude newly generated files, and retain required access controls. There are currently **zero approved deletion targets**.

## Output evidence inventory

Total output/playwright/: **1,256 files; 127,173,606 bytes (121.28 MiB)**. No content-level duplicate check was performed.

| Exact directory | Files | Bytes | MiB | Classification |
| --- | ---: | ---: | ---: | --- |
| `output/playwright/phase6/` | 229 | 18,762,546 | 17.89 | Archive candidate; historical Phase 6/design evidence |
| `output/playwright/phase6-2/` | 131 | 18,049,810 | 17.21 | Archive candidate; historical Phase 6/design evidence |
| `output/playwright/phase6-3/` | 167 | 16,285,991 | 15.53 | Archive candidate; historical Phase 6/design evidence |
| `output/playwright/phase6-4/` | 153 | 11,362,896 | 10.84 | Archive candidate; historical Phase 6/design evidence |
| `output/playwright/scoring54/` | 57 | 10,332,028 | 9.85 | Retain pending evidence review; not proven redundant |
| `output/playwright/explanation55/` | 64 | 8,963,245 | 8.55 | Retain pending evidence review; not proven redundant |
| `output/playwright/service-desk/` | 144 | 8,452,956 | 8.06 | Retain pending evidence review; not proven redundant |
| `output/playwright/discovery52/` | 44 | 8,007,287 | 7.64 | Retain pending evidence review; not proven redundant |
| `output/playwright/phase5_final/` | 66 | 7,990,748 | 7.62 | Retain pending evidence review; not proven redundant |
| `output/playwright/eligibility53/` | 28 | 5,183,854 | 4.94 | Retain pending evidence review; not proven redundant |
| `output/playwright/public-critique/` | 47 | 3,573,574 | 3.41 | Archive candidate; historical Phase 6/design evidence |
| `output/playwright/geofence51/` | 16 | 3,036,551 | 2.90 | Retain pending evidence review; not proven redundant |
| `output/playwright/public554/` | 23 | 2,853,242 | 2.72 | Retain pending evidence review; not proven redundant |
| `output/playwright/registration553/` | 35 | 2,210,596 | 2.11 | Retain pending evidence review; not proven redundant |
| `output/playwright/public63-approved/` | 52 | 2,108,282 | 2.01 | Archive candidate; historical Phase 6/design evidence |

**P1-A historical archive set:** exactly output/playwright/phase6/, phase6-2/, phase6-3/, phase6-4/, public-critique/ and public63-approved/: **779 files; 70,143,099 bytes (66.89 MiB)**. Report links exist for some of these groups; preserve archive path mapping. Content may contain sensitive screenshots and must remain private.

Do not include service-desk/ in that set merely because its name resembles a UI task. Its provenance/retention remains uncertain. Keep registration553/ and public554/ as current acceptance evidence. Preserve accepted Phase 5 evidence and failure diagnostics needed to explain fixes. Earlier timestamp alone does not prove redundant or failed status.

Repeated-run review scopes (P2-R; no runs selected for removal):

| Group | Run directories | Evidence needed before selecting older runs |
| --- | ---: | --- |
| discovery52 | 3 | Reconcile with Task 5.2 report and final accepted run. |
| eligibility53 | 2 | Keep eligibility regression proof. |
| scoring54 | 4 | Preserve accepted scoring examples/full-precision ordering evidence. |
| explanation55 | 6 | Preserve final explanations/escaping and corrected-run evidence. |
| phase5_final | 3 | Keep final accepted integration proof and relevant failure/retry history. |
| geofence51 | 1 | Keep authoritative boundary test evidence; not a repeat-run candidate. |

## Historical release artifacts — P1-H

Exact files under dist/; ZIP contents and manifests were not opened. All predate Task 5.5.1 hardening. Treat as potentially secret-bearing recovery artifacts. Never publish, merge into a new release or delete without owner disposition and verified recovery requirements.

| Exact path | Bytes |
| --- | ---: |
| dist/fixitpro-release-20261027-094858.zip | 573,667 |
| dist/fixitpro-release-20261027-094858.manifest.txt | 6,332 |
| dist/fixitpro-release-20261026-115344.zip | 564,252 |
| dist/fixitpro-release-20261026-115344.manifest.txt | 6,262 |
| dist/fixitpro-release-20261026-112727.zip | 560,705 |
| dist/fixitpro-release-20261026-112727.manifest.txt | 6,196 |
| dist/fixitpro-release-20261026-110247.zip | 558,768 |
| dist/fixitpro-release-20261026-110247.manifest.txt | 6,256 |
| dist/fixitpro-release-20261026-104448.zip | 558,746 |
| dist/fixitpro-release-20261026-104448.manifest.txt | 6,256 |

Combined: **2,847,440 bytes (2.72 MiB)**. KEEP dist/.htaccess (19 bytes). Possible space is not included in any approved cleanup total.

## CLI artifacts — P2-R

.playwright-cli/: **30 files; 95,360 bytes**, including **17 zero-byte page snapshots**. Generated, not runtime dependencies; no session directories/tools should be removed. Review inactive-session status and preserve diagnostics referenced by current reports. A future manifest must list exact filenames; this audit does not authorize a wildcard purge.

scratch/: only scratch/.htaccess, 19 bytes — **KEEP**.

## Small script candidates — review only

Static runtime filename references: zero for the following. Support references may include tests, docs or self-mentions; no-reference is not proof of obsolescence. None was executed.

| Exact path | Bytes | Proposed disposition / risk |
| --- | ---: | --- |
| test_env.php | 240 | Debug entrypoint; consider retirement after checking external/manual use. Root HTTP policy and release filter already exclude it. |
| tests/inspect_bookings.php | 1,782 | Test DB inspection utility; retain until maintainer confirms superseded. |
| tests/inspect_test_data.php | 6,854 | Same; DB-backed, not a safe inventory command to execute. |
| tests/setup_worker_session.php | 1,389 | Synthetic session helper; review callers and connected-DB guard before retirement. |
| tests/snap_helper.php | 952 | Session/snapshot helper, potentially manually invoked; review coverage. |
| tests/snap_runner.php | 668 | DB/session runner; review use with snapshot suite. |
| tests/snap_teardown_helper.js | 2,636 | Legacy browser helper; inspect external tool use; not proven obsolete. |
| tests/test_server_port.php | 1,331 | Legacy browser/server/session diagnostic; hold. |
| tests/test_why_redirect.php | 741 | Legacy session/redirect diagnostic; hold. |
| tests/test_login_worker.php | 1,106 | Has custom test-name check/config/db dependencies and support reference; high-risk review, not automatic execution/removal. |
| tests/test_early_check.php | 19,222 | DB-writing regression-style script; retain until unique checks/overlap are established. |

Total review scope: **36,921 bytes (0.04 MiB)**. This tiny maximum saving does not justify risking test coverage. Keep all current Phase 1–5.5 regression tests and their harnesses. In particular **KEEP tests/execute_cleanup.php (960 bytes) and tests/test_legacy_cleanup_retired.php**: retirement enforcement is a current security requirement.

## Documentation and schema history

- KEEP docs/ as the default: 55 files, 632,405 bytes before this audit.
- Historical review-only Phase 6 reports: docs/history/phase-6/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md (16,495), PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md (25,955), PHASE6_UIUX_AUDIT.md (38,111), PHASE6_UIUX_IMPROVEMENT_PLAN.md (34,290). Combined 114,851 bytes. Any archive/index proposal must retain original history; no deletion suggested.
- Root database_schema_and_erd.txt: 9,664 bytes; noncanonical reference document, no runtime reference found. Review freshness before archival; do not treat it as executable installer.
- db/schema_reconciled.sql: 20,759 bytes; db/skilledworkers.sql: 18,554 bytes. Historical/support references exist (15 and 11 lexical support matches respectively, which can include docs/self-mentions). Hold as potentially sensitive schema/export history; contents were not displayed or executed.
- KEEP db/install.sql (24,632 bytes), all nine migration files, db/demo_seed.sql (12,238 bytes) and db/.htaccess. Demo seed is optional/development-only, but not automatically unnecessary. No database object or data is in this manifest.

## Always protected

| Scope | Disposition |
| --- | --- |
| .agents/ (66 files, 22,694,993 bytes), .codex/, .impeccable/ | KEEP installed tools/configuration; hooks remain disabled. |
| .git/, branch, index, dirty work and existing backups | KEEP; no reset/stash/clean/GC/repack/commit. |
| includes/config.local.php, .env variants, credentials/keys | KEEP; no contents in reports or backup copies made by this audit. |
| assets/uploads/ (330 files, 3,673,982 bytes) and storage/ (113 files, 44,559 bytes) | KEEP all; no orphan/dedup/retention decision without separately approved ownership review. |
| Current runtime PHP/CSS/JS, boundary, sound/logo, Composer dependencies | KEEP; deployment and direct HTTP use can exist without lexical references. |
| Access-control files, including duplicate .htaccess copies | KEEP every location-specific protection. |
| Current Phase 1–5.5 tests, reports and accepted evidence | KEEP; no coverage deletion based only on age or filenames. |

No empty runtime-directory deletion is proposed. No database, credential, uploaded document, skill, backup or source-code cleanup is authorized. Follow PHASE5_5_CLEANUP_EXECUTION_PLAN.md for a separately approved, file-specific future action.

