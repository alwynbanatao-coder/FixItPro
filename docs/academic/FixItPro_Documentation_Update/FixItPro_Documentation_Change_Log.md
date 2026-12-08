# FixItPro Documentation Change Log

## Source and verification basis

- Reviewed the supplied Chapters 1–3 manuscript, active PHP pages and services, `db/install.sql`, applied migration files, and implementation reports. `docs/SYSTEM_WORKFLOW.md` was treated as a historical specification where it conflicted with current code.
- Queried `information_schema` on the local `skilledworkers` database in a read-only transaction. The current database has 31 base tables and 55 declared foreign keys. `trusted_devices` is absent. The schema snapshot in `FixItPro_Figures_Source/verified_schema.json` contains metadata only.
- No application source, database record, or database schema was changed.

## Manuscript edits

- Chapter 1: corrected the location and arrival description; described customer-selected multiple booking offers, worker responses, Cash Payment Acknowledgment, and the implemented web scope. Clarified the 40/40/20 DSS weights and added an objective for completion and acknowledgment records. Replaced the older workflow illustration with an updated three-role diagram that omits worker income, platform payments, and general-user OTP claims.
- Chapter 2: retained the literature, cited studies, related-system comparison, and reference entries. Replaced the Input–Process–Output–Feedback illustration with one showing geofencing, rule-based DSS ranking, customer selection, Multiple Booking Offers, service completion, and Cash Payment Acknowledgment.
- Chapter 3: aligned the architecture, local XAMPP deployment, security, integration, use cases, DFD description, ERD explanation, database summary, and interface description with current code and schema. Kept the planned evaluation in future tense and preserved the ISO/IEC 25010 methodology.
- Replaced the outdated principal schema table content with current table names and fields. Preserved the manuscript's page setup, chapter hierarchy, front matter, and reference entries.

## Figure edits

- Replaced the ten old Chapter 3 illustrations and corrected the sequence to Figures 1–12. The original chapter lacked Figures 8 and 12 and labeled the use case figure as 9.
- Corrected Figure 1 with activities specific to each Agile stage; Figure 8 with actors, a system boundary, oval use cases, and associations; Figure 10 with numbered DFD processes, external entities, logical stores, and balanced labeled flows; and Figure 11 with a readable core PK/FK relationship view and cardinalities. Editable SVG and PNG sources are included.
- Embedded Appendix A in both Word documents. It includes the full 31-table physical ERD and legible tables of all primary keys and 55 declared foreign-key pairs with cardinalities. The editable SVG and Mermaid sources remain available separately.
- Figure 12 now uses fresh Playwright browser captures of current public worker discovery, login, customer registration, and worker registration pages. The four full-size plates make form text readable. Protected role pages are not represented as current captures.
- Added a concise explanation beside each figure in both Word deliverables.

## Remaining researcher review

1. Confirm the approved research wording, particularly whether the added specific objective and the distinction between implemented prototype and planned pilot evaluation match faculty guidance.
2. Recheck citations and related-system claims against the final approved bibliography. Existing citations and reference entries were preserved; no new academic source was invented.
3. Capture protected role screens separately if the faculty requires them; no authenticated customer, worker, or administrator session was available for fresh screenshots during this revision.
4. Perform a final page-by-page check in Microsoft Word. The bundled `render_docx.py` could not start because `soffice.exe` is absent from the runtime. Structural, image-dimension, and source-diagram checks passed, but page raster inspection remains unavailable on this host.
