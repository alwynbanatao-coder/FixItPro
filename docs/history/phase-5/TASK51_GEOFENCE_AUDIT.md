# Task 5.1 audit — before implementation

Baseline: clean `phase5-geofencing-dss`, commit `1b400cd` (completed Phase 4 checkpoint). No branch operations or live database access.

Confirmed causes:
- `AppointmentValidator::validateAppointment()` rejects addresses beyond `service_radius_km`, affecting creation, acceptance, rescheduling and slot validation.
- `api/dss.php` independently drops workers outside their individual radius before ranking. Outside customer coordinates silently become the city centre.
- `includes/config.php` and `customer/book.php` embed a hand-drawn 12-point polygon. `assets/data/bacolod-boundary.geojson` is unused and its claimed admin level differs from the actual source.
- Booking JavaScript fails open when polygon data is missing. Reverse geocoding uses a broad rectangular bounding box. Worker profile map accepts pins which the profile backend later rejects.
- Dashboard's display circle is described as service coverage. Worker profile incorrectly describes radius as an active matching restriction.
- Booking POST casts malformed coordinate input and replaces missing/partial coordinates with undocumented barangay approximations. Those are not verified destinations; preserve address-only/manual-arrival support without fabricating a pin.

Source verification: downloaded the public OSM relation `11349321` full JSON, verified Bacolod / administrative / admin_level 6 / relation version 18. Reassembled original outer-way nodes without simplification using `tests/import_bacolod_boundary.js`: all 547 bundled vertices match the source. Retain that geometry, correct metadata and record provenance/hash. OSM is community-maintained, not a legally certified cadastral boundary. Original file preserved in the external task checkpoint.

Scope: mandatory city eligibility only; ranking weights/formula, pricing, scheduling, 100m arrival threshold, GPS publication rules and historical records remain unchanged. No schema change needed. Use a fresh `fixitpro_geofence51_test` initialized from canonical installer, verify identity before writes; synthetic fixtures only.
