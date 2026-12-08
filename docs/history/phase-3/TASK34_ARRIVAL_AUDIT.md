# Task 3.4 source audit (before implementation)

- Branch: `phase2-booking-pricing`; existing changes retained. Current copies of affected files saved outside the repository in the private Task 3.4 artifact directory before edits.
- `BookingService::arrived()` accepts an assigned worker's unsupported declaration and writes `arrival_method=manual`. It does not consult GPS or an approved arrival request. The dashboard posts directly to this path.
- `BookingService::start()` checks only `status=arrived`; it lacks service-level worker ownership, current account validation, and evidence checks. Previously self-reported records can therefore enable work.
- `requestManualArrival()` / `resolveManualArrival()` already implement customer/admin fallback with profile → booking → request locks. They need service-level active-role validation, full travel-session requirements, checked conditional resolution, and consistent request/audit UI.
- `api/geofence.php` validates 60-second freshness, accuracy at most `MAX_ARRIVAL_ACCURACY_METERS` (50 m), Bacolod containment, ordering and travel state, but stores the latest fix per worker without booking identity. Arrival tolerance is `SHARED_GEOFENCE_RADIUS_METERS` (100 m).
- `customer/includes/book_helpers.php` substitutes barangay coordinates when no pin is supplied. `bookings.lat/lng` do not record exact-destination provenance. Treating all existing coordinates as exact would permit false GPS arrival.
- `api/booking.php` is the existing protected action controller; job_action handles accept/decline and navigate redirects to the dashboard. No additional arrival endpoint is needed.
- Customer tracking and admin booking pages already offer manual-resolution controls. Admin lacks a reject action; worker lacks request/pending UI. Some tracking text labels every arrival as an unsupported worker report.

Implementation: retain existing statuses, request table, arrival evidence fields, locks and notifications. Add default-false destination confirmation and nullable GPS booking binding; no historical inference/backfill. Validate stored fresh session-bound GPS in arrived(), retain independent manual approval, and require verified evidence before start(). Installer/system-check schema discovery remains canonical. Only synthetic `_test` databases will be used; live database is untouched.
