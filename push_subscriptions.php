<?php
require_once __DIR__ . '/admin_auth.php';

$role = $_SESSION['role'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 0);
if (!in_array($role, ['director', 'destination_admin'], true) || $userId < 1) {
    http_response_code(403);
    exit('Not authorised.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

header('Content-Type: application/json; charset=utf-8');
$submittedToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if (!is_string($submittedToken) || !is_string($sessionToken) ||
    $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid security token. Refresh the dashboard and try again.']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data) || !is_string($data['action'] ?? null)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid subscription request.']);
    exit;
}

$action = $data['action'];
if ($action === 'unsubscribe') {
    $endpoint = $data['endpoint'] ?? '';
    if (!is_string($endpoint) || !filter_var($endpoint, FILTER_VALIDATE_URL) ||
        parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid push endpoint.']);
        exit;
    }
    $endpointHash = hash('sha256', $endpoint);
    $stmt = $conn->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?');
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not update push subscription.']);
        exit;
    }
    $stmt->bind_param('is', $userId, $endpointHash);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not remove push subscription.']);
        exit;
    }
    echo json_encode(['success' => true, 'subscribed' => false]);
    exit;
}

if ($action !== 'subscribe') {
    http_response_code(400);
    echo json_encode(['error' => 'Unknown subscription action.']);
    exit;
}

$subscription = $data['subscription'] ?? null;
$endpoint = is_array($subscription) ? ($subscription['endpoint'] ?? '') : '';
$keys = is_array($subscription) ? ($subscription['keys'] ?? []) : [];
$p256dh = is_array($keys) ? ($keys['p256dh'] ?? '') : '';
$auth = is_array($keys) ? ($keys['auth'] ?? '') : '';

if (!is_string($endpoint) || !filter_var($endpoint, FILTER_VALIDATE_URL) ||
    parse_url($endpoint, PHP_URL_SCHEME) !== 'https' ||
    !is_string($p256dh) || !preg_match('/\A[A-Za-z0-9_-]{20,200}\z/', $p256dh) ||
    !is_string($auth) || !preg_match('/\A[A-Za-z0-9_-]{10,100}\z/', $auth)) {
    http_response_code(400);
    echo json_encode(['error' => 'The browser returned an invalid push subscription.']);
    exit;
}

$endpointHash = hash('sha256', $endpoint);
$stmt = $conn->prepare(
    'INSERT INTO push_subscriptions (user_id, endpoint_hash, endpoint, p256dh, auth)
     VALUES (?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE
        user_id = VALUES(user_id),
        endpoint = VALUES(endpoint),
        p256dh = VALUES(p256dh),
        auth = VALUES(auth),
        updated_at = CURRENT_TIMESTAMP'
);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(['error' => 'Push subscription storage is unavailable. Apply the push subscriptions database migration.']);
    exit;
}
$stmt->bind_param('issss', $userId, $endpointHash, $endpoint, $p256dh, $auth);
$ok = $stmt->execute();
$stmt->close();
if (!$ok) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not save this browser subscription.']);
    exit;
}

echo json_encode(['success' => true, 'subscribed' => true]);
