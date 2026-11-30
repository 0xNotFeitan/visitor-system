<?php

// Start the session if one has not already been started.
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/session_bootstrap.php';
}

// Prevent protected pages from being cached.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Verify authentication and active session token.
require_once __DIR__ . '/admin_auth.php';

// Force users who must change their password to do so first.
if ((int)($_SESSION['must_change_password'] ?? 0) === 1) {
    header('Location: change_password.php');
    exit;
}

// Only directors and destination administrators may access Messages.
$role = $_SESSION['role'] ?? '';

if (!in_array($role, ['director', 'destination_admin'], true)) {
    http_response_code(403);
    exit('You are not authorised to access Messages.');
}

// Determine the permitted destination.
if ($role === 'director') {
    $destinationId = 1;
} else {
    $destinationId = (int)($_SESSION['destination_id'] ?? 0);
}

if ($destinationId <= 0) {
    http_response_code(403);
    exit('Your account does not have a valid destination assignment.');
}

// Validate the message ID.
$messageId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$messageId || $messageId <= 0) {
    http_response_code(400);
    exit('Invalid message reference.');
}
// Create or repair the CSRF token for message actions.
if (
    !isset($_SESSION['message_csrf_token']) ||
    !is_string($_SESSION['message_csrf_token']) ||
    !preg_match('/\A[a-f0-9]{64}\z/', $_SESSION['message_csrf_token'])
) {
    $_SESSION['message_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['message_csrf_token'];


// Identify and validate the requested message action.
$notesToSave = null;
$messageAction = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Verify the CSRF token.
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        http_response_code(403);
        exit('Invalid security token. Please reload the page and try again.');
    }

    // Identify the action being submitted.
    $messageAction = $_POST['message_action'] ?? '';

    $allowedActions = [
        'save_notes',
        'schedule',
        'resolve',
        'reopen'
    ];

    if (
        !is_string($messageAction) ||
        !in_array($messageAction, $allowedActions, true)
    ) {
        http_response_code(400);
        exit('Invalid message action.');
    }

    // Validate notes only when saving notes.
    if ($messageAction === 'save_notes') {

        $submittedNotes = $_POST['admin_notes'] ?? '';

        if (!is_string($submittedNotes)) {
            http_response_code(400);
            exit('Invalid administrator notes.');
        }

        $notesToSave = trim($submittedNotes);

        if (strlen($notesToSave) > 5000) {
            http_response_code(400);
            exit('Administrator notes cannot exceed 5,000 characters.');
        }

        if ($notesToSave === '') {
            $notesToSave = null;
        }
    }
}


// Load the database connection.
require_once __DIR__ . '/db.php';

// Escape output safely.
function messageDetailsEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Build the same ownership conditions used by messages.php.
$messageSql = "
    SELECT
        v.id,
        v.fullname,
        v.visitor_type,
        v.phone_number,
        v.faculty_organization,
        v.purpose,
        v.visitor_message,
        v.message_subject,
        v.message_read_at,
        v.preferred_return,
        v.queue_status,
        v.admin_notes,
        v.resolved_at,
        v.availability_snapshot,
        v.status_message_snapshot,
        v.time_in,
        d.name AS destination_name

    FROM visitors v

    INNER JOIN destinations d
        ON (
            v.destination COLLATE utf8mb4_general_ci =
                CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci

            OR

            v.destination COLLATE utf8mb4_general_ci =
                d.name COLLATE utf8mb4_general_ci
        )

    WHERE v.id = ?
      AND v.is_alternate = 1
      AND d.id = ?

      AND (
          v.admin_id IS NULL

          OR EXISTS (
              SELECT 1
              FROM users assigned_admin
              WHERE assigned_admin.id = v.admin_id
                AND assigned_admin.destination_id = d.id
                AND assigned_admin.role IN (
                    'director',
                    'destination_admin'
                )
          )
      )

    LIMIT 1
";

// Start a transaction so the ownership check and first-read
// timestamp update happen together.
if (!$conn->begin_transaction()) {
    error_log('Message details: could not start transaction.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$transactionStarted = true;

try {

    // Retrieve only a message belonging to this administrator's
    // authorised destination.
    $messageStmt = $conn->prepare($messageSql . ' FOR UPDATE');

    if (!$messageStmt) {
        throw new Exception('Could not prepare message lookup.');
    }

    $messageStmt->bind_param(
        'ii',
        $messageId,
        $destinationId
    );

    if (!$messageStmt->execute()) {
        $messageStmt->close();
        throw new Exception('Could not execute message lookup.');
    }

    $messageResult = $messageStmt->get_result();

    $message = $messageResult
        ? $messageResult->fetch_assoc()
        : null;

    $messageStmt->close();

    // Do not reveal whether a message belonging to another
    // destination exists.
    if (!$message) {
        $conn->rollback();

        http_response_code(404);
        exit('Message not found or you are not authorised to view it.');
    }

    // Process the submitted action after verifying message ownership.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        if ($messageAction === 'save_notes') {

            $notesStmt = $conn->prepare("
                UPDATE visitors
                SET admin_notes = ?
WHERE id = ?
  AND is_alternate = 1

  AND (
      admin_id IS NULL

      OR EXISTS (
          SELECT 1
          FROM users assigned_admin
          WHERE assigned_admin.id = visitors.admin_id
            AND assigned_admin.destination_id = ?
            AND assigned_admin.role IN (
                'director',
                'destination_admin'
            )
      )
  )

  AND EXISTS (
      SELECT 1
      FROM destinations d
      WHERE d.id = ?
        AND (
            visitors.destination COLLATE utf8mb4_general_ci =
                CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
            OR
            visitors.destination COLLATE utf8mb4_general_ci =
                d.name COLLATE utf8mb4_general_ci
        )
  )
            ");

            if (!$notesStmt) {
                throw new Exception('Could not prepare notes update.');
            }

             $notesStmt->bind_param(
             'siii',
             $notesToSave,
             $messageId,
             $destinationId,
             $destinationId
);

            if (!$notesStmt->execute()) {
                $notesStmt->close();
                throw new Exception('Could not save administrator notes.');
            }

            $notesStmt->close();

      
        } elseif ($messageAction === 'schedule') {

          
$actionStmt = $conn->prepare("
    UPDATE visitors
    SET queue_status = 'scheduled'
    WHERE id = ?
      AND is_alternate = 1
      AND queue_status = 'pending'

      AND (
          admin_id IS NULL

          OR EXISTS (
              SELECT 1
              FROM users assigned_admin
              WHERE assigned_admin.id = visitors.admin_id
                AND assigned_admin.destination_id = ?
                AND assigned_admin.role IN (
                    'director',
                    'destination_admin'
                )
          )
      )

      AND EXISTS (
          SELECT 1
          FROM destinations d
          WHERE d.id = ?
            AND (
                visitors.destination COLLATE utf8mb4_general_ci =
                    CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
                OR
                visitors.destination COLLATE utf8mb4_general_ci =
                    d.name COLLATE utf8mb4_general_ci
            )
      )
");

if (!$actionStmt) {
    throw new Exception('Could not prepare scheduling action.');
}

$actionStmt->bind_param(
    'iii',
    $messageId,
    $destinationId,
    $destinationId
);

if (!$actionStmt->execute()) {
    $actionStmt->close();
    throw new Exception('Could not schedule message.');
}

if ($actionStmt->affected_rows !== 1) {
    $actionStmt->close();
    $conn->rollback();
    $transactionStarted = false;

    header(
        'Location: message_details.php?id=' .
        $messageId .
        '&action=conflict'
    );

    exit;
}

$actionStmt->close();


        } elseif ($messageAction === 'resolve') {

           
$actionStmt = $conn->prepare("
    UPDATE visitors
    SET queue_status = 'resolved',
        resolved_at = NOW()
    WHERE id = ?
      AND is_alternate = 1
      AND queue_status IN ('pending', 'scheduled')

      AND (
          admin_id IS NULL

          OR EXISTS (
              SELECT 1
              FROM users assigned_admin
              WHERE assigned_admin.id = visitors.admin_id
                AND assigned_admin.destination_id = ?
                AND assigned_admin.role IN (
                    'director',
                    'destination_admin'
                )
          )
      )

      AND EXISTS (
          SELECT 1
          FROM destinations d
          WHERE d.id = ?
            AND (
                visitors.destination COLLATE utf8mb4_general_ci =
                    CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
                OR
                visitors.destination COLLATE utf8mb4_general_ci =
                    d.name COLLATE utf8mb4_general_ci
            )
      )
");

if (!$actionStmt) {
    throw new Exception('Could not prepare resolution action.');
}

$actionStmt->bind_param(
    'iii',
    $messageId,
    $destinationId,
    $destinationId
);

if (!$actionStmt->execute()) {
    $actionStmt->close();
    throw new Exception('Could not resolve message.');
}

if ($actionStmt->affected_rows !== 1) {
    $actionStmt->close();
    $conn->rollback();
    $transactionStarted = false;

    header(
        'Location: message_details.php?id=' .
        $messageId .
        '&action=conflict'
    );

    exit;
}

$actionStmt->close();


        } elseif ($messageAction === 'reopen') {

          
$actionStmt = $conn->prepare("
    UPDATE visitors
    SET queue_status = 'pending',
        resolved_at = NULL
    WHERE id = ?
      AND is_alternate = 1
      AND queue_status = 'resolved'

      AND (
          admin_id IS NULL

          OR EXISTS (
              SELECT 1
              FROM users assigned_admin
              WHERE assigned_admin.id = visitors.admin_id
                AND assigned_admin.destination_id = ?
                AND assigned_admin.role IN (
                    'director',
                    'destination_admin'
                )
          )
      )

      AND EXISTS (
          SELECT 1
          FROM destinations d
          WHERE d.id = ?
            AND (
                visitors.destination COLLATE utf8mb4_general_ci =
                    CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
                OR
                visitors.destination COLLATE utf8mb4_general_ci =
                    d.name COLLATE utf8mb4_general_ci
            )
      )
");

if (!$actionStmt) {
    throw new Exception('Could not prepare reopen action.');
}

$actionStmt->bind_param(
    'iii',
    $messageId,
    $destinationId,
    $destinationId
);

if (!$actionStmt->execute()) {
    $actionStmt->close();
    throw new Exception('Could not reopen message.');
}

if ($actionStmt->affected_rows !== 1) {
    $actionStmt->close();
    $conn->rollback();
    $transactionStarted = false;

    header(
        'Location: message_details.php?id=' .
        $messageId .
        '&action=conflict'
    );

    exit;
}

$actionStmt->close();


        }
    }

    // Record the administrator's message action in the same transaction.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $actionStates = [
            'schedule' => ['pending', 'scheduled'],
            'resolve' => [$message['queue_status'] ?? 'pending', 'resolved'],
            'reopen' => ['resolved', 'pending'],
            'save_notes' => ['admin_notes', 'admin_notes']
        ];
        $states = $actionStates[$messageAction] ?? ['unknown', 'updated'];
        $oldValue = $messageAction === 'save_notes'
            ? ['admin_notes' => $message['admin_notes'] ?? null]
            : ['queue_status' => $states[0]];
        $newValue = $messageAction === 'save_notes'
            ? ['admin_notes' => $notesToSave]
            : ['queue_status' => $states[1]];

        if (!writeAuditLog(
            $conn,
            'visitor_message_' . $messageAction,
            'Administrator performed the ' . $messageAction . ' action on visitor message ' . (int)$messageId . '.',
            'visitor_message',
            (int)$messageId,
            $oldValue,
            $newValue
        )) {
            throw new Exception('Could not record message action in audit log.');
        }
    }

    // Record the first time this message is opened.
    // COALESCE preserves the original timestamp if it was
    // already read.
    $readStmt = $conn->prepare("
        UPDATE visitors
        SET message_read_at = COALESCE(message_read_at, NOW())
        WHERE id = ?
          AND is_alternate = 1
    ");

    if (!$readStmt) {
        throw new Exception('Could not prepare read update.');
    }

    $readStmt->bind_param('i', $messageId);

    if (!$readStmt->execute()) {
        $readStmt->close();
        throw new Exception('Could not update message read status.');
    }

    $readStmt->close();

    // Retrieve the actual saved read timestamp.
    $timestampStmt = $conn->prepare("
        SELECT message_read_at
        FROM visitors
        WHERE id = ?
        LIMIT 1
    ");

    if (!$timestampStmt) {
        throw new Exception('Could not prepare timestamp lookup.');
    }

    $timestampStmt->bind_param('i', $messageId);

    if (!$timestampStmt->execute()) {
        $timestampStmt->close();
        throw new Exception('Could not retrieve read timestamp.');
    }

    $timestampResult = $timestampStmt->get_result();
    $timestampRow = $timestampResult
        ? $timestampResult->fetch_assoc()
        : null;

    $timestampStmt->close();

    if (!$timestampRow) {
        throw new Exception('Read timestamp could not be retrieved.');
    }

    $message['message_read_at'] = $timestampRow['message_read_at'];

// Commit the read update.
if (!$conn->commit()) {
    throw new Exception('Could not commit message read update.');
}

$transactionStarted = false;
// Redirect after a successful action to prevent duplicate submissions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $redirectStatus = [
        'save_notes' => 'notes_saved',
        'schedule' => 'scheduled',
        'resolve' => 'resolved',
        'reopen' => 'reopened'
    ][$messageAction] ?? 'updated';

    header(
        'Location: message_details.php?id=' .
        $messageId .
        '&action=' .
        $redirectStatus
    );

    exit;
}

} catch (Throwable $error) {

    if ($transactionStarted) {
        $conn->rollback();
        $transactionStarted = false;
    }

    error_log(
        'Message details error: ' . $error->getMessage()
    );

    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

// Format the queue status for display.
$queueStatus = $message['queue_status'] ?: 'pending';

$statusLabels = [
    'pending' => 'Pending',
    'scheduled' => 'Scheduled',
    'resolved' => 'Resolved'
];

$statusLabel = $statusLabels[$queueStatus] ?? 'Pending';

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Message Details</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin-ui.css">


</head>

<body class="admin-layout message-details-page">
    <aside class="admin-sidebar">

        <div class="admin-brand">
            <img src="ui_logo-removebg-preview.png" alt="Logo">
            <span>Visitor Management</span>
        </div>

        <nav class="admin-nav">

            <a href="admin_dashboard.php">
                <span class="nav-icon" aria-hidden="true">▦</span>
                <span class="nav-label">Dashboard</span>
            </a>

            <a href="messages.php" class="active">
                <span class="nav-icon" aria-hidden="true">✉</span>
                <span class="nav-label">Messages</span>
            </a>

            <?php if ($role === 'director'): ?>

                <a href="destinations.php">
                    <span class="nav-icon" aria-hidden="true">⌂</span>
                    <span class="nav-label">Manage Destinations</span>
                </a>

            <?php endif; ?>

            <a href="backup_records.php">
                <span class="nav-icon" aria-hidden="true">⇩</span>
                <span class="nav-label">Export Records</span>
            </a>

            <a href="logout.php" class="nav-logout">
                <span class="nav-icon" aria-hidden="true">↪</span>
                <span class="nav-label">Logout</span>
            </a>

        </nav>

    </aside>

    <div class="admin-main">

        <header class="admin-topbar">

            <div>
                <span class="topbar-label">ADMINISTRATION</span>
                <h2>Message Details</h2>
            </div>

        </header>

        <main class="message-details-content">

            <a href="messages.php" class="message-back-link">
                ← Back to Messages
            </a>

            <div class="message-details-heading">

                <h2>
                    <?= messageDetailsEscape(
                        $message['message_subject'] ?: '(No subject)'
                    ) ?>
                </h2>

                <p>
                    Message for
                    <strong>
                        <?= messageDetailsEscape($message['destination_name']) ?>
                    </strong>
                </p>

            </div>

            <section class="message-details-card">

                <h3>Visitor Information</h3>

                <div class="message-information-grid">

                    <div class="message-information-item">
                        <label>Full name</label>
                        <p><?= messageDetailsEscape($message['fullname']) ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Phone number</label>
                        <p><?= messageDetailsEscape(
                            $message['phone_number'] ?: 'Not provided'
                        ) ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Visitor type</label>
                        <p><?= messageDetailsEscape(
                            ucfirst($message['visitor_type'])
                        ) ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Faculty / Organisation</label>
                        <p><?= messageDetailsEscape(
                            $message['faculty_organization'] ?: 'Not provided'
                        ) ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Submission date</label>
                        <p><?= messageDetailsEscape($message['time_in']) ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Preferred return</label>
                        <p><?= !empty($message['preferred_return'])
                            ? messageDetailsEscape($message['preferred_return'])
                            : 'Not specified' ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Read on</label>
                        <p><?= messageDetailsEscape(
                            $message['message_read_at']
                        ) ?></p>
                    </div>

                    <div class="message-information-item">
                        <label>Message status</label>
                        <p>
                            <span class="message-status <?= messageDetailsEscape($queueStatus) ?>">
                                <?= messageDetailsEscape($statusLabel) ?>
                            </span>
                        </p>
                    </div>

                </div>

            </section>

            <section class="message-details-card">

                <h3>Visitor Message</h3>

                <div class="message-body"><?= messageDetailsEscape(
                    $message['visitor_message'] ?: 'No message content was provided.'
                ) ?></div>

            </section>

            <section class="message-details-card">

                <h3>Purpose</h3>

                <div class="message-body"><?= messageDetailsEscape(
                    $message['purpose'] ?: 'Not provided'
                ) ?></div>

            </section>

            <section class="message-details-card">

                <h3>Message Actions</h3>

                <p style="color:#64748b;font-size:13px;margin-bottom:18px;">
                    Update the progress of this visitor message.
                </p>

                <div class="message-action-buttons">

                    <?php if ($queueStatus === 'pending'): ?>

                        <form method="POST"
                              action="message_details.php?id=<?= (int)$message['id'] ?>">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= messageDetailsEscape($csrfToken) ?>">

                            <input type="hidden"
                                   name="message_action"
                                   value="schedule">

                            <button type="submit" class="schedule-button">
                                Schedule
                            </button>

                        </form>

                    <?php endif; ?>

                    <?php if (in_array($queueStatus, ['pending', 'scheduled'], true)): ?>

                        <form method="POST"
                              action="message_details.php?id=<?= (int)$message['id'] ?>">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= messageDetailsEscape($csrfToken) ?>">

                            <input type="hidden"
                                   name="message_action"
                                   value="resolve">

                            <button type="submit" class="resolve-button">
                                Resolve Message
                            </button>

                        </form>

                    <?php endif; ?>

                    <?php if ($queueStatus === 'resolved'): ?>

                        <form method="POST"
                              action="message_details.php?id=<?= (int)$message['id'] ?>">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= messageDetailsEscape($csrfToken) ?>">

                            <input type="hidden"
                                   name="message_action"
                                   value="reopen">

                            <button type="submit" class="reopen-button">
                                Reopen Message
                            </button>

                        </form>

                    <?php endif; ?>

                </div>

                        </section>

            <section class="message-details-card">

                <h3>Administrator Notes</h3>

    <p style="color:#64748b;font-size:13px;">
        These notes are private. Visitors cannot see them.
    </p>

    <?php

$actionMessages = [
    'notes_saved' => 'Administrator notes saved successfully.',
    'scheduled' => 'Message marked as scheduled.',
    'resolved' => 'Message resolved successfully.',
    'reopened' => 'Message reopened and moved back to pending.',
    'conflict' => 'This message could not be updated because its status or assignment has changed. Please refresh the page and try again.'
];

$requestedAction = $_GET['action'] ?? '';

$actionMessage = (
    is_string($requestedAction) &&
    isset($actionMessages[$requestedAction])
)
    ? $actionMessages[$requestedAction]
    : '';
?>

<?php if ($actionMessage !== ''): ?>

    <p style="color:#15803d;font-weight:600;">
        <?= messageDetailsEscape($actionMessage) ?>
    </p>

<?php endif; ?>

    <form method="POST" action="message_details.php?id=<?= (int)$message['id'] ?>">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= messageDetailsEscape($csrfToken) ?>"
        >
        <input
    type="hidden"
    name="message_action"
    value="save_notes"
>

        <textarea
            name="admin_notes"
            rows="6"
            maxlength="5000"
            placeholder="Write private notes about this message..."
            style="
                width:100%;
                box-sizing:border-box;
                padding:12px;
                border:1px solid #cbd5e1;
                border-radius:8px;
                resize:vertical;
                font:inherit;
                line-height:1.6;
            "
        ><?= messageDetailsEscape($message['admin_notes']) ?></textarea>

        <button
            type="submit"
            style="
                margin-top:12px;
                padding:10px 18px;
                background:#1a73e8;
                color:white;
                border:0;
                border-radius:7px;
                cursor:pointer;
                font-weight:600;
            "
        >
            Save Notes
        </button>

    </form>

</section>
        </main>

    </div>

</body>

</html>
