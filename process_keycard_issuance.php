<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Only Receptionists can issue keycards.
if (($_SESSION['role'] ?? '') !== 'receptionist') {
    http_response_code(403);
    exit('You are not authorized to issue keycards.');
}

// Only POST requests are allowed.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: admin_dashboard.php');
    exit;
}

// Validate the CSRF token.
$sessionToken = $_SESSION['csrf_token'] ?? '';
$postedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($sessionToken) ||
    !is_string($postedToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $postedToken)
) {
    http_response_code(403);
    exit('Invalid request token. Return to the dashboard and try again.');
}

// Validate submitted IDs.
$visitorId = filter_input(INPUT_POST, 'visitor_id', FILTER_VALIDATE_INT);
$keycardId = filter_input(INPUT_POST, 'keycard_id', FILTER_VALIDATE_INT);

if (
    !$visitorId || $visitorId < 1 ||
    !$keycardId || $keycardId < 1
) {
    header('Location: admin_dashboard.php');
    exit;
}

// The logged-in receptionist's user ID.
$issuedBy = (int)$_SESSION['user_id'];

// Use PHP's configured timezone (Africa/Lagos).
$currentTime = date('Y-m-d H:i:s');

$expiryCutoff = date(
    'Y-m-d H:i:s',
    strtotime('-30 minutes')
);
$today = date('Y-m-d');

$transactionStarted = false;

try {
    // Begin the transaction.
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Could not start issuance transaction.');
    }

    $transactionStarted = true;

    // Lock the pending visitor record.
    $stmt = $conn->prepare(
        "SELECT
            v.id,
            v.fullname,
            v.checkin_status,
v.is_alternate,
v.keycard_id,
v.registered_at,
d.id AS destination_id
         FROM visitors v
         LEFT JOIN destinations d
            ON (
                v.destination COLLATE utf8mb4_general_ci =
                CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci

                OR

                v.destination COLLATE utf8mb4_general_ci =
                d.name COLLATE utf8mb4_general_ci
            )
         WHERE v.id = ?
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare visitor lookup.');
    }

    $stmt->bind_param('i', $visitorId);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Could not retrieve visitor.');
    }

    $result = $stmt->get_result();
    $visitor = $result ? $result->fetch_assoc() : null;
    $stmt->close();
// Check the registration age using PHP's Lagos timezone.
$registeredAt = (
    $visitor && !empty($visitor['registered_at'])
)
    ? strtotime($visitor['registered_at'])
    : false;

$registrationWithinWindow =
    $registeredAt !== false &&
    $registeredAt > strtotime($expiryCutoff) &&
    $registeredAt <= strtotime($currentTime);
    // Confirm that the visitor is eligible for keycard issuance.
if (
    !$visitor ||
    $visitor['is_alternate'] === null ||
    (int)$visitor['is_alternate'] !== 0 ||
    $visitor['checkin_status'] !== 'pending' ||
    $visitor['keycard_id'] !== null ||
    $visitor['destination_id'] === null ||
    !$registrationWithinWindow
) {
    throw new RuntimeException(
        'Visitor registration has expired or is not eligible for keycard issuance.'
    );
}
    

    $destinationId = (int)$visitor['destination_id'];

    // Lock the selected keycard before checking its availability.
    $cardStmt = $conn->prepare(
        "SELECT id, card_number, destination_id, is_assigned
         FROM keycards
         WHERE id = ?
         FOR UPDATE"
    );

    if (!$cardStmt) {
        throw new RuntimeException('Could not prepare keycard lookup.');
    }

    $cardStmt->bind_param('i', $keycardId);

    if (!$cardStmt->execute()) {
        $cardStmt->close();
        throw new RuntimeException('Could not retrieve keycard.');
    }

    $cardResult = $cardStmt->get_result();
    $card = $cardResult ? $cardResult->fetch_assoc() : null;
    $cardStmt->close();

    // Confirm that the card exists, is available and belongs
    // to the visitor's destination.
    if (
        !$card ||
        (int)$card['is_assigned'] !== 0 ||
        (int)$card['destination_id'] !== $destinationId
    ) {
        throw new RuntimeException(
            'Selected keycard is unavailable or belongs to another destination.'
        );
    }

    // Record the actual check-in and keycard issuance.
   $stmt = $conn->prepare(
    "UPDATE visitors
     SET
        keycard_id = ?,
        issued_by = ?,
        issued_at = ?,
        checkin_status = 'checked_in',
        time_in = ?,
        date = ?,
        time_out = NULL,
        status = 'active'
     WHERE id = ?
       AND is_alternate = 0
       AND checkin_status = 'pending'
       AND keycard_id IS NULL
       AND registered_at IS NOT NULL
       AND registered_at > ?
       AND registered_at <= ?"
);

    if (!$stmt) {
        throw new RuntimeException('Could not prepare visitor update.');
    }

    $stmt->bind_param(
    'iisssiss',
    $keycardId,
    $issuedBy,
    $currentTime,
    $currentTime,
    $today,
    $visitorId,
    $expiryCutoff,
    $currentTime
);

    if (!$stmt->execute() || $stmt->affected_rows !== 1) {
        $stmt->close();
        throw new RuntimeException('Could not update visitor record.');
    }

    $stmt->close();

    // Mark the selected keycard as assigned.
    $cardStmt = $conn->prepare(
        "UPDATE keycards
         SET is_assigned = 1
         WHERE id = ?
           AND destination_id = ?
           AND is_assigned = 0"
    );

    if (!$cardStmt) {
        throw new RuntimeException('Could not prepare keycard update.');
    }

    $cardStmt->bind_param('ii', $keycardId, $destinationId);

    if (!$cardStmt->execute() || $cardStmt->affected_rows !== 1) {
        $cardStmt->close();
        throw new RuntimeException('Could not assign selected keycard.');
    }

    $cardStmt->close();

    // Notify the Director and Destination Admin after successful check-in.
    // Super Admins and Receptionists are deliberately excluded.

    $notificationMessage =
        $visitor['fullname'] . ' is heading to your destination.';

    $notificationStmt = $conn->prepare(
        "INSERT INTO notifications
        (
            user_id,
            visitor_id,
            destination_id,
            type,
            title,
            priority,
            message,
            is_read
        )
        SELECT
            u.id,
            ?,
            ?,
            'visitor_checked_in',
            'Visitor Checked In',
            'normal',
            ?,
            0
        FROM users u
        WHERE u.destination_id = ?
          AND (
              u.role = 'destination_admin'
              OR (
                  u.role = 'director'
                  AND u.destination_id = 1
              )
          )"
    );

    if (!$notificationStmt) {
        throw new RuntimeException(
            'Could not prepare check-in notification.'
        );
    }

    $notificationStmt->bind_param(
        'iisi',
        $visitorId,
        $destinationId,
        $notificationMessage,
        $destinationId
    );

    if (!$notificationStmt->execute()) {
        $notificationStmt->close();

        throw new RuntimeException(
            'Could not save check-in notification.'
        );
    }

    $notificationStmt->close();

    // Audit check-in and keycard issuance in the same transaction.
    if (!writeAuditLog(
        $conn,
        'visitor_checkin_keycard_issued',
        'Receptionist completed check-in for ' . $visitor['fullname'] . '.',
        'visitor',
        (int)$visitorId,
        [
            'checkin_status' => 'pending',
            'keycard_id' => null
        ],
        [
            'checkin_status' => 'checked_in',
            'keycard_id' => (int)$keycardId,
            'card_number' => (int)$card['card_number']
        ]
    )) {
        throw new RuntimeException('Could not record completed check-in in audit log.');
    }

    // Commit both changes together.
    if (!$conn->commit()) {
        throw new RuntimeException('Could not commit keycard issuance.');
    }

    $transactionStarted = false;

    // Send browser push alerts only after the check-in transaction commits.
    // Push delivery is best-effort and must never undo a completed check-in.
    $vapidPublicKey = getenv('VAPID_PUBLIC_KEY') ?: '';
    $vapidPrivateKey = getenv('VAPID_PRIVATE_KEY') ?: '';
    $vapidSubject = getenv('VAPID_SUBJECT') ?: '';
    $autoloadPath = __DIR__ . '/vendor/autoload.php';

    if (
        $vapidPublicKey !== '' &&
        $vapidPrivateKey !== '' &&
        preg_match('/\A(?:mailto:[^\s]+|https:\/\/[^\s]+)\z/i', $vapidSubject) &&
        is_file($autoloadPath)
    ) {
        try {
            require_once $autoloadPath;

            $pushStmt = $conn->prepare(
                "SELECT DISTINCT ps.endpoint_hash, ps.endpoint, ps.p256dh, ps.auth
                 FROM push_subscriptions ps
                 INNER JOIN notifications n ON n.user_id = ps.user_id
                 WHERE n.visitor_id = ?
                   AND n.type = 'visitor_checked_in'"
            );

            if (!$pushStmt) {
                throw new RuntimeException('Could not prepare push recipient lookup.');
            }

            $pushStmt->bind_param('i', $visitorId);
            if (!$pushStmt->execute()) {
                throw new RuntimeException('Could not load push recipients.');
            }

            $pushRecipients = $pushStmt->get_result();
            $webPush = new \Minishlink\WebPush\WebPush([
                'VAPID' => [
                    'subject' => $vapidSubject,
                    'publicKey' => $vapidPublicKey,
                    'privateKey' => $vapidPrivateKey
                ]
            ]);

            $pushPayload = json_encode([
                'title' => 'Visitor Checked In',
                'body' => $notificationMessage,
                'tag' => 'visitor-checkin-' . $visitorId,
                'url' => '/admin_dashboard.php'
            ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            while ($pushRow = $pushRecipients->fetch_assoc()) {
                $subscription = \Minishlink\WebPush\Subscription::create([
                    'endpoint' => $pushRow['endpoint'],
                    'keys' => [
                        'p256dh' => $pushRow['p256dh'],
                        'auth' => $pushRow['auth']
                    ],
                    'contentEncoding' => 'aes128gcm'
                ]);
                $webPush->queueNotification($subscription, $pushPayload);
            }
            $pushStmt->close();

            foreach ($webPush->flush() as $pushReport) {
                if ($pushReport->isSubscriptionExpired()) {
                    $expiredEndpoint = $pushReport->getEndpoint();
                    $expiredHash = hash('sha256', $expiredEndpoint);
                    $cleanup = $conn->prepare(
                        'DELETE FROM push_subscriptions WHERE endpoint_hash = ?'
                    );
                    if ($cleanup) {
                        $cleanup->bind_param('s', $expiredHash);
                        $cleanup->execute();
                        $cleanup->close();
                    }
                } elseif (!$pushReport->isSuccess()) {
                    error_log('A visitor check-in push notification could not be delivered.');
                }
            }
        } catch (Throwable $pushError) {
            error_log('Visitor check-in push notification failed: ' . $pushError->getMessage());
        }
    }

    // Display success on the receptionist dashboard.
    $_SESSION['checkout_message'] = [
        'type' => 'success',
        'text' => 'Keycard issued successfully. The visitor is now checked in.'
    ];

    $conn->close();

    header('Location: admin_dashboard.php');
    exit;

} catch (Throwable $e) {

    // Undo all database changes if anything failed.
    if ($transactionStarted) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'Keycard issuance rollback failed: ' .
                $rollbackError->getMessage()
            );
        }
    }

    error_log('Keycard issuance failed: ' . $e->getMessage());

    $_SESSION['checkout_message'] = [
        'type' => 'error',
        'text' => 'Keycard issuance could not be completed. Please try again or contact the system administrator.'
    ];

    $conn->close();

    header('Location: admin_dashboard.php');
    exit;
}
