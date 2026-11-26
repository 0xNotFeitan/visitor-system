
<?php
require_once 'admin_auth.php';

// Only Directors and Destination Admins can manage notifications.
$role = $_SESSION['role'] ?? '';
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (
    !in_array($role, ['director', 'destination_admin'], true) ||
    $userId <= 0
) {
    header('Location: admin_dashboard.php');
    exit;
}

// This endpoint must only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

// Validate the existing application CSRF token.
$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $submittedToken)
) {
    http_response_code(403);
    exit('Invalid request. Please refresh the page and try again.');
}

// Directors can only manage notifications for Director's Office.
// Destination Admins can only manage notifications for their assigned destination.
$destinationId = ($role === 'director')
    ? 1
    : (int) ($_SESSION['destination_id'] ?? 0);

if ($destinationId <= 0) {
    header('Location: admin_dashboard.php');
    exit;
}

// Mark only this administrator's notifications for the permitted destination.
$stmt = $conn->prepare(
    'UPDATE notifications
     SET is_read = 1
     WHERE user_id = ?
       AND destination_id = ?
       AND is_read = 0'
);

if (!$stmt) {
    error_log('Could not prepare mark notifications as read query.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$stmt->bind_param('ii', $userId, $destinationId);

if (!$stmt->execute()) {
    error_log('Could not execute mark notifications as read query.');
    $stmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$stmt->close();

header('Location: admin_dashboard.php');
exit;
