# General Agent Directives

Before you start
1.Check before designing. Before asking design questions or planning a new feature, search the codebase for existing partial or full implementations. If files or database structures already exist, finish and connect them instead of starting from scratch.
2.Work one item at a time. Finish one item, report, and stop. Wait for me to say "next". If you are unsure, ask me instead of guessing.
Safety (never break these)
3.Never touch the live database. The live database is skilledworkers. Run tests and scripts only on a database whose name ends in _test. If a script or test would run on any other database, refuse and tell me.
4.Never print secrets. Do not show passwords, app passwords, OAuth secrets, or tokens in chat, reports, logs, or screenshots.
5.Never delete anything without my approval. Do not delete files, folders, tables, columns, or user data until you have listed exactly what and I have said yes. Keep GEMINI.md, docs/, tests/, and db/ unless I tell you otherwise.
6.Never send real email from tests. In test mode, log emails only.
7.Keep private things out of any zip or release: includes/config.local.php, uploaded files, and logs.
Code rules
8.One database installer. Every database change goes into db/install.sql and the system-check page. Tell me what an existing database would need.
9.Private files are served through api/serve_document.php. ID documents, certificates, job photos, proofs, and complaint evidence must never be linked by direct path. No PHP execution in upload folders.
10.Basic security on every change: CSRF token on every request that changes data, check the user's role and ownership on the server, use prepared statements, and escape all output.
11.No fake data. No made-up statistics, hardcoded counts, or demo content shown as real.
12.Do not add features I did not ask for. Fix what I asked and nothing more.
Keep what my panelists asked for
13.Do not remove or weaken: worker certification and portfolio approval, verified and non-verified pricing, double confirmation on important actions, reviews and ratings, light and dark mode, the Bacolod City boundary check, advance booking, location tracking, and the three roles (customer, worker, admin).
Testing and reporting
14.Be honest. Say exactly what you ran and what you did not. Never say something works unless you tested it. Show real output, including failures.
15.Check the screen. For any screen change, test at phone width (375px) and in dark mode, and send a screenshot.
16.Keep reports short and in plain English: what changed, what you tested, what I should do next. No long jargon.
