# FixItPro

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Customers (Service Seekers) and Skilled Workers (Service Providers) are equal primary audiences; Administrators support platform operations, verification, and dispute/accountability oversight.

- **Customers (Service Seekers):** Need to discover eligible skilled workers in Bacolod City, compare 25 current specific services across 8 categories, submit guided 3-stage quotation requests, review itemized fixed-price quotations and revisions, track authorized arrival/travel, confirm work completion and cash payment, communicate via booking chat, and submit dual-blind reviews.
- **Skilled Workers (Service Providers):** Need to complete identity verification and statutory/technical trade credential submissions, apply for and activate specific services with starting prices, manage weekly schedules and online/advance-booking availability, respond to quotation requests and on-site variations, execute the 5-step job lifecycle (Quotation, Travel & Arrival, Safety Check, Work & Completion, Cash & Review), and track earnings/reports.
- **Administrators:** Need to review worker identity, credential, and specific-service qualification queues, monitor bookings, manage service categories and reference pricing, resolve complaints, review reports, accountability incidents, disputed cash settlements, and account deletion requests with full audit logging.

## Product Purpose

FixItPro is a web-based, mobile-responsive home repair and skilled-service marketplace serving Bacolod City, Philippines (61 barangays, citywide worker coverage). Successful use means an eligible worker and customer can move from service discovery to a valid appointment, transparent itemized fixed-price agreement, verified arrival, and authorized service completion with clear next actions, agreed pricing snapshots, and protected personal data.

The workspace directory is `Skilledworkers2-backup-20261122` (originating from `Skilledworkers2`); the product name is FixItPro.

## Product Mechanism

Citywide service eligibility and a Decision Support System (DSS) help customers compare eligible workers. Mandatory eligibility checks — verified active account, active approved/activated specific service(s), credential/expiry validity, authoritative Bacolod City boundary coverage, and schedule/lead-time availability — run before recommendation scoring. Scores assist customer choice; they are not probabilities, guarantees, or promises that every slot is available.

- **DSS Ranking & Transparency:** Preserves approved weights (**rating 40%**, **distance 40%**, **availability 20%**), Bayesian rating adjustment, Haversine straight-line distance from saved public service-area pins, Candidate A time-aware availability, and full-precision sorting. Offline workers who opt into advance booking remain eligible for future appointments.
- **Guided Specific-Service Quotation Flow:** Customers complete a 3-stage guided flow (`1. Services & Worker` → `2. Details & Location` → `3. Review & Submit`) across the 8 canonical categories and 25 currently bookable catalog services. Retired catalog records remain for historical bookings and existing requests. Workers respond with itemized labor and materials quotations (with optional revisions or on-site variations requiring mutual approval). Legacy hourly booking records remain supported in read-only/historical views where applicable.
- **Flexible Scheduling with Mutual Confirmation (Panel-Required):** Customers may request a specific date and time, a date with a morning/afternoon/anytime preference, or the next available appointment. Preferences and suggested times are not reservations. Workers manage recurring hours and date-specific unavailability; feasible suggestions account for duration, confirmed appointments, and travel buffers. Only a mutually accepted, server-validated quotation or replacement appointment reserves the time. Either party may initiate rescheduling; the original confirmed appointment and agreed pricing remain effective until the replacement is explicitly accepted by both parties.
- **Hybrid Quotation Model:** For `Job` services, each labor line is Fixed Price automatically with no redundant method selector. For `Visit`, `Point`, `Fixture`, `sqm`, `Item`, and `Unit` services, the Worker chooses Unit-Based Pricing or Fixed Price per labor line; the Customer explicitly accepts or rejects the immutable quotation version. Fixed-price scope is required and snapshots requested and confirmed quantities, included work, limitations, and the agreed deliverable. A fixed amount is charged once; a measurement such as 25 sqm is retained as scope and is not multiplied into that amount. Unit-based labor is the confirmed quantity multiplied by its unit rate. Materials remain separately itemized and quantity-priced.
- **Quotation Transparency & Revisions:** Each version shows its quotation reference, service scope, pricing method, requested and confirmed quantities, included work and limitations, labor and material lines and subtotals, total, proposed appointment, and expiration. A revision compares its original approved amount with proposed scope changes, reason, labor/material deltas, net adjustment, and revised total. The accepted agreement and reservation remain effective until the Customer explicitly accepts the revision; additional work and charges are never automatic. Settlement remains direct cash to the Worker.
- **Conditional Settlement:** When a Worker submits a completion report and the Customer independently confirms that every agreed service and quantity is complete, FixItPro automatically establishes an approved settlement at the latest accepted quotation total if no pending revision, unresolved adjustment, or relevant dispute remains. The itemized labor and material snapshot and settlement record are preserved, and both parties proceed directly to independent cash acknowledgment. Partial quantities, incomplete fixed-price work, material adjustments, emergency withdrawals, and disputed amounts continue through the existing mutually approved settlement process; fixed-price labor is never prorated automatically.
- **Qualification & Eligibility Policy:** Across the 25 current services, the owner-approved distribution is **6** `practical_experience` services and **19** `technical_competency` services. Qualification architecture, reusable verified credentials, expiry checks, and administrator approval for each service remain in force. Plumbing, Electrical, and Refrigeration & Air Conditioning services require relevant TESDA trade competency; applicable statutory authorization, supervision, and permits remain separate job-specific requirements. Workers receive qualification guidance and submit supporting documents and evidence summaries independently for each selected service; evidence is not automatically shared across a batch. Historical approvals remain on their original service records; a versioned mapping may preserve an approval only when existing verified evidence demonstrably covers the complete current scope. Consolidated scopes without complete evidence, expanded scopes, and new competencies require administrator review. Mapped worker starting prices remain inactive proposals until workers confirm them, and no pricing unit is silently converted.

No market-leadership, customer-volume, or service-quality claims are implied or fabricated.

## Operating Context

- **Architecture:** Server-rendered PHP (`8.0+`) with vanilla JavaScript/AJAX enhancements, MariaDB/MySQL, Leaflet (`assets/vendor/leaflet/`), and browser geolocation; developed locally on XAMPP and backed by `db/install.sql`. Retain the existing PHP/MySQL architecture without framework migration.
- **Primary Workflows:**
  - *Customer:* Registration & email OTP verification → saved Bacolod address & declarations (`customer/profile.php`) → Customer Home (`customer/dashboard.php`) & 3-stage discovery (`customer/discover.php`) → quotation comparison & acceptance (`quotation_requests.php`) → live arrival/travel tracking & mutual safety/completion/cash acknowledgment (`customer/tracking.php`) → 7-day dual-blind review (`customer/reviews.php`) & history (`customer/history.php`).
  - *Worker:* Registration with government ID + selfie capture & automated pre-check → email OTP verification → profile, service pin & credentials (`worker/profile.php`, `worker/verification.php`) → specific-service applications (`worker/profile.php?specific_services=1`) → schedule & availability (`worker/calendar.php`) → active job lifecycle & dispatch (`worker/dashboard.php`, `quotation_requests.php`) → earnings & reviews (`worker/reports.php`).
  - *Administrator:* Mandatory login OTP → operational overview & needs-attention queue (`admin/dashboard.php`) → worker identity, credential, portfolio & specific-service review (`admin/verifications.php`) → booking monitor (`admin/bookings.php`), people (`admin/users.php`), categories/reference prices (`admin/categories.php`), complaints/accountability/settlements (`admin/complaints.php`), and account deletion requests (`admin/account_deletion_requests.php`).
- **Locale & Payment Rules:** All schedules, travel-day gates, and deadlines are enforced in `Asia/Manila`. Monetary amounts render in Philippine pesos (`₱`) with `tabular-nums` alignment. Payment is cash directly to the worker upon completion, recorded via mutual cash payment acknowledgment; no online payment gateway or platform service fee exists.
- **Navigation Principles:** Role-grouped persistent left sidebar (`240px` on desktop) paired with progressive shell navigation (`assets/js/shell_navigation.js`) for compatible pages, collapsing below `992px` into a slide-over drawer and mobile bottom navigation bar (`includes/footer.php`). Customer Home leads with the active booking decision, category strip, and recent bookings; Worker Home leads with availability and the active job; Admin Overview links each queue directly to its review route.
  - **Dedicated Chat Navigation (Confirmed Requirement):** Customer–worker **Chat** must be a dedicated, clearly visible sidebar navigation item for **both Customer and Worker** roles, with accessible mobile navigation (bottom bar / mobile drawer), rather than being hidden exclusively inside Bookings, Requests, or booking details. Administrators do not have a customer–worker chat inbox.
- **Customer–Worker Chat & Conversation Experience:**
  - *Implemented Conversation Experience:* Conversation view (`/chat.php` with multi-booking inbox and `/chat.php?booking_id=<id>` or `?modal=1`), JSON polling/send/read API (`/api/chat.php`, `includes/messaging.php`), `sessionStorage` draft persistence, idempotent `request_id` delivery, quick-reply chips, `type='message'` notifications, per-message `read_at` tracking, and dedicated Customer/Worker Chat navigation with live unread badges in `includes/sidebar.php` and `includes/footer.php` are implemented.
  - *Required Conversation Experience:* Conversations remain scoped to a specific booking (`booking_id`), displaying booking context (booking `#`, service scope, counterparty name/role) and supporting unread indicators backed by real unread message/notification state.
  - *Authorized Participants & Privacy:* Strictly restricted to the booking's active `customer_id` and `worker_id` (server-enforced on page, `fetch`, and `send`); non-participants and administrators cannot read private booking messages, and private GPS/identity documents stay out of chat.
  - *Workflow Separation:* Chat supports day-of coordination only. Official **quotation** (offers, revisions, acceptance, rejection, withdrawal), **scheduling/rescheduling**, **travel & arrival verification**, **work completion**, **accountability/settlement**, and **cash payment acknowledgment** workflows remain separate, server-enforced system actions — chat messages never trigger or replace official state transitions.

## Capabilities and Constraints

- Preserve server-side authentication, active-account checks, role/ownership authorization, shared CSRF validation, prepared SQL, and distinct customer/worker/admin permissions (including mandatory admin login OTP and no silent worker Google OAuth).
- Enforce the authoritative Bacolod City boundary/geofence (`assets/data/bacolod-boundary.geojson`, `includes/service_area.php`) and citywide coverage; never restore barangay-only or arbitrary radius restrictions.
- Keep worker public saved service-area pins (`worker_profiles.service_lat`/`service_lng`), private device GPS, and booking-authorized travel coordinates strictly separated. Discovery maps use public pins with worker avatars/icons in orange markers and blue customer comparison pins (never numbered worker markers or raw home coordinates). Live travel tracking activates only after authorized travel start on the scheduled work day and stops when authorization ends.
- Serve private identity documents, trade credentials, resumes, completion proofs, and dispute evidence solely through access-checked routes (`api/serve_document.php`).
- Preserve `skilledworkers` (live) and `skilledworker_backupdb` (dev) protection: automated database-writing tests must target an authorized isolated `_test` database (`skilledworker_backupdb_test` on port `3307`) using synthetic data only.

## Brand Commitments & Visual Personality

- **Identity:** Retain the FixItPro name, existing logo (`assets/uploads/FixitProLogo-removebg-preview.png`), and orange/slate palette (`#EA580C` / `#C2410C` Burnt/Deep Tangerine paired with clean slate surfaces) across light and dark themes.
- **Visual Personality:** Calm, trustworthy, operational clarity — drawing usability inspiration from **Linear** (crisp navigation and scannable statuses), **Taskrabbit** (clear service-to-worker matching), **Airbnb** (split map/card comparison), and **Jobber** (itemized quotations and job-lifecycle tracking).
- **Surface Discipline:** Solid flat colors only — zero gradients, zero glassmorphism, zero neon glows, and zero pure black (`#000000`). Use `DESIGN.md` as the authoritative visual token and component specification.
- **Copy & Tone:** Grounded, transparent explanations tied to actual account, eligibility, pricing, and booking states; progressive disclosure for secondary/dispute controls.

## Evidence on Hand

- [DESIGN.md](DESIGN.md): Unified visual system governing colors, typography (Wix Madefor Display, Instrument Sans, and Source Code Pro), surfaces, components, and motion.
- [GEMINI.md](GEMINI.md), [AGENTS.md](AGENTS.md), and [SYSTEM AGENTS.md](SYSTEM%20AGENTS.md): Project safety, testing, database isolation, and business-rule constraints.
- [db/install.sql](db/install.sql): Canonical fresh-install schema.
- `tests/output/ia-prototypes/index.html` and `tests/test_*.php`: Reviewed UI prototypes and automated regression/integration suites.
- [README.md](README.md): Local XAMPP setup and operational notes. All demo/seed records are synthetic and must not be represented as production metrics or testimonials.
- [chat.php](chat.php), [api/chat.php](api/chat.php), [includes/messaging.php](includes/messaging.php), and [assets/js/chat.js](assets/js/chat.js): Booking-scoped messaging, multi-booking conversation inbox, per-message `read_at` tracking, and dedicated Customer/Worker sidebar/mobile Chat navigation with unread badges.

## Product Principles

1. **Equal Clarity for Both Sides:** Give customers and skilled workers first-class, purpose-built workflows while keeping administrative oversight auditable.
2. **State & Action Transparency:** Always surface the current lifecycle state and next permitted action without weakening server-enforced rules.
3. **Strict Boundary Separation:** Keep presence vs. advance-booking eligibility, recommendation score vs. guarantee, and public service pins vs. live travel GPS unambiguously distinct.
4. **Honest Pricing & Mutual Confirmation:** Preserve agreed quotation/snapshot pricing and require explicit mutual confirmation for arrival, variations, completion, and cash acknowledgment.
5. **Privacy & Safety by Default:** Protect identity documents, resumes, and home coordinates under strict server-side authorization.

## Accessibility & Inclusion

- Preserve keyboard-operable controls, visible `:focus-visible` focus rings, accessible `<dialog>` modals and `<details>` disclosures, `aria-live` status regions, and `4.5:1+` text contrast across both light and dark themes.
- Pair status badges with text/icon labels — never rely on color alone to communicate state or required actions.
- Respect `@media (prefers-reduced-motion: reduce)` across transitions and modal animations.
- Current UI language is English; formal WCAG conformance certification and multi-language localization remain open product decisions.

## Mobile-First Constraints

- **Web Delivery:** Mobile-responsive web application verified at `375px` (mobile), `768px` (tablet), and `1280px` (desktop) — not a native mobile app.
- **Touch & Viewport Ergonomics:** Single-column collapse below `768px`, zero horizontal overflow (`overflow-x: clip`), `16px` minimum input font size on coarse-pointer (`@media (pointer: coarse)`) devices to prevent auto-zoom, `touch-action: manipulation`, safe-area inset padding (`env(safe-area-inset-*)`), and `:hover` lifts gated inside `@media (hover: hover) and (pointer: fine)` to eliminate sticky touch hover states.
- **Network & Hardware Constraints:** Device geolocation for travel/arrival requires HTTPS (or trusted localhost) in production, with manual arrival confirmation fallback when GPS is unavailable.
