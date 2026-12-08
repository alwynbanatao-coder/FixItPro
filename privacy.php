<?php
require_once __DIR__ . '/includes/config.php';
$pageTitle = 'Privacy Policy';
$pageDescription = 'What FixItPro collects, why it is used, and how long the current application retains it.';
$contactIsPlaceholder = str_ends_with(strtolower(LEGAL_CONTACT_EMAIL), '.invalid');
require_once __DIR__ . '/includes/header.php';
?>
<main class="legal-page" id="main-content" tabindex="-1">
    <div class="legal-inner">
        <h1>Privacy Policy</h1>
        <p>This page describes data handled by the FixItPro application as currently implemented. It is an operational description; the site operator should review it for local legal requirements before publication.</p>

        <h2>Information we collect</h2>
        <ul>
            <li><strong>Account and contact details:</strong> name, email address, phone number, and account verification information. These support registration, sign-in, account security, notifications, and contact between booking participants.</li>
            <li><strong>Worker verification and profile information:</strong> identity-document images or PDFs, certificates, profile details, services, rates, availability, portfolio images, and the worker's saved service-area location. These support worker review, service discovery, and booking decisions.</li>
            <li><strong>Booking information:</strong> selected service, schedule, service address and any supplied coordinates, job description, booking status/history, cancellation reason, itemized quotations, completion evidence, cash payment acknowledgments, and related notifications. These are used to create and administer bookings, resolve disputes, and maintain booking history.</li>
            <li><strong>Messages and reports:</strong> booking chat, reviews, complaints, uploaded evidence, participant statements, and administrator decisions. These support communication, moderation, and dispute handling.</li>
            <li><strong>Travel location:</strong> when a worker explicitly starts travelling for an accepted booking, the application can receive GPS coordinates, fix time, and accuracy. It stores the latest fix for that worker and uses it for booking-specific tracking and arrival checks. The assigned customer can view precise location only for their own booking during its authorized travel window. A worker's saved service-area location is separate from live GPS.</li>
            <li><strong>Session/device data:</strong> the application uses session cookies and may store a trusted-device token hash and browser user-agent string to support sign-in security.</li>
        </ul>

        <h2>How information is used and shared</h2>
        <p>Information is used to operate accounts, verify worker credentials, recommend services, schedule and administer bookings, provide booking notifications and chat, support travel/arrival workflows, calculate or review booking amounts, and handle complaints and safety issues.</p>
        <p>Booking participants receive information needed for their own booking. Job photos and completion proofs are served only to the booking participants and authorized administrators. Approved portfolio images are public. A worker's saved service-area pin may be exposed in public discovery/profile maps; it is not live GPS. Precise live worker location is not part of public discovery and is available only to the assigned customer during the authorized travel window. Authorized administrators can review account verification materials, booking records, complaints, and related evidence when performing moderation or operational duties. Email messages are sent through the SMTP provider configured by the site operator.</p>
        <p>When a customer selects or moves a pin on the saved-address map, the coordinates are checked against the Bacolod City boundary. Address lookup is available only when the site operator configures a private or self-hosted geocoding service; the pin is not sent to a public geocoder. If no private service is configured, customers enter the address manually.</p>

        <h2>Retention</h2>
        <p>The watchdog removes the latest worker-location point after it is no longer needed: a point is retained for 24 hours after tracking ends, then becomes eligible for cleanup. Tracking-end events include confirmed arrival or service start, cancellation, completion, expiry, decline, a reschedule request, assignment change, or account suspension. Booking arrival evidence and booking history are kept; this cleanup removes only the worker's latest location point. The application does not retain a route history through this table.</p>
        <p>The application does not define automatic retention periods or scheduled deletion for account/contact data, identity and certificate files, booking history, messages, reviews, complaints, or evidence. These records may remain until the site operator takes action; self-service account-data export is not provided.</p>

        <h2>Security and requests</h2>
        <p>Access to records is controlled by application authorization and deployment rules. Identity documents and other sensitive uploads require the web server to honor the supplied access-control configuration; operators using Nginx or another server must configure equivalent protections.</p>
        <p>Customers and workers can submit an account-deletion request from their profile. The application records it and notifies administrators; an administrator reviews and handles or declines it with a recorded note. The request does not automatically delete the account. The intended procedure is to anonymize identifying account details where appropriate while preserving booking, billing, complaint, and audit records that must remain for operational or dispute purposes. To ask a question or request access, correction, or deletion, contact the address configured by the site operator:
            <?php if ($contactIsPlaceholder): ?>
                <code><?= e(LEGAL_CONTACT_EMAIL) ?></code>
                <span>(placeholder; the operator must replace it with a monitored address)</span>
            <?php else: ?>
                <a href="mailto:<?= e(LEGAL_CONTACT_EMAIL) ?>"><?= e(LEGAL_CONTACT_EMAIL) ?></a>
            <?php endif; ?>
            Requests are handled by an administrator; the application does not define a response deadline or automatically anonymize records. Some operational or dispute records may need to be retained by the operator.
        </p>
    </div>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
