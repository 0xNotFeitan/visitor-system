<?php
require_once 'admin_auth.php';

if (($_SESSION['role'] ?? '') !== 'super_admin') {
    http_response_code(403);
    exit('Only the Super Admin can perform a keycard recovery checkout.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: destinations.php');
    exit;
}

$sessionToken = $_SESSION['csrf_token'] ?? '';
$postedToken = $_POST['csrf_token'] ?? '';
if (
    !is_string($sessionToken) ||
    !is_string($postedToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $postedToken)
) {
    http_response_code(403);
    exit('Invalid request token.');
}

$keycardId = filter_input(INPUT_POST, 'keycard_id', FILTER_VALIDATE_INT);
$reasonInput = $_POST['reason'] ?? '';
$reason = is_string($reasonInput) ? trim($reasonInput) : '';
$physicalReturned = ($_POST['physical_returned'] ?? '') === 'yes';

if (!$keycardId || $keycardId < 1 || !$physicalReturned || strlen($reason) < 10 || strlen($reason) > 255) {
    $_SESSION['destination_flash'] = [
        'type' => 'error',
        'message' => 'Confirm that the physical card has been returned and enter a reason of 10 to 255 characters.'
    ];
    header('Location: destinations.php');
    exit;
}

require_once 'audit_logger.php';
$timeOut = date('Y-m-d H:i:s');

try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Could not start recovery checkout transaction.');
    }

    // Lock the keycard first, then its currently checked-in visitor.
    $cardStmt = $conn->prepare(
        'SELECT id, card_number, destination_id, is_assigned
         FROM keycards WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    if (!$cardStmt) throw new RuntimeException('Could not prepare keycard lookup.');
    $cardStmt->bind_param('i', $keycardId);
    if (!$cardStmt->execute()) throw new RuntimeException('Could not load keycard.');
    $card = $cardStmt->get_result()->fetch_assoc();
    $cardStmt->close();

    if (!$card || (int)$card['is_assigned'] !== 1) {
        throw new DomainException('This keycard is not currently assigned.');
    }

    $visitorStmt = $conn->prepare(
        "SELECT id, fullname, destination, time_in, time_out, checkin_status
         FROM visitors
         WHERE keycard_id = ?
           AND is_alternate = 0
           AND checkin_status = 'checked_in'
         ORDER BY id DESC
         LIMIT 1 FOR UPDATE"
    );
    if (!$visitorStmt) throw new RuntimeException('Could not prepare visitor lookup.');
    $visitorStmt->bind_param('i', $keycardId);
    if (!$visitorStmt->execute()) throw new RuntimeException('Could not load assigned visitor.');
    $visitor = $visitorStmt->get_result()->fetch_assoc();
    $visitorStmt->close();

    if (!$visitor || !empty($visitor['time_out'])) {
        throw new DomainException('No currently checked-in visitor is linked to this card.');
    }

    $destinationStmt = $conn->prepare(
        "SELECT id FROM destinations
         WHERE id = ?
           AND (
             ? = CAST(id AS CHAR)
             OR ? = name
           )
         LIMIT 1"
    );
    if (!$destinationStmt) throw new RuntimeException('Could not prepare destination verification.');
    $destinationId = (int)$card['destination_id'];
    $visitorDestination = (string)$visitor['destination'];
    $destinationStmt->bind_param('iss', $destinationId, $visitorDestination, $visitorDestination);
    if (!$destinationStmt->execute()) throw new RuntimeException('Could not verify visitor destination.');
    $destinationMatch = $destinationStmt->get_result()->fetch_assoc();
    $destinationStmt->close();

    if (!$destinationMatch) {
        throw new DomainException('The visitor and keycard destination do not match.');
    }

    $updateVisitor = $conn->prepare(
        "UPDATE visitors
         SET time_out = ?, status = 'inactive', checkin_status = 'checked_out'
         WHERE id = ? AND checkin_status = 'checked_in'
           AND (time_out IS NULL OR time_out = '' OR time_out = '0000-00-00 00:00:00')"
    );
    if (!$updateVisitor) throw new RuntimeException('Could not prepare visitor checkout.');
    $visitorId = (int)$visitor['id'];
    $updateVisitor->bind_param('si', $timeOut, $visitorId);
    if (!$updateVisitor->execute() || $updateVisitor->affected_rows !== 1) {
        $updateVisitor->close();
        throw new RuntimeException('Visitor checkout did not update exactly one record.');
    }
    $updateVisitor->close();

    $releaseCard = $conn->prepare(
        'UPDATE keycards SET is_assigned = 0 WHERE id = ? AND is_assigned = 1'
    );
    if (!$releaseCard) throw new RuntimeException('Could not prepare keycard release.');
    $releaseCard->bind_param('i', $keycardId);
    if (!$releaseCard->execute() || $releaseCard->affected_rows !== 1) {
        $releaseCard->close();
        throw new RuntimeException('Keycard release did not update exactly one record.');
    }
    $releaseCard->close();

    if (!writeAuditLog(
        $conn,
        'superadmin_keycard_recovery_checkout',
        'Super Admin recovered a physically returned keycard and checked out its visitor. Reason: ' . $reason,
        'visitor',
        $visitorId,
        [
            'checkin_status' => 'checked_in',
            'time_out' => null,
            'keycard_id' => $keycardId,
            'card_number' => (int)$card['card_number'],
            'keycard_assigned' => 1
        ],
        [
            'checkin_status' => 'checked_out',
            'time_out' => $timeOut,
            'keycard_id' => $keycardId,
            'card_number' => (int)$card['card_number'],
            'keycard_assigned' => 0,
            'reason' => $reason
        ]
    )) {
        throw new RuntimeException('Could not record the recovery checkout in the audit log.');
    }

    if (!$conn->commit()) {
        throw new RuntimeException('Could not commit recovery checkout.');
    }

    $_SESSION['destination_flash'] = [
        'type' => 'success',
        'message' => 'Visitor checked out and keycard released successfully.'
    ];
} catch (DomainException $e) {
    $conn->rollback();
    $_SESSION['destination_flash'] = ['type' => 'error', 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Super Admin keycard recovery checkout failed: ' . $e->getMessage());
    $_SESSION['destination_flash'] = [
        'type' => 'error',
        'message' => 'The recovery checkout failed. No changes were saved.'
    ];
}

header('Location: destinations.php');
exit;
