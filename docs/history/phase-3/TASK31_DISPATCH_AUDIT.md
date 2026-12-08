# Task 3.1 dispatch audit (before implementation)

2026-10-31. Existing branch phase2-booking-pricing contains uncommitted Phase 2
work and user edits to GEMINI.md. No branch change, reset, commit or live database
write is authorized. Relevant original files are copied outside the web root before
editing so the existing work remains recoverable.

Root causes:

1. worker_dispatch.php chooses oldest created pending row with LIMIT 1, then checks
   a five-minute display window. An old row starves every newer request.
2. Booking creation already stores pending_expires_at (24-hour policy bounded by
   scheduled_at). Acceptance and maintenance use it, but popup uses created+300s.
   Legacy NULL deadlines have an existing created+24h/scheduled_at fallback.
3. Popup pauses polling, decrements a local counter, and auto-declines on timeout.
   This changes status based on an unrelated browser deadline.
4. Dashboard selects every pending row, including expired ones; popup/list use
   separate retrieval rules. Popup acceptance hides the whole requests container.
5. Decline trusts the caller's stale booking and does not check expiry under a lock.
   Frontend decline reports success even for unsuccessful HTTP/JSON responses.
6. There is no close/reopen path or poll-failure message, and repeat polling can
   replay the same alert. Existing test assumes five-minute expiry, hardcodes another
   test database in subprocesses, and deletes fixtures; it cannot validate this task.
7. The active-job wrapper hides the main request list after acceptance. Shared alert
   initialization also consumes ordinary alerts, including hidden error panels;
   dispatch needs the existing alert-persistent marker to retain its live status UI.

Plan: share deadline and eligible-queue retrieval between server list and API; filter
before deterministic deadline/id ordering without LIMIT; expose explicit +08:00 ISO
deadline and server time; use a monotonic client/server time anchor; continue polling
with stale-response protection; make close a local dismissal with explicit reopening;
refresh both list and popup from the same read-only response; expired UI disables
actions without POSTing decline; acceptance/decline revalidate expiry transactionally.
Preserve existing scheduling/availability validation, pricing, verification, CSRF,
ownership, notifications, statuses and maintenance policy. No schema change needed.
