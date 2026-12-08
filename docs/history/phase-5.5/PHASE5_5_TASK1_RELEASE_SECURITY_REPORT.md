# Phase 5.5 — Task 5.5.1: Secure release packaging

Completed: 2026-11-02. Branch: `phase6-uiux-performance`. HEAD remains `0f71588867482af295b5d71885957025ef87ff7d`.

## Scope and preservation

Read `GEMINI.md`, `SYSTEM AGENTS.md`, `README.md`, `.gitignore`, and the existing builder before editing. No database connection, migration, email, OAuth request, browser session, application redesign, or Git mutation was performed.

Before editing, saved the original builder, README, Git status, and a SHA-256 preservation inventory outside the project:

`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/release-security-20261102-170437/`

The 79 inventoried pre-existing files remain byte-identical, including the original `SYSTEM AGENTS.md` and `index.php` edits, password-page working copies, `PRODUCT.md`, historical Phase 6 reports, and all existing `.agents`, `.codex`, and `.impeccable` files. No local tools, uploads, credentials, releases, backups, or reports were deleted. Credential files and private storage were not copied into the checkpoint or verification archive.

## Exact files changed by this task

| File | Change |
| --- | --- |
| `tools/make_release.php` | Load the extracted policy; reject file symlinks during enumeration. Preserve existing CLI, archive naming, ZIP construction, and manifest behavior. |
| `tools/release_filter.php` | New centralized, pure path-normalization and exclusion policy. |
| `tests/test_release_filter.php` | New database-free allowed/disallowed path tests. |
| `tests/test_release_packaging.php` | New read-only runtime selection and synthetic builder/ZIP verification test. |
| `README.md` | Document exclusions, preservation, safe tests, and manifest review. |
| `docs/history/phase-5.5/PHASE5_5_TASK1_RELEASE_SECURITY_REPORT.md` | This report. |

No authentication, OTP, registration, booking, pricing, DSS, geofencing, GPS, arrival, service-category, UI, credential, or database files were changed.

## Previous vulnerabilities and implemented policy

The original builder centralized exclusions in an embedded function and converted backslashes, but comparisons were case-sensitive and several rules covered only specific root paths. It permitted `.env.local`, nested environment files, local tool directories, Playwright output, and other development/runtime artifacts. It also accepted ambiguous relative paths and did not explicitly skip file symlinks.

The extracted policy now:

- Rejects `.env` and all `.env.*` variants, including nested, uppercase, and example variants; also rejects local/deployment credential filename variants, credential/secret files, Composer `auth.json`, and private key formats. Preserves the explicit setup template `includes/config.local.example.php`; the real `includes/config.local.php` is excluded.
- Excludes hidden development/editor/cache directories at any depth, including `.agents`, `.codex`, `.impeccable`, `.playwright-cli`, `.git`, `.vscode`, and `.idea`. Ordinary hidden files are excluded except deployed `.htaccess` protections.
- Excludes `output`, Playwright reports, screenshots/test evidence, fixtures, tests, docs, tools, caches, temporary directories, node dependencies, sessions, logs, private storage, backup directories, and generated release files. Includes numbered/compound SQL, log, and backup suffixes.
- Preserves only `storage/.htaccess` and `storage/index.php` from storage. Preserves only upload `.htaccess` files and the existing root public FixItPro logo from upload paths; identity documents, certifications, portfolio/user photos, job images, complaints, and proofs are excluded.
- Excludes database dumps and alternate schemas; preserves only `db/install.sql` and `db/.htaccess` under `db`.
- Compares policy keys case-insensitively while retaining original archive filenames, supports Unix/Windows separators, and rejects absolute paths, traversal, empty segments, control characters, NTFS streams, and trailing-dot/space ambiguities. File symlinks are skipped; directory symlinks are not followed by the existing iterator.

These are packaging exclusions only. All local development files remain installed.

## Tests actually executed

PHP 8.0.30 with ZipArchive; no application configuration or database was loaded by the tests.

| Command/check | Actual result |
| --- | --- |
| `C:/xampp/php/php.exe tests/test_release_filter.php` | **491 passed**. Application files, assets/data, dependencies, nested sensitive paths, hidden tools, environment variants, private uploads, evidence, both separators, uppercase variants, compound backups, and malformed/unusual filenames. |
| `C:/xampp/php/php.exe tests/test_release_packaging.php <new external directory>` | **1,093 passed**. Real project selection contained 202 eligible files; all 132 checked required runtime/deployment files were retained. Actual builder executed only on synthetic fixtures outside the checkout. |
| Synthetic ZIP verification | **133 entries**: 132 required-path synthetic files plus the manifest. ZIP consistency, every entry name/content, excluded fixtures, and matching internal/external manifests passed. No actual project archive was generated. |
| PHP lint | All four modified/new packaging PHP scripts passed. |
| Database-free Composer autoload check | PHPMailer, SMTP, and Exception classes resolved successfully without application configuration or sending mail. |
| `C:/xampp/php/php.exe tests/test_dss_scoring54.php` | **1,170 passed**. |
| `node tests/test_geofence51.js` | **562 passed**. |
| `node tests/test_dss_explanations55.js` | **12 passed**. |
| `git diff --check` | Passed; Git emits the pre-existing index.php LF/CRLF normalization warning. |
| Existing-file SHA-256 inventory | **79 checked, zero differences**. |

The initial filter/ZIP checks also passed before adding compound-backup and credential-variant coverage; the figures above are the final run. No database-backed tests were needed or run. No JavaScript source changed. No symlink fixture was created on Windows; link handling was inspected in the builder. Browser/UI testing and a deployed full-runtime smoke test were not performed because this task changes only offline packaging.

## Runtime files verified as retained

Read-only selection checked all existing application PHP under `admin`, `api`, `cron`, `customer`, `worker`, and `includes` (excluding the real local configuration), all files under `assets/css`, `assets/js`, `assets/data`, and `assets/sounds`, Composer PHP internals and PHPMailer source, plus explicit entrypoints and setup protections.

Examples include `index.php`, login/OTP/password recovery/Google entrypoints, `api/serve_document.php`, `api/job_action.php`, `api/dss.php`, booking/pricing/appointment/ranking classes, `assets/data/bacolod-boundary.geojson`, `assets/js/service_area.js`, `vendor/autoload.php`, Composer platform/autoload files, PHPMailer/SMTP/Exception, dependency licenses, the canonical installer, access-control files, the public logo, and the local configuration example. The selected file inventory is stored externally; private/rejected local filenames and their contents were not included in that inventory.

Final evidence directory:

`C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/release-security-20261102-170437/packaging-final/`

It contains `verification.json`, `selected-project-files.json`, and the synthetic fixture/ZIP. The synthetic ZIP SHA-256 is `fdd8652308e3174e4b603d420b58ea81b02f12d93d9c64e6e37106ee5aa7ddc0`. Nothing was published or uploaded. Earlier verification artifacts were retained.

## Local configuration and owner actions

Metadata-only checks confirmed that `includes/config.local.php` exists, is ignored by `.gitignore` line 11, and is absent from `git ls-files`. Its contents were not displayed, changed, copied, or used by these tests. Git ignore behavior and release filtering are independent protections.

The supplied review finding states that the previously shared ZIP contained secret-like SMTP and Google OAuth credentials. That historical archive was not reopened or independently rescanned during this task. Treat potentially exposed values as compromised: the owner must revoke/rotate the SMTP credentials or app passwords and Google OAuth client secrets through the relevant providers, review relevant access/activity, and securely update their own local/deployment configuration afterward. No secret values are recorded here, and no credentials or OAuth behavior were changed. This packaging fix does not revoke previously distributed secrets or sanitize existing archives/backups.

## Remaining risks and deployment requirements

- This is a filename policy, not a content-based secret scanner. Credentials embedded in an otherwise permitted PHP/JSON asset, the setup example, or dependency source require separate owner review. Review the final manifest and approved source before sharing any real release.
- Hidden runtime directories and newly introduced runtime components under excluded development-directory names require an explicit policy review before future packaging. Existing runtime selections passed.
- A source tree changing during ZIP creation remains a general concurrency risk; build releases from a stable, reviewed checkout. A real deployment archive and deployment runtime were deliberately not exercised with local private data.
- Recipients must supply their own local configuration and preserve the packaged Apache access protections. Runtime storage/upload data is provisioned separately and must never be copied into a shareable release.
- No schema changes, database access, automatic migration, Git commit/push, branch switch, reset, stash, deletion, or Phase 5.5.2 work occurred.

## Final Git status

```text
## phase6-uiux-performance...origin/phase6-uiux-performance
 M README.md
 M "SYSTEM AGENTS.md"
 M forgot-password.php
 M index.php
 M reset-password.php
 M tools/make_release.php
?? .agents/
?? .codex/
?? .impeccable/
?? PRODUCT.md
?? docs/PHASE5_5_TASK1_RELEASE_SECURITY_REPORT.md
?? docs/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md
?? docs/PHASE6_UIUX_AUDIT.md
?? docs/PHASE6_UIUX_IMPROVEMENT_PLAN.md
?? tests/test_release_filter.php
?? tests/test_release_packaging.php
?? tools/release_filter.php
```

The SYSTEM/index edits and other status entries predating this task were preserved. Password-page status entries were already present with no content diff against the checkpoint; no normalization or index refresh was attempted. Only the six files listed above were changed/created by this task. Task 5.5.1 is complete; stop here.
