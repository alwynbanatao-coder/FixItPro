# FixItPro — Chapter IV (4.1 Model Performance Results): Evidence-Backed Answers to Questions 1–37

**Tested Version:** Git commit `434b483` (`434b4832c907a81197be0db9c67be2442f2a8476`)  
**Execution Date/Time:** `2026-12-08` (`22:02–22:08 +08:00`, `Asia/Manila`)  
**Runtime Environment:** PHP `8.0.30` (XAMPP CLI), Node.js `v24.15.0`, MariaDB/MySQL port `3307`, isolated test database `skilledworker_backupdb_test` (enforced via `tests/test_guard.php` and `AUTHORIZED_DATABASES`).  
**Raw Evidence Files:**
- [evidence.json](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/evidence.json)
- [q18_dss_response_export.json](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/q18_dss_response_export.json)
- [chapter4_evidence_runner.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/chapter4_evidence_runner.php)
- [automated_suites_cli.log](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/automated_suites_cli.log)
- [phase4_sequential_cli.log](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/phase4_sequential_cli.log)

> **Integrity Policy:** Every score, distance, coordinate, rejection message, and test count below comes directly from executing real PHP/JS application code or inspecting repository files. Any physical/manual scenario not executed is explicitly labeled **`Not tested`**.

---

## A. Bayesian Rating Adjustment (Q1–Q4)

### Q1. What exact Bayesian formula is implemented?
- **Confirmed:** $B = \dfrac{vR + mC}{v + m}$ with **`m = 3`** and **`C = 3.5`**.
- **Source Constants:** [includes/config.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L107-L108) (`DSS_BAYESIAN_M = 3`, `DSS_BAYESIAN_PRIOR = 3.5`), read in [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L316-L317).
- **Source Function:** `WorkerRecommendationRanker::score()` in [includes/classes/WorkerRecommendationRanker.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L25-L26):
  ```php
  $bayesianRating = (($reviewCount * $averageRating) + ($bayesianM * $bayesianPrior))
      / ($reviewCount + $bayesianM);
  ```

### Q2. Five actual test workers (anonymized, executed on `skilledworker_backupdb_test`)

| Worker | Average rating ($R$) | Review count ($v$) | Computed $B$ (Full Precision) | Displayed $B$ (2 dp) | Normalized $B/5$ | Weighted ($0.40 \times B/5$) |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| **Worker A** | `0.00` (no reviews) | `0` | `3.5` | `3.50` | `0.7` | `0.27999999999999997` |
| **Worker B** | `5.00` | `1` | `3.875` | `3.88` | `0.775` | `0.31000000000000005` |
| **Worker C** | `4.00` | `3` | `3.75` | `3.75` | `0.75` | `0.30000000000000004` |
| **Worker D** | `4.50` | `10` | `4.269230769230769` | `4.27` | `0.8538461538461538` | `0.34153846153846157` |
| **Worker E** | `3.20` | `25` | `3.232142857142857` | `3.23` | `0.6464285714285715` | `0.2585714285714286` |

### Q3. How is the adjusted rating normalized?
- **Confirmed:** $B$ is divided by `5.0` and clamped to `[0.0, 1.0]` **before** applying the `0.40` weight.
- **Exact Code:** [WorkerRecommendationRanker.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L27-L32):
  ```php
  $ratingScore = min(1.0, max(0.0, $bayesianRating / 5.0));
  $finalScore = ($ratingScore * $ratingWeight) + ($proximityScore * $proximityWeight) + ($availabilityScore * $availabilityWeight);
  ```
- **Example (`B = 4.10`):** `4.10 / 5.0 = 0.82`; weighted contribution = `0.82 * 0.40 = 0.328` (32.8 ranking points out of 100).

### Q4. Evidence that the rating calculation works & zero-review display behavior
- **Automated + Live Evidence:** `tests/test_dss_scoring54.php` passed all **1,170** pure scoring/sorting checks (`abs(system - manual) < 1e-12`), and `chapter4_evidence_runner.php` verified `abs_diff_B = 0.0` across Workers A–E in `evidence.json` (`q2_q4`).
- **Zero-review display (`v = 0`, Worker A):** In [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L442-L443), [L469-L471](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L469-L471), and [L656/L679](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L656-L680):
  - `avg_rating` and `rating` are returned as `null` (so no fabricated star rating is shown).
  - Match chip displays `"No customer reviews yet"`.
  - `score_breakdown.rating_explanation` displays: `"No customer reviews yet. The ranking uses a 3.5-star starting value, not an actual customer rating."`
  - Ranking uses $B = 3.5$ (`rating_score = 0.7`, `28.0` points).

---

## B. Haversine Distance Calculation (Q5–Q9)

### Q5. Which two locations are used for the distance calculation?
- **Confirmed:** Distance is calculated between the **customer's designated service destination** (`$lat, $lng`, defaulting to Bacolod City center reference `10.6765, 122.9509` if omitted) and the **worker's saved public service-area pin** (`worker_profiles.service_lat, service_lng`).
- **Source:** [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L9-L10), [L174](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L174), [L380-L384](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L380-L384), and [L667-L670](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L667-L670) (`'location_type' => 'saved'`). Live GPS is never used in discovery.

### Q6. One Bacolod destination and five worker locations (same Workers A–E)

| Location | Latitude | Longitude | System Distance (Full Precision, km) | Displayed Distance (2 dp, km) | Proximity Score $H$ |
| :--- | :---: | :---: | :---: | :---: | :---: |
| **Destination (Reference)** | `10.6765` | `122.9509` | Reference | Reference | — |
| **Worker A** | `10.6800` | `122.9550` | `0.5934398358009303` | `0.59 km` | `0.9762624065679628` |
| **Worker B** | `10.6900` | `122.9600` | `1.800582685951658` | `1.80 km` | `0.9279766925619337` |
| **Worker C** | `10.6400` | `122.9700` | `4.563845422765101` | `4.56 km` | `0.817446183089396` |
| **Worker D** | `10.6200` | `122.9300` | `6.68479061899735` | `6.68 km` | `0.732608375240106` |
| **Worker E** | `10.6680` | `123.0650` | `12.503656681543966` | `12.50 km` | `0.4998537327382414` |
| *Formula-only >25 km (La Carlota, outside Bacolod)* | `10.4167` | `122.9208` | `29.075229200572654` | `29.08 km` | `0.0` *(excluded by geofence in live discovery)* |

### Q7. Earth radius, radian conversion, and rounding behavior
- **Earth radius:** `6371` km (`$R = 6371` in [api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L299-L305); `6371.0` in [AppointmentValidator.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/AppointmentValidator.php#L151-L157) and [service_area.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/service_area.php#L63-L72); `6371000` m in [ArrivalPolicy.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/ArrivalPolicy.php#L47-L51)).
- **Radian conversion:** PHP `deg2rad()` is applied to $\Delta\phi$, $\Delta\lambda$, $\phi_1$, and $\phi_2$.
- **Rounding:** Full IEEE-754 double precision is used for proximity scoring and sorting ([api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L526-L534)). Only the JSON presentation fields are rounded to 2 decimal places (`round($dist, 2)` at [L514](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L514) and [L677](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L677)) and 1 decimal place in match chips (`round($dist, 1)` at [L435/L437](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L435-L437)).

### Q8. How is distance converted into the proximity score?
- **Confirmed:** $H = 1 - \min(d / 25, 1)$ (algebraically identical to $\max(0, 1 - d/25)$ for $d \ge 0$), with `$cityCoverageKm = 25.0` ([api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L311)).
- **Exact Code:** [WorkerRecommendationRanker.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L28):
  ```php
  $proximityScore = 1.0 - min($distanceKm / $cityCoverageKm, 1.0);
  ```
- **Actual outputs:** Shown in Q6 table above (`0.9763` down to `0.4999` for Workers A–E).

### Q9. What happens when distance exceeds 25 km?
- **Confirmed:** **`25 km` is strictly a normalization scale, NOT a booking restriction.** At $d \ge 25\text{ km}$, `min($distanceKm / 25.0, 1.0)` clamps to `1.0`, yielding `proximity_score = 0.0`, while the worker **remains eligible** and still receives rating and availability points (verified in `evidence.json`: at `30.0 km` with $R=4.0, v=3$, online & idle → `proximity = 0.0`, `final_score = 0.5`).
- **Geometric note:** Across all `547` vertices of `bacolod-boundary.geojson`, the maximum vertex-to-vertex span is `35.5594 km` (and `20.6819 km` from the city center), so extreme opposite-edge Bacolod pairs can exceed `25 km` and clamp smoothly to `0.0` without exclusion.

---

## C. Schedule Availability Scoring (Q10–Q13)

### Q10. How is the availability score computed?
- **Graded (3-level) for same-day / unscheduled requests; uniform `1.0` for eligible future appointments.**
- **Exact Code:** [WorkerRecommendationRanker.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L29):
  ```php
  $availabilityScore = $isFutureAppointment ? 1.0 : (($isOnline && !$isBusy) ? 1.0 : ($isOnline ? 0.3 : 0.0));
  ```
- **Rules:**
  - **Future appointment** (`requestedDate > today` in `Asia/Manila`, `isFutureAppointment()` lines 5–9): **`1.0`** for every schedule-eligible worker (current online/busy state does not penalize future bookings).
  - **Same-day or unscheduled browsing:** **`1.0`** (online & not currently on an `arrived`/`in_progress` job), **`0.3`** (online & currently busy), **`0.0`** (offline but accepting advance bookings).

### Q11. Executed Availability Scenarios (Injected Clock: `2026-12-08 09:00:00 +08:00`)

| # | Scenario | Score ($A$) | Eligible? | Actual System Reason / Behavior |
| :-: | :--- | :---: | :---: | :--- |
| 1 | **Online and free today** (`13:00`) | `1.0` | **Eligible** | Passes `AppointmentValidator::validateAppointment()`; online & idle. |
| 2 | **Online but currently occupied** (`in_progress` job, req `13:00`) | `0.3` | **Eligible** | Eligible for non-overlapping `13:00` slot; graded down to `0.3` because `is_busy = true`. |
| 3 | **Offline, same-day request** (`13:00`) | `N/A` | **Excluded** | `"Worker is offline today. Please choose a future date for advance booking."` |
| 4 | **Offline, accepts future booking** (`+1 day 10:00`) | `1.0` | **Eligible** | Future date passes `validateAppointment()`; receives full `1.0` future-appointment score. |
| 5 | **Feasible future appointment** (`+3 days 10:00`) | `1.0` | **Eligible** | Passes all schedule, blackout, working-hours, and conflict checks. |
| 6 | **Overlapping confirmed appointment** (`accepted 10:00–12:00`, req `11:00`) | `N/A` | **Excluded** | `"Worker has a conflicting appointment or buffer interval booked at this time."` |
| 7 | **Insufficient travel buffer** (`accepted 10:00–11:00` + `30 min` buffer, req `11:00`) | `N/A` | **Excluded** | `"Worker has a conflicting appointment or buffer interval booked at this time."` *(Satisfied at `11:30` → Eligible, `1.0`)* |
| 8 | **Outside working hours** (shift `09:00–17:00`, req `17:30–18:30`) | `N/A` | **Excluded** | `"Appointment interval (17:30 - 18:30) falls outside the worker’s working hours (09:00 - 17:00)."` |

*Supplementary lead-time check executed:* Same-day `09:30` (30 min ahead) → **Excluded** (`"Appointments must be scheduled at least 1 hour(s) in advance."`); `10:30` (90 min ahead) → **Eligible** (`1.0`).

### Q12. Are unavailable workers filtered out before ranking?
- **Yes — hard schedule/availability gates filter out ineligible workers before `WorkerRecommendationRanker::score()` runs** ([api/dss.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L359-L378)):
  - **Ineligible (excluded before ranking):** Offline AND `accepts_advance_booking = 0`, offline for a same-day request, blackout date/schedule exception, outside working hours, or overlapping booking/buffer.
  - **Eligible with reduced score:** An online worker who is currently busy (`is_busy = true`) on an active job (`0.3`), or an offline worker with `accepts_advance_booking = 1` during unscheduled browsing (`0.0`).

### Q13. How does the system check appointment feasibility?
Implemented in `AppointmentValidator::validateAppointment()` ([includes/classes/AppointmentValidator.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/AppointmentValidator.php#L387-L641)):
1. **Standard 30-min boundary** (`isStandardSlot()`, lines 413–416) & **no past dates** (lines 419–421).
2. **Maximum advance booking horizon:** Controlled by `BOOKING_MAX_HORIZON_DAYS` ([config.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L190)) — currently **`0` (no maximum advance booking limit enforced)**.
3. **Same-day lead time:** `BOOKING_MIN_LEAD_HOURS = 1` ([config.php:191](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L191)); online same-day requests must satisfy `$scheduledTs > $now + 3600` (strictly > 1 hour, lines 458–462). Offline workers require tomorrow or later (lines 463–465).
4. **Blackout dates & partial-day exceptions:** Checked against `worker_unavailable_dates` and `worker_schedule_exceptions` (lines 467–496).
5. **Working hours:** Full interval `[start, start + duration]` must fit within `worker_schedule` (`is_working = 1`, `start_time` to `end_time`; missing row means closed, lines 498–523).
6. **Estimated duration & travel buffer overlap:** Duration from `booking_quotations.estimated_duration_minutes` or `bookings.estimated_duration_hours` (default `120` min via `BookingPricing::reservationMinutes()`, [BookingPricing.php:78-86](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/BookingPricing.php#L78-L86)). Default `BOOKING_TRAVEL_BUFFER_MINUTES = 0` ([config.php:189](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L189)), overridable per booking (`bookings.travel_buffer_minutes`) or via `FIXITPRO_TRAVEL_BUFFER_MINUTES`. Overlap condition (line 593): `($scheduledTs < $bEndTs + $bBufferSec) && ($bStartTs < $appointmentEndTs + $bBufferSec)`.

---

## D. Weighted Scoring Model & Provider Ranking (Q14–Q19)

### Q14. Are the weights still 40%, 40%, and 20%?
- **Confirmed:** `DSS_WEIGHT_RATING = 0.40`, `DSS_WEIGHT_PROXIMITY = 0.40`, `DSS_WEIGHT_AVAILABILITY = 0.20` ([includes/config.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L104-L106)).

### Q15. Exact final score formula, score range, and rounding order
- **Formula:** $S = 0.40 \cdot \text{rating\_score} + 0.40 \cdot \text{proximity\_score} + 0.20 \cdot \text{availability\_score}$ ([WorkerRecommendationRanker.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L30-L32)).
- **Score Range:** `[0.0, 1.0]` (displayed as `0`–`100%` match percentage).
- **Rounding Order:** **Ranking occurs BEFORE rounding** using full IEEE-754 double precision ([api/dss.php:527-534](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L527-L534)); rounding to 4 decimals (`round($w['score'], 4)` at [L678](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L678)) occurs only during JSON serialization.

### Q16. Complete Recommendation Scenario (Live `api/dss.php` Execution)
- **Service:** `General Cleaning` (`service_id = 37`, `category_id = 3`) · **Destination:** `(10.6765, 122.9509)` · **Appointment:** `2026-12-11 10:00` (future) · **Sort:** `recommended`

| Worker | Rating Score ($B/5$) | Proximity ($H$) | Availability ($A$) | Final Score (Full Precision) | Displayed Score (`match_pct`) | Rank (Among A–E) |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| **Worker B** | `0.775` | `0.9279766925619337` | `1.0` | `0.8811906770247735` | `0.8812` (`88%`) | **#1** |
| **Worker A** | `0.7` | `0.9762624065679628` | `1.0` | `0.870504962627185` | `0.8705` (`87%`) | **#2** |
| **Worker D** | `0.8538461538461538` | `0.732608375240106` | `1.0` | `0.8345818116345041` | `0.8346` (`83%`) | **#3** |
| **Worker C** | `0.75` | `0.817446183089396` | `1.0` | `0.8269784732357583` | `0.8270` (`83%`) | **#4** |
| **Worker E** | `0.6464285714285715` | `0.4998537327382414` | `1.0` | `0.6585129216667251` | `0.6585` (`66%`) | **#5** |

### Q17. Tie-breaking rule & demonstrated tied-score case
- **Rule:** `WorkerRecommendationRanker::sort()` ([WorkerRecommendationRanker.php:53](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerRecommendationRanker.php#L53)) sorts by `score DESC`, breaking exact full-precision ties deterministically by `user.id ASC`: `($b['score'] <=> $a['score']) ?: ((int)$a['id'] <=> (int)$b['id'])`.
- **Demonstrated Live Tie (`evidence.json` `q17`):** `Worker G` (`user_id = 7727`) and `Worker H` (`user_id = 7733`) had identical inputs (`v = 6`, `R = 4.33`, `d = 1.2292922562209616 km`, `A = 1.0`) and strictly equal scores `0.9045979905671313` → returned deterministically in order `[7727, 7733]` (Rank #1, Rank #2).

### Q18. Exported recommendation response
- Complete exported JSON response for the exact Q16 scenario saved at [q18_dss_response_export.json](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/q18_dss_response_export.json) (includes `score`, `bayesian_rating`, `distance_km`, `score_breakdown`, `points`, `match_reasons`, and rank order).

### Q19. Pre-ranking eligibility rules & 4 tested excluded workers
Verified in [api/dss.php:150-262](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/dss.php#L150-L262) and [WorkerSpecificServiceManagement.php:211-236](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/WorkerSpecificServiceManagement.php#L211-L236):
- Active, identity-verified, email-verified worker account (`u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL`)
- Valid saved Bacolod service pin (`isWithinBacolodBoundary()`)
- Approved & active `worker_specific_services` row with confirmed `starting_price > 0` within catalog reference range & matching unit
- Live `worker_specific_service_eligibility` view + unexpired, fingerprint-verified supporting credentials (`worker_specific_service_credentials` + `worker_certifications`)
- Appointment feasibility via `AppointmentValidator::validateAppointment()`

**4 Excluded Workers Tested in Q16 Run (`in_dss_response = false` for all 4):**
- **`F1` (Unapproved / pending service):** Excluded — `"Approval, identity, service availability or required evidence is not currently valid."`
- **`F2` (`is_verified = 0`):** Excluded by SQL `WHERE u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL` (`api/dss.php:203`).
- **`F3` (Expired certification):** Excluded — `"Approval, identity, service availability or required evidence is not currently valid."`
- **`F4` (`is_working = 0` on requested day):** Excluded — `"Worker is not scheduled to work on this day."`

---

## E. Geofencing Validation (Q20–Q23)

### Q20. Boundary file, source, version, and validation function
- **Authoritative Booking Boundary File:** [assets/data/bacolod-boundary.geojson](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/assets/data/bacolod-boundary.geojson) (`76,498` bytes, `547` vertices, single closed `Polygon`).
- **Source & Version (from file metadata):** OpenStreetMap relation `11349321` (`https://www.openstreetmap.org/relation/11349321`, `relation_version: 18`, `relation_timestamp: 2025-08-26T16:01:40Z`, `retrieved_at: 2026-11-01T05:41:50.340Z`, ODbL 1.0).
- **Display-Only Land Overlay:** [assets/data/bacolod-land.geojson](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/assets/data/bacolod-land.geojson) (geoBoundaries / NAMRIA, PSA, OCHA — explicitly marked `"Display only; not booking eligibility"`).
- **Validation Function:** `isWithinBacolodBoundary($lat, $lng): bool` in [includes/service_area.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/service_area.php#L27-L43) (ray-casting point-in-polygon with inclusive edge tolerance `1e-10`).

### Q21. Inside, outside, and boundary coordinate tests (Executed via `isWithinBacolodBoundary()`)

| Test Location | Coordinates (`lat, lng`) | Expected | Actual (`isWithinBacolodBoundary`) | Pass / Fail |
| :--- | :---: | :---: | :---: | :---: |
| **Inside Bacolod (1)** — Public Plaza | `10.6765, 122.9509` | Accept | `true` | **PASS** |
| **Inside Bacolod (2)** — Mandalagan | `10.7000, 122.9650` | Accept | `true` | **PASS** |
| **Talisay City** | `10.7440, 122.9670` | Reject | `false` | **PASS** |
| **Murcia** | `10.6047, 123.0400` | Reject | `false` | **PASS** |
| **Bago City** | `10.5333, 122.8333` | Reject | `false` | **PASS** |
| **Near city boundary** (mapped edge midpoint) | `10.6408318, 122.82420445` | Accept (edge inclusive) | `true` | **PASS** |
| **Near city boundary** (~0.1 m inside / outside) | `10.64083258, 122.82420508` / `10.64083102, 122.82420382` | Accept / Reject | `true` / `false` | **PASS** |
| **Banago shoreline** (saved reference point) | `10.6960, 122.9450` | Verify | `true` (booking polygon); `false` (offshore in `bacolod-land.geojson`) | **Verified (discrepancy persists in display overlay only)** |

### Q22. Has the Banago shoreline discrepancy been resolved?
- **No — not altered, and explicitly documented as a display-only reference discrepancy** ([docs/UI_UX_IMPLEMENTATION_REPORT.md:28-30](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/UI_UX_IMPLEMENTATION_REPORT.md#L28-L30)).
- **Impact:** The saved Banago reference coordinate `(10.6960, 122.9450)` falls slightly offshore in the simplified 2020 geoBoundaries/NAMRIA land-display overlay (`bacolod-land.geojson`), **but returns `true` (Accepted)** in the authoritative OSM administrative booking polygon (`bacolod-boundary.geojson`). Therefore, Banago service eligibility is **not blocked**.

### Q23. Evidence of accepted & rejected locations
- Full machine-readable coordinate inputs, independent winding-number cross-checks, and actual booleans are recorded in [evidence.json](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/evidence.json#L717-L799) (`q21_q23`).

---

## F. GPS Tracking & Arrival Verification (Q24–Q29)

### Q24. What is the current arrival radius?
- **Both values exist in the codebase for distinct workflows:**
  - **`30.0 meters` (Revised Specific-Quote Workflow — Active Cutover):** `ArrivalPolicy::specificQuoteRadiusMeters()` ([includes/classes/ArrivalPolicy.php:4-11](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/ArrivalPolicy.php#L4-L11), default `30.0`, overridable via `FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS`), enforced in `SpecificQuoteTravelService` ([SpecificQuoteTravelService.php:688](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/SpecificQuoteTravelService.php#L688)).
  - **`100.0 meters` (Legacy Hourly Workflow & Shared Complaint Geofence):** `SHARED_GEOFENCE_RADIUS_METERS = 100.0` / `ARRIVAL_RADIUS_KM = 0.10` ([includes/config.php:179-180](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L179-L180)).

### Q25. Actual GPS Settings Verified in Source Code

| Parameter | Previous Value | Current Code Value | Implementing Source File & Line |
| :--- | :---: | :---: | :--- |
| **Arrival radius** | `30 m` (revised scope) | **`30.0 m`** (specific-quote) / **`100.0 m`** (legacy hourly) | [ArrivalPolicy.php:4-6](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/ArrivalPolicy.php#L4-L6) · [config.php:179-180](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L179-L180) |
| **Maximum accuracy estimate** | `50 m` | **`50.0 m`** (`MAX_ARRIVAL_ACCURACY_METERS`) | [config.php:181](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.php#L181) · [api/geofence.php:88,160](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/geofence.php#L88) · [ArrivalPolicy.php:31](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/ArrivalPolicy.php#L31) |
| **Maximum reading age** | `60 seconds` | **`60,000 ms` (60 s)** (both fix timestamp & server receipt) | [api/geofence.php:84-87,167,257](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/api/geofence.php#L84-L87) · [ArrivalPolicy.php:26-27](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/classes/ArrivalPolicy.php#L26-L27) |
| **Minimum upload interval** | `4 seconds` | **`4,000 ms` (4 s)** (exponential backoff to `60 s` on error) | [assets/js/worker_location.js:16](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/assets/js/worker_location.js#L16) · [worker/dashboard.php:1256](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/worker/dashboard.php#L1256) |
| **Customer polling interval** | `About 3 seconds` | **`3,000 ms` (3 s)** (status poll `15 s`; legacy `LOCATION_POLL_INTERVAL = 10` unused by tracking JS) | [assets/js/customer_tracking.js:9](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/assets/js/customer_tracking.js#L9) · [customer/tracking.php:1633](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/customer/tracking.php#L1633) |

### Q26. Physical dual-device tracking test
- **`Not tested` (physical dual-device field travel test has not been executed).** All tracking and arrival tests executed to date use simulated GPS payloads, server-side integration fixtures (`tests/test_specific_quote_arrival_phase4b.php`), and mocked browser geolocation (`tests/test_worker_location.js`).

### Q27. Arrival & Tracking Conditions (Executed Results)

| Test Scenario | Expected Behavior | Actual Result / Message | Pass / Fail |
| :--- | :--- | :--- | :---: |
| **Within radius, qualifying reading** (`10 m`, acc `15 m`, age `5 s`) | GPS verification permitted | `PERMITTED` (`distance = 9.9888 m` for both `30 m` and `100 m` radii) | **PASS** |
| **Outside radius** (`60 m` vs `30 m`; `150 m` vs `100 m`) | GPS verification restricted | `REJECTED`: `"GPS has not verified arrival at the service destination. Move closer and retry, or request manual confirmation."` | **PASS** |
| **Poor GPS accuracy** (`80 m > 50 m`) | GPS verification restricted | `REJECTED`: `"GPS accuracy is insufficient. Retry outdoors or request manual confirmation."` | **PASS** |
| **Stale GPS reading** (`90 s > 60 s`) | Reading rejected | `REJECTED`: `"GPS evidence is stale or predates travel. Wait for a fresh update or request manual confirmation."` | **PASS** |
| **Permission denied / no GPS fix** (`fix = null`) | Manual fallback where applicable | `REJECTED`: `"No GPS update for this travel session. Enable location access and retry, or request manual confirmation."` *(Manual fallback permitted in Phase 4B test #29–30)* | **PASS** |
| **No customer authorization** (`travel_started_at_ms = null`) | Tracking blocked | `SpecificQuoteTravelService::isDeparted() === false` → `api/geofence.php` returns `state: "tracking_ended"` / blocks POST | **PASS** |
| **Both confirm arrival** (`status = 'arrived'`) | Tracking stops | `SpecificQuoteTravelService::isDeparted() === false` → `api/geofence.php` returns `state: "tracking_ended"` (also verified in Phase 4B test #24) | **PASS** |
| **Browser suspended / phone locked** | Document observed behavior | **`Not tested` (physical device).** Code behavior: `assets/js/worker_location.js:116-120` listens to `visibilitychange` and pauses GPS when hidden (`"GPS paused while this booking page is hidden. Background or locked-screen updates are not guaranteed."`). | **Not tested (physical)** |

### Q28. How does manual arrival confirmation work?
- **Specific-Quote Workflow (`SpecificQuoteTravelService.php:664-734`):** Both **worker and customer must independently confirm arrival** before `bookings.status` transitions to `'arrived'`. Manual fallback is **rejected if valid GPS is available** (Phase 4B test #15) and requires the worker to provide both a manual arrival reason (`10–1000` chars) and GPS failure description (`5–2000` chars) without fabricating coordinates. No silent admin override bypasses mutual arrival in specific-quote travel.
- **Legacy Hourly Workflow (`ArrivalPolicy.php:69-71`):** Allows customer approval of `booking_arrival_requests` OR an explicit administrator override (`resolved_actor_role='admin'`) only when `independent_evidence` (≥10 chars) and `resolution_reason` (≥10 chars) are documented.

### Q29. When does tracking start and stop?
- **Starts:** Only after (1) customer authorizes travel and (2) worker explicitly records departure (`travel_started_at_ms` set and `booking_travel_authorizations.status = 'departed'`). Online availability alone **never** starts GPS (`api/geofence.php:197`; verified in `test_worker_location.js` test #5).
- **Stops:** Immediately upon mutual arrival (`status = 'arrived'`), cancellation hold (`state = 'cancellation_hold'`), safety withdrawal, or another job becoming active (`api/geofence.php:58-73, 227-246`).
- **During service / in background:** Tracking **cannot continue during service** (`status = 'in_progress'` fails `status === 'accepted'` / `isDeparted()` checks). Background tracking is **not guaranteed** and is explicitly paused on `visibilitychange` when the tab is hidden ([assets/js/worker_location.js:116-120](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/assets/js/worker_location.js#L116-L120)).

---

## G. Algorithm & Functional Testing Evidence (Q30–Q33)

### Q30. Automated & Manual Tests Actually Executed (`2026-12-08`, Git `434b483`)

| Test File | Exact Command | Result / Distinct Cases | Notes / Limitations |
| :--- | :--- | :---: | :--- |
| [tests/test_release_filter.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_release_filter.php) | `php tests/test_release_filter.php` | **PASS** (`506` checks, exit `0`) | Static/policy filter suite; no DB loaded. |
| [tests/test_dss_scoring54.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_dss_scoring54.php) | `php tests/test_dss_scoring54.php` | **PASS** (`1,170` checks, exit `0`) | Pure formula/sorting checks across 384 parameter combos + 3 worked fixtures + tie/timezone tests. |
| [tests/test_specific_quote_arrival_phase4b.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_specific_quote_arrival_phase4b.php) | `DB_NAME=skilledworker_backupdb_test DB_PORT=3307 php tests/test_specific_quote_arrival_phase4b.php` | **PASS** (`55` distinct cases, exit `0`) | Full DB + API + concurrency arrival tests; simulated GPS fixes. |
| [tests/test_specific_quote_completion_phase4d.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_specific_quote_completion_phase4d.php) | `DB_NAME=skilledworker_backupdb_test DB_PORT=3307 php tests/test_specific_quote_completion_phase4d.php` | **PASS** (`27` distinct cases, exit `0`) | Mutual completion, proof photo, disputes, concurrency, DB restoration. |
| [tests/test_worker_location.js](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_worker_location.js) | `node tests/test_worker_location.js` | **PASS** (`5` distinct cases, exit `0`) | Mocked browser `navigator.geolocation` & Web Locks. |
| [chapter4_evidence_runner.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/docs/academic/FixItPro_Documentation_Update/chapter4_evidence/chapter4_evidence_runner.php) | `DB_NAME=skilledworker_backupdb_test DB_PORT=3307 php .../chapter4_evidence_runner.php` | **PASS** (`41` distinct cases, `errors: []`, exit `0`) | End-to-end live `api/dss.php`, `AppointmentValidator`, `isWithinBacolodBoundary`, `ArrivalPolicy`. |
| [tests/test_specific_discovery_phase2c.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_specific_discovery_phase2c.php) | `DB_NAME=skilledworker_backupdb_test php tests/test_specific_discovery_phase2c.php` | **FAIL** (`81` passed, `1` failed, exit `255`) | Failed at line 24 (`ALL approved and activated services discoverable for offline future worker`). |
| [tests/test_specific_quote_settlement_phase5b.php](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/tests/test_specific_quote_settlement_phase5b.php) | `DB_NAME=skilledworker_backupdb_test DB_PORT=3307 php tests/test_specific_quote_settlement_phase5b.php` | **FAIL** (`0` completed, exit `255`) | Stale fixture price rejected by catalog range guard (`Full Yard Cleanup labor must be within PHP 1,000.00–2,000.00 per Job`). |
| Physical dual-device mobile GPS travel | N/A | **Not tested** | Not physically executed. |

### Q31. Distinct Executed Test Case Summary (Not Assertions or Repeated Runs)

| Component | Passed | Failed | Not tested | Sources Counted |
| :--- | :---: | :---: | :---: | :--- |
| **Bayesian rating** | `8` | `0` | `0` | 5 workers A–E (`chapter4_evidence_runner.php`) + 3 worked fixtures (`test_dss_scoring54.php`) |
| **Haversine distance** | `6` | `0` | `0` | 5 Bacolod workers A–E + 1 >25 km formula case (`chapter4_evidence_runner.php`) |
| **Availability scoring** | `15` | `0` | `0` | 8 main + 3 extra scenarios (`chapter4_evidence_runner.php`) + 4 Manila timezone boundary cases (`test_dss_scoring54.php`) |
| **Weighted ranking** | `7` | `0` | `0` | 5-worker ranking scenario + 1 exact tie (`G`/`H`) + 1 full-precision rounding-separation case |
| **Eligibility filtering** | `85` | `1` | `0` | 4 excluded workers `F1–F4` (`chapter4_evidence_runner.php`) + 81 passed / 1 failed (`test_specific_discovery_phase2c.php`) |
| **Geofencing** | `9` | `0` | `0` | 2 inside + 3 outside + 3 edge/0.1 m + 1 Banago shoreline (`chapter4_evidence_runner.php`) |
| **GPS tracking** | `7` | `0` | `2` | 5 JS cases (`test_worker_location.js`) + 2 server start/stop gates (`chapter4_evidence_runner.php`); Not tested: physical dual-device travel, physical phone lock/suspend |
| **Arrival verification** | `61` | `0` | `0` | 55 cases (`test_specific_quote_arrival_phase4b.php`) + 6 `ArrivalPolicy::gpsEvidence` cases (`chapter4_evidence_runner.php`) |

### Q32. Manual Computations vs. Actual System Results
- **Tolerance:** `1e-12` (IEEE-754 double precision).
- **Observed Maximum Differences (`evidence.json` & `test_dss_scoring54.php`):**
  - Bayesian rating $B$ (Workers A–E): **`0.0`** (exact bit-for-bit match)
  - Haversine distance (Workers A–E, `AppointmentValidator::haversine` vs `bacolodDistanceKm`): **`1.11e-16` km** (1 ULP IEEE-754)
  - Final weighted score $S$ (Workers A–E + G/H): **`0.0`** (exact match across all 7 ranked workers; `< 1e-12` across all 384 exhaustive combinations in `test_dss_scoring54.php`).

### Q33. Observed Issues & Limitations
- **Resolved:** Legacy `trusted_devices` removed; `db/schema_reconciled.sql` and `verified_schema.json` synced to 47 base tables + 1 view / 89 FKs; full-precision sorting fixed prior to rounding.
- **Unresolved Test/Fixture Defects Observed Today:**
  1. `tests/test_specific_discovery_phase2c.php:24` failed (`ALL approved and activated services discoverable for offline future worker`) under current cutover catalog state — requires investigation of `SpecificServiceDiscovery::search()` for multi-service offline future filtering.
  2. `tests/test_specific_quote_settlement_phase5b.php` failed at fixture setup because its hardcoded `Full Yard Cleanup` labor price falls outside the updated `service_catalog` reference range (`PHP 1,000.00–2,000.00 per Job`).
- **Untested Scenarios:** Physical dual-device field GPS travel (Q26) and physical mobile screen-lock/OS-suspension behavior (Q27 #8).

---

## H. Comparison with Objectives, Strengths, Limitations & Workflow (Q34–Q37)

### Q34. Chapter I Objectives Status (from `FixItPro_Chapters_1-3_UPDATED.docx`, Section 1.2)

| Chapter I Specific Objective | Implementation Status | Test Status | Supporting Evidence |
| :--- | :---: | :---: | :--- |
| **1. Bacolod City location feature** (filter eligible workers, interactive map, booking-specific travel tracking, GPS or manual arrival) | **Implemented** | **Tested (Simulated GPS); Not tested (Physical Field)** | `isWithinBacolodBoundary()` (9/9), `test_worker_location.js` (5/5), `test_specific_quote_arrival_phase4b.php` (55/55). |
| **2. Booking, quotation/offer, scheduling, rescheduling, cancellation, dispute, completion & availability workflows** | **Implemented** (evolved from multiple offers to specific-service itemized quotations) | **Partially Tested** | `AppointmentValidator` (11/11), `test_specific_quote_completion_phase4d.php` (27/27), `test_release_filter.php` (506/506); `phase5b` settlement fixture needs price-range update. |
| **3. Rule-based DSS ranking** (40% Bayesian rating, 40% proximity, 20% availability; customer chooses provider) | **Implemented** | **Tested** | `test_dss_scoring54.php` (1,170/1,170), `chapter4_evidence_runner.php` Q2/Q6/Q11/Q16/Q17 (0.0 diff). |
| **4. Completion records, Cash Payment Acknowledgment, reviews, notifications & admin oversight** | **Implemented** | **Partially Tested** | `test_specific_quote_completion_phase4d.php` (27/27), `test_release_filter.php` (506/506); `phase5b` settlement test blocked by stale fixture price. |

### Q35. Strengths Demonstrated by Actual Testing
- **Exact mathematical reproducibility:** `0.0` discrepancy between manual and system DSS scores across live API calls and `< 1e-12` across 1,170 automated checks.
- **Deterministic, transparent tie-breaking & explainability:** Full-precision sorting before rounding, `id ASC` tie-breaking, and explicit zero-review messaging without fabricating star ratings.
- **Strict pre-ranking eligibility & credential enforcement:** Expired credentials, unverified accounts, unapproved services, and non-working days are excluded before scoring; 89 InnoDB FKs (10 composite) enforce integrity at the DB layer.
- **Race-safe arrival & completion state machines:** Phase 4B (55/55) and Phase 4D (27/27) prove concurrent arrival/cancellation and completion/dispute races always produce exactly one coherent winner and restore exact DB state.

### Q36. Limitations Encountered
- **Observed Issues:** Two legacy/phase test scripts (`phase2c` offline multi-service discovery case and `phase5b` stale `Full Yard Cleanup` price fixture) failed under the current catalog; Banago saved reference point `(10.6960, 122.9450)` sits offshore in the simplified `bacolod-land.geojson` display overlay (though accepted by `bacolod-boundary.geojson`).
- **Design Limitations:** Web browser Geolocation API cannot guarantee background/screen-locked GPS updates (`worker_location.js` pauses on `visibilitychange`); straight-line Haversine distance does not reflect road travel time or traffic; default `BOOKING_TRAVEL_BUFFER_MINUTES = 0` unless configured per booking; `BOOKING_MAX_HORIZON_DAYS = 0` imposes no upper date cap.
- **Future / Deployment Risks:** Physical dual-device mobile GPS accuracy under indoor/urban-canyon conditions has not yet been field-tested; local XAMPP deployment uses HTTP until production TLS is configured.

### Q37. Current Booking & Settlement Workflow (Reconciling Multiple Booking Offers vs. Quotation-Based Workflow)
- **Active Cutover Mode:** `SPECIFIC_QUOTE_CUTOVER_ENABLED = true` in [includes/config.local.php:37](file:///c:/xampp/htdocs/Skilledworkers2-backup-20261122/includes/config.local.php#L37) (`BookingPricing::specificQuoteEnabled()` returns `true`). The legacy `legacy_hourly` Multiple Booking Offers path (`FIXITPRO_MULTIPLE_BOOKING_OFFERS=1`) is retained only for historical/backwards-compatible records and explicitly guarded by `ck_3a_model` (`bookings` CHECK constraint).
- **Implemented Specific-Quote State Machine:**
  1. **Specific-Service Request:** Customer selects active catalog services → creates `bookings` (`booking_model = 'specific_quote'`, `status = 'quotation_pending'`) + `booking_requested_services` + `booking_scheduling_preferences`.
  2. **Itemized Quotation & Acceptance Reservation:** Worker submits versioned `booking_quotations` + `booking_quotation_items` + `booking_quotation_services` (validated against catalog price ranges in `QuotationRequestService.php:115`). Only upon **customer quote acceptance** does the booking set `accepted_quotation_id`, `reservation_confirmed_at`, and transition to `accepted`, running `AppointmentValidator` conflict/overlap checks under `FOR UPDATE` locks.
  3. **Travel, Arrival & Safety:** Customer authorizes travel → worker departs (`booking_travel_authorizations.status = 'departed'`) → live GPS tracking starts → both parties independently confirm arrival (`30 m` GPS or documented manual fallback, verified by Phase 4B 55/55) → both acknowledge on-site safety → worker starts work (`in_progress`).
  4. **Itemized Completion & Independent Cash Settlement:** Worker submits itemized completion report with proof photo → customer independently confirms (`completed`) or disputes (`requires_admin_review = 1`, verified by Phase 4D 27/27) → independent cash settlement & acknowledgments recorded in `booking_settlements` and `booking_payment_acknowledgments` (`booking_payment_events`), with zero online payment processing.
