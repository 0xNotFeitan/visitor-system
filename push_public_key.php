<?php
require_once __DIR__ . '/admin_auth.php';

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['director', 'destination_admin'], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Push notifications are not available for this role.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$publicKey = getenv('VAPID_PUBLIC_KEY') ?: '';
if ($publicKey === '') {
    http_response_code(503);
    echo json_encode(['error' => 'Push notifications have not been configured yet.']);
    exit;
}

echo json_encode(['publicKey' => $publicKey], JSON_UNESCAPED_SLASHES);
