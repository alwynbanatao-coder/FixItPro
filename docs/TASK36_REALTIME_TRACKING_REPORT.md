# Task 3.6 — Real-time tracking reliability

Implemented and verified on the fresh synthetic database `fixitpro_realtime36_test`, using the current canonical installer. The connected database identity was checked before writes. No live database queries/writes, migrations, branch changes, commits or pushes were performed. Existing persisted fixtures and project files were retained. Pre-edit copies of the ten modified files are outside the web root in `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task36-before`.

## Root causes

Worker/customer loops stopped permanently after five transient failures. Permission denial, unavailable position and timeout shared one message. Idle online pages collected GPS before travel. Customer freshness relied on receipt time and the device clock, could overstate the life of an old fix, and could restore LIVE after a connection error. Status requests lacked complete timeout/recovery handling; late responses and animations needed cancellation. Availability for new jobs incorrectly hid otherwise valid travel GPS. Browser screenshots also showed the information sheet covering the mobile worker marker. The source audit preceded implementation: `C:/xampp/htdocs/Skilledworkers2/docs/TASK36_REALTIME_TRACKING_AUDIT.md`.

## What changed

- Keep high-accuracy getCurrentPosition, maximumAge 0 and 15-second acquisition timeout; add an independent watchdog. One controller per worker/tab, immutable booking/session identity, Web Locks/storage fallback and generation guards prevent duplicate or late uploads. Invalid, inaccurate, stale/future and duplicate cached readings are filtered before upload.
- Worker errors distinguish permission denied, position unavailable, timeout, upload/network failure and definitive authorization/session revocation. Settings/HTTPS guidance and Retry location access are beside the active job. Visibility/offline pauses invalidate pending work and release leadership; foreground/connectivity recovery stays bound to the same booking.
- Transient retries continue at a bounded rate instead of stopping after five attempts. Normal GPS/customer location polling remains 10 seconds, customer status polling 15 seconds and worker status polling 30 seconds. Backoff remains capped at 60 seconds. Existing upload timeout is 15 seconds; customer location/status and worker status requests have 12-second timeouts. No lifecycle mutation is automatically retried.
- GPS now requires an authorized booking travel session, including at the API. Idle online availability no longer collects/uploads unbound GPS. Online/offline availability toggles remain intact. The two old idle-presence regression expectations were updated for this explicit Task 3.6 requirement.
- Fresh GPS during authorized travel remains visible when the worker is unavailable for new jobs; the availability flag is not a GPS freshness signal. Current account, approval, ownership, sole-active-job and exact session checks remain enforced.
- Server responses provide booking/session IDs, fix/receipt/server epochs and the earlier fix/receipt expiry. The customer controller uses monotonic elapsed time and conservatively subtracts request latency. An old fix does not gain another minute of LIVE status; device clock/timezone skew does not authorize freshness.
- Customer polling updates the existing Leaflet marker with setLatLng/safe smooth animation, without reinitializing the map. Invalid/stale/unavailable/end states remove the live marker and cancel animations. Connection state cannot be overwritten by the freshness ticker. The UI shows last successful update, accuracy, retry and browser-delay guidance. Map padding accounts for the information sheet; the sheet can scroll and no longer covers the live marker in tested viewports. Worker popup identity uses safe DOM text.
- A repeated GPS fix can proceed to the existing independent server arrival verification after a non-revoking out-of-order response; it does not authorize arrival itself. BookingService/ArrivalPolicy still enforce current role, ownership, session, confirmed destination, freshness, accuracy and 100-metre arrival tolerance. Double confirmation and duplicate-submit protection remain.
- Updated assets use file-modification versions in page URLs. Existing tabs should still be refreshed when deploying PHP/JS together.

No booking statuses, pricing, billing, request expiry, DSS, geofencing boundaries or schema were changed. Existing ordinary travel policy already used 60-second freshness and 50-metre accuracy; these limits were preserved. Arrival remains 60 seconds / 50 metres / 100 metres.

## Exact files modified or added

Modified:

- `C:/xampp/htdocs/Skilledworkers2/api/geofence.php`
- `C:/xampp/htdocs/Skilledworkers2/assets/js/worker_location.js`
- `C:/xampp/htdocs/Skilledworkers2/assets/js/worker_dashboard.js`
- `C:/xampp/htdocs/Skilledworkers2/worker/dashboard.php`
- `C:/xampp/htdocs/Skilledworkers2/customer/tracking.php`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_worker_location.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_tracking_isolation.php`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_arrival_browser.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_travel_browser.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_tracking_isolation_browser.js`

Added:

- `C:/xampp/htdocs/Skilledworkers2/assets/js/customer_tracking.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_realtime_tracking.js`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_realtime_tracking.php`
- `C:/xampp/htdocs/Skilledworkers2/tests/test_realtime_tracking_browser.js`
- `C:/xampp/htdocs/Skilledworkers2/docs/TASK36_REALTIME_TRACKING_AUDIT.md`
- `C:/xampp/htdocs/Skilledworkers2/docs/TASK36_REALTIME_TRACKING_REPORT.md`

Legacy browser harness changes add bounded DevTools waits and page/script readiness, allow foreground GPS leadership transfer, tolerate ended-page reloads, and read customer HTTP responses with independent cookies. An old waiting-label assertion was updated. These fix test assumptions exposed by recovery behavior; application authorization assertions remain.

## Actual verification

| Check | Final result |
|---|---|
| New real-time JavaScript tests | 23 groups passed |
| New real-time HTTP/database integration | 25 checks passed |
| Existing worker GPS coordination | All 5 groups passed |
| Phase 1 security | 100 checks passed |
| Phase 2 pricing | 48 checks passed |
| Scheduling/rescheduling | All 12 sections passed |
| Booking lifecycle (assertions enabled) | Passed |
| Task 3.1 dispatch | 31 backend checks and 8 JavaScript groups passed |
| Task 3.2 acceptance | 48 checks passed |
| Task 3.3 travel | 37 checks and browser regression passed |
| Task 3.4 arrival | 96 checks and browser regression passed |
| Task 3.5 isolation | 68 checks and browser regression passed |
| SQLite policy and JavaScript pricing | Passed |
| Affected PHP/JavaScript syntax and task-file whitespace | Passed; unrelated GEMINI.md trailing spaces retained |

New tests cover all three geolocation error codes, secure-context rejection, invalid/poor/duplicate fixes, hung acquisition/uploads/status requests, indefinite rate-capped retries, current session revocation, hidden/offline/pagehide races, fixed booking identity, clock skew, exact remaining freshness, stale marker removal, recovery, and one map/marker across distinct fresh fixes.

Test development found an emulated sensor timestamp that preceded travel; refreshing the sensor override after the real travel start fixed the fixture. Legacy browser runs exposed fixed-delay/role-cookie and ended-page readiness assumptions; one stalled headless test process and only its own descendants were stopped, with records/files retained. The corrected bounded harnesses passed.

## End-to-end browser evidence

Two independent headless Microsoft Edge instances represented worker and customer. Native browser Geolocation used synthetic CDP sensor coordinates and browser permission controls; neither browser used physical device GPS. The flow created a valid next-day booking through BookingService, accepted it through the worker API, then placed only that newly created synthetic booking on the current Manila work date as a controlled test fixture (avoiding an overnight wait). No application scheduling policy was changed.

The worker explicitly started travel. An emulated fix passed the real PHP endpoint and MariaDB write, and the customer displayed it. A distinct second fix moved the SAME Leaflet marker on the SAME map; there was one worker marker plus the service destination marker. Last-update and accuracy information was verified. Fetch-layer network interruption removed LIVE/coordinates, recovery restored them, actual browser permission denial/grant exercised retry guidance, a deliberately aged synthetic fix became stale, and protected GPS arrival ended tracking. A different customer's HTTP request was rejected with no coordinates.

Final observed capture-to-verified-marker times: first fix **11,048 ms**; second fix **3,983 ms**, with the existing **10,000 ms** polling interval. Measurements use local synthetic browser timestamps and 100-ms observation sampling; the second includes the animation/verification wait. They are observations, not an instant-update guarantee or production benchmark. The test records only timing/flags in `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task36-screenshots/timing.json`.

Real screenshots, desktop 1280px and mobile viewport 375px, light/dark:

- 32 Task 3.6 screenshots in `C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98/task36-screenshots` (before travel, loading, live, interruption, recovery, permission denial, stale and ended).
- 24 arrival regression screenshots in sibling `task36-arrival-screenshots`.
- 12 travel regression screenshots in sibling `task36-travel-screenshots`.
- 24 isolation regression screenshots in sibling `task36-isolation-screenshots`.

Screenshots were inspected. The final browser test additionally asserts the live marker is above the information sheet at both widths/themes and checks no horizontal overflow. All accounts, destinations and GPS samples were synthetic.

## Database and remaining limits

No migration or installer update is required. The Task 3.4 migration was not reapplied. Only the fresh `_test` database received test writes; no existing database/fixtures were deleted.

Physical Android Chrome, physical GPS, actual phone screen locking, hardware/network handoff and continuous background tracking were **not tested**. Desktop Edge and responsive mobile emulation do not establish phone behavior. Hidden/offline recovery was tested through browser events and controlled unit tests. Browsers may throttle/suspend background work; the app intentionally pauses hidden tracking and recovers in the foreground. There is no native service or hidden background tracking, and browser GPS is not spoof-proof.

Real-phone verification needs a reachable trustworthy secure origin, usually HTTPS with a certificate the phone trusts; normal HTTP to a PC LAN IP is not equivalent to trusted desktop localhost. See the primary [W3C Geolocation specification](https://www.w3.org/TR/geolocation/) and [Secure Contexts specification](https://www.w3.org/TR/secure-contexts/). On an isolated test booking, verify permissions, two fixes in the foreground, disconnection/reconnection, tab return and screen lock/unlock with a separate customer device/browser; record observed pauses rather than assuming uninterrupted GPS. Leaflet/library/map tiles still require network availability. Existing conflicting/incomplete legacy sessions continue to require operator review.

Task 3.6 acceptance criteria pass for the verified secure, foreground browser conditions and isolated test environment, with the physical-device limitations above. No live deployment validation is claimed. Task 3.7 has not begun; stop here.
