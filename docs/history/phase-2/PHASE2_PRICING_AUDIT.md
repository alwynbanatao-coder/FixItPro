# Phase 2 pricing audit and implementation decisions

Recorded before pricing functions were modified, 2026-10-31.
Baseline: clean `phase2-booking-pricing`, commit 1393a7d (Phase 1).

Current behavior: the customer selector offers 1,2,3,4,5,6,8 hours but only changes
JavaScript estimates, which impose an unsupported universal two-hour minimum.
Creation stores one hour and one current hourly rate in the overloaded
duration_hours/total_price fields. Scheduling always reserves two hours, including
existing reservations. Completion overwrites those fields using the latest profile
rate, elapsed time rounded up to half hours, one-hour minimum, eight-hour automatic
cap, and administrator review above twelve hours. Phase 1 approval is transactional
and must remain so. No worker minimum-billing field exists.

Decisions:

- Customer estimated duration: whole hours 1–8; fractional input is rejected.
  Default remains two hours. Workers choose minimum billing in half-hour increments
  from 1–8 hours, default one hour for backward compatibility. Minimum billing does
  not expand the anticipated working interval; selected duration controls it.
- Add one worker minimum-duration field. New bookings snapshot hourly rate,
  minimum duration, estimated duration, estimate, and pricing method. Monetary
  calculations use integer cents; no service fees or payment integration.
- Preserve duration_hours/total_price as legacy billable/final fields. New bookings
  keep them NULL until completion. Store actual elapsed hours separately. Estimates
  remain unchanged at completion or administrator approval.
- Normal final billing: snapshot rate times max(snapshot minimum, rounded actual
  half hours), capped at eight automatic billable hours. Above twelve actual hours
  requires existing administrator review. The estimate is never automatically
  substituted for the final amount.
- Legacy rows retain NULL snapshots. Existing reservation behavior falls back to
  two hours, not legacy duration_hours (which has mixed historical meaning).
  Existing completed amounts remain untouched. Unfinished legacy jobs without an
  agreed-rate snapshot go to administrator billing review at completion rather than
  silently using a current rate. This is an intentional integrity safeguard.
- Acceptance and rescheduling reuse each booking's stored estimated duration.
  Every overlap check uses each existing reservation's own duration. Worker-profile
  locks serialize creation and schedule changes. Add a composite worker/status/time
  index for these checks. DSS ranking is unchanged; selected-worker slots are the
  authoritative duration-aware availability check.
- Additive migration only: no deletions, destructive DDL, fabricated historical
  estimates, or automatic backfill of historical rates. Apply to a restored isolated
  _test database and verify before updating the live schema.
