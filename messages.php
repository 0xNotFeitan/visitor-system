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

// Load the database connection.
require_once __DIR__ . '/db.php';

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

// Confirm that the destination exists.
$destinationStmt = $conn->prepare(
    'SELECT id, name FROM destinations WHERE id = ? LIMIT 1'
);

if (!$destinationStmt) {
    error_log('Messages: could not prepare destination lookup.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$destinationStmt->bind_param('i', $destinationId);

if (!$destinationStmt->execute()) {
    error_log('Messages: could not execute destination lookup.');
    $destinationStmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$destinationResult = $destinationStmt->get_result();
$destination = $destinationResult
    ? $destinationResult->fetch_assoc()
    : null;

$destinationStmt->close();

if (!$destination) {
    http_response_code(403);
    exit('Your assigned destination could not be found.');
}

$destinationName = $destination['name'];

// Validate the inbox filter.
$filter = $_GET['filter'] ?? 'all';

if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}

// Validate pagination.
$allowedRows = [10, 25, 50, 100];

$requestedRows = isset($_GET['rows_per_page'])
    ? (int)$_GET['rows_per_page']
    : 10;

$rowsPerPage = in_array($requestedRows, $allowedRows, true)
    ? $requestedRows
    : 10;

$page = isset($_GET['page'])
    ? max(1, (int)$_GET['page'])
    : 1;

// Build the shared message ownership conditions.
//
// A message must:
// 1. Be an alternate message.
// 2. Match the logged-in administrator's destination.
// 3. Have either no assigned administrator (legacy record),
//    or a valid director/destination administrator assigned
//    to that same destination.
//
// Records with invalid or conflicting admin_id values are
// deliberately excluded for review.
$baseSql = "
    FROM visitors v

    INNER JOIN destinations d
        ON (
            v.destination COLLATE utf8mb4_general_ci =
                CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci

            OR

            v.destination COLLATE utf8mb4_general_ci =
                d.name COLLATE utf8mb4_general_ci
        )

    WHERE v.is_alternate = 1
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
";

// Apply unread/read filter.
if ($filter === 'unread') {
    $baseSql .= ' AND v.message_read_at IS NULL ';
} elseif ($filter === 'read') {
    $baseSql .= ' AND v.message_read_at IS NOT NULL ';
}

// Count total messages.
$countSql = 'SELECT COUNT(*) AS total ' . $baseSql;

$countStmt = $conn->prepare($countSql);

if (!$countStmt) {
    error_log('Messages: could not prepare message count.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$countStmt->bind_param('i', $destinationId);

if (!$countStmt->execute()) {
    error_log('Messages: could not execute message count.');
    $countStmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$countResult = $countStmt->get_result();
$countRow = $countResult
    ? $countResult->fetch_assoc()
    : null;

$totalMessages = (int)($countRow['total'] ?? 0);

$countStmt->close();

// Calculate pagination.
$totalPages = (int)ceil($totalMessages / $rowsPerPage);

$page = max(1, min($page, max(1, $totalPages)));

$offset = ($page - 1) * $rowsPerPage;

// Fetch unread and read counts for the authorised destination.
$unreadSql = "
    SELECT COUNT(*) AS total
    $baseSql
";

$unreadStmt = $conn->prepare($unreadSql);

if (!$unreadStmt) {
    error_log('Messages: could not prepare unread count.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$unreadStmt->bind_param('i', $destinationId);

if (!$unreadStmt->execute()) {
    error_log('Messages: could not execute unread count.');
    $unreadStmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

// The filter is applied to this count query too, so use a separate
// query without the read filter for the overall unread count.
$unreadStmt->close();

$unreadCountSql = "
    SELECT COUNT(*) AS total
    FROM visitors v
    INNER JOIN destinations d
        ON (
            v.destination COLLATE utf8mb4_general_ci =
                CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
            OR
            v.destination COLLATE utf8mb4_general_ci =
                d.name COLLATE utf8mb4_general_ci
        )
    WHERE v.is_alternate = 1
      AND d.id = ?
      AND v.message_read_at IS NULL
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
";

$unreadCountStmt = $conn->prepare($unreadCountSql);

if (!$unreadCountStmt) {
    error_log('Messages: could not prepare overall unread count.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$unreadCountStmt->bind_param('i', $destinationId);

if (!$unreadCountStmt->execute()) {
    error_log('Messages: could not execute overall unread count.');
    $unreadCountStmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$unreadCountResult = $unreadCountStmt->get_result();
$unreadCountRow = $unreadCountResult
    ? $unreadCountResult->fetch_assoc()
    : null;

$unreadCount = (int)($unreadCountRow['total'] ?? 0);

$unreadCountStmt->close();

// Fetch messages for the inbox.
$messageSql = "
    SELECT
        v.id,
        v.fullname,
        v.visitor_type,
        v.phone_number,
        v.message_subject,
        v.message_read_at,
        v.preferred_return,
        v.queue_status,
        v.time_in,
        d.name AS destination_name

    $baseSql

    ORDER BY v.time_in DESC, v.id DESC
    LIMIT ? OFFSET ?
";

$messageStmt = $conn->prepare($messageSql);

if (!$messageStmt) {
    error_log('Messages: could not prepare inbox query.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$messageStmt->bind_param(
    'iii',
    $destinationId,
    $rowsPerPage,
    $offset
);

if (!$messageStmt->execute()) {
    error_log('Messages: could not execute inbox query.');
    $messageStmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

$messageResult = $messageStmt->get_result();

$messages = [];

if ($messageResult) {
    while ($row = $messageResult->fetch_assoc()) {
        $messages[] = $row;
    }
}

$messageStmt->close();

// Escape output safely.
function messageEscape($value): string {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Messages</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin-ui.css">
</head>

<body class="admin-layout messages-page">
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
                <?php if ($unreadCount > 0): ?>
                    <span><?= $unreadCount ?></span>
                <?php endif; ?>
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
                <h2>Messages</h2>
            </div>
        </header>

        <main class="messages-content">

            <div class="messages-heading">
                <p>
                    Messages for
                    <strong><?= messageEscape($destinationName) ?></strong>
                </p>
            </div>

            <div class="messages-summary">
                <span>
                    Total messages:
                    <strong><?= $totalMessages ?></strong>
                </span>

                <span>
                    Unread messages:
                    <strong><?= $unreadCount ?></strong>
                </span>
            </div>

            <div class="messages-filters">
                <a
                    href="messages.php?filter=all"
                    class="<?= $filter === 'all' ? 'active' : '' ?>"
                >
                    All
                </a>

                <a
                    href="messages.php?filter=unread"
                    class="<?= $filter === 'unread' ? 'active' : '' ?>"
                >
                    Unread
                </a>

                <a
                    href="messages.php?filter=read"
                    class="<?= $filter === 'read' ? 'active' : '' ?>"
                >
                    Read
                </a>
            </div>

            <div class="messages-table-wrapper">

                <?php if (count($messages) > 0): ?>

                    <table class="messages-table">
                        <thead>
                            <tr>
                                <th>Visitor</th>
                                <th>Subject</th>
                                <th>Visitor Type</th>
                                <th>Received</th>
                                <th>Preferred Return</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($messages as $message): ?>

                                <?php
                                $isUnread = empty($message['message_read_at']);
                                ?>

                                <tr class="<?= $isUnread
                                    ? 'message-unread'
                                    : 'message-read' ?>">

                                    <td>
                                        <?= messageEscape($message['fullname']) ?>
                                    </td>

                                    <td>
                                        <?= messageEscape(
                                            $message['message_subject'] ?: '(No subject)'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= messageEscape(
                                            ucfirst($message['visitor_type'])
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= messageEscape($message['time_in']) ?>
                                    </td>

                                    <td>
                                        <?= !empty($message['preferred_return'])
                                            ? messageEscape($message['preferred_return'])
                                            : 'Not specified' ?>
                                    </td>

                                    <td>
                                        <?php if ($isUnread): ?>
                                            <span class="message-status unread">
                                                Unread
                                            </span>
                                        <?php else: ?>
                                            <span class="message-status">
                                                Read
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <a
                                            class="message-open-link"
                                            href="message_details.php?id=<?= (int)$message['id'] ?>"
                                        >
                                            Open message
                                        </a>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>
                    </table>

                <?php else: ?>

                    <div class="messages-empty">
                        <h3>No messages found</h3>
                        <p>
                            There are currently no
                            <?= messageEscape($filter) ?>
                            messages for this destination.
                        </p>
                    </div>

                <?php endif; ?>

            </div>

            <?php if ($totalPages > 1): ?>

                <div class="messages-pagination">

                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                        <a
                            href="messages.php?filter=<?= urlencode($filter) ?>&rows_per_page=<?= $rowsPerPage ?>&page=<?= $i ?>"
                            class="<?= $i === $page ? 'active' : '' ?>"
                        >
                            <?= $i ?>
                        </a>

                    <?php endfor; ?>

                </div>

            <?php endif; ?>

        </main>

    </div>

</body>
</html>
