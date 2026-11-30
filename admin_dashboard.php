<?php

function previewText($text, $limit = 12) {
    $text = trim((string)($text ?? ''));

    if ($text === '') {
        return '';
    }

    $words = preg_split('/\s+/', $text);
    $limit = max(1, (int)$limit);

    if (count($words) > $limit) {
        return implode(' ', array_slice($words, 0, $limit)) . '...';
    }

    return $text;
}

// Verify authentication and active session token.
require_once 'admin_auth.php';
// Allow only recognised administrator roles.
$role = $_SESSION['role'] ?? '';

$allowedRoles = [
    'super_admin',
    'director',
    'destination_admin',
    'receptionist'
];

if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    exit('You are not authorised to access the dashboard.');
}

// Force users who must change their password to do so first.
if ((int)($_SESSION['must_change_password'] ?? 0) === 1) {
    header("Location: change_password.php");
    exit;
}

// --- Handle filters ---

// Accept only recognised filter values.
$filterInput = $_GET['filter'] ?? 'all';

$filter = (
    is_string($filterInput)
    && in_array($filterInput, ['all', 'checked_in', 'checked_out'], true)
)
    ? $filterInput
    : 'all';

// Accept only numeric destination IDs.
$destinationInput = $_GET['filter_destination'] ?? '';

$filter_destination = (
    is_string($destinationInput)
    && ctype_digit($destinationInput)
)
    ? $destinationInput
    : '';

// Accept only the permitted page sizes.
$allowedPageSizes = [10, 25, 50, 100];

$rowsInput = $_GET['rows_per_page'] ?? '10';

$validatedRows = is_string($rowsInput)
    ? filter_var($rowsInput, FILTER_VALIDATE_INT)
    : false;

$rows_per_page = (
    $validatedRows !== false
    && in_array($validatedRows, $allowedPageSizes, true)
)
    ? $validatedRows
    : 10;

$whereParts = [];

// Exclude alternate messages from the normal visitor records table.
// Keep legacy normal visitor records where is_alternate is NULL.
$whereParts[] = "(
    v.is_alternate = 0
    OR v.is_alternate IS NULL
)";

// Keep pending registrations out of the existing visitor records table.
// They will have their own Pending Check-ins queue.
$whereParts[] = "(
    v.checkin_status IS NULL
    OR v.checkin_status IN ('checked_in', 'checked_out')
)";
// Apply role-based destination restrictions.
if (in_array($role, ['director', 'destination_admin'], true)) {

    // Director is restricted to Director's Office (destination ID 1).
    // Destination Admin is restricted to their assigned destination.
    $dashboardDestinationId = ($role === 'director')
        ? 1
        : (int)($_SESSION['destination_id'] ?? 0);

    if ($dashboardDestinationId > 0) {
        $whereParts[] = "(
            v.destination = CAST($dashboardDestinationId AS CHAR)
            OR v.destination = (
                SELECT name
                FROM destinations
                WHERE id = $dashboardDestinationId
            )
        )";
    } else {
        // Fail closed if the administrator has no valid destination.
        $whereParts[] = "1 = 0";
    }
}


if ($role === 'receptionist') {
    // Calculate today's date boundaries using PHP's configured timezone.
    $todayStart = date('Y-m-d 00:00:00');
    $tomorrowStart = date(
        'Y-m-d 00:00:00',
        strtotime('tomorrow')
    );

    // Show only visitors whose check-in time falls within today.
    $whereParts[] = "(
        v.time_in >= '$todayStart'
        AND v.time_in < '$tomorrowStart'
    )";

    // Show only visitors explicitly marked as checked in.
    $whereParts[] = "(
        v.checkin_status = 'checked_in'
        AND (
            v.time_out IS NULL
            OR v.time_out = ''
            OR v.time_out = '0000-00-00 00:00:00'
        )
    )";
}
// Preserve role-based visitor scope for dashboard summary cards.
$summaryWhereParts = $whereParts;
if ($filter === 'checked_in') {

    $whereParts[] = "(
        v.checkin_status = 'checked_in'
        AND (
            v.time_out IS NULL
            OR v.time_out = ''
            OR v.time_out = '0000-00-00 00:00:00'
        )
    )";

} elseif ($filter === 'checked_out') {

    $whereParts[] = "(
        v.checkin_status = 'checked_out'
        OR (
            v.time_out IS NOT NULL
            AND v.time_out != ''
            AND v.time_out != '0000-00-00 00:00:00'
        )
    )";
}

// Only Super Admin can apply the global destination filter.
if ($role === 'super_admin' && $filter_destination !== '') {
    $filter_destination_id = (int)$filter_destination;

    if ($filter_destination_id > 0) {
        $destinationCondition = "(
            v.destination = CAST($filter_destination_id AS CHAR)
            OR v.destination = (
                SELECT name
                FROM destinations
                WHERE id = $filter_destination_id
            )
        )";

        // Apply to the visitor table.
        $whereParts[] = $destinationCondition;

        // Also apply to summary cards.
        $summaryWhereParts[] = $destinationCondition;
    }
}

$whereClause = count($whereParts) ? "WHERE " . implode(" AND ", $whereParts) : "";
// --- Dashboard summary counts ---
// These counts use role-based scope and the selected Super Admin destination,
// but ignore the Checked In / Checked Out table filter.
$summaryWhereClause = count($summaryWhereParts)
    ? "WHERE " . implode(" AND ", $summaryWhereParts)
    : "";

$summarySql = "
    SELECT
        COUNT(*) AS total_visitors,

        SUM(
            CASE
                WHEN v.checkin_status = 'checked_in'
                  AND (
                      v.time_out IS NULL
                      OR v.time_out = ''
                      OR v.time_out = '0000-00-00 00:00:00'
                  )
                THEN 1 ELSE 0
            END
        ) AS checked_in_visitors,

        SUM(
            CASE
                WHEN v.checkin_status = 'checked_out'
                  OR (
                      v.time_out IS NOT NULL
                      AND v.time_out != ''
                      AND v.time_out != '0000-00-00 00:00:00'
                  )
                THEN 1 ELSE 0
            END
        ) AS checked_out_visitors

    FROM visitors v
    $summaryWhereClause
";

$summaryResult = $conn->query($summarySql);

if ($summaryResult === false) {
    error_log('Dashboard summary query failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load dashboard summary. Please try again later.');
}

$summaryCounts = $summaryResult->fetch_assoc() ?: [];

$totalVisitorsSummary = (int)($summaryCounts['total_visitors'] ?? 0);
$checkedInSummary = (int)($summaryCounts['checked_in_visitors'] ?? 0);
$checkedOutSummary = (int)($summaryCounts['checked_out_visitors'] ?? 0);

// --- Pagination setup ---

// Validate the requested page number.
$pageInput = $_GET['page'] ?? '1';

$validatedPage = is_string($pageInput)
    ? filter_var($pageInput, FILTER_VALIDATE_INT)
    : false;

$page = (
    $validatedPage !== false
    && $validatedPage > 0
)
    ? $validatedPage
    : 1;

// Count total rows.
$count_sql = "SELECT COUNT(*) AS total FROM visitors v $whereClause";
$count_result = $conn->query($count_sql);

if ($count_result === false) {
    error_log(
        'Dashboard visitor count query failed: ' . $conn->error
    );

    http_response_code(500);
    exit('Unable to load visitor records. Please try again later.');
}

$count_row = $count_result->fetch_assoc();

if ($count_row === null) {
    error_log('Dashboard visitor count query returned no result.');

    http_response_code(500);
    exit('Unable to load visitor records. Please try again later.');
}

$total_rows = (int)$count_row['total'];

// Calculate total pages using the validated page size.
$totalPages = (int) ceil($total_rows / $rows_per_page);

// Prevent requests for pages beyond the last available page.
$page = max(1, min($page, max(1, $totalPages)));

$start = ($page - 1) * $rows_per_page;


// Fetch paginated data
$sql = "SELECT v.id, v.fullname, v.faculty_organization, v.phone_number, v.purpose, 
               d.name AS destination, v.visitor_type, v.time_in, v.time_out, 
    v.is_alternate, v.checkin_status, k.card_number AS keycard        FROM visitors v
       LEFT JOIN destinations d
    ON (
v.destination COLLATE utf8mb4_general_ci =
    CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
OR
v.destination COLLATE utf8mb4_general_ci =
    d.name COLLATE utf8mb4_general_ci
    )
        LEFT JOIN keycards k ON v.keycard_id = k.id
        $whereClause
        ORDER BY v.time_in DESC
        LIMIT $start, $rows_per_page";

$result = $conn->query($sql);

if ($result === false) {
    error_log(
        'Dashboard visitor records query failed: ' . $conn->error
    );

    http_response_code(500);
    exit('Unable to load visitor records. Please try again later.');
}

$paginated_data = [];

while ($row = $result->fetch_assoc()) {
    $paginated_data[] = $row;
}
// Fetch pending normal registrations for receptionists.
$pendingCheckins = [];

if ($role === 'receptionist') {

    // Automatically expire overdue pending registrations.
    require_once __DIR__ . '/pending_checkin_expiry.php';

    try {
        $expiredCount = expirePendingCheckins($conn);

    } catch (Throwable $e) {
        error_log(
            'Dashboard pending registration expiry failed: ' .
            $e->getMessage()
        );
    }


    // Fetch registrations that are still pending.
    // Calculate the valid pending registration window.
$pendingExpiryCutoff = date(
    'Y-m-d H:i:s',
    strtotime('-30 minutes')
);

$pendingCurrentTime = date('Y-m-d H:i:s');
    $pendingSql = "
        SELECT
            v.id,
            v.fullname,
            v.phone_number,
            v.purpose,
            v.visitor_type,
            v.checkin_reference,
            v.registered_at,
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
        WHERE v.is_alternate = 0
          AND v.checkin_status = 'pending'
          AND v.registered_at IS NOT NULL
          AND v.registered_at > '$pendingExpiryCutoff'
          AND v.registered_at <= '$pendingCurrentTime'
          AND v.keycard_id IS NULL
        ORDER BY v.registered_at ASC, v.id ASC
    ";

$pendingResult = $conn->query($pendingSql);

if ($pendingResult === false) {
    error_log(
        'Dashboard pending check-ins query failed: ' . $conn->error
    );

    http_response_code(500);
    exit('Unable to load pending check-ins. Please try again later.');
}

while ($row = $pendingResult->fetch_assoc()) {
    $pendingCheckins[] = $row;
}
}
// Fetch all destinations.
$destinationOptions = [];

$dest_sql = "SELECT id, name FROM destinations ORDER BY name ASC";
$dest_result = $conn->query($dest_sql);

if ($dest_result === false) {
    error_log(
        'Dashboard destinations query failed: ' . $conn->error
    );

    http_response_code(500);
    exit('Unable to load destinations. Please try again later.');
}

while ($row = $dest_result->fetch_assoc()) {
    $destinationOptions[] = $row;
}

/* --- Fetch notifications for the dashboard --- */
$notificationRows = [];
$notificationError = false;
$unreadNotificationCount = 0;

$notificationRole = $_SESSION['role'] ?? '';
$notificationUserId = (int) ($_SESSION['user_id'] ?? 0);

// Only Directors and Destination Admins can see dashboard notifications.
if (
    in_array($notificationRole, ['director', 'destination_admin'], true)
    && $notificationUserId > 0
) {
    // Director is always restricted to Director's Office (destination 1).
    // Destination Admin is restricted to their assigned destination.
    $notificationDestinationId = ($notificationRole === 'director')
        ? 1
        : (int) ($_SESSION['destination_id'] ?? 0);

    if ($notificationDestinationId > 0) {
                // Count unread notifications for this administrator only.
        $unreadCountSql = "
            SELECT COUNT(*) AS unread_count
            FROM notifications
            WHERE user_id = ?
              AND destination_id = ?
              AND is_read = 0
              AND type <> 'new_visitor'
        ";

        $unreadCountStmt = $conn->prepare($unreadCountSql);

        if ($unreadCountStmt) {
            $unreadCountStmt->bind_param(
                'ii',
                $notificationUserId,
                $notificationDestinationId
            );

            if ($unreadCountStmt->execute()) {
                $unreadCountResult = $unreadCountStmt->get_result();
                $unreadCountRow = $unreadCountResult
                    ? $unreadCountResult->fetch_assoc()
                    : null;

                $unreadNotificationCount = (int)(
                    $unreadCountRow['unread_count'] ?? 0
                );
            } else {
                error_log('Dashboard unread notification count query failed.');
            }

            $unreadCountStmt->close();
        } else {
            error_log('Dashboard unread notification count prepare failed.');
        }
        $notificationSql = "
            SELECT n.id, n.user_id, n.destination_id, n.title,
                   n.message, n.type, n.priority, n.is_read, n.created_at,
                   d.name AS destination_name,
                   u.username AS recipient_username
            FROM notifications n
            LEFT JOIN destinations d ON d.id = n.destination_id
            LEFT JOIN users u ON u.id = n.user_id
            WHERE n.user_id = ?
              AND n.destination_id = ?
              AND n.type <> 'new_visitor'
            ORDER BY n.created_at DESC, n.id DESC
            LIMIT 1
        ";

        $notificationStmt = $conn->prepare($notificationSql);

        if ($notificationStmt) {
            $notificationStmt->bind_param(
                'ii',
                $notificationUserId,
                $notificationDestinationId
            );

            if ($notificationStmt->execute()) {
                $notificationResult = $notificationStmt->get_result();

                while ($notification = $notificationResult->fetch_assoc()) {
                    $notificationRows[] = $notification;
                }
            } else {
                $notificationError = true;
            }

            $notificationStmt->close();
        } else {
            $notificationError = true;
        }
    }
}
$checkoutMessage = $_SESSION['checkout_message'] ?? null;

/* --- Count unread messages for authorised administrators --- */

$unreadMessageCount = 0;

$messagesRole = $_SESSION['role'] ?? '';

if (in_array($messagesRole, ['director', 'destination_admin'], true)) {

    // Directors are restricted to Director's Office (ID 1).
    // Destination administrators use their assigned destination.
    $messagesDestinationId = ($messagesRole === 'director')
        ? 1
        : (int)($_SESSION['destination_id'] ?? 0);

    if ($messagesDestinationId > 0) {

        $unreadMessageSql = "
            SELECT COUNT(*) AS unread_count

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

        $unreadMessageStmt = $conn->prepare($unreadMessageSql);

        if ($unreadMessageStmt) {

            $unreadMessageStmt->bind_param(
                'i',
                $messagesDestinationId
            );

            if ($unreadMessageStmt->execute()) {

                $unreadMessageResult = $unreadMessageStmt->get_result();

                if ($unreadMessageResult) {
                    $unreadMessageRow = $unreadMessageResult->fetch_assoc();

                    $unreadMessageCount = (int)(
                        $unreadMessageRow['unread_count'] ?? 0
                    );
                }
            } else {
                error_log('Dashboard: unread message count query failed.');
            }

            $unreadMessageStmt->close();

        } else {
            error_log('Dashboard: could not prepare unread message count query.');
        }
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

unset($_SESSION['checkout_message']);

?>

<!DOCTYPE html>
<html lang="en">
<head>
  <title>Admin Dashboard</title>
  <link rel="stylesheet" href="style.css">
  <link rel="stylesheet" href="admin-ui.css">

</head>
<body class="admin-layout dashboard-page">
  <!-- Fixed Admin Sidebar -->
  <aside class="admin-sidebar">
    <div class="admin-brand">
      <img src="ui_logo-removebg-preview.png" alt="Logo">
      <span>Visitor Management</span>
    </div>

    <nav class="admin-nav">
      <a href="admin_dashboard.php" class="active">
        <span class="nav-icon" aria-hidden="true">▦</span>
        <span class="nav-label">Dashboard</span>
      </a>

<?php if (in_array($role, ['director', 'destination_admin'], true)): ?>
    <a href="messages.php">
        <span class="nav-icon" aria-hidden="true">✉</span>
        <span class="nav-label">Messages</span>

<span
    id="messageUnreadBadge"
    class="message-unread-badge"
    <?= $unreadMessageCount <= 0 ? 'hidden' : '' ?>
>
    <?= $unreadMessageCount > 99 ? '99+' : $unreadMessageCount ?>
</span>
    </a>
<?php endif; ?>

<?php if (
    in_array(
        $_SESSION['role'] ?? '',
        ['director', 'destination_admin'],
        true
    )
): ?>
    <a href="admin_notifications.php">
<span class="nav-icon" aria-hidden="true">🔔︎</span>
        <span class="nav-label">Notifications</span>

<span
    id="notificationUnreadBadge"
    class="message-unread-badge"
    <?= $unreadNotificationCount <= 0 ? 'hidden' : '' ?>
>
    <?= $unreadNotificationCount > 99
        ? '99+'
        : $unreadNotificationCount ?>
</span>
    </a>
<?php endif; ?>
      <?php if (
          $_SESSION['role'] === 'super_admin' ||
          $_SESSION['role'] === 'director'
      ): ?>
        <a href="destinations.php">
          <span class="nav-icon" aria-hidden="true">⌂</span>
          <span class="nav-label">Manage Destinations</span>
        </a>
      <?php endif; ?>

        <?php if (in_array($role, ['super_admin', 'director'], true)): ?>
        <a href="audit_logs.php">
          <span class="nav-icon" aria-hidden="true">▤</span>
          <span class="nav-label">Audit &amp; Session Logs</span>
        </a>
<?php endif; ?>

<?php if ($role === 'super_admin'): ?>
        <a href="admin_management.php">
          <span class="nav-icon" aria-hidden="true">♙</span>
          <span class="nav-label">Administrator Accounts</span>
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

  <!-- Main Dashboard Area -->
  <div class="admin-main">
<?php
    $dashboardUsername = trim(
        (string)($_SESSION['username'] ?? 'Administrator')
    );

    $dashboardRole = (string)($_SESSION['role'] ?? 'administrator');

    $dashboardRoleLabel = ucwords(
        str_replace('_', ' ', $dashboardRole)
    );

    $dashboardInitial = strtoupper(
        substr($dashboardUsername, 0, 1)
    );
    ?>

    <header class="admin-topbar">
      <div class="admin-topbar-brand">
        <span class="topbar-eyebrow">ADMINISTRATION</span>
        <strong>Visitor Management System</strong>
      </div>

      <div class="admin-user-identity">
        <div class="admin-user-avatar">
          <?= htmlspecialchars($dashboardInitial, ENT_QUOTES, 'UTF-8') ?>
        </div>

        <div class="admin-user-details">
          <strong>
            <?= htmlspecialchars($dashboardUsername, ENT_QUOTES, 'UTF-8') ?>
          </strong>
          <span><?= htmlspecialchars($dashboardRoleLabel, ENT_QUOTES, 'UTF-8') ?></span>
          <small>Signed in</small>
        </div>
      </div>
    </header>


    <main class="admin-content">
<h1 class="admin-page-title">Dashboard Overview</h1>
<div class="dashboard-live-status" role="status" aria-live="polite">
    <span class="live-status-dot"></span>
    <span id="dashboardLiveText">Live updates enabled</span>
    <span class="live-status-separator">·</span>
    <span>Updated <time id="dashboardLastUpdated">Just now</time></span>
</div>

<div class="dashboard-quick-actions">
    <span class="quick-actions-label">QUICK ACTIONS</span>

    <div class="quick-actions-links">

        <?php if ($role === 'receptionist'): ?>

            <a href="#livePendingCheckins">
                Pending Check-ins
            </a>

            <a href="#liveVisitorRecords">
                Today's Visitor Records
            </a>

        <?php elseif ($role === 'director' || $role === 'destination_admin'): ?>

            <a href="messages.php">
                Messages
            </a>

            <a href="admin_notifications.php">
                Notifications
            </a>

            <a href="#liveDashboardAvailability">
                My Availability
            </a>

            <a href="#liveVisitorRecords">
                Visitor Records
            </a>

        <?php elseif ($role === 'super_admin'): ?>

            <a href="destinations.php">
                Manage Destinations
            </a>

            <a href="admin_management.php">Administrator Accounts</a>
            <a href="backup_records.php">
                Export Records
            </a>

            <a href="#liveVisitorRecords">
                Visitor Records
            </a>

        <?php endif; ?>

    </div>
</div>

<section id="liveDashboardSummary" class="dashboard-summary" aria-label="Visitor summary">
    <?php if ($role === 'receptionist'): ?>

        <article class="summary-card summary-card-blue">
            <span class="summary-label">Today's Active Visitors</span>
            <strong><?= number_format($totalVisitorsSummary) ?></strong>
            <small>Visitors still checked in today</small>
        </article>

        <article class="summary-card summary-card-orange">
            <span class="summary-label">Pending Check-ins</span>
            <strong><?= number_format(count($pendingCheckins)) ?></strong>
            <small>Awaiting verification and keycard issuance</small>
        </article>

    <?php else: ?>

        <article class="summary-card summary-card-blue">
            <span class="summary-label">Total Visitors</span>
            <strong><?= number_format($totalVisitorsSummary) ?></strong>
            <small>Within your authorised dashboard scope</small>
        </article>

        <article class="summary-card summary-card-green">
            <span class="summary-label">Checked In</span>
            <strong><?= number_format($checkedInSummary) ?></strong>
            <small>Currently on the premises</small>
        </article>

        <article class="summary-card summary-card-purple">
            <span class="summary-label">Checked Out</span>
            <strong><?= number_format($checkedOutSummary) ?></strong>
            <small>Completed visits</small>
        </article>

    <?php endif; ?>

</section>
<?php if (
    is_array($checkoutMessage) &&
    isset($checkoutMessage['text'])
): ?>
    <?php
    $messageType = ($checkoutMessage['type'] ?? '') === 'success'
        ? 'success'
        : 'error';

    $messageStyles = $messageType === 'success'
        ? 'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;'
        : 'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;';
    ?>
   <div
    id="checkoutNotification"
    class="flash-message"
    role="<?= $messageType === 'error' ? 'alert' : 'status' ?>"
    style="padding:12px 16px;margin:16px 0;border-radius:8px;<?= $messageStyles ?>"
>
        <?= htmlspecialchars(
            (string)$checkoutMessage['text'],
            ENT_QUOTES,
            'UTF-8'
        ) ?>
    </div>

<?php endif; ?>

<?php if (in_array($role, ['director', 'destination_admin'], true)): ?>
<section class="dashboard-feature-grid">
    <section id="liveDashboardNotifications" class="notification-panel" aria-labelledby="dashboardNotificationsTitle">
    <div class="notification-panel-header">
        <h2 id="dashboardNotificationsTitle">
            Notifications
            <?php if ($unreadNotificationCount > 0): ?>
                (<?= $unreadNotificationCount > 99
                    ? '99+'
                    : $unreadNotificationCount ?> unread)
            <?php endif; ?>
        </h2>

        <div class="notification-panel-actions">
        <button type="button" id="enablePushNotifications" class="notification-panel-link push-notification-button"
            data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            Enable push notifications
        </button>
        <a href="admin_notifications.php" class="notification-panel-link">View notification history</a>
        </div>
        <p id="pushNotificationStatus" role="status" aria-live="polite"></p>
    </div>

    <?php if ($notificationError): ?>

        <p role="alert">
            Unable to load notifications right now.
        </p>

    <?php elseif (count($notificationRows) > 0): ?>

        <?php foreach ($notificationRows as $notification): ?>

            <article class="notification-item <?= (int)$notification['is_read'] === 0 ? 'unread' : '' ?>">

                <h3>
                    <?= htmlspecialchars(
                        (string)($notification['title'] ?? ''),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </h2>

                <p>
                    <?= htmlspecialchars(
                        (string)($notification['message'] ?? ''),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </p>

                <small>
                    <?= (int)$notification['is_read'] === 0
                        ? 'Unread'
                        : 'Read' ?>

                    &middot;

                    <?= htmlspecialchars(
                        (string)($notification['created_at'] ?? ''),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </small>

            </article>

        <?php endforeach; ?>

    <?php else: ?>

        <p>No notifications yet.</p>

    <?php endif; ?>

</section>

<?php
$availabilityRole = $_SESSION['role'] ?? '';

$canManageAvailability = in_array(
    $availabilityRole,
    ['director', 'destination_admin'],
    true
);
?>

<?php if ($canManageAvailability): ?>

<?php
// Determine the correct destination for the administrator.
$availabilityDestinationId = ($availabilityRole === 'director')
    ? 1
    : (int)($_SESSION['destination_id'] ?? 0);

$availabilityUserId = (int)($_SESSION['user_id'] ?? 0);

$av = null;

if ($availabilityUserId > 0 && $availabilityDestinationId > 0) {

    $availabilitySql = "
        SELECT
            u.availability_status,
            u.status_message,
            d.name AS destination_name
        FROM users u
        INNER JOIN destinations d
            ON d.id = u.destination_id
        WHERE u.id = ?
          AND u.destination_id = ?
        LIMIT 1
    ";

    $stmt_av = $conn->prepare($availabilitySql);

    if ($stmt_av === false) {
        error_log(
            'Dashboard availability prepare failed: ' . $conn->error
        );

        http_response_code(500);
        exit('Unable to load availability settings. Please try again later.');
    }

    $stmt_av->bind_param(
        'ii',
        $availabilityUserId,
        $availabilityDestinationId
    );

    if (!$stmt_av->execute()) {
        error_log(
            'Dashboard availability query failed: ' . $stmt_av->error
        );

        $stmt_av->close();

        http_response_code(500);
        exit('Unable to load availability settings. Please try again later.');
    }

    $avResult = $stmt_av->get_result();
    $av = $avResult ? $avResult->fetch_assoc() : null;

    $stmt_av->close();
}


if ($av === null) {
    error_log(
        'Dashboard availability record missing for user ID: ' .
        $availabilityUserId
    );

    http_response_code(500);
    exit('Unable to load your availability settings. Please contact an administrator.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>
<div class="availability-card" id="liveDashboardAvailability">
        <h2>My Availability</h2>

    <p>
        Controls whether visitors can check in to
        <strong><?= htmlspecialchars($av['destination_name'] ?? 'your destination') ?></strong>.
    </p>

    <div class="availability-controls">
        <label class="sr-only" for="availabilityStatus">Availability status</label>
        <select id="availabilityStatus" aria-label="Availability status">
            <option value="available" <?= ($av['availability_status'] ?? 'available') === 'available' ? 'selected' : '' ?>>
                Available
            </option>
            <option value="busy" <?= ($av['availability_status'] ?? '') === 'busy' ? 'selected' : '' ?>>
                Busy
            </option>
            <option value="away" <?= ($av['availability_status'] ?? '') === 'away' ? 'selected' : '' ?>>
                Away
            </option>
            <option value="unavailable" <?= ($av['availability_status'] ?? '') === 'unavailable' ? 'selected' : '' ?>>
                Unavailable
            </option>
        </select>

        <input
            id="availabilityMessage"
            maxlength="255"
            value="<?= htmlspecialchars($av['status_message'] ?? '') ?>"
            placeholder="Optional message for visitors"
        >

<button
    type="button"
    id="saveAvailability"
    data-csrf="<?= htmlspecialchars(
        $_SESSION['csrf_token'],
        ENT_QUOTES,
        'UTF-8'
    ) ?>"
>
    Save Status
</button>
    </div>

    <div id="availabilityResult"></div>
</div>

<?php endif; ?>

</section>
<?php endif; ?>

<section class="dashboard-controls">
    <?php if ($_SESSION['role'] !== 'receptionist'): ?>
    <!-- Filter Bar -->
<div class="filter-bar">
      <a href="admin_dashboard.php?filter=all&amp;filter_destination=<?= urlencode($filter_destination) ?>&amp;rows_per_page=<?= $rows_per_page ?>"
     class="<?= $filter === 'all' ? 'active' : '' ?>">All</a>

  <a href="admin_dashboard.php?filter=checked_in&amp;filter_destination=<?= urlencode($filter_destination) ?>&amp;rows_per_page=<?= $rows_per_page ?>"
     class="<?= $filter === 'checked_in' ? 'active' : '' ?>">Checked In</a>

  <a href="admin_dashboard.php?filter=checked_out&amp;filter_destination=<?= urlencode($filter_destination) ?>&amp;rows_per_page=<?= $rows_per_page ?>"
     class="<?= $filter === 'checked_out' ? 'active' : '' ?>">Checked Out</a>
</div>
<?php endif; ?>


<?php if ($role === 'receptionist'): ?>
<section class="dashboard-section pending-section" id="livePendingCheckins">
    <div class="section-heading pending-heading">
        <div>
            <h2>Pending Check-ins</h2>
            <p>Review new visitor registrations and issue an available keycard.</p>
        </div>

        <span class="pending-count">
            <?= number_format(count($pendingCheckins)) ?>
            <?= count($pendingCheckins) === 1 ? 'visitor waiting' : 'visitors waiting' ?>
        </span>
    </div>

    <?php if (count($pendingCheckins) > 0): ?>
        <div class="table-container">
            <table class="visitor-table pending-table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Full Name</th>
                        <th>Phone</th>
                        <th>Purpose</th>
                        <th>Destination</th>
                        <th>Visitor Type</th>
                        <th>Registered At</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($pendingCheckins as $pending): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($pending['checkin_reference'] ?? '') ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($pending['fullname']) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($pending['phone_number']) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(previewText($pending['purpose'], 12)) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($pending['destination'] ?? 'Unknown') ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(ucfirst($pending['visitor_type'])) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($pending['registered_at'] ?? '') ?>
                            </td>

                            <td class="pending-action-cell">
                                <a
                                    class="pending-action"
                                    href="issue_keycard.php?id=<?= (int)$pending['id'] ?>"
                                >
                                    Verify &amp; Issue Keycard
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php else: ?>
        <div class="pending-empty-state">
            <span class="pending-empty-icon">&#10003;</span>
            <strong>All caught up!</strong>
            <p>There are no pending visitor registrations right now.</p>
        </div>
    <?php endif; ?>

</section>
<?php endif; ?>

<form method="GET" action="admin_dashboard.php" class="admin-filters">

    <input type="hidden" name="filter"
           value="<?= htmlspecialchars($filter) ?>">

<?php if (($_SESSION['role'] ?? '') === 'super_admin'): ?>

        <label for="filter_destination"><strong>Destination:</strong></label>

        <select name="filter_destination" id="filter_destination"
                onchange="this.form.submit()">
            <option value="">All Destinations</option>

            <?php foreach ($destinationOptions as $dest): ?>
                <option value="<?= (int)$dest['id'] ?>"
                    <?= (string)$filter_destination === (string)$dest['id']
                        ? 'selected' : '' ?>>
                    <?= htmlspecialchars($dest['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>

    <?php endif; ?>

    <label for="rows_per_page"><strong>Rows per page:</strong></label>

    <select name="rows_per_page" id="rows_per_page"
            onchange="this.form.submit()">
        <?php foreach ([10, 25, 50, 100] as $opt): ?>
            <option value="<?= $opt ?>"
                <?= $rows_per_page == $opt ? 'selected' : '' ?>>
                <?= $opt ?>
            </option>
        <?php endforeach; ?>
    </select>

</form>

</section>

<section class="dashboard-section dashboard-records" id="liveVisitorRecords">
    <div class="section-heading">
        <div>
            <h2>Visitor Records</h2>
            <p>View and manage visitor activity within your permitted access.</p>
        </div>

        <span class="record-count">
            <?= number_format($total_rows) ?> records
        </span>
    </div>

<?php if (count($paginated_data) > 0): ?>
    <div class="table-container">
      <table class="visitor-table">
        <thead>
          <tr>
            <th>Full Name</th>
            <th>Faculty/Organization</th>
            <th>Phone</th>
            <th>Purpose</th>
            <th>Destination</th>
            <th>Visitor Type</th>
            <th>Visitor Status</th>
            <th>Time In</th>
            <th>Keycard</th>
            <th>Time Out</th>
            <?php if ($_SESSION['role'] === 'receptionist'): ?>
            <th>Action</th>
            <?php endif; ?>

          </tr>
        </thead>
        <tbody>
          <?php foreach ($paginated_data as $row): ?>
            <tr>
              <td><?= htmlspecialchars($row['fullname']) ?></td>
              <td><?= htmlspecialchars($row['faculty_organization']) ?></td>
              <td><?= htmlspecialchars($row['phone_number']) ?></td>
              <td>
                <div class="tooltip">
                  <?= htmlspecialchars(previewText($row['purpose'], 12)) ?>
                  <span class="tooltiptext"><?= htmlspecialchars($row['purpose']) ?></span>
                </div>
              </td>
              <td><?= htmlspecialchars($row['destination']) ?></td>
              <td><?= htmlspecialchars(ucfirst($row['visitor_type'])) ?></td>
              <td>
<?php if ((int)$row['is_alternate'] === 1): ?>

    <span class="alt-marker">Message</span>

<?php elseif (
    $row['checkin_status'] === 'checked_out'
    || (
        $row['time_out'] !== null
        && $row['time_out'] !== ''
        && $row['time_out'] !== '0000-00-00 00:00:00'
    )
): ?>

<span class="normal-marker status-checked-out">Checked Out</span>
<?php elseif ($row['checkin_status'] === 'checked_in'): ?>

<span class="normal-marker status-checked-in">Checked In</span>
<?php elseif ($row['checkin_status'] === null): ?>

<span class="status-legacy">Legacy Record</span>
<?php else: ?>

    <span>Status Unavailable</span>

<?php endif; ?>

</td>

              <td><?= htmlspecialchars($row['time_in']) ?></td>
              <td style="font-weight: bold; text-align: center;">
<?= ($row['keycard'] !== null && $row['keycard'] !== '')
    ? htmlspecialchars(str_pad((string)$row['keycard'], 6, '0', STR_PAD_LEFT))
    : '—' ?>
              </td>
              <td><?= ($row['time_out'] && $row['time_out'] !== '0000-00-00 00:00:00') ? htmlspecialchars($row['time_out']) : '—' ?></td>
              
            <?php if ($_SESSION['role'] === 'receptionist'): ?>
              <td>
<?php if (
    (int)$row['is_alternate'] !== 1
    && $row['checkin_status'] === 'checked_in'
    && (
        $row['time_out'] === null
        || $row['time_out'] === ''
        || $row['time_out'] === '0000-00-00 00:00:00'
    )
): ?>
<form method="POST" action="checkout.php" style="margin:0;">
    <input
        type="hidden"
        name="visitor_id"
        value="<?= (int)$row['id'] ?>"
    >
    <input
        type="hidden"
        name="csrf_token"
        value="<?= htmlspecialchars(
            $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32)),
            ENT_QUOTES,
            'UTF-8'
        ) ?>"
    >
    <button type="submit" class="checkout-btn">CHECK OUT</button>
</form>

 <?php else: ?>
    &mdash;
<?php endif; ?>
              </td>
            <?php endif; ?>

            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>

      <!-- Pagination -->
      <div class="pagination">
        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
          <a href="?filter=<?= urlencode($filter) ?>&filter_destination=<?= urlencode($filter_destination) ?>&rows_per_page=<?= $rows_per_page ?>&page=<?= $i ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
        <?php endfor; ?>
      </div>
    </div>
    <?php else: ?>
        <div class="admin-empty-state">
            No visitor records are available for this view.
        </div>
    <?php endif; ?>

</section>

    </main>
  </div>



<script>
document.addEventListener('submit', function (event) {
    const form = event.target;

    if (
        !form.matches ||
        !form.matches('form[action="checkout.php"]')
    ) {
        return;
    }

    const button = form.querySelector('.checkout-btn');

    if (!button || button.disabled) {
        return;
    }

    button.disabled = true;
    button.textContent = 'CHECKING OUT...';
    button.setAttribute('aria-busy', 'true');
});

document.addEventListener('DOMContentLoaded', function () {
    const notification = document.getElementById('checkoutNotification');

    if (!notification) {
        return;
    }

    // Keep error messages visible.
    if (notification.getAttribute('role') === 'alert') {
        return;
    }

    // Automatically fade out successful notifications after 5 seconds.
    setTimeout(function () {
        notification.style.transition = 'opacity 0.5s ease';
        notification.style.opacity = '0';

        setTimeout(function () {
            notification.remove();
        }, 500);
    }, 5000);
});
</script>
<script>

document.addEventListener('DOMContentLoaded', function () {
    const refreshInterval = 10000;

    const liveText = document.getElementById('dashboardLiveText');
    const lastUpdated = document.getElementById('dashboardLastUpdated');

    const sections = [
        'liveDashboardSummary',
        'liveDashboardNotifications',
        'livePendingCheckins',
        'liveVisitorRecords'
    ];

    let isRefreshing = false;
    let availabilityChanged = false;

    function updateStatus(message, connected) {
        if (liveText) {
            liveText.textContent = message;
        }

        const dot = document.querySelector('.live-status-dot');

        if (dot) {
            dot.classList.toggle('is-disconnected', !connected);
        }
    }

    function updateTimestamp() {
        if (lastUpdated) {
            lastUpdated.textContent =
                new Date().toLocaleTimeString();
        }
    }

    function updateBadge(id, sourceDocument) {
        const currentBadge = document.getElementById(id);
        const updatedBadge = sourceDocument.getElementById(id);

        if (!currentBadge || !updatedBadge) {
            return;
        }

        currentBadge.textContent = updatedBadge.textContent.trim();
        currentBadge.hidden = updatedBadge.hidden;
    }

    // Keep availability saving functional even after HTML updates.
    document.addEventListener('input', function (event) {
        if (
            event.target.closest &&
            event.target.closest('#liveDashboardAvailability')
        ) {
            availabilityChanged = true;
        }
    });

    document.addEventListener('change', function (event) {
        if (
            event.target.closest &&
            event.target.closest('#liveDashboardAvailability')
        ) {
            availabilityChanged = true;
        }
    });

    document.addEventListener('click', async function (event) {
        const button = event.target.closest('#saveAvailability');

        if (!button) {
            return;
        }

        const card = button.closest('#liveDashboardAvailability');

        if (!card) {
            return;
        }

        const result = card.querySelector('#availabilityResult');
        const status = card.querySelector('#availabilityStatus');
        const message = card.querySelector('#availabilityMessage');

        if (!result || !status || !message) {
            return;
        }

        button.disabled = true;
        result.textContent = 'Saving availability...';
        result.setAttribute('role', 'status');
        result.setAttribute('aria-live', 'polite');

        const payload = new URLSearchParams({
            csrf_token: button.dataset.csrf || '',
            status: status.value,
            message: message.value
        });

        try {
            const response = await fetch('update_availability.php', {
                method: 'POST',
                headers: {
                    'Content-Type':
                        'application/x-www-form-urlencoded'
                },
                body: payload
            });

            const responseText = await response.text();
            const contentType = response.headers.get('content-type') || '';

            let data;

            try {
                data = JSON.parse(responseText);
            } catch (parseError) {
                // Keep the raw response in the browser console for diagnosis.
                // Do not display server HTML or PHP paths in the page.
                console.error('Availability endpoint returned a non-JSON response.', {
                    httpStatus: response.status,
                    contentType: contentType,
                    responseBody: responseText.slice(0, 1200)
                });

                throw new Error(
                    'Availability request failed (HTTP ' + response.status +
                    ', ' + (contentType || 'unknown response type') +
                    '). Open the browser Console (F12) and check the ' +
                    '“Availability endpoint returned a non-JSON response” entry.'
                );
            }

            if (!response.ok || !data.success) {
                throw new Error(
                    data.error || 'Unable to update availability.'
                );
            }

result.textContent = 'Availability updated.';
availabilityChanged = false;

button.disabled = false;

// Refresh the displayed status after a successful save.
refreshDashboard();

        } catch (error) {
            result.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });

    async function refreshDashboard() {
        if (isRefreshing || document.hidden) {
            return;
        }

        isRefreshing = true;
        updateStatus('Updating dashboard...', true);

        try {
            const response = await fetch(window.location.href, {
                method: 'GET',
                cache: 'no-store',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            if (!response.ok) {
                throw new Error('Dashboard refresh failed.');
            }

            const html = await response.text();

            const parser = new DOMParser();

            const updatedDocument = parser.parseFromString(
                html,
                'text/html'
            );

            // Do not treat a login page or unexpected response as success.
const missingSection = sections.some(function (id) {
    const current = document.getElementById(id);

    return current && !updatedDocument.getElementById(id);
});

            if (missingSection) {
                throw new Error('Unexpected dashboard response.');
            }

            // Refresh the main dashboard sections.
            sections.forEach(function (id) {
                const current = document.getElementById(id);
                const updated = updatedDocument.getElementById(id);

                if (current && updated) {
                    current.innerHTML = updated.innerHTML;
                }
            });

            const pushButton = document.getElementById('enablePushNotifications');
            if (pushButton && window.refreshVisitorPushButton) {
                window.refreshVisitorPushButton(pushButton);
            }

            // Refresh sidebar unread counters.
            updateBadge('messageUnreadBadge', updatedDocument);
            updateBadge('notificationUnreadBadge', updatedDocument);

            // Refresh availability only when it is safe to do so.
            const currentAvailability = document.getElementById(
                'liveDashboardAvailability'
            );

            const updatedAvailability = updatedDocument.getElementById(
                'liveDashboardAvailability'
            );

            if (
                currentAvailability &&
                updatedAvailability &&
                !availabilityChanged &&
                !currentAvailability.contains(document.activeElement)
            ) {
                currentAvailability.innerHTML =
                    updatedAvailability.innerHTML;
            }

            updateTimestamp();
            updateStatus('Live updates connected', true);

        } catch (error) {
            updateStatus('Connection lost — retrying...', false);

        } finally {
            isRefreshing = false;
        }
    }

    // Refresh immediately when the user returns to the dashboard tab.
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refreshDashboard();
        }
    });

    // Refresh every 10 seconds.
    window.setInterval(refreshDashboard, refreshInterval);
});

</script>
<script>
(function () {
  function decodeBase64Url(value) {
    const padding = '='.repeat((4 - value.length % 4) % 4);
    const base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = window.atob(base64);
    const output = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) output[i] = raw.charCodeAt(i);
    return output;
  }

  async function sendSubscription(action, subscription, csrfToken) {
    const response = await fetch('push_subscriptions.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken
      },
      body: JSON.stringify({
        action: action,
        endpoint: subscription ? subscription.endpoint : undefined,
        subscription: subscription ? subscription.toJSON() : undefined
      })
    });
    const result = await response.json();
    if (!response.ok || !result.success) {
      throw new Error(result.error || 'Could not update push notification settings.');
    }
    return result;
  }

  async function refreshPushButton(button) {
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
      button.disabled = true;
      button.textContent = 'Push notifications unavailable';
      return;
    }
    try {
      const registration = await navigator.serviceWorker.register('/service-worker.js');
      const subscription = await registration.pushManager.getSubscription();
      button.textContent = subscription ? 'Disable push notifications' : 'Enable push notifications';
      button.dataset.subscribed = subscription ? '1' : '0';
    } catch (error) {
      button.disabled = true;
      button.textContent = 'Push setup unavailable';
    }
  }

  window.refreshVisitorPushButton = refreshPushButton;

  document.addEventListener('DOMContentLoaded', function () {
    const button = document.getElementById('enablePushNotifications');
    if (button) refreshPushButton(button);
  });

  document.addEventListener('click', async function (event) {
    const button = event.target.closest('#enablePushNotifications');
    if (!button || button.disabled) return;
    const status = document.getElementById('pushNotificationStatus');
    const csrfToken = button.dataset.csrf || '';
    button.disabled = true;

    try {
      const registration = await navigator.serviceWorker.register('/service-worker.js');
      let subscription = await registration.pushManager.getSubscription();

      if (subscription) {
        await sendSubscription('unsubscribe', subscription, csrfToken);
        await subscription.unsubscribe();
        button.textContent = 'Enable push notifications';
        button.dataset.subscribed = '0';
        if (status) status.textContent = 'Push notifications disabled for this browser.';
      } else {
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') throw new Error('Allow notifications in your browser to receive visitor arrival alerts.');

        const keyResponse = await fetch('push_public_key.php', { credentials: 'same-origin', cache: 'no-store' });
        const keyData = await keyResponse.json();
        if (!keyResponse.ok || !keyData.publicKey) throw new Error(keyData.error || 'Push notifications are not configured.');

        subscription = await registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: decodeBase64Url(keyData.publicKey)
        });
        await sendSubscription('subscribe', subscription, csrfToken);
        button.textContent = 'Disable push notifications';
        button.dataset.subscribed = '1';
        if (status) status.textContent = 'Push notifications enabled. You will be alerted after the receptionist checks in a visitor.';
      }
    } catch (error) {
      if (status) status.textContent = error.message || 'Could not update push notifications.';
    } finally {
      button.disabled = false;
    }
  });
})();
</script>
</body>
</html>