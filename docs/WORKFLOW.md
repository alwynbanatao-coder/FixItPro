# FixItPro: System Workflow

> Historical workflow narrative. Verify operational claims against current application code before relying on them.

This document outlines the end-to-end operational workflow of the FixItPro system for research paper documentation.

---

## 1. Overall System Workflow Diagram

```mermaid
flowchart TD
    %% Phase 1: Onboarding
    subgraph Phase1 [Phase 1: Registration & Onboarding]
        A1[User Signs Up: Customer or Worker] --> A2[Verify Email via 6-Digit OTP]
        A2 --> A3{Role Selection}
        A3 -->|Customer| A4[Customer Account Activated]
        A3 -->|Worker| A5[Upload Government ID & Trade Certifications]
        A5 --> A6[Admin Reviews & Approves Credentials]
        A6 --> A7[Worker Profile Verified & Activated]
    end

    %% Phase 2: Discovery & Booking
    subgraph Phase2 [Phase 2: Service Discovery & Booking]
        B1[Customer Selects Category] --> B2[DSS Ranks Workers: Quality, Distance, Availability]
        B2 --> B3[Customer Selects Worker on Interactive Map]
        B3 --> B4[Pick Available Date & Time Slot]
        B4 --> B5[Provide Address & Job Description]
        B5 --> B6[System Locks 2-Hour Safety Buffer]
        B6 --> B7[Submit Booking Request: Status = Pending]
    end

    %% Phase 3: Acceptance & Scheduling
    subgraph Phase3 [Phase 3: Worker Response & Scheduling]
        C1[Worker Receives Booking Notification] --> C2{Worker Decision}
        C2 -->|Decline| C3[Booking Cancelled & Slot Unlocked]
        C2 -->|Reschedule| C4[Worker Proposes New Slot]
        C4 --> C5{Customer Accepts New Slot?}
        C5 -->|No| C3
        C5 -->|Yes| C6[Booking Confirmed: Status = Confirmed]
        C2 -->|Accept| C6
    end

    %% Phase 4: Service Delivery & Tracking
    subgraph Phase4 [Phase 4: Transit, Navigation & Geofence Arrival]
        D1[Worker Clicks 'On My Way'] --> D2[Real-Time GPS Broadcast: 15-30s Interval]
        D2 --> D3[Customer Tracks Worker on Live Map]
        D3 --> D4{Worker within 100m Geofence?}
        D4 -->|Yes| D5[Arrival Automatically Logged: Status = Arrived]
        D5 --> D6[Worker Starts Work: Status = In Progress]
    end

    %% Phase 5: Completion & Settlement
    subgraph Phase5 [Phase 5: Completion & Payment Settlement]
        E1[Job Finished] --> E2[Worker Uploads Completion Photo Proof]
        E2 --> E3[System Computes Billable Hours & Price]
        E3 --> E4{Duration > 12 Hours?}
        E4 -->|Yes| E5[Admin Overtime Review & Price Adjustment]
        E4 -->|No| E6[Invoice Finalized: Status = Completed]
        E5 --> E6
        E6 --> E7[Customer Pays via Cash-on-Completion]
    end

    %% Phase 6: Post-Service
    subgraph Phase6 [Phase 6: Reviews, Ratings & Dispute Arbitration]
        F1[Customer Submits 1-5 Star Review & Sub-ratings] --> F2[System Updates Worker Bayesian Rating Score]
        F3{Any Issue Encountered?}
        F3 -->|No| F4[Service Cycle Concluded]
        F3 -->|Yes| F5[Submit Dispute: Ghosting, Scam, or Property Damage]
        F5 --> F6[Admin Arbitrates Dispute with Evidence & GPS Logs]
        F6 --> F4
    end

    Phase1 --> Phase2
    Phase2 --> Phase3
    Phase3 --> Phase4
    Phase4 --> Phase5
    Phase5 --> Phase6
```

---

## 2. Step-by-Step Workflow Description

### Phase 1: Registration & Account Verification
1. **Sign-up**: The user registers on `register.php` as either a **Customer** or a **Worker**.
2. **Email OTP Authentication**: The system sends a 6-digit numeric One-Time Password (OTP) valid for 5 minutes. The user must verify this code on `verify_otp.php` to activate their account.
3. **Worker Identity Vetting**: Workers submit photos of their Government ID and trade certifications (e.g., TESDA National Certificate).
4. **Administrative Verification**: An administrator inspects the submitted documents in the Admin Portal (`admin/verifications.php`). Once approved, the worker receives a **Verified Pro** badge and is cleared to receive customer bookings.

---

### Phase 2: Service Discovery & Booking
1. **Service Selection**: The customer browses home service categories (Plumbing, Electrical, Carpentry, Appliance Repair, Cleaning).
2. **Decision Support System (DSS) Recommendation**: The platform ranks available technicians based on a 3-part algorithm:
   - **Quality (40%)**: Bayesian average rating.
   - **Proximity (40%)**: Spherical distance to the service address within Bacolod City.
   - **Availability (20%)**: Active online status and schedule compatibility.
3. **Interactive Map**: Customers view technician locations on an interactive Leaflet map (with radial spiderification to prevent overlapping pins).
4. **2-Step Booking Process**:
   - The customer picks an appointment date from the interactive calendar.
   - The system checks real-time worker availability and automatically locks a **2-hour buffer interval** around existing appointments to prevent scheduling conflicts.
   - The customer enters the job description, optional problem photos, and selects their Bacolod City barangay address.
5. **Request Submission**: The booking is saved with status `pending`, notifying the technician.

---

### Phase 3: Acceptance & Scheduling
1. **Technician Review**: The technician receives an instant notification with the job details, schedule, and customer address.
2. **Technician Action**:
   - **Accept**: The booking status changes to `confirmed`.
   - **Decline**: The booking is cancelled, and the time slot is immediately released.
   - **Propose Reschedule**: If the technician is unavailable at that exact hour, they can propose a new appointment time. If the customer accepts, the booking is confirmed for the new time; if rejected, the request is cancelled.

---

### Phase 4: Transit, Navigation & Arrival
1. **Start Travelling**: The worker explicitly starts travel for an accepted booking.
2. **Location Sharing**: The worker's device sends fresh GPS fixes during the travel window. The customer sees the latest authorized location and its update time.
3. **Location Status**: Waiting, live, stale, unavailable, and ended states are shown. GPS distance is straight-line only; it is not presented as road distance or travel time.
4. **Worker Reports Arrival**: The worker explicitly selects **Mark as Arrived**. This changes the booking to `arrived` as a manual report; it is not GPS-verified. GPS proximity alone never changes booking status. The existing customer/admin approval path remains available for a separate manual-arrival request.
5. **Work In Progress**: Once the booking is `arrived`, the worker starts the service, changing the status to `in_progress`.

---

### Phase 5: Completion & Cash Payment Settlement
1. **Work Completion**: When the repair is finished, the technician marks the job as completed and uploads a photo of the completed work.
2. **Billing Calculation**: The system automatically computes the billable hours based on the agreed hourly rate:
   $$\text{Total Price} = \text{Hourly Rate} \times \text{Elapsed Billable Hours}$$
3. **Overtime Review Guard**: If elapsed time exceeds 12 hours (e.g., technician forgot to stop timer), the booking flags for administrative review (`overtime_review`) before final charging to prevent price inflation.
4. **Cash Settlement**: Payment is settled in cash directly between the customer and technician upon completion (Cash-on-Completion), eliminating online payment processing fees.

---

### Phase 6: Ratings, Reviews & Dispute Arbitration
1. **Rating & Review**: The customer rates the service from 1 to 5 stars, with specific sub-ratings for:
   - **Punctuality** (1–5)
   - **Work Quality** (1–5)
   - **Communication** (1–5)
   The feedback updates the technician's Bayesian rating and search ranking.
2. **Dispute Resolution**: If a dispute arises (e.g., worker no-show, overcharging, property damage):
   - Either party can file a formal complaint with evidence photos.
   - The platform administrator investigates via the **Complaints & Disputes** hub.
   - Ghosting claims are objectively cross-checked against the arrival geofence audit log.
   - Customers with 3 or more upheld dispute violations receive an automated 30-day booking privilege suspension.
