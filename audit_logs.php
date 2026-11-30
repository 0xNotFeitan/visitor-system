<?php
require_once 'admin_auth.php';

$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['super_admin', 'director'], true)) {
    http_response_code(403);
    exit('You are not authorised to view audit and session logs.');
}
require_once 'audit_logger.php';

// Mark sessions idle for longer than the configured 30-minute session
// lifetime as expired when the log is viewed.
if (!$conn->query(
    "UPDATE admin_sessions
     SET end_reason = 'expired', logout_at = last_seen_at
     WHERE end_reason = 'active'
       AND last_seen_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
)) {
    error_log('Could not expire stale administrator sessions.');
}

$viewInput = $_GET['view'] ?? 'activity';
$view = is_string($viewInput) && in_array($viewInput, ['activity', 'sessions'], true)
    ? $viewInput : 'activity';
$pageInput = $_GET['page'] ?? '1';
$pageValue = is_string($pageInput) ? filter_var($pageInput, FILTER_VALIDATE_INT) : false;
$page = $pageValue !== false && $pageValue > 0 ? $pageValue : 1;
$perPage = 25;
$offset = ($page - 1) * $perPage;

$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput) ? trim($searchInput) : '';
$searchLike = '%' . $search . '%';

if ($view === 'sessions') {
    $countStmt = $conn->prepare(
        'SELECT COUNT(*) AS total
         FROM admin_sessions
         WHERE username LIKE ? OR role LIKE ? OR end_reason LIKE ? OR ip_address LIKE ?'
    );
    if (!$countStmt) {
        http_response_code(500);
        exit('Unable to load session logs.');
    }
    $countStmt->bind_param('ssss', $searchLike, $searchLike, $searchLike, $searchLike);
    $countStmt->execute();
    $total = (int)$countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();

    $stmt = $conn->prepare(
        'SELECT id, username, role, login_at, last_seen_at, logout_at,
                end_reason, ip_address, user_agent
         FROM admin_sessions
         WHERE username LIKE ? OR role LIKE ? OR end_reason LIKE ? OR ip_address LIKE ?
         ORDER BY login_at DESC
         LIMIT ? OFFSET ?'
    );
    if (!$stmt) {
        http_response_code(500);
        exit('Unable to load session logs.');
    }
    $stmt->bind_param('ssssii', $searchLike, $searchLike, $searchLike, $searchLike, $perPage, $offset);
} else {
    $countStmt = $conn->prepare(
        "SELECT COUNT(*) AS total
         FROM (
             SELECT actor_username AS username, actor_role AS role, action,
                    description, ip_address
             FROM audit_logs
             UNION ALL
             SELECT COALESCE(u.username, 'Deleted administrator') AS username,
                    COALESCE(u.role, 'unknown') AS role,
                    'availability_changed' AS action,
                    CONCAT('Availability changed from ', a.old_status, ' to ',
                           a.new_status, '. ', COALESCE(a.status_message, '')) AS description,
                    a.ip_address
             FROM admin_availability_log a
             LEFT JOIN users u ON u.id = a.user_id
         ) activity
         WHERE username LIKE ? OR role LIKE ? OR action LIKE ?
            OR description LIKE ? OR ip_address LIKE ?"
    );
    if (!$countStmt) {
        http_response_code(500);
        exit('Unable to load audit logs.');
    }
    $countStmt->bind_param('sssss', $searchLike, $searchLike, $searchLike, $searchLike, $searchLike);
    $countStmt->execute();
    $total = (int)$countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();

    $stmt = $conn->prepare(
        "SELECT id, username, role, action, entity_type, entity_id,
                description, outcome, ip_address, user_agent, created_at
         FROM (
             SELECT id, actor_username AS username, actor_role AS role, action,
                    entity_type, entity_id, description, outcome, ip_address,
                    user_agent, created_at
             FROM audit_logs
             UNION ALL
             SELECT a.id, COALESCE(u.username, 'Deleted administrator') AS username,
                    COALESCE(u.role, 'unknown') AS role,
                    'availability_changed' AS action,
                    'administrator' AS entity_type, a.user_id AS entity_id,
                    CONCAT('Availability changed from ', a.old_status, ' to ',
                           a.new_status, '. ', COALESCE(a.status_message, '')) AS description,
                    'success' AS outcome, a.ip_address, a.user_agent, a.created_at
             FROM admin_availability_log a
             LEFT JOIN users u ON u.id = a.user_id
         ) activity
         WHERE username LIKE ? OR role LIKE ? OR action LIKE ?
            OR description LIKE ? OR ip_address LIKE ?
         ORDER BY created_at DESC
         LIMIT ? OFFSET ?"
    );
    if (!$stmt) {
        http_response_code(500);
        exit('Unable to load audit logs.');
    }
    $stmt->bind_param('sssssii', $searchLike, $searchLike, $searchLike, $searchLike, $searchLike, $perPage, $offset);
}
if (!$stmt->execute()) {
    error_log('Audit/session log query failed: ' . $stmt->error);
    $stmt->close();
    http_response_code(500);
    exit('Unable to load logs. Please try again.');
}
$rows = $stmt->get_result();
$totalPages = max(1, (int)ceil($total / $perPage));
$page = min($page, $totalPages);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Audit &amp; Session Logs</title>
<style>
body{font-family:Arial,sans-serif;background:#f5f7fb;color:#202938;margin:0;padding:24px}
.wrap{max-width:1200px;margin:auto;background:#fff;padding:24px;border-radius:12px}
h1{margin-top:0}.tabs{display:flex;gap:12px;margin:18px 0}
.tabs a,.back{padding:9px 13px;border-radius:7px;background:#edf1f7;color:#17365d;text-decoration:none}
.tabs a.active{background:#17365d;color:#fff}
form{display:flex;gap:8px;margin:16px 0}input,button{padding:9px;border:1px solid #cbd3df;border-radius:6px}
button{background:#17365d;color:white;cursor:pointer}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:10px;border-bottom:1px solid #e5e9f0;vertical-align:top}
th{background:#f0f3f8}.muted{color:#687386;font-size:12px}
.pager{display:flex;justify-content:space-between;margin-top:18px}
</style>
</head>
<body>
<div class="wrap">
<a class="back" href="admin_dashboard.php">← Dashboard</a>
<h1>Audit &amp; Session Logs</h1>
<p class="muted">Administrative activity and sign-in history. Records are read-only on this page.</p>
<nav class="tabs">
<a class="<?= $view === 'activity' ? 'active' : '' ?>" href="?view=activity">Audit Activity</a>
<a class="<?= $view === 'sessions' ? 'active' : '' ?>" href="?view=sessions">Login Sessions</a>
</nav>
<form method="get">
<input type="hidden" name="view" value="<?= htmlspecialchars($view, ENT_QUOTES, 'UTF-8') ?>">
<input type="search" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search username, action, IP...">
<button type="submit">Search</button>
</form>
<div class="table-wrap">
<table>
<thead>
<?php if ($view === 'sessions'): ?>
<tr><th>Administrator</th><th>Role</th><th>Login</th><th>Last activity</th><th>Ended</th><th>Session status</th><th>IP / Browser</th></tr>
<?php else: ?>
<tr><th>Time</th><th>Administrator</th><th>Action</th><th>Description</th><th>Result</th><th>IP / Browser</th></tr>
<?php endif; ?>
</thead>
<tbody>
<?php if ($rows->num_rows === 0): ?>
<tr><td colspan="7">No records found.</td></tr>
<?php else: while ($row = $rows->fetch_assoc()): ?>
<tr>
<?php if ($view === 'sessions'): ?>
<td><?= htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['role'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['login_at'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['last_seen_at'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['logout_at'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['end_reason'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['ip_address'] ?? '', ENT_QUOTES, 'UTF-8') ?><div class="muted"><?= htmlspecialchars($row['user_agent'] ?? '', ENT_QUOTES, 'UTF-8') ?></div></td>
<?php else: ?>
<td><?= htmlspecialchars($row['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8') ?><div class="muted"><?= htmlspecialchars($row['role'], ENT_QUOTES, 'UTF-8') ?></div></td>
<td><?= htmlspecialchars($row['action'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['description'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['outcome'], ENT_QUOTES, 'UTF-8') ?></td>
<td><?= htmlspecialchars($row['ip_address'] ?? '', ENT_QUOTES, 'UTF-8') ?><div class="muted"><?= htmlspecialchars($row['user_agent'] ?? '', ENT_QUOTES, 'UTF-8') ?></div></td>
<?php endif; ?>
</tr>
<?php endwhile; endif; ?>
</tbody>
</table>
</div>
<div class="pager">
<span><?= $total ?> record(s) · Page <?= $page ?> of <?= $totalPages ?></span>
<span>
<?php if ($page > 1): ?><a href="?view=<?= $view ?>&q=<?= urlencode($search) ?>&page=<?= $page-1 ?>">Previous</a><?php endif; ?>
<?php if ($page < $totalPages): ?><a href="?view=<?= $view ?>&q=<?= urlencode($search) ?>&page=<?= $page+1 ?>">Next</a><?php endif; ?>
</span>
</div>
</div>
</body>
</html>
<?php $stmt->close(); ?>
