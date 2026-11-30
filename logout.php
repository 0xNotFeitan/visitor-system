<?php
require_once __DIR__ . '/session_bootstrap.php';

// Load the database connection.
require_once 'db.php';
require_once 'audit_logger.php';

// Get the current authenticated user's details.
$userId = (int) ($_SESSION['user_id'] ?? 0);
$sessionToken = $_SESSION['active_session_token'] ?? '';

// Clear the database token only if it still belongs to this session.
if (
    $userId > 0 &&
    is_string($sessionToken) &&
    $sessionToken !== ''
) {
    $stmt = $conn->prepare(
        'UPDATE users
         SET active_session_token = NULL
         WHERE id = ?
         AND active_session_token = ?
         LIMIT 1'
    );

    if ($stmt) {
        $stmt->bind_param('is', $userId, $sessionToken);

        if (!$stmt->execute()) {
            error_log('Could not clear active session token during logout.');
        }

        $stmt->close();
    } else {
        error_log('Could not prepare active session token logout update.');
    }
}

// Record the logout before destroying the authenticated PHP session.
if ($userId > 0) {
    writeAuditLog(
        $conn,
        'admin_logout',
        'Administrator signed out.',
        'admin_session',
        (int)($_SESSION['admin_session_id'] ?? 0)
    );
    closeAdminSession($conn, 'logout');
}

// Close the database connection.
$conn->close();

// Clear the local PHP session.
$_SESSION = [];

// Remove the session cookie from the browser.
if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        time() - 42000,
        $cookieParams['path'],
        $cookieParams['domain'],
        $cookieParams['secure'],
        $cookieParams['httponly']
    );
}

// Destroy the local session.
session_destroy();

// Return to the admin login page.
header('Location: admin_login.php');
exit;
