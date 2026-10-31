# FixItPro — System-Wide Audit Register & Professional UI Master Plan

**Project:** SkilledWorkers / FixItPro (Bacolod City Home-Repair Booking Platform)  
**Evaluated Systems:** Customer Portal, Worker Portal, Admin Console, Authentication & Verification, Real-Time Notifications, DSS Engine, Geofencing, and Global CSS Design System  
**Design Aesthetic:** Modern Clean SaaS / Linear-style (Crisp Inter typography, light-mode default, refined 1px border hierarchy, subtle micro-shadows, safety orange brand accent)  
**Date:** October 2026  

---

## 1. Executive Summary & Audit Overview

A comprehensive system-wide inspection was conducted across all files, database tables, API endpoints, user flows, and styling assets in the FixItPro codebase.

The audit identified:
1. **6 Broken Flows & Runtime Errors:** Including a fatal function error on admin overtime confirmation, a 403 Forbidden link on worker ID verification, missing portfolio moderation feedback and audit logs, bypassed SMTP delivery in OTP verification, unprepared SQL in Google OAuth, and missing JSON headers in the Chat API.
2. **5 Redundant / Unnecessary Code Items & Tech Debt:** Including 12+ redundant DDL schema checks executed on every single HTTP request and polling cycle, obsolete inline table creation queries, orphaned unlinked script files, duplicate configuration templates, and hardcoded placeholder footer links.
3. **7 UI/UX Modernization Focus Areas:** Transitioning the platform from dark-first styling with heavy cards to a world-class Linear/SaaS aesthetic featuring light-mode default, crisp 1px border hierarchy, refined Inter typography, compact data tables, polished status pills, and sleek navigation sidebars.

---

## 2. Comprehensive Findings Register

### 2.1 Broken Flows & Functional Errors

| ID | Location | Finding & Root Cause | Impact | Severity | Status / Planned Fix |
|---|---|---|---|---|---|
| **ERR-01** | [admin/bookings.php:47](file:///c:/xampp/htdocs/Skilledworkers2/admin/bookings.php#L47) | **Missing `audit.php` include causes fatal crash on overtime confirmation:** `admin/bookings.php` calls `recordAdminAudit()` at line 47, but lacks `require_once __DIR__ . '/../includes/audit.php';`. | When an admin attempts to confirm overtime pricing for a completed job, PHP throws `Fatal error: Call to undefined function recordAdminAudit()`, rolling back the transaction and preventing confirmation. | **Critical** | Add `require_once __DIR__ . '/../includes/audit.php';` at top of `admin/bookings.php`. |
| **ERR-02** | [admin/users.php:99](file:///c:/xampp/htdocs/Skilledworkers2/admin/users.php#L99) | **Direct file link to protected government ID triggers 403 Forbidden:** Line 99 links to `<a href="<?= BASE_URL ?>/assets/uploads/<?= e($u['id_document']) ?>">`. Since `assets/uploads/verifications/.htaccess` blocks direct file downloads, admins get 403 Forbidden. | Admins cannot view worker government IDs from the User Management screen. | **High** | Route document links through the secure viewer: `api/serve_document.php?path=<?= urlencode($u['id_document']) ?>`. |
| **ERR-03** | [admin/portfolio.php:16](file:///c:/xampp/htdocs/Skilledworkers2/admin/portfolio.php#L16) | **Missing worker notification, rejection feedback notes, and audit logging on portfolio moderation:** Moderating portfolio images updates `portfolio_images` but never inserts into `notifications`, submits empty rejection notes (`<input type="hidden" name="admin_notes" value="">`), and never calls `recordAdminAudit()`. | Workers receive no feedback or notification when their work samples are approved or rejected, and admin moderation lacks an audit trail. | **High** | Add admin note input prompt on rejection, send in-app notification to worker, and record `recordAdminAudit()`. |
| **ERR-04** | [verify_otp.php:150](file:///c:/xampp/htdocs/Skilledworkers2/verify_otp.php#L150), [resend-verification.php:44](file:///c:/xampp/htdocs/Skilledworkers2/resend-verification.php#L44) | **Bypassed SMTP configuration via native `@mail()`:** Verification emails are sent using PHP's native `@mail()` rather than `sendAppEmail()` from `includes/mailer.php`. | On local XAMPP/Windows environments, `@mail()` fails silently; configured SMTP credentials in `config.local.php` are bypassed, scattering logs in `storage/email_verification_log.txt`. | **Medium** | Replace `@mail()` calls with `sendAppEmail()`, unifying email delivery and fallback logging into `storage/mail_log.txt`. |
| **ERR-05** | [google_login.php:93](file:///c:/xampp/htdocs/Skilledworkers2/google_login.php#L93) | **Unprepared raw SQL concatenation:** `$newUser = $pdo->query("SELECT * FROM users WHERE id=$userId")->fetch();` uses string interpolation instead of a prepared statement. | Inconsistent SQL security practices and vulnerability risk. | **Medium** | Convert to prepared query: `$pdo->prepare('SELECT * FROM users WHERE id = ?')->execute([$userId])`. |
| **ERR-06** | [api/chat.php:3-10](file:///c:/xampp/htdocs/Skilledworkers2/api/chat.php#L3-L10) | **Missing `Content-Type: application/json` header in Chat API:** Responses are emitted without declaring the JSON MIME type. | Default `text/html` header is served to client fetch calls, risking parse warnings or inconsistent client behavior. | **Low** | Add `header('Content-Type: application/json; charset=utf-8');` at top of `api/chat.php`. |

---

### 2.2 Unnecessary & Redundant Code / Tech Debt

| ID | Location | Description | Why It Is Unnecessary / Redundant | Impact | Planned Resolution |
|---|---|---|---|---|---|
| **RED-01** | [includes/db.php:127-130](file:///c:/xampp/htdocs/Skilledworkers2/includes/db.php#L127-L130) | **12+ Redundant Runtime Schema Queries in `getDB()` on every request:** `ensureReviewsSchema()`, `ensureSecuritySchema()`, `ensurePortfolioSchema()`, and `ensureWorkerProfilesSchema()` run `SHOW COLUMNS`, `SHOW TABLES`, and `CREATE TABLE IF NOT EXISTS` on every request. | Schema is already reconciled and frozen in `db/schema_reconciled.sql`. Executing DDL/metadata queries on every page reload and 15s polling interval incurs needless disk I/O and table metadata locks. | Severe Performance Overhead | Remove automatic schema check invocations from `getDB()`; place behind a one-time migration CLI/install check. |
| **RED-02** | [admin/complaints.php:8-24](file:///c:/xampp/htdocs/Skilledworkers2/admin/complaints.php#L8-L24) | **Redundant inline DDL with outdated ENUM:** Runs `CREATE TABLE IF NOT EXISTS complaints` with obsolete 4-value ENUM on every admin complaints page load. | Table already exists in MySQL with 6 statuses; executing DDL on page controller is completely redundant and causes schema confusion. | Unnecessary DB query | Remove inline DDL query from `admin/complaints.php`. |
| **RED-03** | `worker/job_map.php` (removed); `worker/navigate.php` (compatibility redirect) | **Orphaned legacy route:** `worker/job_map.php` remains removed; the former Navigate UI has been consolidated into the active-job section of `worker/dashboard.php`. | Maintaining separate worker job-control pages duplicated actions and GPS logic. | Resolved | Keep `worker/navigate.php` as a redirect-only compatibility path; dashboard is canonical. |
| **RED-04** | [includes/config.local.php.template](file:///c:/xampp/htdocs/Skilledworkers2/includes/config.local.php.template) | **Duplicate configuration template:** Coexists with `includes/config.local.example.php`. | Redundant template file causing developer confusion. | Maintenance ambiguity | Remove `config.local.php.template` in favor of standard `config.local.example.php`. |
| **RED-05** | [includes/footer.php:90, 96-99](file:///c:/xampp/htdocs/Skilledworkers2/includes/footer.php#L90-L99) | **Hardcoded `#` dummy links and inaccurate geographic copy:** Mentions "across the Philippines" instead of Bacolod City service boundary; service links are dead `#` anchors. | Confusing and non-functional footer navigation. | Polish / UX | Link footer services to dynamic category booking URLs and update copy to Bacolod City. |

---

### 2.3 Professional Linear/SaaS UI Modernization Targets

| ID | Component / Area | Current State | Professional Linear/SaaS Target |
|---|---|---|---|
| **UI-01** | **Theme Architecture & Default Tokens** | `:root` defines dark theme colors; `[data-theme="light"]` is an override. Results in dark flash on page load and inconsistent card backgrounds. | **Light-First Default:** Make `:root` define clean light SaaS tokens (surfaces `#FFFFFF`, `#F8FAFC`, `#F1F5F9`; borders `#E2E8F0`, `#CBD5E1`; text `#0F172A`, `#475569`). Refine `[data-theme="dark"]` with sleek matte slate/obsidian tones (`#090D16`, `#111827`, `#1E293B`). |
| **UI-02** | **Card Surfaces & Elevation** | Heavy drop shadows, inconsistent border radiuses, and high-contrast background boxes. | **Sleek 1px Border Hierarchy:** Cards use `border: 1px solid var(--border)`, soft micro-shadows (`0 1px 2px rgba(0,0,0,0.04)`), crisp 12px border radius, and subtle hover elevation (`translateY(-1px)`). |
| **UI-03** | **Typography & Hierarchy** | Standard Inter weights without tracking adjustments; mixed casing on table labels and metadata. | **Crisp SaaS Typography:** Headings with tighter tracking (`letter-spacing: -0.02em`), semibold section headers, uppercase micro-labels (`text-xs font-semibold tracking-wider text-slate-500`), and tabular monospace font for reference codes (`#FIX-00123`) and currency amounts (`₱750.00`). |
| **UI-04** | **Status Badges & Chips** | Inconsistent inline styles, varying font sizes, and high-contrast neon backgrounds. | **Standardized Pill Badges:** Uniform `.badge-pill` system with subtle tinted background (`rgba(...)`), crisp 1px border, status dot indicator (`●`), and uppercase 11px semibold text for all booking, verification, and user statuses. |
| **UI-05** | **Data Tables & Lists** | Loose margins, inconsistent table cell padding, and raw text action buttons across admin and worker views. | **Compact High-Density Tables:** Sticky table headers with muted uppercase labels, 1px row dividers, subtle hover row highlighting (`--bg-hover`), vertically centered cells, and aligned icon-button groups. |
| **UI-06** | **Sidebar & Topbar Navigation** | Simple vertical list of links with basic active state; plain topbar without breadcrumbs. | **Refined SaaS Navigation:** Sidebar with grouped category dividers (`OPERATIONS`, `MANAGEMENT`, `SYSTEM`), subtle left-edge active pill indicator with accent highlight, refined user profile chip with online indicator, and clean topbar header. |
| **UI-07** | **Form Inputs & Buttons** | Standard browser-styled inputs with inconsistent heights and focus states. | **SaaS Form Controls:** Clean 40px input heights, crisp 1px borders, subtle inner shadows, focused ring glow (`0 0 0 3px rgba(234,88,12,0.15)`), and unified button hierarchy (Primary, Secondary, Ghost, Danger). |

---

## 3. Phased Implementation Roadmap

```mermaid
graph TD
    A[Phase 1: Critical Bug Fixes & Redundancy Removal] --> B[Phase 2: Global Linear/SaaS Design System Foundation]
    B --> C[Phase 3: Admin & Worker Portal Dashboard Polish]
    C --> D[Phase 4: Customer Discovery & Booking Flow Modernization]
    D --> E[Phase 5: Public Landing, Auth & System Verification]
```

### Phase 1: Critical Bug Fixes & Tech Debt Removal
- **Step 1.1:** Fix `admin/bookings.php` by importing `require_once __DIR__ . '/../includes/audit.php';` to resolve fatal overtime confirmation crash.
- **Step 1.2:** Update `admin/users.php` to link worker government IDs through `api/serve_document.php?path=...`.
- **Step 1.3:** Complete portfolio moderation flow in `admin/portfolio.php`: prompt for rejection notes, send in-app worker notification, and write audit log.
- **Step 1.4:** Replace `@mail()` with `sendAppEmail()` in `verify_otp.php` and `resend-verification.php`.
- **Step 1.5:** Parameterize `google_login.php` query and add JSON header in `api/chat.php`.
- **Step 1.6:** Eliminate redundant runtime DDL queries from `includes/db.php:getDB()` and remove duplicate inline `CREATE TABLE` in `admin/complaints.php`.
- **Step 1.7:** Remove obsolete `worker/job_map.php` (completed after approval) and remove duplicate `config.local.php.template` only after its use is checked.

### Phase 2: Global Linear/SaaS Design System Foundation
- **Step 2.1:** Restructure `assets/css/main.css` and `assets/css/enhancements.css`: establish light-first default design tokens in `:root` with sleek dark mode in `[data-theme="dark"]`.
- **Step 2.2:** Build unified component styles: 1px border cards, micro-shadows, standardized pill badges with status dots, and compact data tables.
- **Step 2.3:** Modernize `includes/sidebar.php` and `includes/header.php`: implement categorized navigation groups, active indicators, and refined topbar user chips.

### Phase 3: Admin & Worker Portal Dashboard Polish
- **Step 3.1:** Upgrade Admin views (`dashboard.php`, `bookings.php`, `users.php`, `verifications.php`, `complaints.php`, `portfolio.php`, `reviews.php`) to high-density data tables, metric cards with sparkline-style indicators, and clean modal dialogs.
- **Step 3.2:** Upgrade Worker views (`dashboard.php`, `calendar.php`, `profile.php`, `reports.php`, `reviews.php`, `verification.php`) with modern job cards, weekly schedule controls, and earnings breakdown tables. Active job controls and route access are consolidated on the dashboard.

### Phase 4: Customer Discovery & Booking Flow Modernization
- **Step 4.1:** Refine `customer/dashboard.php`: clean category cards, streamlined interactive Leaflet map shell, and active booking banner.
- **Step 4.2:** Modernize `customer/book.php`: multi-step booking wizard with linear progress indicators, interactive map pin drop, address auto-fill, and summary card.
- **Step 4.3:** Polish `customer/history.php`, `customer/tracking.php`, and `customer/worker_profile.php` with real-time status indicators and verified badges.

### Phase 5: Public Landing, Auth & System Verification
- **Step 5.1:** Modernize `index.php` hero section, service cards, testimonials, and footer with authentic Bacolod City references and dynamic category links.
- **Step 5.2:** Polish `login.php`, `register.php`, and `verify_otp.php` with split auth layout and clean numeric OTP pin inputs.
- **Step 5.3:** Execute automated end-to-end regression tests across all roles and viewports (mobile 375px & desktop 1366px).
