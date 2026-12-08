# FixItPro Current Architecture and Data-Flow Diagrams

Editable replacement sources for the high-level architecture, use-case, and DFD figures. These describe the current PHP/MariaDB application and its booking, quotation, tracking, and cash-settlement workflows; they do not certify every endpoint or represent an independently verified production deployment.

## Database snapshot scope

- The verified local development database was `skilledworker_backupdb` on port `3307`. Read-only metadata queries returned **47 base tables, 89 foreign-key constraints, and 101 foreign-key column rows**.
- The canonical fresh-install schema is [`db/install.sql`](../../../db/install.sql). It declares the same 47 table names and 89 FK relationships when `FOREIGN KEY IF NOT EXISTS` is counted.
- The companion [`FixItPro_Current_47_Table_ERD.mmd`](./FixItPro_Current_47_Table_ERD.mmd) is generated from that development database's schema metadata. No application rows were read.
- The production database `skilledworkers` was not queried. Therefore, this snapshot does not assert that production currently has the same counts.
- Earlier figures and manuscript passages that state 31 tables and 55 foreign keys are stale for the verified development schema.

## Figure 2 — Network architecture

```mermaid
flowchart LR
  subgraph clients["Client devices"]
    customer["Customer browser"]
    worker["Worker browser"]
    admin["Administrator browser"]
  end
  subgraph apphost["Verified local development host"]
    apache["Apache (XAMPP)"]
    php["PHP application\nrole pages, APIs, domain services"]
    db[("MariaDB\nskilledworker_backupdb\nport 3307")]
    apache --> php
    php <-->|"prepared SQL / transactions"| db
  end
  customer -->|"HTTP(S) requests"| apache
  worker -->|"HTTP(S) requests"| apache
  admin -->|"HTTP(S) requests"| apache
  customer <-->|"map tiles / geocoding when configured"| maps["Map provider"]
  worker <-->|"map tiles / geocoding when configured"| maps
  customer -->|"browser geolocation, with consent"| php
  worker -->|"authorized location updates"| php
  php <-->|"email transport when configured"| mail["Mail service"]
  note["Production host, TLS termination, and external-provider delivery\nrequire separate deployment verification."]
  apphost -.-> note
```

## Figure 3 — Database architecture

```mermaid
flowchart TB
  pages["PHP pages and APIs"] --> services["Domain services and validation"]
  services --> db[("MariaDB relational schema\n47 tables / 89 FK constraints\nverified local development instance")]
  db --> identity["Accounts, sessions, and access state"]
  db --> services_data["Worker profiles, service catalog,\nqualifications, and schedules"]
  db --> booking_data["Bookings, requests, quotations,\nstatus history, and cancellation"]
  db --> location_data["Travel authorizations, location fixes,\nand arrival confirmations"]
  db --> completion_data["Completion, cash acknowledgments,\nsettlements, and reviews"]
  db --> admin_data["Complaints, notifications,\nand administrative audit records"]
  schema["Full column definitions and constraints:\ndb/install.sql"]
  schema -. "canonical fresh-install schema" .-> db
  erd["Complete key-field relationship view:\nFixItPro_Current_47_Table_ERD.mmd"]
  db -.-> erd
```

## Figure 4 — Application and module architecture

```mermaid
flowchart TB
  subgraph role_ui["Server-rendered role interfaces"]
    customer["Customer pages\nservice discovery, booking, tracking,\ncompletion, cash confirmation, reviews"]
    worker["Worker pages\nprofile and service applications,\nschedule, quotations, travel, job completion"]
    admin["Administrator pages\nverification, service review, users,\ncomplaints, booking oversight, audit"]
  end
  subgraph app["PHP application"]
    routes["Page controllers and API endpoints"]
    auth["Authentication, role/active-account checks,\nCSRF and request validation"]
    discovery["Discovery and DSS\nWorkerRecommendationRanker"]
    lifecycle["Booking, quote, cancellation,\nand pricing services"]
    arrival["Travel and arrival policies\nArrivalPolicy and tracking services"]
    completion["Completion, cash acknowledgment,\nsettlement and review services"]
    shared["Notifications, private-document access,\nand audit/history services"]
  end
  subgraph persistence["Persistence"]
    sql["PDO prepared statements\nand transactional database operations"]
    db[("MariaDB")]
  end
  customer --> routes
  worker --> routes
  admin --> routes
  routes --> auth
  routes --> discovery
  routes --> lifecycle
  routes --> arrival
  routes --> completion
  routes --> shared
  auth --> sql
  discovery --> sql
  lifecycle --> sql
  arrival --> sql
  completion --> sql
  shared --> sql
  sql --> db
```

## Figure 5 — Security architecture

```mermaid
flowchart LR
  request["Browser request"] --> entry["PHP page or API entry point"]
  entry --> auth["Authentication and session checks"]
  auth --> access["Role, active-account,\nownership and participant checks"]
  access --> mutation{"State-changing request?"}
  mutation -->|"yes"| csrf["Shared CSRF validation\nand server-side input validation"]
  mutation -->|"no"| domain["Domain rules and lifecycle validation"]
  csrf --> domain
  domain --> sql["Prepared SQL;\ntransactions for dependent writes"]
  sql --> db[("MariaDB")]
  docs["Private documents"] --> serve["api/serve_document.php\nwith authorization checks"]
  tracking["Precise location updates"] --> track_auth["Booking participant and\neligible tracking-session checks"]
  track_auth --> db
  domain --> audit["Applicable status history,\nnotifications and audit records"]
  audit --> db
```

Controls shown apply to protected flows where implemented; this diagram is not a claim that every route has been independently security-audited.

## Figure 6 — Integration architecture

```mermaid
flowchart LR
  subgraph browser["Browser"]
    ui["Role pages and JavaScript"]
    leaflet["Leaflet map"]
    geo["Browser Geolocation API\n(permission-controlled)"]
  end
  subgraph fixitpro["FixItPro PHP application"]
    api["Pages and APIs"]
    dss["Eligibility and DSS"]
    booking["Booking, quotation,\ntracking and arrival"]
    cash["Completion and cash acknowledgment"]
    notify["Notifications and configured email"]
  end
  db[("MariaDB")]
  tiles["Map tiles / geocoding provider\nwhen configured"]
  mail["Configured email transport\nwhen available"]
  payer["Customer pays worker in cash\noutside the application"]
  ui --> api
  leaflet <-->|"map tiles"| tiles
  geo -->|"location permission and fixes"| api
  api --> dss
  api --> booking
  api --> cash
  api --> notify
  dss --> db
  booking --> db
  cash --> db
  notify --> db
  notify -. "email delivery when configured" .-> mail
  cash -. "records acknowledgment; no gateway" .-> payer
```

No online payment gateway or platform payment collection is represented.

## Figure 7 — Deployment architecture

```mermaid
flowchart TB
  browser["Customer, worker, and administrator browsers"]
  subgraph local["Verified local development environment"]
    apache["XAMPP Apache"]
    php["PHP 8 application"]
    files["Application-managed document storage"]
    db[("MariaDB\nskilledworker_backupdb:3307")]
    apache --> php
    php --> files
    php <-->|"SQL"| db
  end
  browser -->|"local HTTP(S) access"| apache
  prod["Production hosting topology,\nTLS, and provider configuration:\nnot verified by this snapshot"]
  local -.-> prod
```

## Figure 8 — Use-case diagram

```mermaid
flowchart LR
  customer["Customer"]
  worker["Worker"]
  admin["Administrator"]
  subgraph system["FixItPro"]
    discover(["Browse eligible workers\nand DSS recommendations"])
    request(["Select worker and submit\nbooking / service request"])
    quote(["Review, revise, or accept\nservice quotation"])
    schedule(["Manage schedule and\nbooking response"])
    travel(["Start eligible travel;\nshare authorized location"])
    arrival(["Confirm arrival by\neligible GPS or manual path"])
    complete(["Record job completion,\ncash acknowledgment, and review"])
    apply(["Manage profile and apply\nfor services in a category"])
    verify(["Review worker identity,\ncredentials, and service evidence"])
    intervene(["Manage accounts, complaints,\nbooking cases, and audit records"])
  end
  customer --> discover
  customer --> request
  customer --> quote
  customer --> arrival
  customer --> complete
  worker --> schedule
  worker --> apply
  worker --> quote
  worker --> travel
  worker --> arrival
  worker --> complete
  admin --> verify
  admin --> intervene
```

## Figure 9 — Data-flow diagram, level 0

```mermaid
flowchart LR
  customer["Customer"] -->|"search, booking and quote decisions;\narrival, completion and cash confirmations"| system(("Process 0\nFixItPro"))
  system -->|"ranked eligible workers,\nbooking status and history"| customer
  worker["Worker"] -->|"profile, service evidence, schedule,\nquote, travel and completion updates"| system
  system -->|"requests, booking status,\nparticipant-authorized tracking"| worker
  admin["Administrator"] -->|"verification and service decisions;\ncomplaint and account actions"| system
  system -->|"queues, records and audit context"| admin
  system <-->|"authorized map/location requests;\nconfigured email notifications"| external["External services"]
  system <-->|"accounts, services, bookings,\nquotes, tracking, cash and audit data"| db[("D1\nMariaDB data stores")]
```

## Figure 10 — Data-flow diagram, level 1

```mermaid
flowchart LR
  customer["Customer"]
  worker["Worker"]
  admin["Administrator"]
  ext["Map / location / mail services"]
  d1[("D1 Accounts, workers,\nservices and schedules")]
  d2[("D2 Bookings, requests,\nquotations and history")]
  d3[("D3 Travel authorizations,\nlocation and arrival")]
  d4[("D4 Completion, cash,\nsettlement, reviews and cases")]
  d5[("D5 Notifications and\naudit records")]
  p1(("1.0 Account and\neligibility"))
  p2(("2.0 Discovery\nand DSS"))
  p3(("3.0 Booking and\nquotation"))
  p4(("4.0 Travel and\narrival"))
  p5(("5.0 Completion,\ncash and review"))
  p6(("6.0 Administration\nand notifications"))

  customer -->|"account, service and location criteria"| p1
  worker -->|"profile, evidence and schedule"| p1
  p1 <--> d1
  p1 --> p2
  customer -->|"search and booking criteria"| p2
  p2 <--> d1
  p2 -->|"eligible ranked options"| customer
  customer -->|"selected worker / request"| p3
  worker -->|"quote and booking response"| p3
  p3 <--> d1
  p3 <--> d2
  p3 -->|"booking and quote status"| customer
  p3 -->|"booking and quote status"| worker
  worker -->|"authorized travel update"| p4
  customer -->|"arrival confirmation"| p4
  p4 <--> d2
  p4 <--> d3
  p4 <--> ext
  p4 -->|"arrival and tracking state"| customer
  p4 -->|"arrival and tracking state"| worker
  worker -->|"completion and cash record"| p5
  customer -->|"cash confirmation / review"| p5
  p5 <--> d2
  p5 <--> d4
  p6 <--> d1
  p6 <--> d2
  p6 <--> d4
  p6 <--> d5
  admin -->|"verification, service and case decisions"| p6
  p6 -->|"queues and audit context"| admin
  p6 -->|"configured notification requests"| ext
  p6 -->|"booking / review / case notices"| customer
  p6 -->|"booking / review / case notices"| worker
```

The DFD data stores are logical groupings of the verified relational schema, not additional database tables.

## Test and evidence limits

- `tests/test_dss_scoring54.php`: 1,170 pure scoring/sorting checks passed during this review. A browser/API fixture test contains independent Haversine and final-score calculations, but that harness was not run as part of this review.
- `tests/test_booking_location_validation.php`: 29 controller/service validation assertions passed without a database.
- `tests/test_land_coverage.js`: land-containment and boundary samples passed; the test output recorded a Banago reference-pin discrepancy for separate review.
- Automated arrival-policy tests use synthetic GPS evidence and accounts. No evidence was found that two physical mobile devices were used to validate GPS accuracy or the 30 m flow.
