
<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Only Receptionists can access keycard issuance.
if (($_SESSION['role'] ?? '') !== 'receptionist') {
    http_response_code(403);
    exit('You are not authorized to issue keycards.');
}

// Get and validate the pending visitor ID.
$visitorId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$visitorId || $visitorId < 1) {
    header('Location: admin_dashboard.php');
    exit;
}

// Create a CSRF token if one does not already exist.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Helper for safely displaying database values.
function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
// Calculate the pending registration expiry cutoff.
$expiryCutoff = date(
    'Y-m-d H:i:s',
    strtotime('-30 minutes')
);
$currentTime = date('Y-m-d H:i:s');
// Retrieve the pending visitor and their destination.
$stmt = $conn->prepare(
    "SELECT
        v.id,
        v.fullname,
        v.phone_number,
        v.purpose,
        v.visitor_type,
        v.checkin_reference,
        v.registered_at,
        d.id AS destination_id,
        d.name AS destination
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
       AND v.checkin_status = 'pending'
       AND v.registered_at IS NOT NULL
       AND v.registered_at > ?
       AND v.registered_at <= ?
       AND v.keycard_id IS NULL
     LIMIT 1"
);

if (!$stmt) {
    error_log('Could not prepare pending visitor lookup.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$stmt->bind_param(
    'iss',
    $visitorId,
    $expiryCutoff,
    $currentTime
);
if (!$stmt->execute()) {
    error_log('Could not retrieve pending visitor.');
    $stmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$result = $stmt->get_result();
$visitor = $result ? $result->fetch_assoc() : null;
$stmt->close();

// The visitor may have already been issued a card or may no longer exist.
if (!$visitor) {
    http_response_code(404);
    exit(
        'This pending registration could not be found. ' .
        'It may already have been processed.'
    );
}

// Retrieve available keycards for this visitor's destination.
$availableCards = [];

if ($visitor['destination_id'] !== null) {
    $destinationId = (int)$visitor['destination_id'];

    $cardStmt = $conn->prepare(
        "SELECT id, card_number
         FROM keycards
         WHERE destination_id = ?
           AND is_assigned = 0
         ORDER BY card_number ASC"
    );

    if (!$cardStmt) {
        error_log('Could not prepare available keycard lookup.');
        http_response_code(500);
        exit('A system error occurred. Please try again later.');
    }

    $cardStmt->bind_param('i', $destinationId);

    if (!$cardStmt->execute()) {
        error_log('Could not retrieve available keycards.');
        $cardStmt->close();
        http_response_code(500);
        exit('A system error occurred. Please try again later.');
    }

    $cardResult = $cardStmt->get_result();

    while ($card = $cardResult->fetch_assoc()) {
        $availableCards[] = $card;
    }

    $cardStmt->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Visitor & Issue Keycard</title>

       <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin-ui.css">
</head>

<body class="admin-layout keycard-page">
<div class="container">

    <h2>Verify Visitor & Issue Keycard</h2>

    <p>
        Confirm the visitor's identity and registration details
        before assigning a keycard.
    </p>

    <div class="visitor-details">

        <div class="detail">
            <strong>Registration Reference:</strong>
            <?= e($visitor['checkin_reference']) ?>
        </div>

        <div class="detail">
            <strong>Full Name:</strong>
            <?= e($visitor['fullname']) ?>
        </div>

        <div class="detail">
            <strong>Phone Number:</strong>
            <?= e($visitor['phone_number']) ?>
        </div>

        <div class="detail">
            <strong>Purpose:</strong>
            <?= e($visitor['purpose']) ?>
        </div>

        <div class="detail">
            <strong>Destination:</strong>
            <?= e($visitor['destination'] ?? 'Unknown') ?>
        </div>

        <div class="detail">
            <strong>Visitor Type:</strong>
            <?= e(ucfirst($visitor['visitor_type'])) ?>
        </div>

        <div class="detail">
            <strong>Registered At:</strong>
            <?= e($visitor['registered_at']) ?>
        </div>

    </div>

    <?php if (empty($visitor['destination_id'])): ?>

        <div class="notice">
            The visitor's destination could not be identified.
            Please contact the system administrator.
        </div>

    <?php elseif (count($availableCards) === 0): ?>

        <div class="notice">
            There are currently no available keycards for this destination.
            Please check the keycard inventory.
        </div>

    <?php else: ?>

        <form action="process_keycard_issuance.php" method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input
                type="hidden"
                name="visitor_id"
                value="<?= (int)$visitor['id'] ?>"
            >

            <label for="keycard_id">Select an Available Keycard</label>

            <select name="keycard_id" id="keycard_id" required>
                <option value="">-- Select Keycard --</option>

                <?php foreach ($availableCards as $card): ?>
                    <option value="<?= (int)$card['id'] ?>">
            <?= e(str_pad((string)$card['card_number'], 6, '0', STR_PAD_LEFT)) ?>
                    </option>
                <?php endforeach; ?>

            </select>

            <button type="submit">
                Issue Keycard
            </button>

        </form>

    <?php endif; ?>

    <a href="admin_dashboard.php" class="back-link">
        &larr; Back to Reception Dashboard
    </a>

</div>

</body>
</html>
