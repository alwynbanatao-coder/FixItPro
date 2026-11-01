# Task 3.2 root cause (before code changes)

Branch phase2-booking-pricing contains uncommitted Phase 2/Task 3.1 and user work;
preserve it. No live SQL, branch change, commit, deletion, or schema change.

Flow: customer booking helper -> BookingService::createBooking -> validator with
creation lead time -> stored pending_expires_at -> shared pending queue -> either
worker action endpoint -> BookingService::accept -> same validator. Acceptance
currently reuses the creation lead-time and offline/tomorrow checks, even though
the request is pending and its stored deadline has not passed. The service checks
expiry before/after validation, but has no separate scheduled-start boundary and
relies heavily on endpoint authorization. Unexpected database errors can reach
the public action response.

Plan: explicit acceptance context in the existing validator, keeping creation and
reschedule policies unchanged. Acceptance skips creation lead time and the offline
same-day/tomorrow creation restriction, but keeps current availability opt-in,
verification, service, hours, blackout, duration, overlap, and geofence checks.
Validate actor/ownership, retain profile -> booking locking order, reload state,
lock/revalidate account approval, and check expiry and start before committing.
Never change deadline, schedule, duration, pricing snapshots, or fees. Use a protected
server clock method and injectable validator clock for deterministic boundary tests;
no request field can select the clock or acceptance context. Business errors use
DomainException; unexpected failures get generic public messages and server logging.
Maintenance already follows pending_expires_at with the established legacy fallback;
no maintenance or dispatch UI redesign is required.
