# Task 5.2 audit (before implementation)

Branch verified: `phase5-geofencing-dss`. Existing Task 5.1 and unrelated `.gitignore`, `SYSTEM AGENTS.md`, `index.php` changes preserved in external `task52-before` checkpoint. No live database access.

Confirmed defects:
- DSS schedule filtering defaults to 2 hours, ignoring the booking duration, and does not distinguish a date-only search from unrestricted browsing. Unfiltered discovery includes workers with no active services.
- Public worker profile lacks active/email/admin approval restrictions and includes inactive services; legacy NULL advance defaults differ from booking validation.
- Booking search has no request sequencing/abort protection, adds a document popup handler on every result, leaves stale list entries on failure, and does not clear stale selected-worker configuration when service changes.
- Discovery availability is presence, not a reservation guarantee. Backend creation/acceptance/rescheduling already revalidate authoritative eligibility and duration; retain that transaction logic.
- Slot requests omit selected service eligibility. Changing worker can retain an old slot; changing top-level filters needs to invalidate selections.

Plan: validate filter input, apply shared appointment validation with selected duration/service and date-only available-slot checks, preserve ranking/explanation code. Synchronize client request/selection state and public profile gates. Preserve city geometry, radius removal and saved-public-pin privacy. Use fresh canonical `fixitpro_discovery52_test` with identity guard and disabled external email. No schema changes required. Record broader visual issues for Phase 6.
