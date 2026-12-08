# FixItPro documentation index

Source code and current safety directives govern behavior. Implementation reports describe verification at the time they were written; they are not proof of production deployment or an instruction to execute old scripts.

## Current entry points

- [Project README](../README.md): installation, operating notes, release packaging and test guards.
- [GEMINI](../GEMINI.md), [system roles](../SYSTEM%20AGENTS.md), [product context](../PRODUCT.md): safety, business rules and scope. Branch names in older documents may be historical; follow the owner's current task and verified working tree.
- [Deployment](DEPLOYMENT.md): canonical URL, mail, OAuth, private media and access logging. Never print local credentials.
- [Test guide](../tests/README.md#booking-roadmap-regressions): current booking regression suites and isolation requirements.
- [Academic documentation](academic/): manuscript, user manuals, figures, and document-generation sources.
- Fresh installation: **`db/install.sql` only**, imported into a new empty database. The installer is not an upgrade operation. `db/schema_reconciled.sql` and `db/skilledworkers.sql` are historical snapshots; do not execute them against the live database. Keep versioned migrations and synthetic demo fixtures for their reviewed purposes.

## Historical application phase reports

| Area | Main implementation evidence |
|---|---|
| Phase 1 security | [Security implementation](history/phase-1/PHASE1_SECURITY_IMPLEMENTATION.md) |
| Phase 2 booking/pricing | [Implementation report](history/phase-2/PHASE2_IMPLEMENTATION_REPORT.md) |
| Phase 3 dispatch through tracking/lifecycle | [Dispatch](history/phase-3/TASK31_DISPATCH_REPORT.md), [acceptance](history/phase-3/TASK32_ACCEPTANCE_REPORT.md), [travel](history/phase-3/TASK33_TRAVEL_REPORT.md), [arrival](history/phase-3/TASK34_ARRIVAL_REPORT.md), [tracking isolation](history/phase-3/TASK35_TRACKING_ISOLATION_REPORT.md), [tracking reliability](history/phase-3/TASK36_REALTIME_TRACKING_REPORT.md), [lifecycle](history/phase-3/TASK37_LIFECYCLE_REPORT.md) |
| Phase 4 authentication/profile/integration | [Authentication](history/phase-4/TASK41_AUTH_REPORT.md), [profiles](history/phase-4/TASK42_PROFILE_REPORT.md), [integration](history/phase-4/PHASE4_INTEGRATION_REPORT.md) |
| Phase 5 citywide discovery/DSS | [Geofence](history/phase-5/TASK51_GEOFENCE_REPORT.md), [discovery](history/phase-5/TASK52_DISCOVERY_REPORT.md), [eligibility](history/phase-5/TASK53_DSS_ELIGIBILITY_REPORT.md), [scoring](history/phase-5/TASK54_DSS_SCORING_REPORT.md), [explanations](history/phase-5/TASK55_DSS_EXPLANATIONS_REPORT.md), [final integration](history/phase-5/PHASE5_FINAL_REPORT.md) |

Phase 5 reference: `0f71588`. Preserve subsequent approved Phase 5.5 changes; historical Phase 5 test results do not imply the latest working tree has undergone a new database-backed integration run.

## Phase 5.5 safety and reliability

1. [Release security](history/phase-5.5/PHASE5_5_TASK1_RELEASE_SECURITY_REPORT.md).
2. [Booking error safety and retired cleanup](history/phase-5.5/PHASE5_5_TASK2_SAFETY_REPORT.md).
3. [Registration correctness/accessibility](history/phase-5.5/PHASE5_5_TASK3_REGISTRATION_REPORT.md).
4. [Homepage search continuity and truthful copy](history/phase-5.5/PHASE5_5_TASK4_PUBLIC_WORKFLOW_REPORT.md).
5. [Worker readiness and maintenance recovery](history/phase-5.5/PHASE5_5_TASK5_READINESS_MAINTENANCE_REPORT.md).
6. [Performance and maintainability](history/phase-5.5/PHASE5_5_TASK6_PERFORMANCE_MAINTAINABILITY_REPORT.md).

Each report distinguishes executed checks from unverified integration scenarios. Run database-free tests separately from database tests. Verify actual connected `_test` identity before any authorized fixture writes; never access the live `skilledworkers` database during agent work. Do not run cleanup scripts.

## Cleanup history and generated evidence

- [Cleanup audit](history/phase-5.5/PHASE5_5_PROJECT_CLEANUP_AUDIT.md), [manifest](history/phase-5.5/PHASE5_5_CLEANUP_MANIFEST.md), [original execution proposal](history/phase-5.5/PHASE5_5_CLEANUP_EXECUTION_PLAN.md): historical inventory/proposal, not ongoing deletion permission. Their counts predate later evidence and the separately authorized historical removal.
- The owner subsequently authorized archival, verification and removal of exactly 779 historical files in the six Phase 6/design evidence directories. Do not recreate them. The private archive and execution report are outside the project; consult the owner's approved archive index for historical evidence. No private archive content is published here.
- Current synthetic test artifacts belong in task-specific ignored output directories. Reports, test suites, access-control files, migrations, installed skills and old releases remain preserved unless the owner separately approves exact changes.

## Superseded Phase 6 design material

[Phase 6 audit](history/phase-6/PHASE6_UIUX_AUDIT.md), [improvement proposal](history/phase-6/PHASE6_UIUX_IMPROVEMENT_PLAN.md), [Task 6.2 report](history/phase-6/PHASE6_TASK6.2_IMPLEMENTATION_REPORT.md), and [Task 6.3 report](history/phase-6/PHASE6_TASK6.3_IMPLEMENTATION_REPORT.md) are retained historical records of rolled-back work. They do not describe the currently restored application and do not authorize a redesign. Paths to screenshots no longer in the repository are preserved as archive references; see [cleanup history](#cleanup-history-and-generated-evidence) for how to locate that evidence.

Other older audits and walkthroughs remain useful context, but verify their claims against current code, the canonical schema and later task reports.
