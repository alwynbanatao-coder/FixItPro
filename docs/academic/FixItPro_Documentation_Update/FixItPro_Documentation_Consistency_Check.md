# FixItPro Documentation Consistency Check

| Check | Result | Evidence or limit |
|---|---|---|
| Browser-based PHP application, not a native app | Pass | Role pages and Chapter 1/3 descriptions |
| Bacolod City service area | Pass | Discovery and geofence source; scope text |
| Customer selects worker; no automatic assignment | Pass | Booking flow and Figures 4, 8–10 |
| Multiple pending booking offers and worker response | Pass | `AppointmentValidator`, worker dashboard, booking status schema |
| Booking states and history | Pass | `bookings.status` enum and `booking_status_history` |
| DSS weights and future availability interpretation | Pass | 40% quality, 40% distance, 20% availability; scoring report and source |
| Travel GPS and arrival | Pass | Authorized travel sharing; explicit GPS or independent manual arrival; no automatic GPS-only transition |
| Cash Payment Acknowledgment | Pass | Worker record, customer confirmation/discrepancy, admin monitoring; no gateway or platform payout claim |
| Administrator OTP and access controls | Pass | Active authentication and role checks; retired trusted-device flow omitted |
| Database architecture | Pass | Read-only live schema query: 31 tables, 55 declared foreign keys; no `trusted_devices` |
| Figure numbers and captions | Pass | Figures 1–12 in order; Figure 12 uses four full-size current-screen plates |
| UML and DFD notation | Pass | Figure 8 has three actors, a system boundary, use-case ovals, and associations; Figure 10 has external entities, six numbered processes, five stores, and labeled directional flows balanced against Figure 9 |
| ERD completeness | Pass | Figure 11 has readable core PK/FK links and cardinalities; Appendix A is embedded in both documents with 31 tables and 55 foreign-key pairs |
| References | Pass | Existing reference paragraphs unchanged by structural comparison |
| Evaluation results | Pass | Planned research evaluation remains future tense; no survey or UAT result invented |
| Word package and image integrity | Pass | Both DOCX ZIP packages valid; manuscript has 18 embedded images, including four screen plates, two corrected chapter illustrations, and the full ERD |
| Page-by-page visual render | Pending | `render_docx.py` cannot locate bundled `soffice.exe`; page raster review requires a Word or supported LibreOffice environment |
| Figure 12 authenticity | Pass with scope limit | Four fresh captures from current public pages; protected role screens were not captured or claimed |

Both Word appendices embed the complete physical ERD and tabulate the schema relationships. Editable SVG and Mermaid sources and `verified_schema.json` are also supplied. Figures use actual table names and exclude retired authentication and overtime billing structures.
