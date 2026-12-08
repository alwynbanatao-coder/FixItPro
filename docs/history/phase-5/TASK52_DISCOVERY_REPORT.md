# Task 5.2 — worker discovery, map and booking consistency

Completed on `phase5-geofencing-dss`. No live database access, schema changes, migrations, commits, pushes or branch changes. All prior uncommitted work was checkpointed outside webroot in `task52-before`. Byte comparisons confirmed `.gitignore`, `SYSTEM AGENTS.md`, `index.php`, the authoritative GeoJSON and service-area helper remain unchanged from that checkpoint.

## Confirmed issues and fixes

- Discovery previously validated a fixed two-hour appointment, ignoring selected duration. It now validates the requested duration against the existing AppointmentValidator; date-only searches require at least one valid slot on that day. Explicit service/date/time/duration filters reject malformed inputs. Unknown services yield empty results.
- Unfiltered discovery previously included workers with no active service. It now requires an active offered service. Public worker profiles enforce active/email-verified/admin-approved accounts and show active services only. Preselection rejects workers with no active services; legacy NULL advance-booking defaults match existing booking validation.
- Worker-slot API optionally checks the selected active service and safely rejects malformed worker/date/service inputs. Public read responses use no-store. Existing backend creation, acceptance and rescheduling transactions continue to revalidate eligibility, ownership, deadlines and reservations.
- Overlapping browser searches could render results for an old service/date. Each search now aborts its predecessor and ignores late responses, with a 12-second timeout. Loading/failure states clear stale actionable cards, markers and counts. List and map are populated from the same accepted response.
- Popup selection handlers previously accumulated after every search. One delegated handler uses current worker records and user IDs. Clearing/changing service cannot restore the original preselected worker; changing worker or schedule clears stale slot selection. Duration updates both discovery and slot validation.
- Online presence alone previously asserted immediate eligibility. The legacy `can_book_immediate` response flag now requires an actual valid slot today for the selected duration, as well as online/not-busy state. Labels prompt customers to choose an appointment; no immediate transition or lead-time exception was introduced. The current minimum billing value is included in discovery alongside the rate, so selecting a worker retains the existing minimum-aware estimate.

DSS ranking weights, scoring formula, ordering and recommendation explanations were not changed. Task 5.1 polygon/edge rules and radius removal remain intact. Public map coordinates still come only from the worker's deliberately saved service-area pin; no private home/profile fallback or live GPS source was added. Offline advance workers remain visible when the requested date permits booking.

## Exact task files

Modified production files:

- `api/dss.php`
- `api/worker_slots.php`
- `assets/js/booking.js`
- `customer/book.php` (map legend wording only in this task)
- `customer/includes/book_helpers.php`
- `customer/worker_profile.php`

Modified test harnesses (only add the exact isolated database to existing allowlists):

- `tests/auth41_bootstrap.php`
- `tests/auth41_http.php`
- `tests/test_auth_workflows.php`
- `tests/test_profile_workflows.php`
- `tests/test_phase4_integration.php`

Added:

- `tests/discovery52_bootstrap.php`
- `tests/discovery52_router.php`
- `tests/discovery52_playwright.js`
- `tests/run_discovery52_playwright.js`
- `tests/test_discovery52.php`
- `docs/history/phase-5/TASK52_DISCOVERY_AUDIT.md`
- `docs/history/phase-5/TASK52_DISCOVERY_REPORT.md`

Task 5.1 changes remain uncommitted and are not counted as new Task 5.2 edits. Generated screenshots and CLI evidence are under the already ignored `output/playwright/discovery52/` directory.

## Actual validation

Fresh `fixitpro_discovery52_test` initialized from canonical `db/install.sql`, refusing an existing database. The actual connected identity is checked before installation/fixtures and by the regression bootstrap before writes. All data is synthetic; test fixtures/files retained without deletion. Mail is intercepted by test transports and cannot reach real recipients.

| Test | Result |
|---|---|
| Discovery backend + reused Task 5.1 geometry cases | 31 passed, including cross-barangay booking beyond former radius, invalid/outside/address-only coordinates, pricing preservation and stale worker-approval rejection |
| Task 5.1 JavaScript boundary checks | 562 passed |
| Final full installed Playwright CLI / Edge run | 70 passed, 16 screenshots, 0 uncaught page errors |
| Final read-only Playwright/API follow-up | 35 passed, 0 uncaught page errors; includes no-active-service preselection, service-mismatched slots and malformed slot parameters |
| Read-only browser/database assertions | 5 passed; exactly one extra browser booking, no rows from rejected submissions, unchanged price snapshots, no premature travel/arrival/GPS |
| Phase 1 security | 100 passed |
| Phase 2 pricing | 48 passed |
| Scheduling/rescheduling | All 12 sections passed, assertions enabled |
| Booking lifecycle | All 6 sections passed, assertions enabled |
| Acceptance lead time | 48 passed |
| Arrival verification | 96 passed |
| Tracking isolation | 68 passed |
| Real-time tracking PHP / JavaScript | 25 / 23 groups passed |
| Dispatch PHP / JavaScript | 31 / 8 groups passed |
| Scheduled travel | 37 passed |
| Worker GPS JavaScript | 5 groups passed |
| Phase 2 frontend minimum-aware estimate | Passed |
| Phase 4 authentication / profile / integration | 49 / 76 / 46 passed |
| Syntax / whitespace | All 13 affected PHP files and 3 affected JS files passed; `git diff --check` passed |

Browser scenarios use separate customer/worker sessions and synthetic approved, unapproved, inactive, email-unverified, offline advance, closed, service-less, missing/outside saved-pin, short-shift and other-service workers. They verify identity parity between marker DOM and cards; actual card and popup-button selection; rapid service changes with delayed responses; a deliberately failed API request; service and duration filters; empty API results; direct valid/invalid booking POSTs; inside/outside/edge mapping; and 1280px/375px light/dark layouts. A request abort was intentional to verify failure feedback. No screenshot or test outcome is fabricated.

Final full screenshots: `output/playwright/discovery52/run-1793521167507/` (16 PNGs). Examples: `booking-boundary-375-dark.png`, `discovery-failure-375-dark.png`, `worker-citywide-1280-light.png`, `dashboard-boundary-1280-dark.png`. Screenshots were opened for visual inspection. Read-only follow-up evidence: `run-1793521321786/`. Earlier successful run `run-1793520798202/` retained (69 checks, 16 screenshots); screenshot review prompted the stale-count fix, verified in the final run.

Backend logs: `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/discovery52-logs/`. Private random credentials and synthetic mailbox files remain outside webroot; they are not report artifacts. An interrupted terminal session could not be polled after continuation; fixture completion was verified, and the 31-case backend suite was rerun with captured results. No database was reset or deleted. Existing suites' generic “live database pristine” footer refers to their historical wording; all these runs used the guarded isolated database.

## Deployment, remaining limits and Phase 6 notes

Deploy the six production files together and reload existing booking tabs. No installer or migration required. Discovery is a point-in-time read: another booking or administrator change can invalidate a result immediately afterward. Creation/acceptance/rescheduling remain authoritative and reject genuinely stale requests.

Retained recommendation explanations include legacy wording about radius/instant booking; the user explicitly reserved explanation changes for later Phase 5 tasks. Online labels and map legend were clarified without editing those explanation arrays. Existing card clipping/popover placement and unrated-worker display treatment remain Phase 6 UI issues; no broader visual redesign performed. Public discovery continues to require a saved valid service-area pin, while authoritative booking validation does not introduce a new worker-base-location requirement. Missing customer coordinates remain citywide browsing or declared address-only booking under Task 5.1's uncertainty/manual-arrival policy.

Real SMTP/OAuth provider delivery, production Apache deployment and physical-device GPS were not reverified. Browser testing used real Edge with emulated viewport/theme and synthetic API fixtures. Task 5.2 acceptance criteria are met within these stated limits. Test servers are stopped. Stop before Task 5.3.
