# Task 5.4 — approved Candidate A methodology

Status: Candidate A and full-precision recommendation sorting were explicitly approved in the implementation request. Candidate B below is retained for comparison only and is not implemented.

## Unchanged components

For review count n, average rating r and straight-line saved-pin distance d km:

`B = (n*r + 10.5)/(n+3)`; `R = clamp(B/5,0,1)`; `D = 1-min(d/25,1)`.

`Score out of 100 = 100*(0.40*R + 0.40*D + 0.20*A)`.

The 25km distance constant is a normalization scale, not a service restriction. Eligibility, city boundary, service approval, schedules, lead time, reservation conflicts and booking-time prices remain authoritative and unchanged.

## Approved Candidate A

After eligibility: a requested date later than today's date in trusted `Asia/Manila` time gives A=1. Same-day and unscheduled requests retain A=1 for online/idle, A=0.3 for online/busy, and A=0 for offline. Offline same-day creation is still excluded by eligibility. Future date-only searches still require at least one valid start; exact searches require their chosen interval. `immediate` retains existing date-only/no-date browsing semantics and grants no lead-time bypass.

This removes current-presence penalties for an unrelated future appointment. Future workers with identical valid appointment suitability get identical availability points; their rank is then determined by rating and distance. Same-day and unscheduled presence remains a heuristic, not a prediction of responsiveness or attendance.

## Alternative Candidate B — not implemented

Exact eligible appointments: A=1. Date-only searches: A=K/5, where K counts feasible standard starts for the requested duration using AppointmentValidator. No-date browsing: neutral A=1, without asserting any schedule was checked. This uses actual calendar flexibility but favors workers with wider hours or fewer reservations. It would require separate approval; no such ranking criterion is active.

Existing fields supporting the analysis: worker online/advance preferences, user approval/email/activity, category associations and category activity, worker weekly schedules/blackout dates, booking schedule/duration/status and request deadlines. No response-time, attendance, future GPS or forecasting signal was invented. Static public service pins are not live GPS; their existing discovery-versus-booking distinction is preserved.

## Independently calculated example

All three synthetic workers pass the same future appointment eligibility. C is currently busy but its reservation does not overlap the requested future interval. B accepts advance bookings.

| Worker | Average / reviews | Distance | Status | Bayesian rating | Rating points | Distance points |
|---|---|---|---|---|---|---|
| A | 4.2 / 20 | 2km | Online idle | 4.108695652 | 32.869565 | 36.8 |
| B | 4.8 / 30 | 1km | Offline advance | 4.681818182 | 37.454545 | 38.4 |
| C | 4.6 / 10 | 4km | Online busy | 4.346153846 | 34.769231 | 33.6 |

Final score = rating points + distance points + 20*A.

| Context | Current model totals A/B/C | Candidate A totals A/B/C | Candidate B totals A/B/C |
|---|---|---|---|
| Exact future appointment | 89.669565 / 75.854545 / 74.369231 | 89.669565 / 95.854545 / 88.369231 | 89.669565 / 95.854545 / 88.369231 |
| Future date only, K=2/5/3 | 89.669565 / 75.854545 / 74.369231 | 89.669565 / 95.854545 / 88.369231 | 77.669565 / 95.854545 / 80.369231 |
| Exact same-day eligible interval | 89.669565 / excluded / 74.369231 | 89.669565 / excluded / 74.369231 | 89.669565 / excluded / 88.369231 |
| Same-day date only, K=2/—/3 | 89.669565 / excluded / 74.369231 | 89.669565 / excluded / 74.369231 | 77.669565 / excluded / 80.369231 |
| No appointment selected | 89.669565 / 75.854545 / 74.369231 | 89.669565 / 75.854545 / 74.369231 | 89.669565 / 95.854545 / 88.369231 |

Future exact ranking changes from A>B>C to B>A>C. Candidate B date-only ranking would be B>C>A. No-date Candidate A preserves A>B>C. For three otherwise identical future workers (4.5 stars, six reviews, 5km), old online/idle, online/busy and offline totals are 85.333333, 71.333333 and 65.333333; approved Candidate A makes all 85.333333, with exact ties resolved by user ID ascending. A five-star worker with an overlapping requested appointment is excluded before any score is assigned.

The proposal-stage read-only calculations executed independently in PHP and JavaScript and matched. The in-memory candidate grid passed 9,806 bounds/determinism/neutrality/synthetic-gating assertions. Those were mathematical proposal checks, not database integration tests. Actual implementation tests are reported separately in TASK54_DSS_SCORING_REPORT.md.

## Approved precision change

Keep raw score, Bayesian rating and distance in the internal candidate rows until sorting. Preserve existing primary sort modes and ID tie-breaks; round only when constructing the public display response. For example, identical workers at 2.000km and 2.001km both previously rounded to score 0.9013. Their raw scores are 0.9013333333 and 0.9013173333, so the nearer/higher-scoring worker now sorts first even when displayed scores match. Component/display rounding remains unchanged and can produce an apparent sum difference; no weight or allocation adjustment is made to force rounded points to sum.

Recommendation explanations must distinguish future interval eligibility, future date-only open slots and present-status scoring. Scores are ranking indices, not probabilities or reservations. Booking and acceptance still revalidate every mandatory rule. No additional methodology approval is pending for Candidate A/full-precision sorting; Candidate B and any future reliability model remain unapproved.
