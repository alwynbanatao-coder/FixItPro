# Task 5.5 — DSS recommendation explanations

Implemented explanation-only changes on `phase5-geofencing-dss`, preserving Tasks 5.1–5.4. No live database access, schema changes, migrations, commits, pushes, branch changes or destructive cleanup. Prior work was checkpointed outside webroot in `task55-before`. Byte comparisons verified unrelated `.gitignore`, `SYSTEM AGENTS.md`, `index.php`, configuration, authoritative boundary, approved ranker, AppointmentValidator and BookingService unchanged.

## Confirmed defects and corrections

- Radius and instant-booking claims survived older changes. Distance chips now describe citywide service; map badges prompt checking the appointment schedule. The first-result ribbon describes ordering by ranking score and appears only for recommended sorting. Threshold-based “Top Rated” wording now shows the actual customer rating.
- Percentage “match” presentation implied certainty. Cards, map popups and the existing breakdown now show a ranking score out of 100. API field names/numeric values remain compatible; score text explicitly rejects probability, performance-statistic and guarantee interpretations.
- Unrated workers could show a 0.0-star preselected banner and unexplained Bayesian prior. The banner now identifies no customer reviews; breakdown text distinguishes the 3.5-star starting value from actual reviews. Rated explanations use actual visible-review average/count and explain the configured prior blend.
- Distance explanations disclose the provided customer coordinate or city-centre reference, saved public service pin, straight-line approximation and 25km normalization scale. No private home fields/live GPS are used or exposed. Booking.js now omits absent coordinates rather than sending default centre coordinates as though supplied by the customer. The API's existing centre fallback and numeric scoring reference are unchanged.
- Future explanation text distinguishes exact eligible intervals from date-only “at least one start time.” Current-presence text identifies online/idle, online/busy or offline factor, without forecasting responsiveness. Offline advance workers remain eligible for permitted future bookings.
- Independent component/total rounding and equal displayed scores with different full-precision ordering are explicitly disclosed. No score or contribution is manipulated to force a rounded sum.
- One existing card disclosure is reused from map and preselected-worker controls. Native buttons expose aria-expanded/aria-controls, region labels, keyboard focus, Escape closure and close-button focus return. The disclosure remains non-modal. Missing breakdown values show Unavailable rather than invented numbers. Dynamic explanation text is HTML escaped; long words wrap using existing theme colors and card layout.

## Wording and conditions

| Situation | Explanation |
|---|---|
| No customer reviews | “No customer reviews yet. The ranking uses a 3.5-star starting value, not an actual customer rating.” The value follows configuration. |
| Existing reviews | Actual average/count, followed by the configured starting value and review-strength explanation. |
| No customer coordinates | “No customer location selected: distance uses the Bacolod City centre reference.” |
| Supplied customer coordinates | Distance measured from selected service-location coordinates to saved public service-area pin; approximate straight-line distance, not travel time/live GPS/home address; 25km normalizes points and service is citywide. |
| Exact future appointment | Selected future interval passed eligibility; current online status does not affect these points. All eligible future workers receive the same full availability contribution. |
| Future date only | At least one eligible start exists; not a claim that every slot is free. Same neutral full contribution. |
| Same-day | Presence factors are explained after schedule checks: 1 online/idle, 0.3 online/busy, 0 offline (offline same-day creation is still excluded by eligibility). |
| No date | Current presence is used; a specific appointment is not established or reserved. Eligible offline advance booking remains possible. |
| All breakdowns | Ranking index, not probability/performance/guarantee; independently rounded values may not sum; ordering uses full precision. |
| Missing/stale breakdown | Unavailable values or a refresh/current-schedule notice; no fabricated reason or score. |

API additions are plain-text `score_breakdown.rating_explanation`, `distance_basis`, `distance_explanation`, and `score_explanation`. Existing `availability_basis` is preserved and `availability_explanation` is made worker-specific. No numeric scoring field, sort rule, eligibility condition, price or GPS permission changed.

## Exact task files

Modified production:

- `api/dss.php`
- `assets/js/booking.js`
- `assets/css/booking.css`
- `customer/book.php`

Existing test allowlists extended only for the new exact isolated database:

- `tests/auth41_bootstrap.php`
- `tests/auth41_http.php`
- `tests/test_auth_workflows.php`
- `tests/test_profile_workflows.php`
- `tests/test_phase4_integration.php`

Added:

- `tests/explanation55_bootstrap.php`
- `tests/explanation55_router.php`
- `tests/explanation55_playwright.js`
- `tests/run_explanation55_playwright.js`
- `tests/test_explanation55.php`
- `tests/test_dss_explanations55.js`
- `docs/history/phase-5/TASK55_DSS_EXPLANATIONS_AUDIT.md`
- `docs/history/phase-5/TASK55_DSS_EXPLANATIONS_REPORT.md`

## Actual test results

Fresh canonical `fixitpro_explanation55_test` initialized only after checking absence, then actual connected database identity verified before fixtures/writes. Test transport intercepts mail, synthetic accounts/files only. Fixtures retained without deletion/reset. Private fixtures/mail and regression logs are outside webroot under `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/` (`explanation55-private`, `explanation55-logs`).

| Executed check | Result |
|---|---|
| Real explanation renderer, pure JS | 12 passed: zero values, missing/invalid fields, escaped untrusted text, labelled focusable region and close-button name |
| Task 5.4 pure scoring/sorting | 1,170 passed |
| Backend fixture / Task 5.1–5.3 checks | 31 passed |
| Stale-service creation/acceptance | 3 passed |
| Browser/database read-only verification | 5 passed: correct persisted price/location, rejected requests created no booking, no premature travel/arrival/GPS |
| Full Playwright/real Edge | 111 checks, 20 screenshots, zero uncaught page errors |
| Focused map/preselected/long-text/rounding browser run | 76 checks, 8 screenshots, zero uncaught page errors |
| Same-day API context run | 59 checks passed, zero uncaught page errors; no eligible same-day workers at actual server time, correctly returned an empty set |
| Final missing-location client verification | 60 checks passed, zero uncaught page errors: valid future search with absent customer coordinates displays the unchanged city-centre reference correctly |
| Phase 1 security / Phase 2 pricing | 100 / 48 passed |
| Scheduling/rescheduling / lifecycle | All 12 / 6 sections passed with assertions enabled |
| Acceptance / arrival | 48 / 96 passed |
| Tracking isolation / real-time tracking PHP | 68 / 25 passed |
| Dispatch / scheduled travel PHP | 31 / 37 passed |
| Phase 4 authentication / profiles / integration | 49 / 76 / 46 passed |
| Task 5.1 boundary JS | 562 passed |
| Phase 2 frontend estimate | Passed |
| Dispatch / real-time tracking / notification JS | 8 / 23 / 8 groups passed |
| Syntax and whitespace | 10 affected PHP files and 4 affected JS files passed; git diff --check passed |

Browser tests cover future online/busy/offline advance, actual highly rated and unrated fixtures, unscheduled and date-only/exact explanations, centre-reference API metadata, component data versus visible contributions, near-tie ordering, map/list identities, keyboard Enter/Escape, close focus return, expanded/control labels, mouse and emulated touch, preselected/map access, long text, and safe literal rendering of an img/onerror payload. A synthetic 33.3+39.2+20 versus 92 total fixture verifies the rounding disclosure without changing the sum. That fixture is a renderer test, not a real worker score. The focused preselection test initializes the visible date controls before the first search using real server-validated future data; it does not mock eligibility or the API response.

Successful screenshot evidence: `output/playwright/explanation55/run-1793525717398/` (20 PNGs) and `run-1793525942024/` (8 PNGs). Examples: `future-score-breakdown-375-dark.png`, `future-score-breakdown-1280-light.png`, `preselected-explanation-375-light.png`, `synthetic-long-text-375-dark.png`. Actual screenshots were opened and visually inspected. Same-day context evidence: `run-1793526270967/`.

Final missing-location client evidence: `output/playwright/explanation55/run-1793527275208/`. The final run uses a valid future date for the UI assertion while separately checking that the actual same-day result is empty. Test server stopped after each run.

Testing diagnostics retained: an accidental Node invocation of the PHP scoring test failed to parse; rerunning with PHP passed. A temporary launcher-edit error left context mode unrecognized and unintentionally repeated the full browser workflow; it stopped at an already-booked overlapping appointment (`run-1793526099958`), as expected from server validation. Corrected context mode passed. A subsequent missing-location UI check initially waited on the empty same-day list (`run-1793526884993`); its corrected version selects a valid future schedule. No failure is counted as a successful run. Earlier successful full/focused runs remain separate evidence. Existing suites' “live database pristine” footer is historical wording: these runs used only the guarded isolated database.

## Deployment and limits

Deploy the four production files together and reload existing booking tabs. No database migration or dependency required. Numeric API values and approved Task 5.4 ranker remain unchanged; new explanation fields are additive. Search results remain point-in-time recommendations, never reservations.

Same-day API search was exercised but returned no eligible workers at actual test time; a populated same-day disclosure was not observed in a real HTTP result. Controlled Task 5.4 tests cover the same-day presence formula and Manila date boundaries; current-presence and future disclosures were observed in browser. Do not mistake these checks for full manual screen-reader testing, physical-device touch/GPS verification or production deployment validation. NVDA/VoiceOver were not exercised. Long explanations use normal vertical scrolling in the existing worker list. External map tile delivery and broader popup positioning/other Phase 6 visual issues are not guaranteed by these tests.

No scoring calculation defect requiring a methodology change was found. Stop after Task 5.5; do not begin Task 5.6.
