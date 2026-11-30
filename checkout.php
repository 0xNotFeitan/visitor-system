<?php
// Keep runtime diagnostics out of redirect responses.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Verify authentication and active session token.
require_once 'admin_auth.php';

// Only Receptionists are permitted to check out visitors.
if (($_SESSION['role'] ?? '') !== 'receptionist') {
    http_response_code(403);
    exit('You are not authorized to perform visitor checkout.');
}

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

$visitorId = filter_input(INPUT_POST, 'visitor_id', FILTER_VALIDATE_INT);

if (!$visitorId || $visitorId < 1) {
    header('Location: admin_dashboard.php');
    exit;
}

require_once 'db.php';
$timeOut = date('Y-m-d H:i:s');
$todayStart = date('Y-m-d 00:00:00');
$tomorrowStart = date(
    'Y-m-d 00:00:00',
    strtotime('tomorrow')
);
$backupRow = null;

try {
if (!$conn->begin_transaction()) {
    throw new RuntimeException('Could not start checkout transaction.');
}
    // Lock the visitor row so simultaneous checkout requests cannot
    // successfully check out the same visitor twice.
    $stmt = $conn->prepare(
        "SELECT
            v.id,
            v.fullname,
            v.faculty_organization,
            v.purpose,
            v.time_in,
            v.time_out,
            v.keycard_id,
            v.is_alternate,
            v.checkin_status,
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
           AND v.is_alternate = 0
           AND v.checkin_status = 'checked_in'
AND v.time_in >= ?
AND v.time_in < ?
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare visitor lookup.');
    }

$stmt->bind_param(
    'iss',
    $visitorId,
    $todayStart,
    $tomorrowStart
);
 if (!$stmt->execute()) {
        throw new RuntimeException('Could not retrieve visitor.');
    }

    $visitor = $stmt->get_result()->fetch_assoc();
    $stmt->close();

   if (!$visitor) {
    throw new RuntimeException(
        'Visitor record not found, not eligible for checkout, or already unavailable.'
    );
}

    if (
        $visitor['time_out'] !== null &&
        $visitor['time_out'] !== '' &&
        $visitor['time_out'] !== '0000-00-00 00:00:00'
    ) {
        throw new RuntimeException('This visitor has already checked out.');
    }

    // Record checkout only if the visitor is still checked in.
    $stmt = $conn->prepare("
 UPDATE visitors
SET
    time_out = ?,
    status = 'inactive',
    checkin_status = 'checked_out'
WHERE id = ?
  AND is_alternate = 0
AND time_in >= ?
AND time_in < ?
  AND checkin_status = 'checked_in'
    AND (
      time_out IS NULL
      OR time_out = ''
      OR time_out = '0000-00-00 00:00:00'
  )
");

    if (!$stmt) {
        throw new RuntimeException('Could not prepare checkout update.');
    }

$stmt->bind_param(
    'siss',
    $timeOut,
    $visitorId,
    $todayStart,
    $tomorrowStart
);
    if (!$stmt->execute() || $stmt->affected_rows !== 1) {
        $stmt->close();
        throw new RuntimeException('Could not complete checkout.');
    }

    $stmt->close();

    // Release the keycard only after validating its destination.
    if ($visitor['keycard_id'] !== null) {

        if ($visitor['destination_id'] === null) {
            throw new RuntimeException(
                'Visitor destination could not be verified.'
            );
        }

        $keycardId = (int)$visitor['keycard_id'];
        $destinationId = (int)$visitor['destination_id'];

        // Lock and verify the assigned keycard.
        $stmtCard = $conn->prepare(
            "SELECT id, destination_id, is_assigned
             FROM keycards
             WHERE id = ?
             FOR UPDATE"
        );

        if (!$stmtCard) {
            throw new RuntimeException('Could not prepare keycard lookup.');
        }

        $stmtCard->bind_param('i', $keycardId);

        if (!$stmtCard->execute()) {
            $stmtCard->close();
            throw new RuntimeException('Could not retrieve keycard.');
        }

        $card = $stmtCard->get_result()->fetch_assoc();
        $stmtCard->close();

        if (
            !$card ||
            (int)$card['destination_id'] !== $destinationId ||
            (int)$card['is_assigned'] !== 1
        ) {
            throw new RuntimeException(
                'Keycard is invalid, unavailable, or belongs to another destination.'
            );
        }

        // Release only the verified keycard.
        $stmtCard = $conn->prepare(
            "UPDATE keycards
             SET is_assigned = 0
             WHERE id = ?
               AND destination_id = ?
               AND is_assigned = 1"
        );

        if (!$stmtCard) {
            throw new RuntimeException('Could not prepare keycard release.');
        }

        $stmtCard->bind_param('ii', $keycardId, $destinationId);

        if (!$stmtCard->execute() || $stmtCard->affected_rows !== 1) {
            $stmtCard->close();
            throw new RuntimeException('Could not release keycard.');
        }

        $stmtCard->close();
    }

    $backupRow = [
        $visitor['fullname'],
        $visitor['faculty_organization'],
        $visitor['purpose'],
        $visitor['time_in'],
        $timeOut
    ];

    // Record the completed checkout in the same transaction.
    if (!writeAuditLog(
        $conn,
        'visitor_checkout',
        'Receptionist checked out visitor ' . $visitor['fullname'] . '.',
        'visitor',
        (int)$visitor['id'],
        [
            'checkin_status' => 'checked_in',
            'time_out' => null,
            'keycard_id' => $visitor['keycard_id']
        ],
        [
            'checkin_status' => 'checked_out',
            'time_out' => $timeOut,
            'keycard_id' => $visitor['keycard_id']
        ]
    )) {
        throw new RuntimeException('Could not record visitor checkout in audit log.');
    }

    // Commit visitor checkout and keycard release together.
    if (!$conn->commit()) {
        throw new RuntimeException('Could not commit checkout transaction.');
    }


} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $rollbackError) {
        error_log('Checkout rollback failed: ' . $rollbackError->getMessage());
    }

    error_log('Checkout failed: ' . $e->getMessage());

    $_SESSION['checkout_message'] = [
        'type' => 'error',
        'text' => 'Checkout could not be completed. Please try again or contact the system administrator.'
    ];

    $conn->close();

    header('Location: admin_dashboard.php');
    exit;
}


$conn->close();

// CSV backup happens after the database transaction commits.
// If this fails, the checkout remains saved in the database.
if ($backupRow !== null) {
    $backupDirectory = dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'visitor-system-backups'
        . DIRECTORY_SEPARATOR . 'checkout';

    $backupFile = $backupDirectory . DIRECTORY_SEPARATOR . 'checked_out.csv';

    if (!is_dir($backupDirectory)) {
        if (!mkdir($backupDirectory, 0755, true) && !is_dir($backupDirectory)) {
            error_log('Checkout CSV backup directory could not be created.');
        }
    }

    if (is_dir($backupDirectory) && is_writable($backupDirectory)) {
        $handle = fopen($backupFile, 'a');

        if ($handle !== false) {
            if (flock($handle, LOCK_EX)) {

                // Check the file size only after acquiring the lock.
                $fileSize = fstat($handle)['size'] ?? 0;

                if ($fileSize === 0) {
                    fputcsv(
                        $handle,
                        ['Fullname', 'Faculty/Org', 'Purpose', 'Time In', 'Time Out'],
                        ',',
                        '"',
                        '\\'
                    );
                }

                fputcsv($handle, $backupRow, ',', '"', '\\');
                fflush($handle);
                flock($handle, LOCK_UN);
            } else {
                error_log('Could not lock checkout CSV backup file.');
            }

            fclose($handle);
        } else {
            error_log('Could not open checkout CSV backup file.');
        }
    } else {
        error_log('Checkout CSV backup directory is not writable.');
    }
}


$_SESSION['checkout_message'] = [
    'type' => 'success',
    'text' => 'Visitor checked out successfully. The keycard has been released.'
];

header('Location: admin_dashboard.php');
exit;
