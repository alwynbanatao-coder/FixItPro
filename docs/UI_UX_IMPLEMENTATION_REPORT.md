# Approved UI/UX improvements

Implemented 2026-11-04, following UI_UX_AUDIT_AND_IMPROVEMENT_PLAN.md.

## Delivered

1. Customer discovery defaults to the worker list. Map/split views remain available. A compact service/date/time summary accompanies results. Empty results offer Change date or time and Clear filters; clearing also resets the date and sort. Load failures preserve selections and offer Retry search. Search status exposes busy/live feedback.
2. Both customer maps display a sourced land footprint instead of a circle or marine administrative outline. The generated asset intersects the existing administrative boundary with geoBoundaries' pinned NAMRIA/PSA/OCHA land dataset. Only display geometry changed. The server's existing booking boundary remains authoritative.
3. Shared filled buttons use accessible orange/green action shades while the approved orange authentication panel remains intact. Upload keyboard handling, a native portfolio-preview button, and lower toast positioning improve interaction. Shared workflow styles provide reusable search recovery, setup, dialog and navigation patterns.
4. Worker active-job content precedes setup. Completed setup collapses behind Review setup; incomplete setup shows the next requirement and an expandable checklist. Pending approval is labeled Check review status. Customer tracking milestone text is larger.
5. Admin navigation groups existing destinations into Operations, Review queues and Administration. Billing review uses a native dialog with associated labels, Escape dismissal and focus restoration; it is centered, scrollable on short viewports and stacks its actions on narrow screens.
6. Public copy explains worker comparison and arrival in ordinary language, replaces unsupported adoption language, and offers appointment search from the empty worker section. SweetAlert is loaded once through the header instead of twice.

## Verification

- PHP lint passed for changed PHP templates/helpers and JavaScript syntax checks passed.
- Database-free regression checks: 46 public workflow, 40 worker readiness, 479 booking-error safety, and 562 JavaScript boundary checks passed.
- Land-display checks confirm containment within the saved administrative boundary and exclusion of selected sea and neighboring-city samples.
- Current-template synthetic previews passed 105 checks with no JavaScript page errors: booking recovery, compact ready-state onboarding, native billing review, worker registration and login at 375, 768 and 1280 CSS pixels in light/dark themes. Thirty captures are under output/ui-audit/approved-*.png.
- New filled primary/secondary button text contrast is 5.18:1 / 5.48:1 against white labels.
- Separate final browser checks verified the rendered land overlay and centered/scrollable billing dialog at all three widths, both themes, and 520px viewport height, including Escape and focus restoration. No JavaScript page errors in that final check.
- Visual inspection caught and corrected dialog centering and a clipped mobile confirmation label. Native upload activation was reached with Enter; the repeatable matrix intercepts the input click to avoid the CLI file-picker modal guard.
- Mechanical scan: 149 signals (146 advisories, three hidden upload-preview image warnings). Image warnings are not displayed broken images; font/color/radius advisories require context and do not constitute 149 confirmed defects. Scan scopes differ from the initial audit, so counts are not a score comparison.
- Live database, real account submissions, booking transitions, real GPS and production performance were not exercised. The previews omit production authentication/header behavior and use synthetic data. No claim of full accessibility compliance, physical-device testing or improved LCP is made.

## Geographic data limitation

60 of the 61 legacy barangay reference coordinates fall inside the generated land footprint. The saved Banago point (10.6960, 122.9450) falls just offshore in this source. The overlay was not expanded into water to accommodate it, and the reference point was not silently moved. This is a reference-coordinate/source discrepancy, not evidence that Banago's land is excluded.

The land dataset represents 2020 geometry and is simplified; reclaimed areas and shoreline changes require newer authoritative data. The source URL, licence, hashes and clipping method are recorded in assets/data/bacolod-land.geojson. This map is not a cadastral survey.

Rebuild with tools/build_bacolod_land.py and the pinned source after installing Shapely in a build environment. The PHP application does not require Python, Shapely or an online boundary service.

## Artifacts

- Map: output/ui-audit/approved-land-map.png
- Narrow dialog: output/ui-audit/final-admin-375-light.png
- Browser matrix: tests/ui_plan_browser.js and tests/ui_plan_preview.php
- Short-screen check: tests/ui_plan_final_browser.js
- Geometry regression: tests/test_land_coverage.js
- Mechanical scan: output/ui-audit/approved-detector.json

Further performance optimization should use measured baseline timings; the delivered duplicate-script removal is a concrete reduction in repeated evaluation, not a measured speed-up.
