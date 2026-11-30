<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Get the authenticated user's role and ID.
$role = $_SESSION['role'] ?? '';
$userId = (int) ($_SESSION['user_id'] ?? 0);

// Super Admin and Receptionists do not have access to notification history.
if (in_array($role, ['super_admin', 'receptionist'], true)) {
header('Location: admin_dashboard.php');
exit;
}

// Only these administrator roles may access notification history.
if (
    !in_array($role, ['director', 'destination_admin'], true) ||
    $userId <= 0
) {
    header('Location: admin_login.php');
    exit;
}
// Ensure the notification action has a valid CSRF token.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
// Pagination settings.
$perPage = 20;
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);

if ($page === false || $page === null || $page < 1) {
    $page = 1;
}

$offset = ($page - 1) * $perPage;
$error = false;
$notifications = [];
$totalRows = 0;
$unreadCount = 0;
// Determine which notifications this user may access.
// The Director is restricted to the Director's Office (destination 1).
// Destination Admins are restricted to their assigned destination.
$scopeDestinationId = ($role === 'director')
    ? 1
    : (int) ($_SESSION['destination_id'] ?? 0);

if ($scopeDestinationId <= 0) {
    $error = true;
} else {
 $countSql = "
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(is_read = 0), 0) AS unread
    FROM notifications
    WHERE user_id = ?
      AND destination_id = ?
      AND type <> 'new_visitor'
";  

    $countStmt = $conn->prepare($countSql);

    if (!$countStmt) {
        $error = true;
    } else {
        $countStmt->bind_param(
            'ii',
            $userId,
            $scopeDestinationId
        );

        if ($countStmt->execute()) {
$countResult = $countStmt->get_result();

if (!$countResult) {
    $error = true;
} else {
    $countData = $countResult->fetch_assoc() ?: [];
    $totalRows = (int) ($countData['total'] ?? 0);
    $unreadCount = (int) ($countData['unread'] ?? 0);
}
        } else {
            $error = true;
        }

        $countStmt->close();
    }
}
// Calculate pages and prevent requests for pages beyond the last page.
$totalPages = (int) ceil($totalRows / $perPage);

if ($totalPages > 0 && $page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $perPage;

// Retrieve only the notifications this administrator may access.
if (!$error && $totalRows > 0) {
    $sql = "
        SELECT n.id, n.title, n.message, n.type, n.priority,
               n.is_read, n.created_at, d.name AS destination_name
        FROM notifications n
        LEFT JOIN destinations d ON d.id = n.destination_id
        WHERE n.user_id = ?
          AND n.destination_id = ?
          AND n.type <> 'new_visitor'
        ORDER BY n.created_at DESC, n.id DESC
        LIMIT ? OFFSET ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        $error = true;
    } else {
        $stmt->bind_param(
            'iiii',
            $userId,
            $scopeDestinationId,
            $perPage,
            $offset
        );

        if ($stmt->execute()) {
            $result = $stmt->get_result();

            while ($row = $result->fetch_assoc()) {
                $notifications[] = $row;
            }
        } else {
            $error = true;
        }

        $stmt->close();
    }
}
function notificationEscape($value) {
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$firstRow = $totalRows > 0 ? $offset + 1 : 0;
$lastRow = min($offset + $perPage, $totalRows);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notification History</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin-ui.css">

    <style>
        .notifications-page {
            max-width: 1200px;
            margin: 120px auto 40px;
            padding: 20px;
        }

        .notifications-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
        }

        .back-link,
        .page-link {
            display: inline-block;
            padding: 9px 13px;
            border: 1px solid #1a73e8;
            border-radius: 5px;
            color: #1a73e8;
            text-decoration: none;
        }

        .back-link:hover,
        .page-link:hover,
        .page-link.active {
            background: #1a73e8;
            color: white;
        }

        .notification-table {
            width: 100%;
            border-collapse: collapse;
            background: white;
        }

        .notification-table th,
        .notification-table td {
            padding: 12px;
            border-bottom: 1px solid #ddd;
            text-align: left;
            vertical-align: top;
            overflow-wrap: anywhere;
        }

        .notification-table th {
            background: #1a73e8;
            color: white;
        }

        .read-status {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 12px;
            background: #e5e7eb;
            font-size: 12px;
            white-space: nowrap;
        }

        .read-status.unread {
            background: #dbeafe;
            color: #1d4ed8;
        }

        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 24px;
        }

        .pagination .disabled {
            color: #999;
            border-color: #ddd;
            pointer-events: none;
        }

        .pagination-info {
            text-align: center;
            margin-top: 16px;
            color: #555;
        }

        .notice {
            padding: 14px;
            margin: 15px 0;
            border-radius: 6px;
            background: #f3f4f6;
        }

        @media (max-width: 700px) {
            .notifications-page {
                margin-top: 90px;
                padding: 10px;
            }

            .table-container {
                overflow-x: auto;
            }

            .notification-table {
                min-width: 750px;
            }
        }
    </style>
</head>

<body class="admin-layout admin-notifications">
    <aside class="admin-sidebar">
        <a class="admin-brand" href="admin_dashboard.php">
            <img src="ui_logo-removebg-preview.png" alt="University crest">
            <span><strong>Visitor Management</strong><small>Administration</small></span>
        </a>
        <nav class="admin-nav" aria-label="Main navigation">
            <a href="admin_dashboard.php"><span class="nav-icon" aria-hidden="true">⌂</span>Dashboard</a>
            <a href="admin_dashboard.php"><span class="nav-icon" aria-hidden="true">♙</span>Visitor Records</a>
<?php if ($role === 'director'): ?>
    <a href="destinations.php"><span class="nav-icon" aria-hidden="true">⌖</span>Destinations</a>
<?php endif; ?>
            <a class="active" href="admin_notifications.php" aria-current="page"><span class="nav-icon" aria-hidden="true">♧</span>Notifications</a>
            <a href="logout.php" class="nav-logout"><span class="nav-icon" aria-hidden="true">↪</span>Logout</a>
        </nav>
        <div class="sidebar-footer">University Visitor<br>Management System</div>
    </aside>

    <div class="admin-main">
    <header class="admin-topbar">
        <div><span class="topbar-eyebrow">ADMINISTRATION</span><strong>Notification History</strong></div>
        <div class="topbar-account"><span class="account-avatar"><?= notificationEscape(strtoupper(substr($role, 0, 1))) ?></span><span><strong><?= notificationEscape(ucwords(str_replace('_', ' ', $role))) ?></strong><small>Signed in</small></span></div>
    </header>

    <main class="notifications-page">
<div class="notifications-header">
    <h2>Notification History</h2>

    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">

        <?php if (!$error && $unreadCount > 0): ?>
            <form
                method="POST"
                action="mark_notifications.php"
                onsubmit="return confirm('Mark all your notifications as read?');"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= notificationEscape($_SESSION['csrf_token']) ?>"
                >

                <button
                    type="submit"
                    style="padding:9px 13px;border:0;border-radius:5px;background:#1a73e8;color:white;cursor:pointer;"
                >
                    Mark all as read (<?= $unreadCount ?>)
                </button>
            </form>
        <?php endif; ?>

        <a class="back-link" href="admin_dashboard.php">
            ← Back to Dashboard
        </a>

    </div>
</div>

        <?php if ($error): ?>

            <p class="notice">
                We could not load notifications. Please try again.
            </p>

        <?php else: ?>

            <p>
                Showing <?= $firstRow ?>–<?= $lastRow ?>
                of <?= $totalRows ?> notifications.
            </p>

            <?php if (count($notifications) > 0): ?>

                <div class="table-container">
                    <table class="notification-table">
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Message</th>
                                <th>Destination</th>
                                <th>Type</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th>Date</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($notifications as $notification): ?>
                                <tr>
                                    <td>
                                        <?= notificationEscape(
                                            $notification['title'] ?: 'Notification'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= notificationEscape(
                                            $notification['message']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= notificationEscape(
                                            $notification['destination_name']
                                            ?: 'Unknown destination'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= notificationEscape(
                                            $notification['type']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= notificationEscape(
                                            ucfirst($notification['priority'])
                                        ) ?>
                                    </td>

                                    <td>
                                        <span class="read-status <?= $notification['is_read'] ? '' : 'unread' ?>">
                                            <?= $notification['is_read']
                                                ? 'Read'
                                                : 'Unread' ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= notificationEscape(
                                            $notification['created_at']
                                        ) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="pagination" aria-label="Notification pages">

                        <?php if ($page > 1): ?>
                            <a class="page-link"
                               href="?page=<?= $page - 1 ?>">
                                Previous
                            </a>
                        <?php else: ?>
                            <span class="page-link disabled">Previous</span>
                        <?php endif; ?>

                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <a
                                class="page-link <?= $i === $page ? 'active' : '' ?>"
                                href="?page=<?= $i ?>"
                                <?= $i === $page ? 'aria-current="page"' : '' ?>
                            >
                                <?= $i ?>
                            </a>
                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>
                            <a class="page-link"
                               href="?page=<?= $page + 1 ?>">
                                Next
                            </a>
                        <?php else: ?>
                            <span class="page-link disabled">Next</span>
                        <?php endif; ?>

                    </nav>
                <?php endif; ?>

            <?php else: ?>

                <p class="notice">No notifications are available yet.</p>

            <?php endif; ?>

        <?php endif; ?>
    </main>
    </div>
</body>
</html>
<?php
$conn->close();
?>
