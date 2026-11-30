<?php
/**
 * Append-only administrator audit and session helpers.
 * The caller must load db.php before calling these functions.
 */

function auditRequestIp(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)
        ? $ip
        : 'unknown';
}

function auditRequestAgent(): string
{
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return is_string($agent) ? substr($agent, 0, 255) : '';
}

function writeAuditLog(
    mysqli $conn,
    string $action,
    string $description,
    ?string $entityType = null,
    ?int $entityId = null,
    $oldValues = null,
    $newValues = null,
    string $outcome = 'success'
): bool {
    $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $username = (string)($_SESSION['username'] ?? 'system');
    $role = (string)($_SESSION['role'] ?? 'system');
    $oldJson = $oldValues === null ? null : json_encode($oldValues, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $newJson = $newValues === null ? null : json_encode($newValues, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($oldJson === false || $newJson === false) {
        error_log('Audit log JSON encoding failed.');
        return false;
    }

    $stmt = $conn->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, actor_username, actor_role, action, entity_type,
          entity_id, description, old_values, new_values, outcome, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        error_log('Audit log prepare failed: ' . $conn->error);
        return false;
    }

    $ip = auditRequestIp();
    $agent = auditRequestAgent();
    $stmt->bind_param(
        'issssissssss',
        $userId,
        $username,
        $role,
        $action,
        $entityType,
        $entityId,
        $description,
        $oldJson,
        $newJson,
        $outcome,
        $ip,
        $agent
    );
    $ok = $stmt->execute();
    if (!$ok) {
        error_log('Audit log insert failed: ' . $stmt->error);
    }
    $stmt->close();
    return $ok;
}

function createAdminSessionRecord(mysqli $conn, array $user): ?int
{
    $userId = (int)($user['id'] ?? 0);
    if ($userId < 1) {
        return null;
    }

    // A new login replaces any prior session for this administrator.
    $replace = $conn->prepare(
        "UPDATE admin_sessions
         SET end_reason = 'replaced', logout_at = NOW()
         WHERE user_id = ? AND end_reason = 'active'"
    );
    if (!$replace) {
        error_log('Could not prepare prior-session closure.');
        return null;
    }
    $replace->bind_param('i', $userId);
    if (!$replace->execute()) {
        error_log('Could not close prior administrator session.');
        $replace->close();
        return null;
    }
    $replace->close();

    $username = (string)$user['username'];
    $role = (string)$user['role'];
    $ip = auditRequestIp();
    $agent = auditRequestAgent();

    $stmt = $conn->prepare(
        "INSERT INTO admin_sessions (user_id, username, role, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        error_log('Could not prepare administrator session insert.');
        return null;
    }
    $stmt->bind_param('issss', $userId, $username, $role, $ip, $agent);
    if (!$stmt->execute()) {
        error_log('Could not insert administrator session: ' . $stmt->error);
        $stmt->close();
        return null;
    }
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

function touchAdminSession(mysqli $conn): void
{
    $sessionId = (int)($_SESSION['admin_session_id'] ?? 0);
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($sessionId < 1 || $userId < 1) {
        return;
    }

    $stmt = $conn->prepare(
        "UPDATE admin_sessions
         SET last_seen_at = NOW()
         WHERE id = ? AND user_id = ? AND end_reason = 'active'"
    );
    if (!$stmt) {
        error_log('Could not prepare administrator session activity update.');
        return;
    }
    $stmt->bind_param('ii', $sessionId, $userId);
    if (!$stmt->execute()) {
        error_log('Could not update administrator session activity.');
    }
    $stmt->close();
}

function closeAdminSession(mysqli $conn, string $reason = 'logout'): void
{
    if (!in_array($reason, ['logout', 'replaced', 'expired'], true)) {
        $reason = 'logout';
    }
    $sessionId = (int)($_SESSION['admin_session_id'] ?? 0);
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($sessionId < 1 || $userId < 1) {
        return;
    }
    $stmt = $conn->prepare(
        'UPDATE admin_sessions
         SET end_reason = ?, logout_at = NOW(), last_seen_at = NOW()
         WHERE id = ? AND user_id = ? AND end_reason = "active"'
    );
    if (!$stmt) {
        error_log('Could not prepare administrator session closure.');
        return;
    }
    $stmt->bind_param('sii', $reason, $sessionId, $userId);
    if (!$stmt->execute()) {
        error_log('Could not close administrator session.');
    }
    $stmt->close();
}
