<?php
/**
 * Retain audit and administrator session history for three months.
 * Run from the command line through a scheduled task.
 * This script never deletes visitor, keycard, notification, or user records.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/db.php';

try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Could not start audit retention cleanup.');
    }

    // Close stale session records even if the audit page has not been opened.
    $expired = $conn->query(
        "UPDATE admin_sessions
         SET end_reason = 'expired', logout_at = last_seen_at
         WHERE end_reason = 'active'
           AND last_seen_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
    );
    if (!$expired) {
        throw new RuntimeException('Could not expire stale administrator sessions: ' . $conn->error);
    }

    $audit = $conn->query(
        'DELETE FROM audit_logs
         WHERE created_at < DATE_SUB(NOW(), INTERVAL 3 MONTH)
         LIMIT 5000'
    );
    if (!$audit) {
        throw new RuntimeException('Could not clean old audit logs: ' . $conn->error);
    }
    $auditDeleted = $conn->affected_rows;

    $sessions = $conn->query(
        'DELETE FROM admin_sessions
         WHERE login_at < DATE_SUB(NOW(), INTERVAL 3 MONTH)
           AND end_reason <> "active"
         LIMIT 5000'
    );
    if (!$sessions) {
        throw new RuntimeException('Could not clean old session logs: ' . $conn->error);
    }
    $sessionsDeleted = $conn->affected_rows;

    if (!$conn->commit()) {
        throw new RuntimeException('Could not commit audit retention cleanup.');
    }

    echo 'Audit rows removed: ' . $auditDeleted . PHP_EOL;
    echo 'Session rows removed: ' . $sessionsDeleted . PHP_EOL;
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Audit retention cleanup failed: ' . $e->getMessage());
    fwrite(STDERR, "Audit retention cleanup failed. See server logs.\n");
    exit(1);
}
