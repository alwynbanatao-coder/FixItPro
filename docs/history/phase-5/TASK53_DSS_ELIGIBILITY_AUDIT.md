# Task 5.3 eligibility audit

Inspected current DSS query, shared appointment validation, booking creation/acceptance/rescheduling, canonical schema, profile moderation/onboarding, maps, and Tasks 5.1–5.2 reports. Branch `phase5-geofencing-dss`; uncommitted work preserved in external `task53-before` checkpoint.

Existing rules: active worker account, verified email, administrator approval (`users.is_verified`), linked profile, active offered category, online or advance-enabled availability, valid saved public service pin for discovery. Requested appointments use shared lead-time, weekly schedule, blackout, horizon, duration and reservation checks. Category associations have no independent active flag: an offering is active when its association exists and its category is active. Certification approval remains separately managed; no blanket certification prerequisite is present in booking eligibility.

Confirmed gaps: candidate SQL checks category membership but subsequent appointment calls omit `category_id`, so revalidation is weaker than booking's service-aware call. Date/time request validation occurs after candidate DB work. Today/date-only discovery and today's availability indicator can repeat identical worker/slot validation queries. Filter and score logic are interleaved in the API.

Minimal correction: validate request fully before candidate query; carry an authoritative matching active category into shared appointment checks; reuse identical appointment results only within this read-only discovery request; preserve scoring inputs, formulas, sort and explanation text.

Location-policy evidence: installer explicitly defines service_lat/service_lng as worker-defined saved service location; onboarding labels the pin optional. Tasks 5.1–5.2 explicitly preserve direct booking without a worker base pin. Discovery's pin gate supports map/proximity calculations, not qualification to travel citywide. Preserve this distinction; never substitute private profile/home/live GPS coordinates. Static pins have no dedicated verified-at timestamp. Their geographic validity is checkable; their physical currentness is not. An expiry policy would require a separately approved business rule and possibly schema work. No such policy invented.

No new account, certification, location-age or no-date scheduling policy will be introduced. Unscheduled browsing cannot promise a particular appointment; submission and acceptance must revalidate. Use fresh canonical `fixitpro_eligibility53_test`, synthetic fixtures and no external email.
