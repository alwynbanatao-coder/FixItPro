# FixItPro UI/UX audit and approval plan

Date: 2026-11-03. Approved by owner on 2026-11-04; implementation and verification are recorded in UI_UX_IMPLEMENTATION_REPORT.md. The findings below preserve the audit baseline.

Method: independent design assessment A (/root/ui_design_audit) and technical assessment B (/root/ui_technical_audit), synthesized with current user screenshots and source inspection. Representative scope: landing, login, registration, customer discovery/booking/dashboard/tracking, worker dashboard/profile/onboarding, and admin dashboard/bookings/navigation. Scores are provisional expert assessments, not user testing or accessibility certification.

## Verdict

The product has a coherent orange/slate identity and useful booking safeguards. Its biggest weakness is priority: setup, map details, filters and technical explanations compete with the action users need next. Improve workflow clarity and shared controls before decorative polish. Preserve the owner-approved orange authentication panel even where older design documentation contradicts that preference.

## Design health

| Heuristic | Score /4 | Main observation |
|---|---:|---|
| System status | 3 | Good steps and lifecycle notices; current work loses prominence |
| Real-world language | 2 | DSS, ranking and geofencing terminology need optional explanations |
| Control and freedom | 3 | Back/change controls exist; filter reset has limited scope |
| Consistency | 2 | Shared tokens but uneven density and component usage |
| Error prevention | 3 | Constrained appointments, estimates and explicit review |
| Recognition over recall | 3 | Selected booking context is visible |
| Efficiency | 2 | Completed setup repeatedly precedes active work |
| Minimalism and hierarchy | 2 | Map/filter/checklist content competes for attention |
| Error recovery | 2 | Empty results and load failures lack direct recovery |
| Help | 2 | Useful domain help, but practical guidance is uneven |
| Total | 24/40 | Acceptable foundation; significant usability work |

## Technical health

| Dimension | Score /4 | Evidence |
|---|---:|---|
| Accessibility | 2 | Button contrast, keyboard activation and dialog focus gaps |
| Performance | 2 | Duplicate shared script inclusion; runtime measurements still needed |
| Theming | 2 | Tokens exist; hard-coded styles and contrast exceptions remain |
| Responsive | 2 | Breakpoints exist; long onboarding and small milestone text |
| Implementation integrity | 2 | Repeated one-off styles; design documentation and code drift |
| Total | 10/20 | Significant work; provisional source-led assessment |

## Verified priority findings

1. **P1: Map coverage is misleading.** Current user screenshot and assets/js/service_area.js show coverage that includes coastal waters and/or land beyond the city. A circle cannot follow the coastline. Replace only the display overlay with a sourced land footprint, fitted to the city. Preserve the authoritative booking predicate until a separate, tested eligibility change is justified. Existing downloads did not produce usable coastline geometry: this correction is not complete.
2. **P1: Search recovery can leave customers stuck.** assets/js/booking.js:1170 resets category and slot but retains date. Its failure handler around :1524 asks users to retry without an adjacent retry action. Offer Change date/time, clearly scoped Clear filters, and Retry search according to actual state; preserve selections on request failure.
3. **P1: Completed onboarding buries active worker jobs.** worker/dashboard.php:221 renders seven setup items before the active job even when ready. Show the active job and next permitted action first, collapse completed setup, and expand incomplete requirements on demand. The older ready-state mobile fixture is roughly 1,150px tall; current source retains that structure.
4. **P1: Small button labels lack sufficient contrast.** assets/css/main.css primary white/orange pairing is approximately 3.56:1; secondary white/green is 2.54:1 in dark and 3.77:1 in light. Default 14px text needs 4.5:1. Introduce accessible action shades while retaining the recognizable brand orange for appropriate accents.
5. **P1: Custom controls lack complete keyboard behavior.** customer/book.php:431 upload div has tabindex and role=button but no Enter/Space activation. worker/profile.php:340 clickable portfolio image similarly needs a native interactive control. admin/bookings.php:227 billing overlay lacks dialog semantics and focus handling; labels around :255/:261/:266 need associations. Use native controls or a complete accessible dialog pattern.
6. **P2: Excessive and inconsistent information density.** customer/book.php:248–333 combines service/date/time, three views, map, sort and ranking information. Prioritize search inputs and results; demote map and ranking details. Tracking milestones around customer/tracking.php:142 shrink to approximately 10px on mobile. Improve readable metadata and stable toast placement.
7. **P2: Public copy creates avoidable uncertainty.** index.php:231 equates no online workers with checking back later, although advance booking can remain available. :306/:311 emphasize implementation terms; :324 implies established customer trust without supplied evidence. Use practical service language, optional ranking explanation and a valid appointment-search path.
8. **P2: Shared implementation repeats avoidable work.** SweetAlert is included in includes/header.php:132 and includes/footer.php:145. Consolidate to one inclusion; measure asset load and runtime before claiming speed improvements. Repeated inline styles should become reusable controls rather than more override rules.
9. **P2: Admin scan structure needs clearer grouping.** Eight flat destinations and reviews reached through complaints require recall. Group existing tasks and clarify the active subsection. Preserve audit history and authorization.

No P0 blocker was established by this review. Priority count: five P1 groups, four P2 groups. Potential short-screen overflow in the fixed admin billing dialog requires rendered reproduction and is not claimed as confirmed.

## Strengths to preserve

- Three-step booking, selected-worker context, pricing review and explicit worker acceptance.
- Current registration: separate required names, labeled controls, password descriptions and updated confirmation feedback.
- Clear distinctions between public service pins, authorized travel tracking, offline status and advance booking.
- Existing light/dark tokens, responsive navigation and reduced-motion provisions.

## Personas and cognitive load

First-time customers must translate ranking jargon and infer how to recover from no results. Returning mobile workers scroll past seven completed setup cards to act on a job. Keyboard users can reach a photo-upload control without being able to activate it. Admins need clearer queue location and accessible billing review.

Booking exposes several simultaneous decisions: service, date, time, view, sort, map and worker comparison. Worker setup completion should lead into a simpler operational dashboard. Keep booking review and request-versus-confirmed language as reassurance points.

## Proposed implementation sequence

| Phase | Scope | Completion criteria |
|---|---|---|
| 1. Customer discovery and maps | Land-only display geometry; coherent map/list default; useful empty and error states; stable notifications | Sourced coastline and city outline documented; all listed barangay locations verified; sea sample points excluded from display; no neighboring-city expansion; failed requests retain input and offer Retry; date/time recovery works |
| 2. Shared controls and accessibility | Action contrast, form spacing, native upload controls, dialog semantics, focus behavior, toast placement | Normal text >=4.5:1; large text >=3:1; intended 44px touch controls; keyboard activation, Escape, focus trap/return where applicable; no obscured controls |
| 3. Worker dashboard | Active job first; concise next action; compact completed setup; expandable incomplete checklist | Ready worker reaches current job without passing setup cards; pending review, arrival request and start-work states are distinct; lifecycle authorization unchanged |
| 4. Customer booking and tracking | Search summary, progressive ranking details, price review, arrival confirmation, readable milestones | Service, worker, appointment and estimate remain understandable across steps; customer confirmation is discoverable; loading/stale/error states are clear; no fabricated live location |
| 5. Admin operations | Navigation grouping, table scanning, short-screen dialog layout, queue context | Core review tasks usable by keyboard and narrow viewport; booking identity and action consequences visible; no authorization/audit changes |
| 6. Public/auth consistency and final polish | Plain-language landing copy, correct empty availability message, preserve orange auth design, consolidate repeated styles/scripts | Both themes and role variants tested; no regression to name/password controls; no unsupported social proof; measured asset/runtime comparison; final visual pass |

Suggested Impeccable sequence: clarify/layout for phase 1; harden/adapt/colorize for phase 2; distill/onboard for phase 3; clarify/layout for phases 4–5; optimize and polish for phase 6. Implement one surface or shared component group at a time.

## Acceptance matrix

Validate 375px, 768px and 1280px widths in light and dark themes, plus 200% zoom and short-height dialogs. Exercise keyboard-only navigation, upload activation, focus restoration, denied GPS, failed requests, empty results, long names and descriptions, and pending/accepted/travelling/arrival-confirmation/in-progress/completed states. Use synthetic fixtures and isolated test databases. Do not access the live skilledworkers database.

Collect measured frontend timings and network requests before/after performance work. This review has not measured LCP, frame rate or physical-device touch behavior.

## Detector interpretation and evidence limits

Ten representative PHP scans returned 175 signals: 154 font-size, 14 color, four radius advisories, and three image warnings. All three image warnings are hidden upload previews populated before display, not confirmed broken images. The font-size ramp in DESIGN.md omits some already-used CSS sizes, so advisory counts are not defect counts.

Assessment B details and raw scans: output/ui-audit/assessment-b.md and output/ui-audit/detect-*.json. Independent fresh hidden browser tabs inspected current database-free public/auth fixtures. Those fixtures omit the shared production header/footer and do not exercise authenticated database workflows. Current user screenshots and historical captures cross-checked against source supplement them. No visible detector overlay or full end-to-end mobile validation is claimed.

The design sidecar is stale relative to DESIGN.md. Refreshing it with Impeccable document is a separate optional documentation task, not an automatic redesign.

Approval requested: proceed through the six phases in order, starting with customer discovery/maps, with a verified result after each phase.
