<?php
require_once __DIR__ . '/session_bootstrap.php';

// Prevent protected pages from being cached.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Load the database connection.
require_once 'db.php';
require_once 'audit_logger.php';

// Confirm that the user has an authenticated session.
if (
    empty($_SESSION['admin_logged_in']) ||
    empty($_SESSION['user_id']) ||
    empty($_SESSION['active_session_token'])
) {
    $_SESSION = [];
    session_destroy();

    header('Location: admin_login.php');
    exit;
}

// Retrieve the currently stored token for this account.
$userId = (int) $_SESSION['user_id'];

$stmt = $conn->prepare(
'SELECT
    active_session_token,
    must_change_password,
    role,
    destination_id
 FROM users
 WHERE id = ?
 LIMIT 1'
);

if (!$stmt) {
    error_log('Could not prepare active session verification.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$stmt->bind_param('i', $userId);

if (!$stmt->execute()) {
    error_log('Could not execute active session verification.');
    $stmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$result = $stmt->get_result();
$user = $result ? $result->fetch_assoc() : null;

$stmt->close();

// Reject sessions whose token is missing or no longer matches.
if (
    !$user ||
    empty($user['active_session_token']) ||
    !hash_equals(
        $user['active_session_token'],
        $_SESSION['active_session_token']
    )
) {
    $_SESSION = [];
    session_destroy();

    header('Location: admin_login.php');
    exit;
}
// Reject sessions if the account role or destination assignment changed.
$storedRole = (string) ($user['role'] ?? '');
$sessionRole = (string) ($_SESSION['role'] ?? '');

$storedDestinationId = $user['destination_id'] === null
    ? null
    : (int) $user['destination_id'];

$sessionDestinationId = isset($_SESSION['destination_id'])
    ? (int) $_SESSION['destination_id']
    : null;

if (
    $storedRole === '' ||
    $storedRole !== $sessionRole ||
    $storedDestinationId !== $sessionDestinationId
) {
    $_SESSION = [];
    session_destroy();

    header('Location: admin_login.php');
    exit;
}

// Synchronize the password-change requirement with the database.
$_SESSION['must_change_password'] =
    (int) $user['must_change_password'];

// Require administrators to change their password before accessing
// other protected pages.
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');

if (
    $_SESSION['must_change_password'] === 1 &&
    $currentPage !== 'change_password.php'
) {
    header('Location: change_password.php');
    exit;
}

// Keep the persistent session history current for active authenticated use.
touchAdminSession($conn);
