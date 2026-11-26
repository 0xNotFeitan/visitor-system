
<?php

// Start the visitor session if one has not already been started.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Return JSON responses without caching.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Load the database connection.
require_once 'db.php';

// Validate the destination ID supplied by the visitor.
$id = filter_input(INPUT_GET, 'destination_id', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    http_response_code(400);

    echo json_encode([
        'ok' => false,
        'error' => 'Invalid destination.'
    ]);

    exit;
}

// Find the selected destination.
$stmt = $conn->prepare(
    'SELECT id, name
     FROM destinations
     WHERE id = ?
     LIMIT 1'
);

if (!$stmt) {
    error_log('Could not prepare destination availability lookup.');

    http_response_code(500);

    echo json_encode([
        'ok' => false,
        'error' => 'Unable to check destination availability.'
    ]);

    exit;
}

$stmt->bind_param('i', $id);

if (!$stmt->execute()) {
    error_log('Could not execute destination availability lookup.');

    $stmt->close();

    http_response_code(500);

    echo json_encode([
        'ok' => false,
        'error' => 'Unable to check destination availability.'
    ]);

    exit;
}

$result = $stmt->get_result();
$destination = $result ? $result->fetch_assoc() : null;

$stmt->close();

// Return an error if the destination does not exist.
if (!$destination) {
    http_response_code(404);

    echo json_encode([
        'ok' => false,
        'error' => 'Destination not found.'
    ]);

    exit;
}

// Find the administrator responsible for the destination.
$sql = "
    SELECT availability_status, status_message
    FROM users
    WHERE destination_id = ?
        AND role IN ('director', 'destination_admin')
    ORDER BY
        FIELD(role, 'director', 'destination_admin'),
        last_status_change DESC,
        id ASC
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('Could not prepare administrator availability lookup.');

    http_response_code(500);

    echo json_encode([
        'ok' => false,
        'error' => 'Unable to check destination availability.'
    ]);

    exit;
}

$stmt->bind_param('i', $id);

if (!$stmt->execute()) {
    error_log('Could not execute administrator availability lookup.');

    $stmt->close();

    http_response_code(500);

    echo json_encode([
        'ok' => false,
        'error' => 'Unable to check destination availability.'
    ]);

    exit;
}

$result = $stmt->get_result();
$admin = $result ? $result->fetch_assoc() : null;

$stmt->close();

// Do not assume a destination is available when no administrator exists.
if (!$admin) {
    error_log('No responsible administrator found for destination ID: ' . $id);

    http_response_code(503);

    echo json_encode([
        'ok' => false,
        'error' => 'This office availability cannot currently be verified.'
    ]);

    exit;
}

// Validate the administrator's availability status.
$status = trim((string) ($admin['availability_status'] ?? ''));

$validStatuses = [
    'available',
    'busy',
    'away',
    'unavailable'
];

if (!in_array($status, $validStatuses, true)) {
    error_log('Invalid availability status for destination ID: ' . $id);

    http_response_code(503);

    echo json_encode([
        'ok' => false,
        'error' => 'This office availability cannot currently be verified.'
    ]);

    exit;
}

// Close the database connection.
$conn->close();

// Return only the public availability information.
echo json_encode([
    'ok' => true,
    'destination_id' => (int) $id,
    'destination_name' => $destination['name'],
    'status' => $status,
    'message' => $admin['status_message'] ?? ''
]);
