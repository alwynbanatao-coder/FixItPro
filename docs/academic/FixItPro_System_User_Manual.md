# FixItPro System User Manual

**Version:** 1.0  
**Prepared:** 19 November 2026 (Asia/Manila)  
**Scope:** Current customer, worker, and administrator interfaces in the FixItPro project.  
**Evidence:** Current PHP and JavaScript workflows, plus screenshots from an isolated test database. Screenshots show synthetic accounts and are examples, not proof that a live booking was completed.

## Contents

- [Introduction](#introduction)
- [Getting started](#getting-started)
- [Customer guide](#customer-guide)
- [Worker guide](#worker-guide)
- [Administrator guide](#administrator-guide)
- [Booking lifecycle reference](#booking-lifecycle-reference)
- [DSS and geofencing](#dss-and-geofencing)
- [Troubleshooting](#troubleshooting)
- [Limitations and important notices](#limitations-and-important-notices)

## Introduction

FixItPro connects customers who need home services with eligible workers serving **Bacolod City, Negros Occidental**. Customers can compare services and estimated rates, request an appointment, communicate with a worker, follow an authorized travel session, and review completed work. Workers maintain their profiles, services, schedules, credentials, bookings, and cash records. Administrators review identity and trade evidence, moderate complaints, and monitor the system.

| Role | Main navigation |
| --- | --- |
| Customer / Service Seeker | Dashboard, My Profile, Book Service, Booking History |
| Worker / Service Provider | Dashboard, My Profile, Schedule, Reports & Reviews |
| Administrator | Dashboard, Bookings, Verifications, Complaints & Reviews, Account requests, Users, Categories, System check |

Use a current desktop or mobile browser with internet access. A camera or image gallery is needed for document and job-photo uploads. Location sharing and arrival verification require location permission and a secure HTTPS connection on a phone. Keep the worker booking page visible while travelling; web browsers do not promise continuous GPS when the tab is hidden or the screen is locked.

Open the FixItPro address supplied by the project administrator. For a local XAMPP demonstration, the project is normally at http://localhost/Skilledworkers2/. Do not assume that a public tunnel or production deployment is running. The top bar contains notifications, a light/dark theme control, and the account menu. On a narrow screen, use the menu or bottom navigation to reach the same sections.

## Getting started

### Register as a customer

1. Open **Register** and choose **Customer**.
2. Enter your first name, last name, email, mobile number, and password. Submit the form.
3. Enter the one-time code sent to your email on the verification page. Use **Resend** only after the displayed cooldown.
4. After verification, complete **My Profile** and your saved service address before attempting a booking.

The system validates the form, limits repeated code and password attempts, and creates the account only after the registration code is accepted. If the code expires, restart the verification step or request another code as shown on screen.

### Register as a worker

1. Open **Register** and choose **Worker**. Enter your account details.
2. Select one of the supported government ID categories: **Philippine National ID, Philippine Passport, Driver's License, PRC Professional ID, or UMID**. The National ID category includes physical PhilID, printed ePhilID, and Digital National ID recognition profiles; recognition is not guaranteed for every photograph.
3. Use **Take Photo** or **Upload Files** for the ID front or passport photo page, then provide the required selfie. Follow any additional evidence prompt shown for your chosen document.
4. Review the automatic photo-quality, ID-type, and registered-name precheck results. Retake a poor photo or correct a confirmed mismatch. Three genuine inconclusive attempts can offer manual administrator review; a confirmed mismatch remains blocked. A technical OCR failure does not count as an inconclusive-photo attempt.
5. Submit the completed registration and email code. Then finish **My Profile** and wait for administrator identity approval.

The precheck checks whether the photo appears usable and whether readable document evidence agrees with the selected type and registered name. It does **not** prove that a document is authentic or approve a worker. A worker must still pass administrator review and service eligibility requirements.

> **Screenshot placeholder — worker registration and OCR capture.** No government ID or selfie was captured for this manual. Follow the current prompts on the registration page.

### Sign in, sign out, and recover access

1. Enter your email and password on **Log In**. An administrator must also complete the emailed one-time code; an account awaiting email verification follows the verification prompt.
2. Use **Logout** from the account area when finished, especially on a shared device.
3. If you forgot your password, select **Forgot password?**, enter your email, and follow the reset link if delivery is available. The page gives a generic confirmation whether or not an account exists.
4. If a session expires, sign in again and reopen the relevant booking before retrying an action.

## Customer guide

### Complete customer profile

1. Open **My Profile** from the customer navigation.
2. Save your contact information and structured Bacolod service address.
3. Place and confirm the exact destination pin on the map. Check that the address description and pin identify the same service location.
4. Select the address confirmation control and **Save Changes**. Return here to update the saved address or change your password.

The saved address is a convenience for future bookings. Residential addresses are **not** sent to a public address-autocomplete service; you must review the manual pin yourself. Each booking can use a different confirmed address.

### Search, compare, and view workers

1. Open **Book Service**, or choose **Book a Service** on the Dashboard.
2. In **Worker & Schedule**, select a **Service**, **Date**, **Start time**, and **Estimated duration**. Appointments are shown in Philippine time and normally must be within the available booking horizon.
3. Confirm a service destination pin to see location-aware workers. Compare the map/list, service-specific hourly rates, availability labels, and sort choices such as **Recommended**, **Highest Rated**, **Closest Distance**, and **Lowest Hourly Rate**.
4. Select **View Profile** to open the worker profile dialog. Review the introduction, eligible services and rates, credentials, and available customer feedback. **Open Full Page** is available from the dialog.
5. Choose the worker and an offered appointment. A recommendation means you may send a request; the worker has not yet accepted it.

![Customer booking, desktop test view](../user-manual-assets/customer-booking-desktop.png)

*Customer booking on desktop. This synthetic test account has no confirmed saved pin, so worker results are not shown until a destination is selected.*

![Customer booking, mobile test view](../user-manual-assets/customer-booking-mobile.png)

*The same first booking step on a narrow screen; use the bottom navigation and scroll to reach the map and worker list.*

### Send a booking request

1. In **Worker & Schedule**, confirm the service, worker, date, time, and estimated duration.
2. Continue to **Location & Terms**. Choose **Use My Saved Address** or **Use Another Address**. For another address, enter its details, place its exact map pin inside Bacolod City, and confirm that the address and pin agree.
3. Enter a job description of at least 15 words. Add an optional supported job photo if it helps explain the work.
4. Review the listed hourly rate, minimum billable duration, estimate, and cash/cancellation terms. Continue to **Review & Confirm**, agree to the policy, then select **Send Booking Request**.
5. Open **Booking History** to follow the pending request. No payment is collected when the request is sent; the worker must accept it.

The app rechecks worker-service eligibility, the confirmed destination, schedule, and price inputs during submission. The estimated labor cost is based on the selected service rate and duration; final cash settlement is recorded separately.

### Follow and manage a booking

1. Open **Booking History** to see requests, current status, booking details, and actions available for each booking.
2. If the worker proposes another time, inspect the proposed time and response deadline. Choose **Accept (recheck availability)** or **Reject proposal**. Accepting rechecks the new slot; rejection or proposal expiry can return to the original accepted appointment if it is still viable.
3. Use the booking's chat link to discuss details with the assigned worker. Keep important changes in the booking workflow rather than assuming a chat message changes the scheduled time.
4. When authorized travel begins, open **Track & Status**. The live marker appears only while a fresh, accurate, booking-specific worker GPS update exists. A stale or paused reading is labelled accordingly.
5. If the worker requests manual arrival confirmation, choose **Confirm arrival** only when the worker is physically at the service address; otherwise choose **Do not confirm**. Manual confirmation records arrival without GPS.
6. Use the displayed **Cancel booking**, **Request cancellation**, or dispute actions only when they are available. An accepted booking after travel may require the other party's agreement or administrator review.

### Cash, reviews, complaints, and account requests

1. After completed work, review a worker's **Record Cash Payment** entry in Booking History. Choose **Confirm Payment** only if the reported amount matches cash actually paid, or **Report Discrepancy** and explain the difference. Confirmed amounts become locked; a discrepancy goes to administrator review.
2. For a completed booking, choose **Rate & Review**. Rate punctuality, quality, and communication and optionally write a review. The system permits one review for a customer-owned completed booking.
3. Use **Report Issue / File Dispute** on an eligible booking to describe a service issue, no-show, or suspected scam. Available categories depend on role and booking state. Provide the required explanation and evidence when prompted.
4. In **My Profile**, submit an account-deletion request if needed. An administrator handles the request; the request itself does not instantly delete the account.

> **Screenshot placeholder — travel, arrival, cash, and complaint actions.** These are booking-specific and were not exercised or photographed during documentation-only preparation.

## Worker guide

### Finish profile and verification

1. After registration and email verification, open **My Profile**.
2. Complete **Personal Details**, **Experience**, and the **Base Location** service-area pin inside Bacolod City. The base pin is a worker-selected public service location, not a live GPS feed or a home address.
3. In **Services & Rates**, select each service you offer, enter its own hourly rate, describe your skills and tools, and accept the displayed work-scope and safety requirements. Select **Save Profile**.
4. Use **Manage Trade Credentials** to submit a certificate or professional license for a restricted trade. Review its status in the credentials interface. Upload optional portfolio samples in **Portfolio**; an administrator must approve samples before public display.
5. Check **Government ID Verification** for identity status and follow a correction or resubmission request if shown.

![Worker services and rates, desktop test view](../user-manual-assets/worker-services-desktop.png)

*Each selected service has its own rate and eligibility badge. The synthetic example is marked Not Eligible, so it is not bookable.*

![Worker services and rates, mobile test view](../user-manual-assets/worker-services-mobile.png)

*The service-specific rate and requirements on a narrow screen.*

**Three approvals are different:** identity approval verifies the worker account; credential approval evaluates evidence for a regulated trade; **Eligible** on an individual service means that service has met all current requirements. An approved identity or certificate alone does not make every service bookable. Check each service badge after saving or after an administrator decision.

### Schedule and booking requests

1. Open **Schedule** to set **Working Days & Hours** and select **Save Working Hours**. Add an **Availability Note** with **Save Note** if useful.
2. Use **Go Online** or **Go Offline** on Schedule or Dashboard. Going online requires the current account, identity, service pin, selected service, and working-hours prerequisites shown by the app. Offline workers may still appear for eligible future appointments, but cannot promise immediate availability.
3. Review **Incoming Requests** on Dashboard. Open **View Details**, use **Message** if clarification is needed, then **Accept** or **Decline** before the response deadline. Acceptance checks the slot again and may close conflicting offers.
4. If the scheduled time must change, use the booking's **Reschedule** action. The customer must accept the new time; do not treat a sent proposal as an approved schedule change.

### Travel, arrival, and service

1. On the scheduled Manila work day, open the accepted booking on Dashboard. Confirm the customer is ready, then choose **Continue Travel**. Travel cannot start for an unresolved reschedule or an unauthorized booking.
2. Allow location access on the HTTPS site. The booking page reports whether GPS is waiting, active, paused, stale, or blocked. Use **Retry location access** if appropriate.
3. **Get Directions ↗** currently opens Google Maps in a new tab; **Open route ↗** does the same for an appointment. Google Maps is **not** embedded in FixItPro. Switching tabs or locking the phone pauses FixItPro's web GPS updates. Return to the selected booking page and wait for a new fix to resume sharing.
4. At the confirmed destination, choose **I've Arrived** to request GPS verification. A fresh accurate fix is checked against the booking pin. If GPS or the pin cannot be verified, use the manual arrival request and wait for the customer to confirm; it is not represented as GPS-verified arrival.
5. After arrival is confirmed, choose **Start Work**. When finished, upload the required completion proof image and choose **Complete Job**. The completed status and proof become visible to the booking participants.

### Cash, records, and communication

1. On a completed job, select **Record Cash Payment**, enter the actual cash received and an optional note, then **Submit Cash Payment**. If cash has not been received, use **Payment Not Yet Received**.
2. The customer can confirm or dispute the reported amount. Only a customer-confirmed amount contributes to **Total Mutually Acknowledged Cash Earnings**; a disputed or confirmed record is locked against silent edits.
3. Use the booking chat for messages. Open **Reports & Reviews** for completed jobs, cash earnings history, and customer feedback. A worker may post the supported single public reply to a review or report an abusive review.
4. Use booking cancellation or **Report Issue / File Dispute** controls only when presented for that booking. The system may pause travel and work while a cancellation case awaits agreement or administrator review.

## Administrator guide

Administrator access requires an active administrator account, password, and emailed one-time code. Use only the assigned account; private documents are available through protected review pages, not direct upload URLs.

### Dashboard and verification queues

1. Open **Dashboard** to see operational counts, items needing attention, recent bookings, charts, and the **System Audit Log**.
2. Open **Verifications**. Use the **ID Verifications**, **Skill Certifications**, and **Portfolio Images** tabs, search, and status filters to find a submission.
3. For an identity submission, inspect protected front/back or selfie evidence where provided. Read photo-quality, document-type, name, and OCR reason indicators as **advisory**. OCR does not establish authenticity or liveness.
4. Choose **Approve Worker**, **Request Resubmission**, or **Reject Application** as the evidence warrants. Correction and rejection require a reason. **Retry OCR** is available for technical processing failures, not as a substitute for reviewing conflicting evidence.
5. For a trade credential, check category, scope, expiry, and any supervision or environmental requirements, then **Approve Credential**, **Request Correction**, or **Reject Credential**. For a portfolio item, approve or reject the work sample. Recheck the related service's separate eligibility status afterward.

![Administrator verification queues, desktop test view](../user-manual-assets/admin-verifications-desktop.png)

*Verification tabs, precheck filters, and pending queue in an isolated test account. No private evidence is shown.*

![Administrator verification queues, mobile test view](../user-manual-assets/admin-verifications-mobile.png)

*The same queue on a narrow screen. Open the menu for other administrator areas.*

### Accounts, categories, bookings, and cases

1. Open **Users** to search or filter customers and workers. Review the selected account before **Suspend**, **Restore**, or **Archive**. These controls do not target administrator accounts.
2. Open **Categories** to add or edit a service name, icon, description, suggested rate range, and active setting. **Archive** removes a category from active use.
3. Open **Bookings** to filter by status or cash state and inspect a booking. Resolve exceptional booking or cancellation cases only through the controls displayed for that case.
4. Open **Complaints & Reviews**. Review complaints, review reports, low-rating moderation, and **Cancellation Cases** when that queue is available. Record the required notes and choose a supported decision. Review removal and low-rating hide/unhide are moderation actions, not automatic changes to a booking's cash agreement.
5. Open **Account requests** to mark a deletion request handled or declined with a note. This action records a decision; it does **not** itself delete the user's account.
6. Open **System check** for read-only readiness checks of features and database schema. It does not run migrations. Use the Dashboard's audit log to trace available administrative events.

## Booking lifecycle reference

The diagram shows the main path. Side paths and special resolutions are listed below.

    Pending ──accept──> Accepted ──start travel──> Travelling*
       │                   │                              │
       │                   │                        verify/confirm arrival
       │                   │                              │
       │                   │                              ▼
       │                   └──────────────────────────> Arrived ──start work──> In progress ──proof + complete──> Completed
       │                                                                    └──reviewed early stop──> Ended early
       ├──decline──> Declined
       └──timeout/cancel──> Cancelled

    Accepted ──worker proposes new time──> Reschedule proposed
        ├──customer accepts after recheck──> Accepted
        └──reject/expiry──> Accepted or Overdue

    * Travelling is an interface state: the stored booking status remains accepted.

| What users see | Stored status | Who and what can move it forward |
| --- | --- | --- |
| Pending worker response | pending | Customer sends a valid request. Worker can accept or decline; customer may cancel. A pending timeout is stored as cancelled, not as an expired status. |
| Accepted | accepted | Worker accepted a valid slot. On the scheduled work day, an eligible worker may start travel. Reschedule or cancellation actions depend on timing and case rules. |
| Travelling / Worker en route | accepted, with travel timestamps | Worker started the authorized travel session. Fresh booking-scoped GPS can be shared. GPS verification or customer-confirmed manual arrival moves to arrived. |
| New time proposed | reschedule_requested | Worker may propose a time only for an accepted booking before travel and before the original appointment. Customer accepts after availability recheck or rejects. Proposal expiry/rejection returns to accepted if the original appointment remains viable, otherwise overdue. |
| Arrived | arrived | GPS-verified or explicitly customer-confirmed manual arrival. Worker may start work. |
| In progress | in_progress | Worker started after confirmed arrival. Completion requires proof; special early-termination or cancellation decisions may apply. |
| Completed | completed | Worker or authorized administrator completes the job with required proof. Customer can acknowledge cash and submit one review. |
| Declined | declined | Worker declined a request; no further work on that booking. |
| Cancelled / request expired | cancelled | An eligible cancellation was finalized, or a pending request timed out. A cancellation request under review is not itself a final cancelled status. |
| Conflicting offer closed | unavailable_conflict | Another confirmed appointment closed a conflicting pending offer. |
| Stopped early | ended_early | Special reviewed resolution after work began; terminal for that booking. |
| Overdue | overdue | A proposed time closed after the original appointment became unusable; administrator resolution may cancel it. |

## DSS and geofencing

FixItPro checks basic eligibility **before** ranking: an active, approved worker; a valid saved Bacolod service-area pin; an eligible selected worker-service pair; and a compatible appointment when date and time are specified. A restricted trade needs an approved, valid, correctly scoped credential plus other service requirements. A worker's different eligible category must not be hidden by an ineligible one.

The Decision Support System then combines **40% rating, 40% proximity, and 20% availability**. Rating accounts for the reliability of small review counts; proximity is approximate straight-line distance to the worker's saved public service-area pin; availability reflects the selected booking context. A high score is a comparison aid, not a guarantee of skill, travel time, or acceptance. Always check the service-specific rate and available slot.

The four location concepts are different:

| Location | Purpose | Who sees it |
| --- | --- | --- |
| Worker service-area pin | Public discovery and approximate distance | People browsing workers |
| Customer booking pin | Exact confirmed service destination | Assigned participants and authorized staff |
| Worker live GPS | Travel tracking only during an authorized booking | The assigned customer and authorized worker/system |
| Arrival geofence | Checks a fresh, sufficiently accurate fix near the confirmed booking destination | Booking workflow |

The arrival radius is 100 metres, and a GPS fix must meet the app's freshness and accuracy checks. A map pin mismatch, weak signal, denied permission, or hidden tab can prevent verification. Manual customer confirmation is a separately labelled fallback.

## Troubleshooting

| Problem | What to do |
| --- | --- |
| OTP does not arrive | Check the email address and spam folder. Wait for the resend cooldown, request a new code, and restart if the challenge expired. |
| Login fails or is rate limited | Check credentials and verification status. Wait for the displayed lockout period or use **Forgot password?**. |
| ID precheck is Inconclusive | Use a flat, well-lit, upright image with the entire document and readable name fields. Confirm the selected ID type. After three genuine inconclusive attempts, follow the manual-review option if offered. A confirmed mismatch needs corrected account details or a different valid image. |
| Worker cannot go online | Finish email/identity approval, selected service, working hours, and valid Bacolod service pin. Check each service's eligibility badge; approved identity alone is insufficient. |
| No workers appear | Confirm the service, date/time, duration, and Bacolod destination pin. Try another valid slot or category. An ineligible service cannot be booked. |
| Booking cannot proceed | Complete customer profile, exact address/pin confirmation, description, policy agreement, and valid slot. Reopen the worker card if its offer changed. |
| Location permission denied | Enable location for the HTTPS site in phone/browser settings, then use **Retry location access** on the active booking. |
| Tracking is paused or stale | Return to the worker's selected booking tab, keep the screen on, reconnect to the internet, and wait for a fresh accurate fix. The customer should refresh tracking if needed. |
| Arrival verification fails | Move to an open area, confirm the destination pin, and retry with a fresh fix. If still unavailable, request manual customer confirmation rather than claiming GPS verification. |
| Image upload fails | Use the shown supported format and size limit, recapture a readable image, and retry. Do not rename an unsupported file to disguise its type. |
| Session expires | Sign in again, reopen the same booking, and retry the action. Do not rely on a stale open tab. |
| Directions or map unavailable | Check connectivity. **Get Directions ↗** currently opens external Google Maps; return to FixItPro to resume browser GPS. The map may depend on third-party map services. |

## Limitations and important notices

- FixItPro is a local PHP/XAMPP web application prepared for capstone demonstration; this manual does not certify production deployment or public-internet safety.
- Cash is settled directly between customer and worker. FixItPro records worker reports, customer confirmation, and disputes; it does not process an online payment.
- OCR is preliminary assistance. Real documents, lighting, orientation, and text layouts may produce Inconclusive results. Administrator review remains decisive.
- Google Maps directions currently open **outside** the worker dashboard. An embedded Google directions modal is not implemented.
- Browser GPS updates may pause when the tab is hidden, another navigation app is foregrounded, connectivity is lost, or the phone is locked. A returned worker tab must obtain a fresh fix.
- The screenshot examples show isolated synthetic accounts, including an incomplete customer address and an ineligible example service. They do not show a live ID, private destination, completed transaction, or full three-role browser rehearsal.
- Source review confirmed the listed controls and labels. Transactional actions such as actual registration, payment acknowledgment, complaint resolution, identity approval, and live travel were **not** executed while preparing this documentation. Their availability depends on the account, booking state, configured services, and database readiness.
- A Postal ID text preset appears in an administrator resubmission hint, but Postal ID is **not** in the current supported precheck selection list. Use only the five supported ID categories listed above.
