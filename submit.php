<?php

require_once __DIR__ . '/session_bootstrap.php';
require_once 'db.php';
require_once 'audit_logger.php';

/**
 * Safely retrieve a string from POST.
 * Prevents malformed array input from causing TypeErrors.
 */
function postString(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

/**
 * Redirect the visitor back to the check-in page.
 */
function returnToCheckin(
    string $message,
    string $type = 'error',
    ?string $trackingReference = null
): void {
    global $conn, $transactionStarted;

    if (!empty($transactionStarted)) {
        $conn->rollback();
        $transactionStarted = false;
    }

    $_SESSION['visitor_flash'] = [
        'message' => $message,
        'type' => $type,
        'tracking_reference' => $trackingReference
    ];

    header('Location: index.php');
    exit;
}


// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}


// Validate the CSRF token.
$sessionToken = $_SESSION['visitor_csrf_token'] ?? '';
$postedToken = postString('csrf_token');

if (
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    $postedToken === '' ||
    !hash_equals($sessionToken, $postedToken)
) {
    returnToCheckin('Your session expired. Please try again.');
}
// Validate the one-time submission token.
$sessionSubmissionToken = $_SESSION['visitor_submission_token'] ?? '';
$postedSubmissionToken = postString('submission_token');

if (
    !is_string($sessionSubmissionToken) ||
    $sessionSubmissionToken === '' ||
    $postedSubmissionToken === '' ||
    !hash_equals($sessionSubmissionToken, $postedSubmissionToken)
) {
    returnToCheckin(
        'This form has already been submitted or has expired. Please try again.'
    );
}

// Consume the token so the same submission cannot be processed again.
unset($_SESSION['visitor_submission_token']);

// Collect common visitor fields.
$fullname = postString('fullname');
$phone = postString('phone_number');
$visitorType = postString('visitor_type');
$checkinType = postString('checkin_type');

// Collect normal check-in fields.
$faculty = postString('faculty');
$normalPurpose = postString('purpose');

// Collect alternate message fields.
$messageSubject = postString('message_subject');
$visitorMessage = postString('visitor_message');
$preferredReturnInput = postString('preferred_return');


// Validate the destination.
$destinationInput = postString('destination');

$destinationId = filter_var(
    $destinationInput,
    FILTER_VALIDATE_INT
);


// Accept only the two supported submission modes.
if (!in_array($checkinType, ['normal', 'alternate'], true)) {
    returnToCheckin('Invalid submission mode. Please try again.');
}

$isAlternate = ($checkinType === 'alternate') ? 1 : 0;


// Validate common fields.
if (
    !$destinationId ||
    $destinationId < 1 ||
    $fullname === '' ||
    $phone === '' ||
    !in_array($visitorType, ['staff', 'student', 'guest'], true)
) {
    returnToCheckin('Please complete all required fields.');
}

if (
    strlen($fullname) > 100 ||
    !preg_match('/^[0-9]{7,15}$/', $phone)
) {
    returnToCheckin('Please check your name and phone number.');
}


// Validate fields according to the selected submission mode.
if ($isAlternate) {

    if (
        $messageSubject === '' ||
        $visitorMessage === ''
    ) {
        returnToCheckin(
            'Please provide both a message subject and your message.'
        );
    }

    if (
        strlen($messageSubject) > 150 ||
        strlen($visitorMessage) > 2000
    ) {
        returnToCheckin(
            'Your message subject or message is too long.'
        );
    }

    // Faculty is not collected in alternate mode.
    $faculty = '';

    // The existing database requires purpose to contain a value.
    // The actual message is stored separately in visitor_message.
    $purpose = 'Visitor message';

    // Optional preferred return date/time.
    $preferredReturn = null;

    if ($preferredReturnInput !== '') {

        $timezone = new DateTimeZone(
            defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Africa/Lagos'
        );

        $dateObject = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $preferredReturnInput,
            $timezone
        );

        $dateErrors = DateTimeImmutable::getLastErrors();

        $validDate = (
            $dateObject !== false &&
            (
                $dateErrors === false ||
                (
                    $dateErrors['warning_count'] === 0 &&
                    $dateErrors['error_count'] === 0
                )
            ) &&
            $dateObject->format('Y-m-d\TH:i') === $preferredReturnInput
        );

        if (!$validDate) {
            returnToCheckin(
                'Please enter a valid preferred return date and time.'
            );
        }

        if ($dateObject <= new DateTimeImmutable('now', $timezone)) {
            returnToCheckin(
                'Your preferred return date and time must be in the future.'
            );
        }

        $preferredReturn = $dateObject->format('Y-m-d H:i:s');
    }

} else {

    // Normal check-in requires faculty and purpose.
    if (
        $faculty === '' ||
        $normalPurpose === ''
    ) {
        returnToCheckin('Please complete all required fields.');
    }

    if (
        strlen($faculty) > 150 ||
        strlen($normalPurpose) > 255
    ) {
        returnToCheckin(
            'Please check your faculty and purpose details.'
        );
    }

    $purpose = $normalPurpose;

    // These fields do not apply to normal check-in.
    $messageSubject = '';
    $visitorMessage = '';
    $preferredReturn = null;
}


// Initialize transaction and statement tracking.
$transactionStarted = false;
$stmt = null;
$notificationStmt = null;
$recipientStmt = null;


try {

    // Confirm that the selected destination exists.
    $stmt = $conn->prepare(
        'SELECT id
         FROM destinations
         WHERE id = ?
         LIMIT 1'
    );

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare destination query.'
        );
    }

    $stmt->bind_param('i', $destinationId);

    if (!$stmt->execute()) {
        throw new RuntimeException(
            'Could not verify destination.'
        );
    }

    $destination = $stmt->get_result()->fetch_assoc();

    $stmt->close();
    $stmt = null;

    if (!$destination) {
        returnToCheckin(
            'Selected destination was not found.'
        );
    }


    // Start the transaction.
    if (!$conn->begin_transaction()) {
        throw new RuntimeException(
            'Could not start database transaction.'
        );
    }

    $transactionStarted = true;


    // Lock and verify the responsible administrator's availability.
    $stmt = $conn->prepare(
        "SELECT id, availability_status, status_message
         FROM users
         WHERE destination_id = ?
         AND (
             role = 'destination_admin'
             OR (role = 'director' AND destination_id = 1)
         )
         ORDER BY
            FIELD(role, 'director', 'destination_admin'),
            last_status_change DESC,
            id ASC
         LIMIT 1
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare availability query.'
        );
    }

    $stmt->bind_param('i', $destinationId);

    if (!$stmt->execute()) {
        throw new RuntimeException(
            'Could not check availability.'
        );
    }

    $admin = $stmt->get_result()->fetch_assoc();

    $stmt->close();
    $stmt = null;


    if (!$admin) {
        returnToCheckin(
            'We could not verify this office’s availability. Please contact reception.'
        );
    }


    $availability = $admin['availability_status'];

    // Never accept an unknown availability status.
    $validStatuses = [
        'available',
        'busy',
        'away',
        'unavailable'
    ];

    if (!in_array($availability, $validStatuses, true)) {
        returnToCheckin(
            'This office’s availability could not be verified. Please try again later.'
        );
    }


    // Normal check-in is allowed only when available.
    if (!$isAlternate && $availability !== 'available') {
        returnToCheckin(
            'This office is currently unavailable for normal check-in. Please leave a message instead.'
        );
    }


    // Alternate messages are accepted only when the office is not available.
    if ($isAlternate && $availability === 'available') {
        returnToCheckin(
            'This office is available. Please use normal check-in.'
        );
    }


    // Do not assign keycards during visitor registration.
    // Reception will issue a keycard after physical verification.
    $keycardId = null;


    // Prepare visitor record details.
    $destinationValue = (string) $destinationId;

    $date = date('Y-m-d');
    $registeredAt = date('Y-m-d H:i:s');
    $timeIn = $registeredAt;
    $timeOut = null;

    $token = bin2hex(random_bytes(32));

// Set expiry based on the submission type.
$expiresAt = $isAlternate
    ? date('Y-m-d H:i:s', strtotime('+7 days'))
    : date('Y-m-d H:i:s', strtotime('+24 hours'));


    // Alternate-message tracking reference.
    $trackingReference = $isAlternate
        ? 'MSG-' . strtoupper(bin2hex(random_bytes(16)))
        : null;


    // Normal check-in reference.
    $checkinReference = !$isAlternate
        ? 'CHK-' . strtoupper(bin2hex(random_bytes(6)))
        : null;


    // Normal registrations await receptionist approval.
    $checkinStatus = !$isAlternate ? 'pending' : null;


    // Alternate messages enter the message queue.
    $queueStatus = $isAlternate ? 'pending' : null;


    // Record the responsible administrator and availability snapshot.
    $adminId = (int) $admin['id'];

    $availabilitySnapshot = $availability;

    $statusMessageSnapshot = substr(
        (string) ($admin['status_message'] ?? ''),
        0,
        255
    );


    // Save the visitor record.
    $stmt = $conn->prepare(
        'INSERT INTO visitors
        (
            fullname,
            faculty_organization,
            phone_number,
            purpose,
            destination,
            visitor_type,
            date,
            time_in,
            registered_at,
            time_out,
            is_alternate,
            keycard_id,
            token,
            expires_at,
            tracking_reference,
            checkin_reference,
            checkin_status,
            visitor_message,
            queue_status,
            message_subject,
            preferred_return,
            admin_id,
            availability_snapshot,
            status_message_snapshot
        )
        VALUES
        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare visitor record.'
        );
    }

    $stmt->bind_param(
        'ssssssssssiisssssssssiss',
        $fullname,
        $faculty,
        $phone,
        $purpose,
        $destinationValue,
        $visitorType,
        $date,
        $timeIn,
        $registeredAt,
        $timeOut,
        $isAlternate,
        $keycardId,
        $token,
        $expiresAt,
        $trackingReference,
        $checkinReference,
        $checkinStatus,
        $visitorMessage,
        $queueStatus,
        $messageSubject,
        $preferredReturn,
        $adminId,
        $availabilitySnapshot,
        $statusMessageSnapshot
    );

    if (!$stmt->execute()) {
        throw new RuntimeException(
            'Could not save visitor record.'
        );
    }

    $visitorId = $stmt->insert_id;

    $stmt->close();
    $stmt = null;

    // Record registration as an audit event, not as an arrival notification.
    if (!writeAuditLog(
        $conn,
        'visitor_registered',
        ($isAlternate ? 'Visitor submitted an alternate message: ' : 'Visitor registered for a normal check-in: ') . $fullname . '.',
        'visitor',
        (int)$visitorId,
        null,
        [
            'visitor_type' => $visitorType,
            'destination_id' => (int)$destinationId,
            'submission_type' => $isAlternate ? 'alternate_message' : 'normal_checkin'
        ]
    )) {
        throw new RuntimeException('Could not record visitor registration in audit log.');
    }

    // Alternate submissions are visitor messages and remain visible to
    // the assigned Director / Destination Admin. Normal registrations do
    // not create an arrival notification until Reception completes check-in.
    if ($isAlternate) {
        $notificationType = 'visitor_message';
        $notificationTitle = 'New Visitor Message';
        $notificationMessage =
            "New message from visitor: {$fullname}. Subject: {$messageSubject}.";

        $recipientStmt = $conn->prepare(
            "SELECT id
             FROM users
             WHERE destination_id = ?
               AND (
                   role = 'destination_admin'
                   OR (role = 'director' AND destination_id = 1)
               )"
        );
        if (!$recipientStmt) {
            throw new RuntimeException('Could not prepare notification recipients.');
        }
        $recipientStmt->bind_param('i', $destinationId);
        if (!$recipientStmt->execute()) {
            throw new RuntimeException('Could not load notification recipients.');
        }
        $recipients = $recipientStmt->get_result();

        $notificationStmt = $conn->prepare(
            'INSERT INTO notifications
             (user_id, visitor_id, destination_id, type, title, priority, message, is_read)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0)'
        );
        if (!$notificationStmt) {
            throw new RuntimeException('Could not prepare notification insert.');
        }

        $priority = 'normal';
        while ($recipient = $recipients->fetch_assoc()) {
            $recipientId = (int)$recipient['id'];
            $notificationStmt->bind_param(
                'iiissss',
                $recipientId,
                $visitorId,
                $destinationId,
                $notificationType,
                $notificationTitle,
                $priority,
                $notificationMessage
            );
            if (!$notificationStmt->execute()) {
                throw new RuntimeException('Could not save visitor message notification.');
            }
        }
        $notificationStmt->close();
        $notificationStmt = null;
        $recipientStmt->close();
        $recipientStmt = null;
    }

    // Commit visitor record and any alternate-message notification together.
    if (!$conn->commit()) {
        throw new RuntimeException(
            'Could not commit visitor transaction.'
        );
    }

    $transactionStarted = false;

    $conn->close();


    // Successful alternate-message submission.
    if ($isAlternate) {

        $_SESSION['visitor_flash'] = [
            'message' => 'Your message has been delivered.',
            'type' => 'success',
            'tracking_reference' => $trackingReference
        ];

        header('Location: index.php');
        exit;
    }


    // Successful normal visitor registration.
    header(
        'Location: confirmation.php?token=' . urlencode($token)
    );

    exit;


} catch (Throwable $e) {

    // Close any open statements.
    if ($stmt instanceof mysqli_stmt) {
        $stmt->close();
    }

    if ($notificationStmt instanceof mysqli_stmt) {
        $notificationStmt->close();
    }

    if ($recipientStmt instanceof mysqli_stmt) {
        $recipientStmt->close();
    }


    // Roll back incomplete database changes.
    if ($transactionStarted) {
        $conn->rollback();
        $transactionStarted = false;
    }


    // Keep technical details out of visitor-facing messages.
    error_log(
        'Visitor submission failed: ' . $e->getMessage()
    );

    $conn->close();

    returnToCheckin(
        'We could not complete your request. Please try again.'
    );

}
