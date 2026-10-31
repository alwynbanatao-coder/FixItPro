# FixItPro: Research Paper System Workflow & Architecture Specification

> Historical research specification; some target-state statements may not describe current application behavior.

**Project Title:** FixItPro — On-Demand Skilled Home Service Discovery, Scheduling, and Operational Governance Platform  
**Target Deployment:** Bacolod City, Negros Occidental, Philippines  
**Target Audience:** Academic Research Paper, Technical Thesis, and Capstone Documentation  

---

## 1. Executive Summary & Theoretical Framework

FixItPro is an integrated web-based Decision Support System (DSS) and service operations platform engineered to bridge the gap between household service seekers (homeowners) and local informal skilled service providers (carpenters, plumbers, electricians, appliance technicians) within **Bacolod City, Negros Occidental**. 

Informal skilled labor markets in developing metropolitan areas face systemic challenges, including:
1. **Asymmetric Information & Trust Deficits**: Lack of credential verification and historical service accountability.
2. **Scheduling Inefficiencies & Pin Collision**: Unreliable appointment buffers, double-booking conflicts, and overlapping map markers in densely populated barangays.
3. **Dispute & Fraud Vulnerabilities**: Worker no-shows ("ghosting"), inaccurate time tracking, and price inflation.

To address these empirical challenges, FixItPro implements a three-tier client-server architecture combining **multi-criteria decision support scoring (DSS)**, **pessimistic concurrency control for appointment scheduling**, **GPS telemetry arrival geofencing**, **two-tiered verification and moderation queues**, and an **append-only system audit log**.

---

## 2. System Architecture & Entity Relationships

### 2.1 Multi-Tier Architecture Diagram

```mermaid
flowchart TD
    subgraph Presentation_Layer [Presentation Layer / User Interfaces]
        C_UI[Customer Web Portal<br/>customer/dashboard.php, book.php]
        W_UI[Worker Web Portal<br/>worker/dashboard.php, calendar.php]
        A_UI[Admin Command Center<br/>admin/dashboard.php, verifications.php, complaints.php]
        UI_Shared[Shared UX Engine: FixItToast, SweetAlert2, Leaflet.js]
    end

    subgraph Logic_Layer [Business & Application Logic Layer]
        Auth_Engine[Auth & Session Engine<br/>OTP Dispatch, Brute-Force Lockout, Trusted Device Cookies]
        DSS_Engine[Multi-Criteria DSS Engine<br/>Bayesian Quality 40%, Haversine Proximity 40%, Availability 20%]
        Sched_Engine[Booking & Concurrency Engine<br/>2-Hour Safety Buffer, Pessimistic Row Locking, Auto-Expiry]
        Telemetry_Engine[Geolocation & Geofencing Engine<br/>Worker GPS Broadcast, 100m Arrival Threshold, Nominatim Reverse Geocoding]
        Mod_Engine[Audit & Moderation Engine<br/>Two-Tier Verification, Re-computation, Audit Trail]
    end

    subgraph Data_Layer [Data & Storage Layer / MySQL 8.x]
        DB_Users[(users & worker_profiles)]
        DB_Bookings[(bookings & booking_status_history)]
        DB_Reviews[(reviews & review_reports)]
        DB_Complaints[(complaints)]
        DB_Audit[(admin_audit_log - Append Only)]
        FS_Uploads[(Secure File System Storage<br/>verifications/, certifications/, portfolio/, proofs/)]
    end

    Presentation_Layer <--> Logic_Layer
    Logic_Layer <--> Data_Layer
```

---

## 3. End-to-End Operational Modules & Workflows

### 3.1 Module 1: User Onboarding, Multi-Factor Authentication & Worker Vetting

```mermaid
sequenceDiagram
    autonumber
    actor U as User (Customer or Worker)
    participant Auth as Registration & Auth Engine (PHP)
    participant Mail as Mailer Service (PHPMailer / OTP)
    participant DB as Relational Database (MySQL)
    actor Admin as System Administrator

    U->>Auth: Submit Registration Form (Role, Name, Credentials)
    alt Role is Worker
        U->>Auth: Upload Government ID, Trade Certification, & Portfolio
        Auth->>DB: Store Document References with Status = 'pending'
    end
    Auth->>DB: Store pending registration payload in session
    Auth->>Mail: Generate 6-digit numeric OTP (5-minute TTL)
    Mail-->>U: Deliver OTP Email
    U->>Auth: Enter OTP code on verify_otp.php
    Auth->>DB: Validate OTP -> Create user record & initial session
    
    opt If Worker Application
        Admin->>DB: Review worker credentials on admin/verifications.php
        alt Approved
            Admin->>DB: Set is_verified = 1, status = 'approved'
            Admin->>U: Emit 'Account Verified' in-app notification
        else Rejected
            Admin->>DB: Record admin rejection rationale notes
            Admin->>U: Emit rejection notification with corrective feedback
        end
    end
```

#### Detailed Procedural Steps:
1. **Registration & Role Segregation**: Users register as either a `customer` or a `worker` via `register.php`.
2. **Worker Credential Submissions**: Workers upload identity documents (Driver's License, PhilID, Passport) and trade credentials (TESDA National Certificate II/III). Files are strictly validated via MIME type and extension whitelisting (`.png`, `.jpg`, `.jpeg`, `.webp`), renamed to SHA-256 hashes, and stored in quarantined directories (`assets/uploads/verifications/` and `assets/uploads/certifications/`). Direct script execution (`.php`, `.phtml`) is disabled via `.htaccess`.
3. **Email OTP Verification**: Registration triggers a 6-digit numeric OTP with a 5-minute expiry. Once verified, the account is activated.
4. **Login Protection & Trusted Devices**:
   - **Brute-Force Guard**: IP and account combinations exceeding 5 consecutive failed attempts enter a mandatory 15-minute lockout period (`login_attempts` table).
   - **Trusted Device Token**: Users checking *"Remember this device for 30 days"* receive an HMAC-SHA256 persistent cookie matched against the `trusted_devices` table, bypassing repetitive OTP prompts on subsequent logins from recognized hardware.

---

### 3.2 Module 2: Multi-Criteria Decision Support System (DSS) Worker Discovery

The FixItPro discovery engine implements a multi-criteria mathematical model that dynamically scores and ranks eligible workers within the Bacolod City metropolitan boundary.

```mermaid
flowchart TD
    Start[Customer specifies Service Category & Location] --> Filter[Filter Active, Verified, & Geographically Bound Workers]
    Filter --> Criteria1[Quality Criterion 40%<br/>Bayesian Average Rating]
    Filter --> Criteria2[Proximity Criterion 40%<br/>Inverse Haversine Distance to Bacolod Centroid/Address]
    Filter --> Criteria3[Availability Criterion 20%<br/>Live Online Status & Schedule Match]
    
    Criteria1 & Criteria2 & Criteria3 --> Weighting[Composite Score Calculation:<br/>Score = 0.40*Q + 0.40*P + 0.20*A]
    Weighting --> CollisionCheck{Do workers share identical coordinates?}
    CollisionCheck -->|Yes| Spider[Apply Radial Spiderification Offset:<br/>lat' = lat + r*cos theta, lng' = lng + r*sin theta]
    CollisionCheck -->|No| MapRender[Render Interactive Leaflet Markers]
    Spider --> MapRender
    MapRender --> Output[Present Ranked Worker Cards & Interactive Map]
```

#### Mathematical Formulation:

$$\text{Composite Score} = w_q \cdot Q + w_p \cdot P + w_a \cdot A$$

Where weights are standardized: $w_q = 0.40$, $w_p = 0.40$, and $w_a = 0.20$.

1. **Bayesian Adjusted Quality Score ($Q \in [0, 1]$)**:
   Prevents unearned high ranking from single 5-star reviews:
   $$Q = \frac{C \cdot m + \sum_{i=1}^{n} R_i}{C + n} \div 5.0$$
   - $C$: Minimum review confidence threshold (default: 5 reviews).
   - $m$: System-wide baseline mean rating (default: 3.5).
   - $n$: Total eligible, visible reviews for the individual worker.
   - $\sum R_i$: Cumulative sum of ratings awarded to the worker.

2. **Proximity Score ($P \in [0, 1]$)**:
   Computed using the spherical Haversine formula against the customer's coordinates or Bacolod centroid ($10.6765^{\circ}\text{N}, 122.9509^{\circ}\text{E}$):
   $$d = 2r \arcsin\left(\sqrt{\sin^2\left(\frac{\Delta \phi}{2}\right) + \cos(\phi_1)\cos(\phi_2)\sin^2\left(\frac{\Delta \lambda}{2}\right)}\right)$$
   $$P = \max\left(0, 1 - \frac{d}{d_{\max}}\right) \quad \text{where } d_{\max} = 25\text{ km}$$

3. **Availability Score ($A \in \{0.5, 1.0\}$)**:
   - $A = 1.0$: Worker is currently toggled **Online** (`is_available = 1`) and working hours match the query.
   - $A = 0.5$: Worker is offline but accepts forward advance bookings (`accepts_advance_booking = 1`).

4. **Radial Spiderification**: Workers located at identical landmark pins (e.g., barangay halls) are distributed along concentric rings:
   $$\phi' = \phi + \frac{r \cdot \cos(\theta)}{111.32}, \quad \lambda' = \lambda + \frac{r \cdot \sin(\theta)}{111.32 \cdot \cos(\phi)}$$

---

### 3.3 Module 3: Scheduling, Concurrency Control & Booking Lifecycle

```mermaid
stateDiagram-v2
    [*] --> Pending : Customer confirms booking (Locks calendar interval)
    
    Pending --> Confirmed : Worker accepts appointment
    Pending --> Cancelled : Worker declines OR Customer cancels
    Pending --> CancelledBySystem : Expiry timer triggers (Unaccepted within window)
    
    Pending --> RescheduleRequested : Worker proposes alternative slot
    RescheduleRequested --> Confirmed : Customer accepts proposed slot
    RescheduleRequested --> Cancelled : Customer rejects proposal
    
    Confirmed --> Arrived : Worker broadcasts GPS within 100m geofence
    Arrived --> InProgress : Worker officially starts work
    
    InProgress --> Completed : Job done & proof uploaded
    InProgress --> OvertimeReview : Duration exceeds 12-hour sanity threshold
    OvertimeReview --> Completed : Administrator confirms adjusted billing
    
    Completed --> Reviewed : Customer submits rating & feedback
    Completed --> Disputed : Customer or worker files formal complaint
    Reviewed --> [*]
    Disputed --> [*]
```

#### Concurrency & Double-Booking Prevention:
1. **Dynamic Time Slot Engine (`api/worker_slots.php`)**: Evaluates a 30-day forward calendar against worker regular schedules, recurring off-days, and custom blackout dates.
2. **2-Hour Operational Safety Buffer**: For every active booking at start time $T$, the system locks the interval $[T - 2.0\text{h}, T + 2.0\text{h}]$ against new reservations.
3. **Pessimistic Row Locking**: During booking creation or reschedule acceptance, transactions execute with `SELECT ... FOR UPDATE` on the worker profile row to guarantee atomicity and prevent race conditions.
4. **Automated Expiration Daemon**: An automated maintenance routine cancels requests that remain unconfirmed past the confirmation horizon, instantly freeing up slots.

---

### 3.4 Module 4: Real-Time Telemetry & Arrival Geofencing

```mermaid
sequenceDiagram
    autonumber
    actor W as Worker
    participant GPS as Device Geolocation API
    participant Server as FixItPro Backend (worker/dashboard.php, api/geofence.php)
    participant DB as worker_locations & bookings
    actor C as Customer (customer/tracking.php)

    W->>Server: Start travel from the active job on the dashboard
    loop Configured location polling interval while travel is active
        W->>GPS: Sample Latitude & Longitude
        GPS-->>W: Lat, Lng, Accuracy
        W->>Server: POST api/geofence.php with booking ID and CSRF
        Server->>DB: Upsert eligible worker location
    end
    C->>Server: Request authorized booking location
    Server-->>C: Return fresh/stale tracking state
    W->>Server: Manually mark arrived or request manual confirmation
    Note over W,Server: GPS updates do not automatically mark arrival
```

---

### 3.5 Module 5: Job Proof, Billing & Settlement

1. **Proof of Work**: Technicians take an on-site completion photo, uploaded through `assets/uploads/proofs/`.
2. **Transparent Computation**: Total price is computed deterministically:
   $$\text{Final Price} = \max(\text{Minimum Charge}, \text{Hourly Rate} \times \text{Elapsed Billable Hours})$$
3. **Overtime Sanity Check**: If recorded duration exceeds 12.0 hours (e.g., worker forgot to stop timer), the booking automatically enters status `overtime_review`. A platform administrator reviews the timesheet before final invoicing.
4. **Settlement**: Payment is settled in cash directly between customer and worker (Cash-on-Completion), eliminating high payment gateway deductions.

---

### 3.6 Module 6: Review Moderation & Dispute Arbitration

```mermaid
flowchart TD
    Start[Customer or Worker encounters conflict] --> Form[Submit Dispute Dialog via Booking History]
    Form --> Category{Dispute Category}
    
    Category -->|Worker No-Show / Ghosting| AutoCheck[System queries arrival_geofence_verified]
    Category -->|Billing / Scam Inflation| Evidence[Mandatory Evidence File Upload]
    Category -->|Property Damage / Quality| Statement[Detailed Narrative Statement]
    
    AutoCheck & Evidence & Statement --> Route[Record in complaints table]
    Route --> Admin[Admin Reviews in Complaints & Disputes Hub]
    
    Admin --> Decision{Arbitration Decision}
    Decision -->|Upheld Violation| Penalty[Mark complaint 'upheld'<br/>If Customer has >= 3 Upheld Complaints -> 30-Day Booking Suspension]
    Decision -->|Dismissed| Dismiss[Mark complaint 'dismissed'<br/>No penalty applied]
    Decision -->|Resolved| Settlement[Admin logs settlement notes<br/>Audit trail updated]
```

#### Review Moderation Pipeline:
- **Low-Rating Defaulting**: Inside the admin moderation center, customer reviews are filtered to prioritize negative feedback ($\le 2$ stars) requiring intervention.
- **Disputed Review Reports**: Workers can flag reviews containing defamatory language or fraudulent claims. Admins can dismiss the report or remove the review. Removing a review recalculates the worker's Bayesian rating score in real time.

---

### 3.7 Module 7: Administrative Governance & Audit Logging

The platform features an administrative governance portal structured around 6 streamlined destinations:

```mermaid
graph LR
    Admin[Administrator] --> Dash[1. Operational Dashboard<br/>4 Consolidated KPIs & Needs Attention Queue]
    Admin --> Users[2. User Management<br/>Account Activation, Role Filtering, Contextual 'View Portfolio']
    Admin --> Bookings[3. Bookings Management<br/>Overdue Follow-up & Overtime Confirmation]
    Admin --> Categories[4. Service Categories<br/>Pricing Recommendations & Icons]
    Admin --> Verifs[5. Verifications & Moderation Hub<br/>ID Verifications, Certifications, Portfolio Queue]
    Admin --> Disputes[6. Complaints & Disputes<br/>Booking Disputes, Review Reports, Low Ratings <=2 Stars]
```

#### Consolidated KPI Metrics:
- **Gross Revenue / Volume**: Cumulative finalized booking revenue and completed job volume.
- **Total Bookings**: Platform volume with breakdown of active in-flight jobs vs. pending requests.
- **Action Required**: Unified attention metric combining pending worker verifications and open complaints.
- **Active Workers / Users**: Breakdown of enabled service professionals and active customers.

#### System Audit Log (`admin_audit_log`):
Every administrative intervention is captured in an append-only, tamper-evident log:
- **Standardized Event Badges**: `Worker Approved`, `Worker Verification Rejected`, `Dispute Resolved`, `Dispute Upheld`, `Billing Adjusted`, `Review Removed`, `Privileges Suspended`, `Suspension Lifted`.
- **Target Entity Tracking**: Target table and ID (`booking #118`, `user #44`, `review #2`).
- **State Diffs**: Full JSON before/after snapshots of altered database records.
- **Sanitized Rationale**: Human-readable, professional justification notes without internal developer logs.

---

## 4. Database Schema Mapping

| Table Name | Primary Keys & Foreign Keys | Core Purpose in Research Context |
| :--- | :--- | :--- |
| `users` | `id` (PK) | Master identity registry storing hashed credentials, roles (`customer`, `worker`, `admin`), active status, verification status, and suspension timestamps. |
| `worker_profiles` | `id` (PK), `user_id` (FK) | Professional attributes: hourly rates, service latitude/longitude, availability flags, advance booking toggles, and Bayesian rating aggregates. |
| `worker_verifications` | `id` (PK), `worker_id` (FK) | Primary government identity document records awaiting administrative vetting. |
| `worker_certifications` | `id` (PK), `worker_id` (FK) | Skill-specific credentials, licenses, and TESDA certifications. |
| `portfolio_images` | `id` (PK), `worker_id` (FK) | Worker job samples and photographic work portfolios moderated prior to public exhibition. |
| `categories` | `id` (PK) | Service taxonomies (Plumbing, Electrical, Carpentry, Appliance Repair, etc.) with recommended base rates. |
| `bookings` | `id` (PK), `customer_id` (FK), `worker_id` (FK), `category_id` (FK) | Core transactional record tracking appointment schedules, status state transitions, pricing, and geofence verification. |
| `booking_status_history` | `id` (PK), `booking_id` (FK), `changed_by` (FK) | Immutable state transition journal for auditability. |
| `worker_locations` | `id` (PK), `worker_id` (FK) | Ephemeral GPS telemetry store capturing latitude, longitude, and timestamps during active transit. |
| `reviews` | `id` (PK), `booking_id` (FK), `worker_id` (FK), `customer_id` (FK) | Customer feedback metrics storing overall rating, sub-ratings (punctuality, quality, communication), and comments. |
| `review_reports` | `id` (PK), `review_id` (FK), `reported_by` (FK) | Dispute queue for reported or abusive customer reviews. |
| `complaints` | `id` (PK), `booking_id` (FK), `complainant_id` (FK), `against_id` (FK) | Formal arbitration records tracking category (ghosting, scam, quality), evidence file attachments, and resolution notes. |
| `admin_audit_log` | `id` (PK), `admin_id` (FK) | Append-only governance journal storing admin identity, event types, rationale, and JSON before/after state diffs. |
| `trusted_devices` | `id` (PK), `user_id` (FK) | Persistent browser hardware tokens for secure 30-day multi-factor authentication bypass. |
| `notifications` | `id` (PK), `user_id` (FK) | Real-time in-app alert queue for job requests, verifications, and system notices. |

---

## 5. Security & Data Integrity Controls

1. **SQL Injection Defense**: 100% of database interactions leverage PDO prepared statements with strict parameter type binding.
2. **Cross-Site Request Forgery (CSRF)**: All state-modifying POST endpoints require a cryptographically secure token (`csrf()`) verified via `verifyCsrf()`.
3. **Cross-Site Scripting (XSS)**: Dynamic user output is strictly escaped via HTML character entity encoding (`e()`).
4. **Upload Defense-in-Depth**:
   - File extensions and MIME types are validated using `finfo` byte inspection rather than relying on client headers.
   - Files are stored using cryptographic nonces as filenames.
   - Script execution inside upload directories is prohibited via `.htaccess` rules (`php_flag engine off`, `Deny from all` on executable extensions).
5. **Session Security**: Session cookies enforce `HttpOnly`, `SameSite=Lax`, and `Secure` (in HTTPS environments), preventing token extraction via script injection.

---

## 6. How to Reference in Academic Manuscripts

When adapting this specification for thesis chapters or research papers, map the sections as follows:

| Thesis / Paper Section | Relevant System Specification Content |
| :--- | :--- |
| **Chapter 1: Introduction** | Section 1 (Informal skilled labor challenges in Bacolod City; research motivation). |
| **Chapter 3: Methodology (System Design)** | Section 2 (Multi-tier architecture) & Section 3.2 (DSS Multi-criteria mathematical model). |
| **Chapter 3: Methodology (Algorithms)** | Section 3.2 (Bayesian average formula, Haversine proximity, Spiderification equations). |
| **Chapter 3: Methodology (Data Design)** | Section 4 (Relational database schema mapping and entity relationships). |
| **Chapter 4: Implementation & Workflows** | Section 3.1–3.7 (Sequence diagrams, state charts, concurrency safety, geofencing, audit trail). |
| **Chapter 5: Security & Verification** | Section 5 (Security controls, CSRF/XSS mitigations, automated test suite results). |
