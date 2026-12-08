<?php
require_once __DIR__ . '/includes/config.php';
$pageTitle = 'Terms of Service';
$requestedPolicy = $_GET['policy_version'] ?? null;
if ($requestedPolicy !== null) {
    require_once __DIR__ . '/includes/db.php';
    require_once __DIR__ . '/includes/classes/BookingCancellation.php';
    $policy = null;
    try {
        if (is_string($requestedPolicy) && preg_match('/\A[A-Za-z0-9._-]{1,40}\z/', $requestedPolicy)
            && BookingCancellation::installed(getDB())) {
            $policy = BookingCancellation::policy(getDB(), $requestedPolicy);
        }
    } catch (Throwable $error) {
        error_log('Cancellation policy could not be read.');
    }
    if (!$policy) http_response_code(404);
    $pageTitle = 'Booking Cancellation Policy';
    require __DIR__ . '/includes/header.php';
    ?>
    <main class="legal-page" id="main-content" tabindex="-1"><div class="legal-inner">
        <h1>Booking Cancellation Policy</h1>
        <?php if ($policy): ?>
            <p>Version <?= e($policy['version']) ?></p>
            <div style="white-space:pre-wrap;overflow-wrap:anywhere"><?= e($policy['policy_text']) ?></div>
        <?php else: ?>
            <p>This version of the booking cancellation policy is unavailable.</p>
        <?php endif; ?>
    </div></main>
    <?php
    require __DIR__ . '/includes/footer.php';
    return;
}
$pageDescription = 'Rules for using FixItPro accounts, bookings, travel tracking, and dispute reporting.';
$contactIsPlaceholder = str_ends_with(strtolower(LEGAL_CONTACT_EMAIL), '.invalid');
require_once __DIR__ . '/includes/header.php';
?>
<main class="legal-page" id="main-content" tabindex="-1">
    <div class="legal-inner">
        <h1>Terms of Service</h1>
        <p>These terms summarize current FixItPro application behavior. The site operator should review them for local legal requirements before publication.</p>

        <h2>Accounts and worker verification</h2>
        <p>Provide accurate account and contact details, protect your sign-in credentials, and use the service only in the role assigned to your account. Workers may be asked to submit identity documents, certificates, and profile details for review. Submitting documents does not itself mean a worker has been approved.</p>

        <h2>Bookings and communication</h2>
        <p>A customer booking request is not accepted until the worker accepts it. A worker may decline or propose another time; a proposed time takes effect only after the customer accepts it and availability is rechecked. Keep booking communications and service details accurate, and do not use another participant's information outside the booking.</p>
        <p>Cancellation, expiry, arrival, completion, and complaint actions are subject to the booking's current status and the application checks. A qualifying worker-no-show report cancels the affected booking and records the report, but filing is an allegation—not an administrator finding. Administrators review the complaint outcome separately.</p>

        <h2>Location and arrival</h2>
        <p>Precise worker GPS tracking begins only after the assigned worker explicitly starts travelling for an accepted booking. It is available to that booking's customer during the authorized travel window and ends on arrival or when the booking otherwise becomes ineligible. Location may be unavailable or stale because of device permission, connectivity, or GPS conditions; the application does not guarantee continuous tracking or route accuracy. GPS arrival and approved manual-arrival review are distinct records.</p>

        <h2>Rates, billing, and payment</h2>
        <p>Workers provide fixed, itemized quotations for specific services before work begins. Cash is settled directly between the booking participants after completion. The application records their payment acknowledgments and may flag an amount for administrator review; an acknowledgment is not independent proof that cash changed hands. Participants should review the quotation and settlement details before work begins.</p>

        <h2>Reviews, complaints, and acceptable use</h2>
        <p>Reviews and complaints should be truthful, relevant to the booking, and must not contain unlawful, abusive, or unrelated material. A complaint is reviewed by an administrator; submitting it does not establish that its allegations are true. The operator may moderate content or restrict an account under applicable platform rules and recorded outcomes.</p>
        <p>Do not impersonate another person, submit false verification material, misuse location or contact information, interfere with the service, or access another user's booking or private records.</p>

        <h2>Contact</h2>
        <p>Questions about these terms: 
            <?php if ($contactIsPlaceholder): ?>
                <code><?= e(LEGAL_CONTACT_EMAIL) ?></code>
                <span>(placeholder; the operator must replace it with a monitored address)</span>
            <?php else: ?>
                <a href="mailto:<?= e(LEGAL_CONTACT_EMAIL) ?>"><?= e(LEGAL_CONTACT_EMAIL) ?></a>
            <?php endif; ?>
        </p>
    </div>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
