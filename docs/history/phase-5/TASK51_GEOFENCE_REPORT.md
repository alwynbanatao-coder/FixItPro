# Task 5.1 — Bacolod City geofencing report

Completed the citywide eligibility fix on `phase5-geofencing-dss`. No commits, branch operations, live database access, schema changes or migrations. Baseline was clean at Phase 4 checkpoint `1b400cd`. Concurrent changes to `SYSTEM AGENTS.md` and `index.php` were preserved and are not part of this task.

## Changes

- Removed individual-radius rejection from discovery and shared appointment validation. Creation, acceptance and rescheduling continue to use the same scheduling/eligibility validator. Distance remains an input to the existing DSS formula; no scoring changes.
- PHP, booking map and worker profile map use one locally stored, sourced 547-vertex polygon. Missing/invalid polygon data fails closed for coordinate eligibility. Exact mapped edges count as inside; numerical tolerance is 1e-10 degrees, not a service buffer. Tests distinguish points approximately 0.1m to either side.
- Explicit invalid/partial discovery coordinates return 400; outside coordinates return 422 and no workers. Omitting both allows citywide browsing. Worker saved service pins remain subject to existing privacy/location eligibility rules.
- Malformed booking POST coordinates cannot become valid numbers through casting or fallback. Missing both supports a declared street/barangay/Bacolod City address without manufacturing coordinates. Such bookings have `destination_confirmed=0` and retain manual arrival verification. Missing both with an undeclared address is rejected by BookingService.
- Reverse geocoding checks the same polygon before contacting the provider. Worker map refuses outside pins. Profile labels explain that the retained radius is legacy data. Dashboard preserves its illustrative circle, adds the actual boundary and fits that boundary; circle popup explicitly says it is illustrative.
- Approval, services, availability, deadlines, pricing, reservations, arrival thresholds and GPS privacy remain enforced.

## Boundary source and reproducibility

Public source: [OpenStreetMap relation 11349321](https://www.openstreetmap.org/relation/11349321), [full API export](https://www.openstreetmap.org/api/0.6/relation/11349321/full.json), downloaded 2026-11-01. Relation version 18, relation timestamp 2025-08-26T16:01:40Z, admin_level 6. Export includes newer member geometry; relation timestamp alone does not date every node/way. Snapshot SHA-256: `cd8e952b70b931f317834eb54ffd8cd3905bf6a299d08293cb5cc53d7d92a627`.

`tests/import_bacolod_boundary.js` joins the 34 original outer ways, preserving all nodes without simplification. Comparison verified all 547 existing GeoJSON vertices against the export. Original geometry retained; corrected its source metadata/admin level. Source export and original file retained outside webroot under the external task artifact directory. OSM attribution and [ODbL licence](https://www.openstreetmap.org/copyright) recorded in GeoJSON; map tile attribution retained. No online boundary lookup is needed for eligibility at runtime.

## Exact source/test/document files changed

Modified:

- `api/dss.php`
- `api/reverse_geocode.php`
- `assets/data/bacolod-boundary.geojson`
- `assets/js/booking.js`
- `customer/book.php`
- `customer/dashboard.php`
- `customer/includes/book_helpers.php`
- `includes/classes/AppointmentValidator.php`
- `includes/classes/BookingService.php`
- `includes/config.php`
- `worker/profile.php`

Added:

- `assets/js/service_area.js`
- `includes/service_area.php`
- `tests/geofence51_bootstrap.php`
- `tests/geofence51_router.php`
- `tests/geofence51_playwright.js`
- `tests/import_bacolod_boundary.js`
- `tests/run_geofence51_playwright.js`
- `tests/test_geofence51.js`
- `tests/test_geofence51.php`
- `docs/history/phase-5/TASK51_GEOFENCE_AUDIT.md`
- `docs/history/phase-5/TASK51_GEOFENCE_REPORT.md`

Generated browser evidence is under `output/playwright/geofence51/run-1793519572017/` (12 PNGs, CLI result/config/code/snapshot artifacts). These contain synthetic fixtures only; no runtime credentials in screenshot/code/report output.

## Tests actually executed

Fresh `fixitpro_geofence51_test` created from `db/install.sql` after refusing an existing schema. Connected identity verified before initialization/fixtures and by the regression bootstrap before test writes. Synthetic users and records retained; no cleanup/deletion. Test mail transport disabled external delivery.

| Executed check | Result |
|---|---|
| `test_geofence51.php` | 30 passed; cross-barangay worker base in Bata, service in Alangilan beyond 1km; invalid/outside/partial/missing coordinates, edge semantics, pricing, reservations, address-only uncertainty |
| `test_geofence51.js` | 562 passed, including all source vertices and malformed/missing polygon rejection |
| Installed Playwright CLI / Edge, separate customer and worker contexts | 38 passed; 12 actual screenshots; 0 uncaught page errors |
| `test_geofence51.php verify` | 5 read-only checks passed: exactly one extra HTTP booking, rejected requests inserted none, correct price/location, no travel/arrival/GPS activation |
| Phase 1 security | 100 passed |
| Phase 2 pricing | 48 passed |
| Scheduling/rescheduling | All 12 sections passed; assertions explicitly enabled |
| Booking lifecycle | All 6 sections passed; assertions explicitly enabled |
| Acceptance lead time | 48 passed |
| Arrival verification | 96 passed |
| Real-time tracking PHP / JS | 25 / 23 groups passed |
| Tracking isolation | 68 passed |
| Worker dispatch PHP / JS | 31 / 8 groups passed |
| Scheduled travel | 37 passed |
| Worker GPS JavaScript | 5 groups passed |
| Phase 2 estimate renderer | Passed |
| PHP syntax | All 13 affected PHP files passed |
| JavaScript syntax / diff whitespace | Relevant scripts and `git diff --check` passed |

Initial sandbox runs could not write XAMPP sessions; backend suite reran successfully with permitted session access. Read-only verification reran with a private writable session directory and no warnings. An attempted `test_worker_dispatch.js` filename did not exist; the correct `test_dispatch_frontend.js` subsequently ran and all 8 groups passed. Existing suites' generic “live database pristine” footer is their wording: these runs connected only to the isolated database.

Browser screenshots cover booking map, worker service-pin editor and dashboard map at 1280px/375px in light/dark. Representative files: `booking-boundary-375-dark.png`, `worker-citywide-1280-light.png`, `dashboard-boundary-375-light.png`. Screenshots were opened and visually inspected. API/browser parity tested for source vertex, edge and both nearby sides; actual Leaflet click handler rejects an outside replacement pin. Direct HTTP POST confirms backend enforcement.

Regression logs: `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/geofence51-logs/`. Private fixture credentials remain outside webroot and are not report artifacts.

## Deployment and limits

Deploy the changed PHP, JS and GeoJSON files together; reload already-open booking/profile pages. No database migration or radius-data cleanup required. Existing saved radius values and historical bookings remain intact. Old preselected-worker mobile card buttons and map popup can clip within their containers; screenshots document this existing layout limitation. No broader UI redesign performed.

OSM is a documented community-maintained administrative boundary, not a certified cadastral survey. Near-boundary eligibility means position within this pinned geometry; physical GPS uncertainty cannot establish a legal parcel boundary. Address-only bookings are customer-declared and cannot prove the exact physical destination is in the city. No guessed coordinates or GPS evidence is generated. Network reverse-geocoder delivery and real-device GPS were not newly verified; GPS/arrival regressions passed with synthetic data. No automatic source updates are installed; future geometry/topology updates require review.

Task 5.1 functional acceptance criteria met within these stated limits. Test server stopped. Stop here; do not start Task 5.2.
