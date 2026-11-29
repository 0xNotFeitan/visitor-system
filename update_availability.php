
<?php
// Buffer bootstrap output so even early session/database failures remain JSON.
ob_start();

register_shutdown_function(static function (): void {
    $output = ob_get_contents();

    if ($output === false || $output === '') {
        return;
    }

    json_decode($output, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        return;
    }

    $lastError = error_get_last();
    if ($lastError !== null) {
        error_log(
            'Availability endpoint shutdown error: ' .
            ($lastError['message'] ?? 'Unknown PHP error')
        );
    }

    error_log('Availability endpoint emitted a non-JSON response: ' . substr($output, 0, 1200));
    ob_clean();

    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        if (http_response_code() < 400) {
            http_response_code(500);
        }
    }

    echo json_encode([
        'success' => false,
        'error' => 'The availability service could not complete the request. Please check the server logs or contact the administrator.'
    ]);
});

// Use the shared session bootstrap so local and Vercel Preview
// requests read the same authenticated session and CSRF token.
require_once __DIR__ . '/session_bootstrap.php';

// Return consistent JSON responses.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

function availabilityResponse(int $httpCode, array $data): void
{
    http_response_code($httpCode);
    echo json_encode($data);
    exit;
}

// Load the database connection.
require_once 'db.php';

// Verify the authenticated session.
if (
    empty($_SESSION['admin_logged_in']) ||
    empty($_SESSION['user_id']) ||
    empty($_SESSION['active_session_token']) ||
    !is_string($_SESSION['active_session_token']) ||
    empty($_SESSION['role']) ||
    !is_string($_SESSION['role'])
) {
    availabilityResponse(401, [
        'success' => false,
        'error' => 'Not authenticated.'
    ]);
}

$uid = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);

if ($uid === false || $uid < 1) {
    availabilityResponse(401, [
        'success' => false,
        'error' => 'Invalid administrator account.'
    ]);
}

$sessionRole = $_SESSION['role'];

// Only allow POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    availabilityResponse(405, [
        'success' => false,
        'error' => 'Method not allowed.'
    ]);
}

// Verify the CSRF token.
if (
    empty($_SESSION['csrf_token']) ||
    !is_string($_SESSION['csrf_token']) ||
    !isset($_POST['csrf_token']) ||
    !is_string($_POST['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
) {
    availabilityResponse(403, [
        'success' => false,
        'error' => 'Invalid security token.'
    ]);
}

// Validate the submitted availability data.
if (
    !isset($_POST['status'], $_POST['message']) ||
    !is_string($_POST['status']) ||
    !is_string($_POST['message'])
) {
    availabilityResponse(400, [
        'success' => false,
        'error' => 'Invalid availability data.'
    ]);
}

$status = trim($_POST['status']);
$message = trim($_POST['message']);

$validStatuses = [
    'available',
    'busy',
    'away',
    'unavailable'
];

if (!in_array($status, $validStatuses, true)) {
    availabilityResponse(400, [
        'success' => false,
        'error' => 'Invalid availability status.'
    ]);
}

// Validate the message length.
$messageLength = function_exists('mb_strlen')
    ? mb_strlen($message, 'UTF-8')
    : strlen($message);

if ($messageLength > 255) {
    availabilityResponse(400, [
        'success' => false,
        'error' => 'Message must be 255 characters or less.'
    ]);
}

// Prepare audit information.
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

$transactionStarted = false;

try {
    // Start a transaction before checking the current account.
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Could not start availability transaction.');
    }

    $transactionStarted = true;

    // Lock the account and retrieve its current authentication,
    // role, destination and availability information.
    $userStmt = $conn->prepare(
        'SELECT
            active_session_token,
            role,
            destination_id,
            availability_status,
            status_message
         FROM users
         WHERE id = ?
         LIMIT 1
         FOR UPDATE'
    );

    if (!$userStmt) {
        throw new RuntimeException('Could not prepare account lookup.');
    }

    $userStmt->bind_param('i', $uid);

    if (!$userStmt->execute()) {
        $userStmt->close();
        throw new RuntimeException('Could not execute account lookup.');
    }

    $userResult = $userStmt->get_result();

    if (!$userResult) {
        $userStmt->close();
        throw new RuntimeException('Could not retrieve account information.');
    }

    $user = $userResult->fetch_assoc();
    $userStmt->close();

    // Ensure the account still exists.
    if (!$user) {
        $conn->rollback();
        $transactionStarted = false;

        availabilityResponse(404, [
            'success' => false,
            'error' => 'User not found.'
        ]);
    }

    // Verify that this session has not been invalidated.
    if (
        empty($user['active_session_token']) ||
        !hash_equals(
            $user['active_session_token'],
            $_SESSION['active_session_token']
        )
    ) {
        $conn->rollback();
        $transactionStarted = false;

        availabilityResponse(401, [
            'success' => false,
            'error' => 'Your session has expired. Please log in again.'
        ]);
    }

    // The role stored in the database must match the session role.
    if ($user['role'] !== $sessionRole) {
        $conn->rollback();
        $transactionStarted = false;

        availabilityResponse(403, [
            'success' => false,
            'error' => 'Your account permissions have changed. Please log in again.'
        ]);
    }

    // Enforce availability permissions using the current database role.
    $role = $user['role'];
    $destinationId = $user['destination_id'];

    if ($role === 'director') {
        // The Director is restricted to Director's Office (destination 1).
        if ($destinationId === null || (int) $destinationId !== 1) {
            $conn->rollback();
            $transactionStarted = false;

            availabilityResponse(403, [
                'success' => false,
                'error' => 'The Director can only manage Director\'s Office.'
            ]);
        }
    } elseif ($role === 'destination_admin') {
        // Destination Admins must have a valid assigned destination.
        if ($destinationId === null || (int) $destinationId < 1) {
            $conn->rollback();
            $transactionStarted = false;

            availabilityResponse(403, [
                'success' => false,
                'error' => 'No destination is assigned to this account.'
            ]);
        }
    } else {
        // Super Admins, Receptionists and other roles are not permitted.
        $conn->rollback();
        $transactionStarted = false;

        availabilityResponse(403, [
            'success' => false,
            'error' => 'This account cannot change availability.'
        ]);
    }

    // Retrieve the previous availability values.
    $oldStatus = $user['availability_status'] ?: 'available';
    $oldMessage = (string) ($user['status_message'] ?? '');

    // Do not update the database or create duplicate audit records
    // when the submitted values have not changed.
    if ($oldStatus === $status && $oldMessage === $message) {
        if (!$conn->commit()) {
            throw new RuntimeException('Could not complete availability check.');
        }

        $transactionStarted = false;
        $conn->close();

        availabilityResponse(200, [
            'success' => true,
            'status' => $status,
            'message' => $message
        ]);
    }

    // Update the administrator's availability.
    $updateStmt = $conn->prepare(
        'UPDATE users
         SET availability_status = ?,
             status_message = ?,
             last_status_change = CURRENT_TIMESTAMP
         WHERE id = ?'
    );

    if (!$updateStmt) {
        throw new RuntimeException('Could not prepare availability update.');
    }

    $updateStmt->bind_param('ssi', $status, $message, $uid);

    if (!$updateStmt->execute()) {
        $updateStmt->close();
        throw new RuntimeException('Could not execute availability update.');
    }

    $updateStmt->close();

    // Record the change in the availability audit log.
    $logStmt = $conn->prepare(
        'INSERT INTO admin_availability_log
         (
             user_id,
             old_status,
             new_status,
             status_message,
             ip_address,
             user_agent
         )
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    if (!$logStmt) {
        throw new RuntimeException('Could not prepare availability audit log.');
    }

    $logStmt->bind_param(
        'isssss',
        $uid,
        $oldStatus,
        $status,
        $message,
        $ip,
        $ua
    );

    if (!$logStmt->execute()) {
        $logStmt->close();
        throw new RuntimeException('Could not execute availability audit log.');
    }

    $logStmt->close();

    // Commit the availability update and audit record together.
    if (!$conn->commit()) {
        throw new RuntimeException('Could not commit availability update.');
    }

    $transactionStarted = false;

    $conn->close();

    availabilityResponse(200, [
        'success' => true,
        'status' => $status,
        'message' => $message
    ]);

} catch (Throwable $e) {

    // Roll back any incomplete database changes.
    if ($transactionStarted) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'Availability rollback failed: ' .
                $rollbackError->getMessage()
            );
        }
    }

    error_log('Availability update failed: ' . $e->getMessage());

    $conn->close();

    availabilityResponse(500, [
        'success' => false,
        'error' => 'Could not update availability.'
    ]);
}
