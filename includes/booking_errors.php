<?php
/**
 * Booking boundary only. Explicitly approved messages, never exception-class
 * trust or SQL/secret redaction by replacement. New messages fail closed.
 * No application configuration, session, filesystem reads, or DB dependency.
 */
function approvedBookingErrorMessage(Throwable $error): ?string {
    if (!in_array(get_class($error), ['Exception', 'DomainException', 'InvalidArgumentException', 'RuntimeException'], true)
        || $error->getPrevious() !== null) {
        return null;
    }
    $message = $error->getMessage();
    $approved = [
        'Read and agree to the applicable cancellation policy before continuing.',
        'The cancellation policy changed. Review and agree to the current version.',
        'This booking is paused while a cancellation case is open.',
        'This cancellation action is no longer available. Refresh the booking.',
        'Provide a valid cancellation reason and request.',
        'Use the cancellation request or early termination action for this booking.',
        'This cancellation request was already used with different details.',
        'You are not authorized to manage this cancellation case.',
        "A reason is required to decline a booking.",
        "Cannot view slots for past dates.",
        "Invalid date and time selected.",
        "Invalid date format.",
        "Missing customer, worker, or service category.",
        "No proposed time found for this booking.",
        "No reschedule request to accept.",
        "No reschedule request to reject.",
        "Only pending bookings can be declined.",
        "Only pending bookings can be rescheduled.",
        "Only accepted bookings can be rescheduled.",
        "Cannot reschedule a booking after travel has already started.",
        "Cannot reschedule while a cancellation request is pending review.",
        "Please provide a complete service address.",
        "Please provide a detailed job description of at least 5 characters.",
        "The original appointment time has passed; no reschedule proposal can be opened.",
        "The requested booking location is outside the Bacolod City service boundary. FixItPro exclusively serves Bacolod City.",
        "The selected worker is not verified or cannot accept bookings.",
        "This booking cannot be cancelled at its current status.",
        "This booking request has expired and cannot be rescheduled.",
        "Worker not found or inactive.",
        'A manual arrival request is already awaiting a decision.',
        'A pending manual-arrival request prevents filing a worker no-show complaint until it is reviewed.',
        'A photo of the completed work is required to mark this job as done. Please upload a proof image.',
        'A reason is required to cancel an accepted booking.',
        'A recorded arrival prevents filing a worker no-show complaint.',
        'A travel session is already recorded. Its incomplete state needs review before another travel start.',
        'A valid service start timestamp is required before completing this booking.',
        'A worker no-show complaint has already been filed for this booking.',
        'Administrator approval requires why customer confirmation was unavailable and independent supporting evidence.',
        'Advance booking must be scheduled for tomorrow or later because the worker is offline.',
        'An active authorized account is required for this action.',
        'An active, email-verified and approved worker account is required to start travel.',
        'Another job is already active. Complete or resolve it before starting this booking.',
        'Another job is already active. Complete or resolve that job before starting travel or work on this booking. This booking remains unchanged.',
        'Arrival is not confirmed. Ask the customer to confirm before starting work.',
        'Arrival requires an accepted booking with authorized active travel and no pending reschedule.',
        'Booking assignment changed; refresh and retry.',
        'Booking no longer exists or its worker profile is unavailable.',
        'Booking not found or you are not authorized to report it.',
        'Booking not found.',
        'Cannot complete booking. The job must be in progress before it can be marked as completed.',
        'Cannot schedule appointments in the past.',
        'Cannot start work before confirmed arrival. Refresh the booking.',
        'Explain why manual arrival is needed (10–2000 characters) and the GPS problem (5–2000 characters).',
        'GPS accuracy is insufficient. Retry outdoors or request manual confirmation.',
        'GPS coordinates are invalid. Retry or request manual confirmation.',
        'GPS evidence is stale or predates travel. Wait for a fresh update or request manual confirmation.',
        'GPS has not verified arrival at the service destination. Move closer and retry, or request manual confirmation.',
        'Manual arrival request is no longer pending.',
        'No GPS update for this travel session. Enable location access and retry, or request manual confirmation.',
        'Only the assigned worker may decline this booking.',
        'Only the assigned worker may report arrival.',
        'Only the assigned worker may start travel.',
        'Only the assigned worker or an administrator may complete this booking.',
        'Only the booking customer may resolve this request.',
        'Only the customer can file a worker no-show complaint.',
        'Provide a Bacolod City street and barangay, or a valid service-location pin.',
        'Recent worker location activity near the booking address prevents filing a worker no-show complaint.',
        'Resolution details must be at most 2000 characters.',
        'The assigned worker account is inactive.',
        'The assigned worker must remain active and approved before arrival confirmation.',
        'The booking cannot be completed before the service start time.',
        'The booking schedule needs review.',
        'The exact service destination is unconfirmed. Request manual arrival confirmation.',
        'The requested booking location is outside the Bacolod City service boundary or has invalid coordinates.',
        'The scheduled appointment has already started.',
        'The scheduled work date has passed. This booking needs review or rescheduling before travel.',
        'The selected worker does not offer this service category.',
        'The selected worker is no longer available for booking.',
        'The selected worker is not verified or currently active.',
        'The service location must include both latitude and longitude.',
        'The worker account must be verified before completing bookings.',
        'This arrival request belongs to an earlier travel session. Refresh the booking or contact support.',
        'This arrival request was already resolved. Refresh the booking.',
        'This booking has already been accepted.',
        'This booking has been cancelled and cannot be accepted.',
        'This booking has been declined and cannot be accepted.',
        'This booking is no longer pending.',
        'This booking request has expired and can no longer be accepted.',
        'This booking request has expired and can no longer be declined.',
        'This booking was already updated or its start time is invalid. Refresh and review its current status.',
        'This booking was already updated. Refresh and check its current status.',
        'This booking was already updated. Refresh the page and review its current status.',
        'This is not your booking.',
        'Travel has already started. Continue the existing session.',
        'Travel is unavailable while a reschedule proposal is unresolved.',
        'Travel requires an accepted booking.',
        'Travel state changed. Please refresh this booking.',
        'Worker approval and email verification are required.',
        'Worker has a conflicting appointment or buffer interval booked at this time.',
        'Worker is not scheduled to work on this day.',
        'Worker is offline and not accepting advance bookings.',
        'Worker is offline today. Please choose a future date for advance booking.',
        'Worker marked this date unavailable.',
        'Worker no-show complaints are available 30 minutes after the scheduled time.',
        'Worker no-show complaints are only available for accepted bookings with no recorded arrival.',
        'Worker profile is unavailable.',
        'Worker profile not found.',
        'This booking is no longer eligible for travel tracking.',
        'An active, approved worker account is required for location updates.',
        'Another job is active or this travel session ended. Open the active booking explicitly to share its location.',
        'This GPS fix is older than the last received fix. Wait for a new location update.',
        'The GPS fix became stale while waiting. Capture a fresh location and retry.',
        'Workers cannot approve their own arrival.',
        'Workers may cancel an accepted booking only before arrival.',
        'You already have an active appointment booked with this worker around that time.',
        'You are not authorized to accept this booking.',
        'You are not authorized to start travel for this booking.',
        'Your worker account is inactive or unavailable.',
        'Your worker account must be email-verified and approved before accepting bookings.',
        'Choose a valid service.',
        'This booking request is still processing. Please retry shortly.',
        'This booking form was already submitted with different details. Open a new booking form and try again.',
        'This worker no longer offers the selected service.',
        'Estimated duration must be a whole number between 1 and 8.',
        'Minimum billable duration must be between 1 and 8.',
        'Minimum billable duration must be a number with at most 2 decimal places.',
        'Minimum billable duration must use half-hour increments.',
        'Hourly rate must be between 0 and 99999999.99.',
        'Hourly rate must be a number with at most 2 decimal places.',
        'Labor amount exceeds the supported monetary limit.',
        'No file was uploaded.',
        'Uploaded file exceeds the maximum allowed size (5MB).',
        'File size must not exceed 5MB.',
        'Unsupported file type.',
        'File extension does not match its detected MIME type.',
        'A confirmed map pin within Bacolod City is required.',
        'A confirmed map pin within Bacolod City is required for your booking address to ensure accurate dispatch and worker safety.',
        'Select a valid Bacolod City barangay.',
        'Enter your street, building, or purok address.',
        'Enter a more specific street address (at least 8 characters, e.g., house number and street or subdivision).',
        'Enter a complete street address including street name and house/purok number.',
        'Enter a valid street address.',
        'Enter a valid street address instead of a placeholder.',
        'Enter a nearby landmark or reference point (at least 5 characters) to help the worker locate you.',
        'Enter a nearby landmark or reference point of at least 5 characters.',
        'Enter a recognizable landmark or reference point.',
        'Enter a recognizable landmark or reference point instead of a placeholder.',
        'Specific-service requests cannot use legacy booking actions.',
        'Legacy category-only hourly booking creation is disabled. Use specific-service discovery and quotation requests.',
        'Specific-service quotation bookings cannot use legacy reschedule; use quotation revisions.',
        'Specific-service quotation bookings must be declined through quotation_requests.php.',
        'Specific-service quotation bookings cannot enter legacy arrival before Phase 4/5.',
        'ETA updates are closed once worker arrival is recorded.',
        'Overdue travel remedies are closed once the worker has recorded arrival.',
        'Mutual safety acknowledgment is unavailable on this schema.',
        'Verified mutual arrival is required before safety acknowledgment or starting work.',
        'Verified mutual arrival authorization is unavailable.',
        'The accepted travel agreement or reservation changed; safety acknowledgment cannot proceed.',
        'Check with your authorized recipient before acknowledging on-site safety.',
        'Worker approval is required to acknowledge safety.',
        'Worker approval is required to start work.',
        'Both customer and worker must acknowledge on-site safety before starting work.',
        'Customer safety acknowledgment changed; refresh.',
        'Worker safety acknowledgment changed; refresh.',
        'Booking changed during work start.',
        'Mutual completion is unavailable on this schema.',
        'Worker approval is required to submit completion.',
        'Work must be in progress before submitting a completion report.',
        'Active work authorization is unavailable.',
        'A completion decision has already been recorded for this booking.',
        'No agreed services found for this booking.',
        'Completion report may only update agreed quotation services.',
        'Provide completion status for every agreed service.',
        'Each agreed service must be marked completed or not completed.',
        'Provide a reason (5–1000 characters) for every incomplete service.',
        'Completion report state changed; refresh.',
        'Job completion requires an active in-progress booking.',
        'The worker must submit an itemized completion report first.',
        'This completion report is disputed and requires review.',
        'Completion report is not awaiting confirmation.',
        'Consult with your authorized recipient before confirming job completion.',
        'Completion confirmation changed; refresh.',
        'Booking changed during completion confirmation.',
        'Provide a dispute or defect reason (10–1000 characters).',
        'Completion disputes require an active in-progress booking.',
        'Completion report can no longer be disputed here.',
        'Completion dispute state changed; refresh.',
        'Late cancellations (<2 hours before appointment) require a reason (5–1000 characters).',
        'Cancellation reason cannot exceed 1000 characters.',
        'Accountability reporting is unavailable on this schema.',
        'Provide a no-show report reason (10–1000 characters).',
        'No-show reports are available after the 15-minute grace period past the scheduled time.',
        'Worker no-show reports require an accepted booking without confirmed arrival.',
        'The worker recorded arrival; use false-arrival dispute if they are not at the destination.',
        'Recent worker location activity near the destination prevents filing a worker no-show report.',
        'Customer no-show reports require an active accepted or arrived booking.',
        'Record departure or arrival before reporting a customer no-show.',
        'Provide a false-arrival dispute reason (10–1000 characters).',
        'False-arrival disputes require an active accepted or arrived booking.',
        'Consult with your authorized recipient before reporting a false arrival.',
        'No worker arrival record exists to dispute.',
        'Provide a justification or dispute explanation (5–1000 characters).',
        'Accountability incident not found or access denied.',
        'This incident has already been resolved.',
        'Settlement workflow is unavailable on this schema.',
        'Settlement proposals require an accepted quotation and active, completed, or withdrawn work.',
        'A finalized settlement already exists for this booking.',
        'An active settlement proposal is already awaiting counterparty decision.',
        'This settlement is disputed and requires administrator review.',
        'Full settlement requires all agreed services to be completed and must match the accepted quotation total.',
        'Itemized settlement amounts must sum exactly to the proposed settlement total.',
        'Settlement items may only reference agreed quotation services.',
        'Settlement proposal not found.',
        'Only a proposed settlement can be approved.',
        'The counterparty must independently approve this settlement proposal.',
        'This settlement proposal is no longer pending.',
        'Only the counterparty can reject or dispute this proposal.',
        'Specific-service travel actions are unavailable outside the enabled test environment.',
        'Enter an estimated travel duration between 1 and 240 minutes.',
        'Invalid travel readiness request key.',
        'This readiness receipt was already used for different details.',
        'Travel requires a confirmed specific-service booking with an accepted quotation.',
        'Accepted quotation is missing or no longer active.',
        'The assigned worker account must remain active, email-verified, and approved before travel.',
        'Accepted quotation services are missing.',
        'Worker eligibility or credentials for an agreed service are no longer valid.',
        'An active travel readiness request or confirmation already exists for this booking.',
        'Travel readiness request not found.',
        'Only a pending readiness request can be confirmed.',
        'This readiness request is outdated because the agreement or schedule changed. Ask the worker for a new request.',
        'This readiness request is outdated or expired. Ask the worker for a new request.',
        'Confirm that the authorized adult recipient is ready at the service location.',
        'Provide a brief reason (5–500 characters) to withdraw readiness.',
        'Readiness cannot be withdrawn after departure. Use emergency/safety withdrawal if needed.',
        'No active travel readiness request or authorization to withdraw.',
        'Departure has already been recorded for this booking.',
        'Customer readiness confirmation is required before departing.',
        'Previous readiness authorization is no longer valid. Request fresh customer readiness before departing.',
        'Previous readiness authorization is no longer valid or expired. Request fresh customer readiness before departing.',
        'Provide a cancellation reason (5–1000 characters).',
        'Only confirmed bookings can be cancelled here.',
        'Ordinary cancellation is unavailable after departure. Use emergency or safety withdrawal if needed.',
        'Provide an emergency/safety withdrawal reason of at least 10 characters.',
        'Emergency/safety withdrawal applies after authorized departure while en route.',
        'Post-departure withdrawal requires an active booking while en route.',
        'Enter the remaining travel time in minutes (1–240).',
        'ETA updates require an active authorized travel session.',
        'Departed travel authorization is unavailable.',
        'Invalid delay remedy.',
        'Customer delay remedies become available 30 minutes after the original agreed ETA.',
        'Delay remedies require an active departed booking.',
        'Provide a brief rescheduling reason (5–1000 characters).',
        'Specific-service quotation bookings cannot enter legacy job execution before Phase 4/5.',
        'On-site variation requires verified work-start evidence.',
        'On-site variations are closed once completion is submitted or disputed.',
        'Variations are closed once a settlement is finalized.',
        'The 7-day review window has closed.',
        'Published reviews cannot be edited.',
        'Reviews require actual service work to have started.',
        'Reviews require actual service work to have been completed.',
        'Reviews open only after mutually verified or appropriately resolved work completion.',
        'Review rating must be an integer between 1 and 5.',
        'Review feedback must be 2000 characters or fewer.',
    ];
    if (in_array($message, $approved, true)) return $message;
    if (in_array($message, [
        'An error occurred during file upload (Code: 3).',
        'The uploaded file could not be read. Please upload it again.',
    ], true)) {
        return 'The photo upload did not finish. Choose the photo again and retry.';
    }

    // Only bounded server-generated numbers/times may vary in public messages.
    $patterns = [
        '~\\ABookings can only be scheduled up to [0-9]{1,3} days in advance\\.\\z~D',
        '~\\AAppointments must be scheduled at least [0-9]{1,3}(?:\\.[0-9]{1,2})? hour\\(s\\) in advance\\.\\z~D',
        '~\\AAppointments must begin on a 30-minute boundary\\.\\z~D',
        '~\\AAppointments must begin at standard start times: (?:[0-2][0-9]:[0-5][0-9], ){0,23}[0-2][0-9]:[0-5][0-9]\\.\\z~D',
        '~\\AAppointment interval \\([0-2][0-9]:[0-5][0-9] - [0-2][0-9]:[0-5][0-9]\\) falls outside the worker’s working hours \\([0-2][0-9]:[0-5][0-9] - [0-2][0-9]:[0-5][0-9]\\)\\.\\z~uD',
        '~\\ATravel will be available on your scheduled work date\\. Scheduled: [A-Z][a-z]{2} [0-9]{2}, [0-9]{4} \\(Asia/Manila\\)\\.\\z~D',
        '~\\AYour booking privileges are temporarily suspended until (?:January|February|March|April|May|June|July|August|September|October|November|December) [0-9]{1,2}, [0-9]{4}, [0-9]{1,2}:[0-5][0-9] (?:AM|PM) due to upheld disputes against your account\\. Please contact customer support if you believe this is in error\\.\\z~D',
        '~\\AThe pinned location is [0-9]{1,3}(?:\\.[0-9])? km away from .+\'s center\\. Please place your pin within .+ or select the matching barangay\\.\\z~uD',
        '~\\AThis worker is not currently eligible for [A-Za-z /&-]+\\. Reason: .+\\z~uD',
        '~\\ACannot accept booking: You are no longer eligible for [A-Za-z /&-]+ \\(.+\\)\\.\\z~uD',
    ];
    foreach ($patterns as $pattern) if (preg_match($pattern, $message)) return $message;

    // Shared validator reasons wrapped by acceptance/rescheduling: recursively
    // approve the inner reason, not arbitrary text following a familiar prefix.
    foreach (['Cannot accept booking: ', 'Cannot propose this time: '] as $prefix) {
        if (str_starts_with($message, $prefix)) {
            $reason = substr($message, strlen($prefix));
            if (str_starts_with($reason, 'Cannot accept booking: ') || str_starts_with($reason, 'Cannot propose this time: ')) return null;
            if (strlen($reason) < 500 && approvedBookingErrorMessage(new Exception($reason)) !== null) return $message;
        }
    }
    $prefix = 'The proposed time slot is no longer available (';
    $suffix = '). The existing booking has not been changed.';
    if (str_starts_with($message, $prefix) && str_ends_with($message, $suffix)) {
        $reason = substr($message, strlen($prefix), -strlen($suffix));
        if (strlen($reason) < 500 && !str_starts_with($reason, $prefix)
            && approvedBookingErrorMessage(new Exception($reason)) !== null) return $message;
    }
    if (preg_match('~\\AInvalid file format \\([a-z0-9.+-]+/[a-z0-9.+-]+\\)\\. Allowed formats: JPG/JPEG, PNG, WebP\\.\\z~D', $message)) {
        return 'Choose a JPG, PNG or WebP image for this booking.';
    }
    return null;
}

/** Diagnostic metadata only: no message, trace, SQL, arguments, IDs or request data. */
function bookingErrorResponse(Throwable $error, string $context, ?callable $logger = null): array {
    $approved = approvedBookingErrorMessage($error);
    if ($approved !== null) return ['expected' => true, 'message' => $approved];
    $context = in_array($context, ['create', 'action', 'dispatch_action', 'slots', 'location', 'dispatch_read', 'complaint', 'billing'], true) ? $context : 'action';
    $kind = $error instanceof PDOException ? 'database'
        : ($error instanceof Error ? 'internal' : ($error instanceof RuntimeException ? 'runtime' : 'unexpected'));
    $source = str_replace('\\', '/', $error->getFile());
    $root = str_replace('\\', '/', dirname(__DIR__)) . '/';
    $source = str_starts_with($source, $root) ? substr($source, strlen($root)) : 'external';
    if (!preg_match('~\\A[a-zA-Z0-9_./-]+\\z~D', $source)) $source = 'external';
    $diagnostic = json_encode(['event'=>'booking_failure','operation'=>$context,'kind'=>$kind,
        'source'=>$source,'line'=>$error->getLine()], JSON_UNESCAPED_SLASHES);
    // Logging failure must never replace the original safe response.
    try {
        if ($logger !== null) $logger($diagnostic);
        else error_log($diagnostic);
    } catch (Throwable $ignored) {}
    $message = match ($context) {
        'create' => 'Could not submit your booking. Check Booking History before trying again.',
        'slots' => 'Could not load appointment times. Please refresh and try again.',
        'location' => 'Could not save this location. Please retry.',
        default => 'Could not update this booking. Please refresh and review its current status before trying again.',
    };
    return ['expected'=>false, 'message'=>$message];
}

