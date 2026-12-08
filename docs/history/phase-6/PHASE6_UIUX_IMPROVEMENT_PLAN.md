# Phase 6 — FixItPro UI/UX improvement plan

Prepared November 1, 2026, UTC+8, from [Task 6.1 evidence](PHASE6_UIUX_AUDIT.md), and updated to integrate the owner's approved Moderate Visual Redesign direction. The original audit findings, priorities, safeguards and acceptance criteria remain the foundation; the additions below extend the planned visual scope of Tasks 6.3–6.6. No fixes, mockups, design-system files or application styles were created during the audit. This subsequent plan update is documentation only and does not begin redesign implementation.

## 1. Recommended direction

Refine FixItPro as a dependable Bacolod home-service marketplace. Preserve the existing logo, safety-orange identity, slate surfaces, Inter typography and server-rendered architecture. Public pages help a person choose a service or role; role dashboards help a person see the current state and perform the next permitted action. Administrator screens prioritize context and accountable decisions over decoration.

Keep these concepts separate in wording and appearance: online presence, eligibility for a selected appointment, DSS ranking, booking acceptance, travel, arrival, active work, estimated labor cost and final billing. Public service pins must never look like live worker GPS. A ranking is an index, not a likelihood or quality guarantee. Cash payment goes directly to the worker; completed job value is not platform revenue.

Use Taskrabbit, Angi and MyKuya only as general references for discoverable services, comparison and clear marketplace workflows. No external design/assets/code were copied or fetched for this plan.

### Proposed system refinements

| Axis | Direction and concrete application |
|---|---|
| Core palette | Retain orange `#EA580C` as identity/accent; existing darker orange `#C2410C` is a candidate for accessible action surfaces. Retain light base `#F8FAFC`, white surface `#FFFFFF`, dark base `#0A0D14`, light-theme text `#0F172A`. Validate combinations rather than assuming brand colors are readable everywhere. |
| Semantic colors | Define separate text, icon, border and filled-button values for success/warning/danger. Preserve color plus status text. Existing green buttons need contrast correction; do not reuse a success badge color indiscriminately as a button background. |
| Type | Keep Inter and system fallback; use existing tokens consistently. Body 16px, ordinary support text generally 14px, compact metadata only where legible; replace 10.4px ribbon copy. Use headings to identify tasks and sections, not ornamental labels on every box. |
| Spacing | Keep 4px-based spacing and a small documented set of page/card/form gaps. Give mobile content room around sticky controls, but avoid repeated empty card padding that separates related decisions. |
| Layout | Left-align task information; preserve service comparison and current-action hierarchy. Scope tables to either a true table or a working mobile card adaptation. Give grid children a defined shrinking behavior. Avoid global minimum widths for unrelated components. |
| Components | Consolidate actual shell/navigation, action buttons, status badges, labeled inputs, field errors, empty states, dialogs, toasts, table wrappers and DSS disclosures. Refactor gradually around demonstrated defects. |
| Themes | Root-scoped semantic variables, explicit map/control treatment and themed dialogs. Check resting, focus, disabled, loading, validation and success states in both themes. |
| Motion | Use action feedback for selection/disclosure/progress. Preserve meaningful state with reduced motion; no new attention-seeking animations are needed. |

The incumbent component world is the basis for refinement. A new font, framework, rebrand, analytics module or decorative redesign is not required to correct the audit findings.

## Approved Moderate Visual Redesign

The owner has approved a **moderate visual redesign** of the existing interfaces. This permits purposeful changes to layout, grouping and hierarchy within the current product; it is not a complete redesign, rebrand, framework rewrite or authorization to change business rules. Retain the FixItPro logo and branding, orange/slate identity, Inter typography, light/dark themes and PHP/HTML/CSS/JavaScript architecture.

Improve dashboard composition, cards, buttons, spacing, typography, navigation/sidebar organization, form layouts and feedback, mobile responsiveness, accessibility, keyboard interaction, and the presentation of statuses and primary actions. Reuse the shared design system across surfaces, including the accessible action colors, adaptive cards, navigation behavior and map-theme foundations documented in the [Task 6.2 implementation report](PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md). The original token proposals above are audit-era recommendations; do not restore failing color combinations or undo evidenced shared fixes when redesigning a role surface.

### Distinct layouts within one shared system

| Surface | Task-focused hierarchy | Shared-system requirement |
|---|---|---|
| Public / account entry — 6.3 | Explain available services, make customer/worker entry clear, and guide visitors through the existing account task | Consistent navigation, service presentation, labeled forms, action hierarchy and feedback |
| Customer — 6.4 | Prioritize service discovery, upcoming bookings, clear booking status and the next permitted customer action | Consistent worker cards, DSS disclosures, map/list controls, booking summaries and form components |
| Worker — 6.5 | Prioritize current jobs, actionable requests, upcoming work, scheduling and next permitted actions; surface unresolved readiness requirements | Consistent status/action components and controls, with a work-focused layout rather than a copy of the customer dashboard |
| Administrator — 6.6 | Prioritize pending approvals, important operational issues and clear management actions using existing records | Consistent tables/cards, filters, queues and consequential dialogs, with enough context for accountable decisions |

Use existing information and supported actions to create these different hierarchies. Do not add analytics, invented urgency, fabricated counts, new eligibility rules or unsupported capabilities. Navigation may be regrouped for clarity, but every existing destination, role restriction and useful route must remain reachable. Consistent components do not require identical dashboard layouts.

### Design opportunities versus confirmed defects

The broader layout changes are **approved design opportunities**, not additional confirmed defects. Examples include reorganizing dashboard sections, reducing unnecessary nested cards, improving form grouping, summarizing completed readiness and making existing approval queues easier to scan. Record the intended user benefit and before/after evidence separately from defect resolution. The original **23 findings, UX-01 through UX-23**, their severity distribution, source/browser evidence and audit references remain unchanged. High-impact defect fixes retain priority over visual polish; source-only findings still require safe reproduction before claiming a browser-verified resolution.

### Evidence and acceptance gate for every redesigned interface

- Capture and inspect **before/after Playwright screenshots for each redesigned interface**, including relevant open menus/dialogs, validation and loading/empty/error/success states where safely reachable. Record page/route, role, viewport, theme, state and fixture context so comparisons are meaningful. Existing audit captures may support a baseline only after verifying that they match the pre-change implementation; use the Task 6.2 state for shared components already changed.
- Verify **1280px desktop, 768px tablet and 375px mobile in both light and dark themes** for every redesigned interface. Measure visible descendant bounds as well as document width; distinguish intentional table scrolling from clipped values, actions and overlays. Keep evidence in existing ignored testing-output locations and describe emulation accurately, not as physical-device testing.
- Check hierarchy and primary-action visibility, consistent component states, readable typography/spacing, measured contrast, labels, keyboard order, focus entry/return, Escape and background interaction. Preserve the shared navigation and map-theme fixes while testing role-specific layouts.
- Preserve all existing functionality and security: authentication and administrator OTP, authorization/ownership/CSRF, worker verification/private documents, booking lifecycle, pricing snapshots, DSS scoring/explanations, geofencing and authorized GPS tracking. Run applicable syntax and safe regression checks after each implementation task; visual evidence alone does not prove behavior is preserved.
- Prefer read-only inspection. When authentication, fixtures or tests write data, verify the actual isolated database identity ending in `_test` before each category of write operation. Use synthetic accounts and non-delivering mail only; never query/write the live database, reset existing test databases, expose secrets/personal data, or bypass security to reach a screenshot state.
- Each task report must map retained defect IDs and separate design opportunities to files changed, before/after evidence, test results and remaining gaps. Do not mark an implementation task complete without evidence for its scope and acceptance criteria; safely unreachable states remain explicitly unverified. This plan amendment itself changes no task to completed and authorizes no implementation in this documentation-only task.

## 2. Priorities and ownership

The audit identifies **0 Critical / 7 High / 14 Medium / 2 Low** findings. Correct the high-impact foundations before surface polish. Treat source-only findings as implementation requirements with a mandatory reproduction fixture/acceptance test, not as browser-certified failures.

| Priority | Issues | Proposed owner task | Intended outcome |
|---|---|---|---|
| First | UX-01, UX-06, shared part of UX-14/15 | 6.2 | Readable actions, working mobile adaptive-card foundation, coherent shell/theme behavior |
| High | UX-04; UX-10/11/16 | 6.3 | Keyboard-operable role selection, truthful registration/help, visible legal headings |
| High | UX-03, UX-05; UX-08/09/17/21, customer chat part of UX-12 | 6.4 | Reliable discovery, preserved future-worker intent, accessible review and coherent booking presentation |
| High | UX-02; UX-13/18/22/23, worker chat part of UX-12 | 6.5 | Usable calendar, clear worker state/settings and travel-start action |
| High | UX-07; admin UX-01/13/19/20 | 6.6 | Accessible billing dialog, usable management controls and accurate administrative language |
| Cross-role gate | UX-04/05/06/07/12/13/14 and responsive findings | 6.7 | Keyboard, labels, focus, contrast and mobile regressions verified across roles |
| Final | Performance risks/opportunities and complete regression matrix | 6.8 | Measured improvements only, evidence of no workflow regressions |

The ownership table retains the original defect priorities. Tasks 6.3–6.6 additionally own the approved visual opportunities for their respective surfaces, subject to the common evidence gate above. Tasks 6.2, 6.7 and 6.8 remain shared-foundation, cross-role verification and final regression/performance work respectively; they are not replaced by the redesign direction.

## 3. Customer improvements

1. Repair mobile history cards without changing booking actions, ownership, cancellation/rescheduling eligibility or recorded amounts (UX-01).
2. Make map sizing and popup pan stable when switching views and crossing responsive widths. Test coincident pins, marker keyboard activation, popup bounds and legend overlap; preserve saved public service locations and authorized live tracking separation (UX-03/15).
3. Preserve preselected future-worker intent. Explain an unavailable current date and provide a clear schedule choice; never show a selected worker as reserved before server checks. Make every banner action fit at 375px (UX-08/09).
4. Reconcile the protected two-step requirement with the three-step implementation before editing. Prefer two clear task stages with review integrated where approved, retaining all validation, estimate inspection, explicit confirmation and double confirmation required by the project. Do not remove review merely to reduce a counter (UX-17).
5. Keep the existing DSS disclosure behavior and factual explanations. Correct the ribbon's clipping and size rather than shortening away important rating/distance/availability caveats (UX-21).
6. Make the eligible review groups named, focus-visible and operable with native controls; create a safe isolated fixture for an unreviewed completed booking only when implementation testing is approved (UX-05).
7. Label chat and turn quick replies into real controls while preserving explicit sending, pending-message identity and draft safety (UX-12).

Cost-estimate review must continue to show selected duration, worker hourly rate, configured minimum and excluded materials/additional costs separately from final billing. Preserve all booking-time snapshots and server calculations. Never introduce a universal two-hour minimum.

## 4. Worker improvements

1. Repair calendar grid/toolbar containment and choose a usable mobile view arrangement; leave weekly-hour rules and accepted-job reservations intact (UX-02).
2. Keep the readiness checklist authoritative and actionable. Consider an expandable completed summary to expose current bookings sooner, while always surfacing unfinished requirements. This is an opportunity rather than an extra confirmed defect.
3. Match upload guidance to the existing 5MB validator and explain submitted/pending/rejected/approved states without adding certification requirements (UX-10).
4. Name the availability-note control and distinguish its descriptive public copy from actual schedule availability. Keep offline advance-booking explanations accurate (UX-13).
5. Replace empty rating averages with a no-review state. Reduce ordinary profile decisions by removing the compatibility-only radius from the normal task, without deleting its data or changing eligibility (UX-18/22).
6. Use “Start travel” for the first travel action and retain the scheduled-date explanation, double confirmation, privacy implications and all arrival gates (UX-23).
7. Apply chat semantic fixes to the worker conversation as well as the customer conversation (UX-12).

## 5. Administrator improvements

1. Repair adaptive user cards, label searches/filters and maintain understandable pagination. Keep genuinely two-dimensional tables scrollable with an obvious affordance and important identity/status/action columns prioritized (UX-01/13).
2. Give the overtime dialog a complete accessible modal contract, associated fields, clear close action and short-screen scrolling. Do not change its pricing defaults, final approval checks or business rules without separate approval (UX-07).
3. Preserve worker identity/certification/portfolio approval and complaint auditability. Use specific themed double confirmations for important review moderation instead of the single native confirmation (UX-20).
4. Describe the existing sum as completed job value, with direct-cash context. Do not create new financial or predictive analytics (UX-19).

## 6. Implementation sequence and acceptance criteria

### Task 6.2 — Shared foundations and immediate responsive repairs

Scope: UX-01 foundation, UX-06, shared UX-14/15; narrowly scoped tokens/components. Begin with the mobile card minimum-width conflict because later role work depends on it. Document the system only when implementation is authorized; do not repair unrelated configuration drift.

Acceptance:

- At 375px, adaptive history/user cards have no off-card values/actions or required sideways navigation; test long synthetic names/statuses. True tables retain intentional, contained scrolling.
- Normal-sized action/link text meets 4.5:1, large text 3:1, and meaningful control boundaries/focus meet applicable contrast criteria in both themes. Calculate gradients and all states, not token names alone.
- Theme toggle changes the actual root and all shared surfaces consistently; body/root map-selector mismatch is gone.
- Mobile navigation has an explicit disclosure/modal model, correct expanded state, logical focus, background behavior, Escape and focus restoration.
- No booking, location, ranking, pricing, authentication or notification logic changes. Run applicable existing frontend checks and render all three role shells at 1280/768/375px.

Carry-forward verification: use the linked Task 6.2 implementation evidence as the shared-component baseline during Tasks 6.3–6.8. Retain all criteria above and recheck affected shared components across roles when a later layout change touches them; this planning update does not independently re-certify or reopen completed implementation.

### Task 6.3 — Public pages, account entry and trustworthy copy

Scope: UX-04/10/11/16, extended with moderate layout improvements to the homepage and service presentation, login and registration, customer/worker role selection, password recovery and related account-entry pages, public navigation and responsive layouts. Preserve all existing authentication, verification and administrator OTP requirements.

Acceptance:

- Keyboard-only visitor can choose either registration role, perceive selection and submit the same role value; test direct customer and worker entry URLs.
- Displayed upload limit matches the existing server limit; boundary file tests use isolated synthetic fixtures and no real documents/mail.
- Adoption, background-check and encryption claims are removed or supported by owner-supplied evidence; access-control descriptions remain factual.
- Privacy/Terms headings and anchor targets clear the fixed navigation at all audited widths and text zoom.
- Required/invalid form states preserve entered safe values and identify the field/action needed. Sign-in, normal verification and administrator OTP requirements remain distinct.

Additional visual acceptance:

- Homepage/service grouping makes supported services and existing entry actions easy to identify without adding unsupported trust claims or changing service categories. Preserve the logo, orange/slate identity and Inter.
- Login, registration, role selection and recovery pages use coherent form widths, field grouping, labels, helper/error feedback and primary/secondary action hierarchy. Preserve submitted values, validation, recovery behavior and authentication destinations.
- Public navigation and responsive layouts keep all existing destinations reachable, retain the Task 6.2 disclosure/focus behavior and clear fixed navigation around page headings.
- Apply the common before/after Playwright evidence gate to each redesigned public/account interface at 1280/768/375px in both themes, including safely reachable form-error and menu states. Record any account-entry or OTP state that cannot be safely exercised rather than claiming it passed.

### Task 6.4 — Customer discovery, booking, history and reviews

Scope: customer UX-01, UX-03/05/08/09/12/17/21 and map theme integration, extended with moderate layout improvements to the customer dashboard, service discovery/search, worker recommendation cards and DSS explanations, map/list presentation, booking interface/estimates/confirmation, booking history/tracking, customer chat, reviews and profile. Prioritize discovery, upcoming bookings and clear booking status. Visual approval does not resolve UX-17's two-step/three-step discrepancy or authorize a step-count change without the existing presentation agreement.

Acceptance:

- Owner-approved two-step presentation is reconciled with current three-step source; mandatory fields, explicit estimate review and existing confirmations remain. No silent workflow expansion or business-rule edits.
- Direct profile → booking retains future-worker intent or supplies clear recovery guidance. Test evening/no-today-slot, offline advance, changed service, invalid/stale preselection and browser back navigation.
- Worker cards, selected banner, score ribbon and all CTAs fit at 375px; disclosure stays inside card, opens by keyboard, exposes state and closes with focus return.
- Map popups remain within map bounds after Split/List/Map transitions, keyboard marker activation, coincident pins, resize 1280→375→1280 and settled animation. Controls/legend never hide essential popup actions.
- Review groups expose criterion and each numeric value, checked state and visible focus; keyboard and pointer produce the same preview and permitted submit state.
- Chat chips are buttons and composer has a durable label; drafts/idempotency and explicit send remain intact.
- Compare before/after API worker IDs/order/scores and pricing snapshots using existing safe regressions. Invalid/unavailable appointments remain rejected. No test booking is written outside a verified `_test` target.

Additional visual acceptance:

- The customer dashboard makes service discovery and upcoming/current bookings easy to find, showing authoritative status and the next permitted action together. Empty bookings and unavailable results provide clear existing recovery paths without implying availability or a reservation.
- Discovery/search, worker cards, DSS disclosures and map/list controls share consistent spacing, typography and action hierarchy. Keep score explanations and location uncertainty readable; preserve ranking order and the distinction between saved public pins and live GPS.
- Booking details, estimates and confirmation present selected duration, agreed rate, configured minimum and estimated versus final cost clearly. History/tracking organize status and permitted actions without hiding cancellation/rescheduling explanations or changing lifecycle gates.
- Chat, review and profile layouts use shared forms and feedback while preserving drafts, explicit send, review eligibility and existing account functions. Implement the existing review/chat accessibility criteria alongside layout work.
- Apply the common before/after Playwright evidence gate to each redesigned customer interface at 1280/768/375px in both themes, including populated/empty discovery, upcoming bookings, relevant tracking states and safely reachable validation/confirmation states.

### Task 6.5 — Worker operation and schedule usability

Scope: UX-02/13/18/22/23; worker chat semantics and optional completed-readiness summary, extended with moderate layout improvements to the worker dashboard, incoming booking requests, active/upcoming jobs, availability controls, calendar/schedule, readiness/verification, and worker profile/services/pricing/portfolio. Prioritize current jobs, actionable requests, scheduling and next permitted actions.

Acceptance:

- At 375px, all seven calendar days and view/navigation controls are usable without clipping. Verify pointer, keyboard, month/list view, long event titles and weekly-hour editing in both themes and at 768px.
- Public availability note is labeled and never replaces actual weekly hours or biography. Online/offline presence does not promise immediate eligibility.
- No-review state is explicit without modifying rating data. Compatibility radius removal does not change stored compatibility values, citywide discovery or booking eligibility.
- An unstarted accepted job says Start travel; an existing session uses accurate continuation language. Future-date control stays disabled with a visible explanation; pending manual arrival and unavailable Start Work explain why.
- Safely verify request, travel, independent arrival, start and completion states using approved isolated fixtures; preserve double confirmations, proof handling and billing snapshots.

Additional visual acceptance:

- Worker dashboard hierarchy distinguishes current work, actionable requests and upcoming appointments. Each job groups its actual status, timing, relevant customer communication and next permitted action; disabled actions retain visible explanations.
- Availability and calendar controls distinguish online presence, advance-booking settings and actual scheduled hours. Responsive arrangements must not alter saved availability, booking overlap rules, request expiry or scheduled-travel restrictions.
- Readiness and verification show unresolved requirements prominently; any compact completed summary retains its details and links. Document/certification and portfolio submission states remain clear, with private delivery and administrator approval requirements intact.
- Profile, service and pricing forms group related decisions, preserve existing values/validation and keep worker-configured hourly/minimum terms understandable. Portfolio organization retains approval status and existing management actions; no new requirements or analytics are introduced.
- Apply the common before/after Playwright evidence gate to each redesigned worker interface at 1280/768/375px in both themes. Include request/active/upcoming/empty presentations and relevant readiness, verification and calendar states using safe fixtures; explicitly record lifecycle states not executed.

### Task 6.6 — Administrator management and consequential dialogs

Scope: UX-07/13/19/20 and administrator UX-01 integration, extended with moderate layout improvements to the administrator dashboard, user/worker management, verification and portfolio approval queues, booking supervision, complaints/moderation, tables, filters, dialogs and navigation. Prioritize pending approvals, important operational issues and clear management actions using existing records.

Acceptance:

- User filters and moderation search have associated labels, retain active filter context and work with pagination. Mobile adaptive cards keep all actions visible.
- Overtime dialog announces its purpose, starts focus inside, contains Tab/Shift+Tab, closes with Escape/explicit cancel, restores focus and scrolls on a short mobile viewport. Every field has a meaningful label. Finalizing remains server-authorized and auditable.
- Important review/verification/account decisions retain required double confirmation; cancellation at either stage performs no write.
- Existing job-value metric describes actual completed records and direct-cash limits; no new analytics or revenue claims.
- Verify synthetic pending/rejected/approved document and complaint states without exposing private upload URLs, real records or bypassing ownership/role checks.

Additional visual acceptance:

- The administrator dashboard organizes existing pending approvals and operational exceptions into clear, actionable sections with links to the relevant management context. Do not invent severity, add predictive/descriptive analytics or misrepresent completed job value as platform revenue.
- User/worker management, verification/portfolio queues and complaints/moderation consistently group identity, submission/status context and permitted actions. Existing search/filter/pagination behavior and account/approval auditability remain intact.
- Booking supervision and consequential dialogs expose the information needed for a decision before the action. Preserve double confirmations, cancellation paths, exceptional billing/arrival rules, server authorization and audit records.
- Tables retain relationships where local scrolling is intentional; adaptive cards keep necessary values/actions visible. Reorganized sidebar/navigation preserves every role-authorized destination and the shared focus/background model.
- Apply the common before/after Playwright evidence gate to each redesigned administrator interface at 1280/768/375px in both themes, including safely reachable queue, filter, empty, validation and dialog states. Do not finalize consequential actions merely to obtain screenshots; use approved isolated tests when those transitions require verification.

### Task 6.7 — Cross-role accessibility and responsive verification

Scope: close accessibility gaps in the implemented surfaces, not an excuse to defer known High findings until this task.

Acceptance:

- Complete representative keyboard journeys for customer booking/review/chat, worker request/schedule/travel and administrator moderation/billing. No unnamed essential controls, invisible focus or focus behind modal overlays.
- Verify status changes/errors via suitable semantics/live feedback, preserve understandable loading/empty/error/success recovery, and do not rely on color alone.
- Test 375px, 768px and 1280px; add 320px and 200% text/zoom where practical. Measure descendant bounds and intentional scrollers, not just document scroll width.
- Inspect both themes, reduced motion, long synthetic content, sticky headers/bottom bars/dialogs and form focus. Design for generous touch targets; distinguish the 44px target from WCAG minimum/spacing exceptions.
- Use an available screen reader when practical and document its actual scope. Do not claim WCAG conformance from a screenshot/automated scan alone. No unapproved package installation.

- Review the redesigns together against the shared system: cards, buttons, typography, spacing, form feedback, statuses, themes and navigation should be consistent while customer, worker and administrator layouts retain their distinct task priorities.
- Verify the per-interface before/after evidence required by Tasks 6.3–6.6 covers desktop, tablet and mobile in both themes, not only one representative dashboard per role. Recheck Task 6.2 contrast, card containment, drawer stacking/focus and root-scoped map behavior after layout changes.

### Task 6.8 — Measured visual performance and final regression

Scope: profile demonstrated delays and finish verification; no new frameworks, WebSockets, workers, analytics or speculative optimization.

Acceptance:

- Establish a reproducible baseline: test browser, hardware/emulation, cache state, network/CPU settings, routes, external resource behavior and relevant paint/layout metrics. Mark lab versus production evidence accurately.
- Investigate map initialization, external font/library blocking, image dimensions/weight, polling and duplicate CSS only when the measurements or visible failure justify work.
- Keep pages useful during loading/failure, preserve drafts/feedback, avoid layout shifts around maps/cards/CTAs, and verify reduced-motion alternatives.
- Re-run relevant protected Phase 1–5 regressions after implementation under verified isolated database identities. Synthetic mail only; never reset existing test databases.
- Capture/review the complete role × viewport × theme matrix plus targeted states. Record before/after evidence and unresolved gaps, run diff/syntax checks appropriate to actual code changes, and stop for owner review without committing/pushing automatically.

- Consolidate per-interface before/after Playwright evidence from the moderate redesign, including the 1280/768/375px light/dark matrix and changed interaction states. Confirm that improvements to hierarchy and consistency did not introduce clipping, hidden actions, theme regressions or measurable loading/layout-shift regressions.
- Preserve traceability for all 23 original audit IDs separately from approved design opportunities. Final status must cite implementation and verification evidence, retain unresolved/unverified scenarios and avoid closing a task solely because its visual changes were made.

## 7. Risks and constraints to carry into implementation

| Risk | Required protection |
|---|---|
| Broad CSS selector changes affect multiple routes, FullCalendar and Leaflet | Scope repairs; render every dependent role, table and map state |
| Simplifying booking changes validation or reserved duration | Agree presentation first; preserve AppointmentValidator/BookingService, snapshots and selected-duration semantics |
| Retaining a selected worker implies availability | Mark intent as unconfirmed; rerun existing eligibility; do not force a worker into the ranked eligible list |
| Theme or badge changes misstate status | Preserve authoritative lifecycle states and distinguish acceptance from travel/GPS |
| Client dialog refactor weakens authorization/confirmation | Keep role/ownership/CSRF checks and server transactions; verify cancelling each confirmation has no effect |
| Upload help fix expands security policy | Change instructions to existing policy; do not change MIME, size, private delivery or document approval rules |
| Better calendar layout changes appointment rules | Preserve listed start slots, weekly working hours, overlap checks and Asia/Manila dates |
| Visual optimization harms messaging/tracking | Retain bounded polling, authorized tracking windows, draft safety and idempotency |
| Synthetic evidence appears real | Label test/demo activity and exclude real personal documents/locations, credentials and OTPs |

Preserve all current uncommitted work and the disabled Impeccable hooks. No live database queries/writes, schema changes, DSS weight/scoring changes, geofence edits, pricing changes, auth bypasses, real emails, new dependencies, commits, pushes or destructive cleanup are part of this plan.

## 8. Recommended next action

Review this integrated plan and the [Task 6.2 implementation evidence](PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md), then authorize the next implementation task separately. Retain the shared mobile-card, contrast, navigation and map-theme foundations while proceeding through public, customer, worker and administrator surfaces, followed by Tasks 6.7 and 6.8. Resolve the two-step versus three-step discrepancy before Task 6.4 implementation.

**The approved Moderate Visual Redesign direction is integrated into the existing Phase 6 plan. This update performs no implementation and marks no additional implementation task complete.** Task 6.1 remains the original audit with documented testing limits; Task 6.2 has its own implementation report and evidence. Tasks 6.3–6.8 require their respective scoped work and acceptance evidence. Stop after this documentation update.
