# Task 3.3 pre-edit audit

start_travel in api/booking.php calls BookingService::startTravel; job_action only
accepts/declines and navigate.php redirects to the dashboard. The service locks
profile then booking and rejects ownership/state/duplicate/proposal violations,
but never compares scheduled_at to the Manila date or independently revalidates
the worker's active/approved account. Dashboard enables Mark En Route for every
accepted unstarted booking. Direct API requests therefore bypass any date intent.

GPS GET requires accepted state and travel timestamps, ownership, freshness and
active accounts; booking-scoped GPS POST also requires explicit travel start.
Acceptance alone does not expose customer live tracking. No single-travel-session
conflict restriction exists in startTravel; do not invent one here. Existing online
presence GPS updates are separate and must not be redesigned.

Plan: shared server-side Manila calendar-date policy, enforced in the locked service
with active-worker/account checks, used by dashboard and existing status refresh.
Reject new starts before/after scheduled date; preserve already-started sessions
across midnight and existing arrival/completion logic. Preserve confirmation and add
loading/double-submit protection. No schema/GPS-interval/pricing/dispatch change.
Phase 2 pricing regression currently starts travel on a future fixture; adjust only
that fixture's schedule to today before travel to respect the newly approved rule.
Preserve all uncommitted source via private before-copies; no live SQL or Git changes.
