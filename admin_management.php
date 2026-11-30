<?php
require_once __DIR__ . '/admin_auth.php';

if (($_SESSION['role'] ?? '') !== 'super_admin') {
    http_response_code(403);
    exit('Only the Super Admin can manage administrator accounts.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$messages = $_SESSION['account_messages'] ?? ['success' => [], 'error' => []];
unset($_SESSION['account_messages']);

function accountMessage(string $type, string $message): void {
    global $messages;
    $messages[$type][] = $message;
}

function accountDestinationIsValid(mysqli $conn, int $destinationId, string $role): bool {
    if ($role === 'receptionist') {
        return $destinationId === 0;
    }
    if ($role === 'director') {
        return $destinationId === 1;
    }
    if ($role !== 'destination_admin' || $destinationId <= 1) {
        return false;
    }
    $stmt = $conn->prepare('SELECT id FROM destinations WHERE id = ? LIMIT 1');
    if (!$stmt) return false;
    $stmt->bind_param('i', $destinationId);
    $ok = $stmt->execute();
    $stmt->store_result();
    $valid = $ok && $stmt->num_rows === 1;
    $stmt->close();
    return $valid;
}

function generateTemporaryPassword(): string {
    return bin2hex(random_bytes(12));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        accountMessage('error', 'Your security token expired. Refresh and try again.');
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'create_admin') {
            $username = trim((string)($_POST['username'] ?? ''));
            $role = $_POST['role'] ?? '';
            $destinationId = filter_var($_POST['destination_id'] ?? '0', FILTER_VALIDATE_INT);
            $destinationId = $destinationId === false ? -1 : (int)$destinationId;

            if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
                accountMessage('error', 'Username must be 3–50 characters using letters, numbers, dots, underscores, or hyphens.');
            } elseif (!in_array($role, ['director', 'receptionist', 'destination_admin'], true)) {
                accountMessage('error', 'Choose a valid administrator role.');
            } elseif (!accountDestinationIsValid($conn, $destinationId, $role)) {
                accountMessage('error', 'The selected destination does not match the administrator role. Director accounts belong to Director’s Office; Receptionists have no destination; Destination Admins must be assigned to another destination.');
            } else {
                try {
                    $temporaryPassword = generateTemporaryPassword();
                    $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
                    if (!is_string($passwordHash)) throw new RuntimeException('Password hashing failed.');
                    if ($role === 'receptionist') {
                        $insert = $conn->prepare(
                            "INSERT INTO users (username, password, role, destination_id, must_change_password)
                             VALUES (?, ?, 'receptionist', NULL, 1)"
                        );
                        if (!$insert) throw new RuntimeException($conn->error);
                        $insert->bind_param('ss', $username, $passwordHash);
                    } else {
                        $insert = $conn->prepare(
                            'INSERT INTO users (username, password, role, destination_id, must_change_password)
                             VALUES (?, ?, ?, ?, 1)'
                        );
                        if (!$insert) throw new RuntimeException($conn->error);
                        $insert->bind_param('sssi', $username, $passwordHash, $role, $destinationId);
                    }
                    if (!$insert->execute()) {
                        $duplicate = $insert->errno === 1062;
                        $insert->close();
                        if ($duplicate) throw new DomainException('That username is already in use.');
                        throw new RuntimeException($conn->error);
                    }
                    $createdUserId = (int)$conn->insert_id;
                    $insert->close();
                    if (!writeAuditLog(
                        $conn,
                        'administrator_created',
                        'Created administrator account ' . $username . '.',
                        'administrator',
                        $createdUserId,
                        null,
                        ['username' => $username, 'role' => $role, 'destination_id' => $destinationId]
                    )) {
                        error_log('Administrator account created but audit record could not be saved.');
                    }
                    $_SESSION['account_credentials'] = [
                        'username' => $username,
                        'password' => $temporaryPassword,
                        'role' => $role
                    ];
                    accountMessage('success', 'Administrator account created. Copy the temporary password below; the new administrator must change it at first sign-in.');
                } catch (DomainException $e) {
                    accountMessage('error', $e->getMessage());
                } catch (Throwable $e) {
                    error_log('Administrator creation failed: ' . $e->getMessage());
                    accountMessage('error', 'Unable to create the administrator account. Check the username and try again.');
                }
            }
        } elseif ($action === 'update_assignment') {
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $role = $_POST['role'] ?? '';
            $destinationId = filter_var($_POST['destination_id'] ?? '0', FILTER_VALIDATE_INT);
            $destinationId = $destinationId === false ? -1 : (int)$destinationId;
            if (!$userId || $userId < 1 || $userId === (int)$_SESSION['user_id']) {
                accountMessage('error', 'You cannot change your own account assignment here.');
            } elseif (!in_array($role, ['director', 'receptionist', 'destination_admin'], true) ||
                !accountDestinationIsValid($conn, $destinationId, $role)) {
                accountMessage('error', 'Choose a valid role and matching destination.');
            } else {
                $check = $conn->prepare('SELECT id, role FROM users WHERE id = ? LIMIT 1');
                if (!$check) {
                    accountMessage('error', 'Unable to verify that account.');
                } else {
                    $check->bind_param('i', $userId);
                    $check->execute();
                    $existing = $check->get_result()->fetch_assoc();
                    $check->close();
                    if (!$existing || $existing['role'] === 'super_admin') {
                        accountMessage('error', 'That account cannot be reassigned here.');
                    } else {
                        if ($role === 'receptionist') {
                            $update = $conn->prepare(
                                "UPDATE users
                                 SET role = 'receptionist', destination_id = NULL, active_session_token = NULL
                                 WHERE id = ? AND role <> 'super_admin'"
                            );
                            if ($update) $update->bind_param('i', $userId);
                        } else {
                            $update = $conn->prepare(
                                'UPDATE users
                                 SET role = ?, destination_id = ?, active_session_token = NULL
                                 WHERE id = ? AND role <> "super_admin"'
                            );
                            if ($update) $update->bind_param('sii', $role, $destinationId, $userId);
                        }
                        if (!$update) {
                            accountMessage('error', 'Unable to prepare the account update.');
                        } else {
                            if ($update->execute() && $update->affected_rows >= 0) {
                                if (!writeAuditLog(
                                    $conn,
                                    'administrator_role_or_destination_changed',
                                    'Updated administrator role or destination assignment.',
                                    'administrator',
                                    (int)$userId,
                                    ['role' => $existing['role']],
                                    ['role' => $role, 'destination_id' => $destinationId]
                                )) {
                                    error_log('Administrator assignment changed but audit record could not be saved.');
                                }
                                accountMessage('success', 'Account assignment updated. The administrator must sign in again.');
                            } else {
                                accountMessage('error', 'Unable to update that account.');
                            }
                            $update->close();
                        }
                    }
                }
            }
        } elseif ($action === 'reset_password') {
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$userId || $userId < 1 || $userId === (int)$_SESSION['user_id']) {
                accountMessage('error', 'You cannot reset your own password from this page.');
            } else {
                try {
                    $temporaryPassword = generateTemporaryPassword();
                    $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
                    if (!is_string($passwordHash)) throw new RuntimeException('Password hashing failed.');
                    $update = $conn->prepare(
                        'UPDATE users
                         SET password = ?, must_change_password = 1, active_session_token = NULL
                         WHERE id = ? AND role <> "super_admin"'
                    );
                    if (!$update) throw new RuntimeException($conn->error);
                    $update->bind_param('si', $passwordHash, $userId);
                    if (!$update->execute() || $update->affected_rows !== 1) {
                        $update->close();
                        throw new DomainException('Account not found or cannot be reset.');
                    }
                    $update->close();
                    $usernameStmt = $conn->prepare('SELECT username, role FROM users WHERE id = ? LIMIT 1');
                    if (!$usernameStmt) throw new RuntimeException($conn->error);
                    $usernameStmt->bind_param('i', $userId);
                    $usernameStmt->execute();
                    $target = $usernameStmt->get_result()->fetch_assoc();
                    $usernameStmt->close();
                    if (!writeAuditLog(
                        $conn,
                        'administrator_password_reset',
                        'Reset password for administrator account ' . (string)$target['username'] . '.',
                        'administrator',
                        (int)$userId,
                        null,
                        ['password_reset' => true, 'must_change_password' => true]
                    )) {
                        error_log('Administrator password reset completed but audit record could not be saved.');
                    }
                    $_SESSION['account_credentials'] = [
                        'username' => $target['username'],
                        'password' => $temporaryPassword,
                        'role' => $target['role']
                    ];
                    accountMessage('success', 'Password reset. The administrator must change the temporary password at next sign-in.');
                } catch (DomainException $e) {
                    accountMessage('error', $e->getMessage());
                } catch (Throwable $e) {
                    error_log('Administrator password reset failed: ' . $e->getMessage());
                    accountMessage('error', 'Unable to reset that password right now.');
                }
            }
        } elseif ($action === 'delete_admin') {
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $deleteDestination = ($_POST['delete_destination'] ?? '') === '1';

            if (!$userId || $userId < 1 || $userId === (int)$_SESSION['user_id']) {
                accountMessage('error', 'You cannot delete your own account.');
            } else {
                try {
                    if (!$conn->begin_transaction()) {
                        throw new RuntimeException('Could not start account deletion transaction.');
                    }

                    $accountStmt = $conn->prepare(
                        'SELECT id, username, role, destination_id
                         FROM users WHERE id = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$accountStmt) throw new RuntimeException($conn->error);
                    $accountStmt->bind_param('i', $userId);
                    if (!$accountStmt->execute()) throw new RuntimeException($accountStmt->error);
                    $targetAccount = $accountStmt->get_result()->fetch_assoc();
                    $accountStmt->close();

                    if (!$targetAccount || $targetAccount['role'] === 'super_admin') {
                        throw new DomainException('This account is protected or no longer exists.');
                    }

                    $destinationId = $targetAccount['destination_id'] === null
                        ? 0
                        : (int)$targetAccount['destination_id'];

                    if ($deleteDestination && $destinationId <= 1) {
                        throw new DomainException('Only a non-Director destination assigned to this account can be deleted. Director’s Office is protected.');
                    }

                    // Preserve availability audit history as well.
                    $availabilityHistory = $conn->prepare(
                        'SELECT id FROM admin_availability_log WHERE user_id = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$availabilityHistory) throw new RuntimeException($conn->error);
                    $availabilityHistory->bind_param('i', $userId);
                    if (!$availabilityHistory->execute()) throw new RuntimeException($availabilityHistory->error);
                    $availabilityHistory->store_result();
                    $hasAvailabilityHistory = $availabilityHistory->num_rows > 0;
                    $availabilityHistory->close();
                    if ($hasAvailabilityHistory) {
                        throw new DomainException('This administrator has availability audit history. Preserve that history before deleting the account.');
                    }

                    // Preserve visitor attribution and notification history.
                    $visitorHistory = $conn->prepare(
                        'SELECT id FROM visitors
                         WHERE admin_id = ? OR issued_by = ?
                         LIMIT 1 FOR UPDATE'
                    );
                    if (!$visitorHistory) throw new RuntimeException($conn->error);
                    $visitorHistory->bind_param('ii', $userId, $userId);
                    if (!$visitorHistory->execute()) throw new RuntimeException($visitorHistory->error);
                    $visitorHistory->store_result();
                    $hasVisitorHistory = $visitorHistory->num_rows > 0;
                    $visitorHistory->close();
                    if ($hasVisitorHistory) {
                        throw new DomainException('This administrator is linked to visitor records. Reassign or preserve those records before deleting the account.');
                    }

                    $notificationHistory = $conn->prepare(
                        'SELECT id FROM notifications WHERE user_id = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$notificationHistory) throw new RuntimeException($conn->error);
                    $notificationHistory->bind_param('i', $userId);
                    if (!$notificationHistory->execute()) throw new RuntimeException($notificationHistory->error);
                    $notificationHistory->store_result();
                    $hasNotificationHistory = $notificationHistory->num_rows > 0;
                    $notificationHistory->close();
                    if ($hasNotificationHistory) {
                        throw new DomainException('This administrator has notification history. The account cannot be deleted without losing those records.');
                    }

                    $destinationName = '';
                    if ($deleteDestination) {
                        $destinationStmt = $conn->prepare(
                            'SELECT id, name FROM destinations WHERE id = ? LIMIT 1 FOR UPDATE'
                        );
                        if (!$destinationStmt) throw new RuntimeException($conn->error);
                        $destinationStmt->bind_param('i', $destinationId);
                        if (!$destinationStmt->execute()) throw new RuntimeException($destinationStmt->error);
                        $destination = $destinationStmt->get_result()->fetch_assoc();
                        $destinationStmt->close();
                        if (!$destination) throw new DomainException('The assigned destination no longer exists.');
                        $destinationName = (string)$destination['name'];

                        $otherAdmins = $conn->prepare(
                            'SELECT id FROM users
                             WHERE destination_id = ? AND id <> ?
                             LIMIT 1 FOR UPDATE'
                        );
                        if (!$otherAdmins) throw new RuntimeException($conn->error);
                        $otherAdmins->bind_param('ii', $destinationId, $userId);
                        if (!$otherAdmins->execute()) throw new RuntimeException($otherAdmins->error);
                        $otherAdmins->store_result();
                        $hasOtherAdmins = $otherAdmins->num_rows > 0;
                        $otherAdmins->close();
                        if ($hasOtherAdmins) {
                            throw new DomainException('This destination has other assigned administrators. Reassign or delete those accounts first.');
                        }

                        $destinationVisitors = $conn->prepare(
                            'SELECT id FROM visitors
                             WHERE destination = ? OR destination = ?
                             LIMIT 1 FOR UPDATE'
                        );
                        if (!$destinationVisitors) throw new RuntimeException($conn->error);
                        $destinationIdText = (string)$destinationId;
                        $destinationVisitors->bind_param('ss', $destinationIdText, $destinationName);
                        if (!$destinationVisitors->execute()) throw new RuntimeException($destinationVisitors->error);
                        $destinationVisitors->store_result();
                        $hasDestinationVisitors = $destinationVisitors->num_rows > 0;
                        $destinationVisitors->close();
                        if ($hasDestinationVisitors) {
                            throw new DomainException('This destination has visitor records. They must be preserved, so the destination cannot be deleted.');
                        }

                        $destinationNotifications = $conn->prepare(
                            'SELECT id FROM notifications WHERE destination_id = ? LIMIT 1 FOR UPDATE'
                        );
                        if (!$destinationNotifications) throw new RuntimeException($conn->error);
                        $destinationNotifications->bind_param('i', $destinationId);
                        if (!$destinationNotifications->execute()) throw new RuntimeException($destinationNotifications->error);
                        $destinationNotifications->store_result();
                        $hasDestinationNotifications = $destinationNotifications->num_rows > 0;
                        $destinationNotifications->close();
                        if ($hasDestinationNotifications) {
                            throw new DomainException('This destination has notification history. It cannot be deleted while those records exist.');
                        }

                        $assignedCards = $conn->prepare(
                            'SELECT id FROM keycards
                             WHERE destination_id = ? AND is_assigned = 1
                             LIMIT 1 FOR UPDATE'
                        );
                        if (!$assignedCards) throw new RuntimeException($conn->error);
                        $assignedCards->bind_param('i', $destinationId);
                        if (!$assignedCards->execute()) throw new RuntimeException($assignedCards->error);
                        $assignedCards->store_result();
                        $hasAssignedCards = $assignedCards->num_rows > 0;
                        $assignedCards->close();
                        if ($hasAssignedCards) {
                            throw new DomainException('This destination still has assigned keycards. Check them in or release them before deletion.');
                        }

                        $cardHistory = $conn->prepare(
                            'SELECT v.id
                             FROM visitors v
                             INNER JOIN keycards k ON k.id = v.keycard_id
                             WHERE k.destination_id = ?
                             LIMIT 1 FOR UPDATE'
                        );
                        if (!$cardHistory) throw new RuntimeException($conn->error);
                        $cardHistory->bind_param('i', $destinationId);
                        if (!$cardHistory->execute()) throw new RuntimeException($cardHistory->error);
                        $cardHistory->store_result();
                        $hasCardHistory = $cardHistory->num_rows > 0;
                        $cardHistory->close();
                        if ($hasCardHistory) {
                            throw new DomainException('Keycards from this destination are linked to visitor history and cannot be deleted.');
                        }

                        $deleteCards = $conn->prepare(
                            'DELETE FROM keycards WHERE destination_id = ? AND is_assigned = 0'
                        );
                        if (!$deleteCards) throw new RuntimeException($conn->error);
                        $deleteCards->bind_param('i', $destinationId);
                        if (!$deleteCards->execute()) throw new RuntimeException($deleteCards->error);
                        $deleteCards->close();
                    }

                    $deleteAccount = $conn->prepare(
                        'DELETE FROM users WHERE id = ? AND role <> "super_admin"'
                    );
                    if (!$deleteAccount) throw new RuntimeException($conn->error);
                    $deleteAccount->bind_param('i', $userId);
                    if (!$deleteAccount->execute() || $deleteAccount->affected_rows !== 1) {
                        throw new RuntimeException('The administrator account could not be deleted.');
                    }
                    $deleteAccount->close();

                    if ($deleteDestination) {
                        $deleteDestinationStmt = $conn->prepare(
                            'DELETE FROM destinations WHERE id = ?'
                        );
                        if (!$deleteDestinationStmt) throw new RuntimeException($conn->error);
                        $deleteDestinationStmt->bind_param('i', $destinationId);
                        if (!$deleteDestinationStmt->execute() || $deleteDestinationStmt->affected_rows !== 1) {
                            throw new RuntimeException('The destination could not be deleted.');
                        }
                        $deleteDestinationStmt->close();
                    }

                    if (!writeAuditLog(
                        $conn,
                        'administrator_deleted',
                        'Deleted administrator account ' . (string)$targetAccount['username'] . '.',
                        'administrator',
                        (int)$userId,
                        [
                            'username' => (string)$targetAccount['username'],
                            'role' => (string)$targetAccount['role'],
                            'destination_id' => $targetAccount['destination_id']
                        ],
                        ['deleted' => true]
                    )) {
                        throw new RuntimeException('Could not record administrator deletion in audit log.');
                    }

                    if (!$conn->commit()) throw new RuntimeException('Could not commit account deletion.');
                    accountMessage(
                        'success',
                        $deleteDestination
                            ? 'Administrator account and destination "' . $destinationName . '" were deleted. Eligible unassigned keycards were removed.'
                            : 'Administrator account "' . $targetAccount['username'] . '" was deleted.'
                    );
                } catch (DomainException $e) {
                    $conn->rollback();
                    accountMessage('error', $e->getMessage());
                } catch (Throwable $e) {
                    $conn->rollback();
                    error_log('Administrator deletion failed: ' . $e->getMessage());
                    accountMessage('error', 'Unable to delete the administrator account. No changes were saved.');
                }
            }
        } elseif ($action === 'dismiss_credentials') {
            unset($_SESSION['account_credentials']);
        } else {
            accountMessage('error', 'Unknown account-management action.');
        }
    }

    $_SESSION['account_messages'] = $messages;
    header('Location: admin_management.php');
    exit;
}

// Display temporary credentials for this response only.
$credentials = $_SESSION['account_credentials'] ?? null;
unset($_SESSION['account_credentials']);

$destinations = [];
$destinationResult = $conn->query('SELECT id, name FROM destinations ORDER BY name');
if ($destinationResult) {
    while ($row = $destinationResult->fetch_assoc()) $destinations[] = $row;
}

$accounts = [];
$accountResult = $conn->query(
    'SELECT u.id, u.username, u.role, u.destination_id, d.name AS destination_name
     FROM users u
     LEFT JOIN destinations d ON d.id = u.destination_id
     ORDER BY u.role, u.username'
);
if ($accountResult) {
    while ($row = $accountResult->fetch_assoc()) $accounts[] = $row;
}

function accountEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Administrator Accounts</title>
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="admin-ui.css">
<style>
body.admin-layout.account-management { display:block; min-height:100vh; padding:0; background:var(--admin-page); color:var(--admin-text); }
.account-wrap { max-width:none; margin:26px 30px 40px; padding:24px; border:1px solid var(--admin-border); border-radius:16px; background:#fff; box-shadow:var(--admin-shadow); }
.account-page-heading { display:flex; justify-content:space-between; align-items:flex-start; gap:18px; flex-wrap:wrap; margin-bottom:20px; }
.account-page-heading h1 { margin:0 0 7px; color:var(--admin-navy); font-size:25px; }
.account-page-heading p { margin:0; }
.account-page-links { display:flex; flex-wrap:wrap; gap:9px; }
.account-page-links a { display:inline-flex; align-items:center; min-height:38px; padding:8px 13px; border:1px solid #c8d5e5; border-radius:8px; color:#173d69; text-decoration:none; font-size:12px; font-weight:650; }
.account-page-links a:hover { background:#edf4ff; border-color:#1769e0; }
.account-card { margin:18px 0; padding:21px; border:1px solid var(--admin-border); border-radius:13px; background:#fff; box-shadow:0 2px 10px rgba(16,45,82,.035); }
.account-card h2 { margin:0 0 13px; color:var(--admin-navy); font-size:18px; }
.account-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:14px; align-items:end; }
.account-field label { display:block; margin:0 0 6px; color:#172b4d; font-size:12px; font-weight:700; }
.account-field input,.account-field select,.account-table select { width:100%; min-height:42px; padding:9px; border:1px solid #8798ad; border-radius:7px; background:#fff; color:#172b4d; }
.account-button { display:inline-flex; align-items:center; justify-content:center; min-height:39px; padding:9px 13px; border:1px solid #1769e0; border-radius:7px; background:#1769e0; color:#fff; font-size:12px; font-weight:700; cursor:pointer; }
.account-button:hover { background:#1058c7; }
.account-button.danger { border-color:#a61b1b; background:#a61b1b; color:#fff; }
.account-button.danger:hover { background:#861515; }
.account-table-wrap { width:100%; overflow-x:auto; }
.account-table { width:100%; border-collapse:separate; border-spacing:0; font-size:12px; }
.account-table th,.account-table td { padding:12px; border-bottom:1px solid #e1e8f2; text-align:left; vertical-align:top; }
.account-table th { background:#102d52; color:#fff; font-weight:650; white-space:nowrap; }
.account-table tbody tr:nth-child(even) td { background:#f8fafd; }
.account-table tbody tr:hover td { background:#f0f5fc; }
.account-note { color:#526176; line-height:1.55; font-size:12px; }
.account-alert { padding:12px 15px; margin:10px 0; border-radius:8px; background:#e8f1ff; color:#173b70; border:1px solid #9bbce9; font-size:13px; }
.account-alert.account-success { background:#e8f7ee; color:#14532d; border-color:#9ccfb0; }
.account-error { background:#fff0f0; color:#8b1111; border-color:#e6a0a0; }
.account-credentials { border:2px solid #176b3a; background:#f0fff5; }
.account-credentials code { display:inline-block; padding:8px; background:#fff; color:#102a19; border:1px solid #789b83; border-radius:6px; overflow-wrap:anywhere; }
.account-action-stack { display:flex; flex-direction:column; align-items:flex-start; gap:9px; min-width:190px; }
.account-delete-form { width:100%; padding:10px; border:1px solid #efc4c4; border-radius:8px; background:#fff8f8; }
.account-delete-form .account-button { width:100%; }
.delete-destination-choice { display:flex; align-items:flex-start; gap:7px; margin:0 0 9px; color:#7f1d1d; font-size:11px; font-weight:650; line-height:1.45; }
.delete-destination-choice input { width:16px; height:16px; margin:1px 0 0; flex:0 0 auto; }
.protected-destination-note { max-width:190px; margin:0 0 8px; color:#7f1d1d; }
.account-management input:focus-visible,.account-management select:focus-visible,.account-management button:focus-visible,.account-management a:focus-visible { outline:3px solid #1769e0; outline-offset:2px; }
@media(max-width:760px) { .account-wrap { margin:14px; padding:15px; } .account-card { padding:15px; } .account-page-heading h1 { font-size:21px; } }
</style>
</head>
<body class="admin-layout account-management">
<aside class="admin-sidebar">
  <a class="admin-brand" href="admin_dashboard.php">
    <img src="ui_logo-removebg-preview.png" alt="Visitor Management logo">
    <span>Visitor Management</span>
  </a>
  <nav class="admin-nav" aria-label="Administrator navigation">
    <a href="admin_dashboard.php"><span class="nav-icon" aria-hidden="true">▦</span><span class="nav-label">Dashboard</span></a>
    <a href="destinations.php"><span class="nav-icon" aria-hidden="true">⌂</span><span class="nav-label">Destinations</span></a>
    <a href="admin_management.php" class="active" aria-current="page"><span class="nav-icon" aria-hidden="true">♙</span><span class="nav-label">Administrator Accounts</span></a>
    <a href="backup_records.php"><span class="nav-icon" aria-hidden="true">⇩</span><span class="nav-label">Export Records</span></a>
    <a href="logout.php" class="nav-logout"><span class="nav-icon" aria-hidden="true">↪</span><span class="nav-label">Logout</span></a>
  </nav>
</aside>
<div class="admin-main">
<header class="admin-topbar">
  <div><span class="topbar-eyebrow">ADMINISTRATION</span><strong>Administrator Accounts</strong></div>
  <div class="topbar-account">
    <span class="account-avatar" aria-hidden="true"><?= accountEscape(strtoupper(substr((string)($_SESSION['username'] ?? 'A'), 0, 1))) ?></span>
    <span><strong><?= accountEscape((string)($_SESSION['username'] ?? 'Administrator')) ?></strong><small>Super Admin</small></span>
  </div>
</header>
<main class="account-wrap">

<header class="account-page-heading">
<div><h1>Administrator Accounts</h1><p class="account-note">Create, assign, reset and safely remove Director, Receptionist and Destination Admin accounts.</p></div>
<div class="account-page-links"><a href="admin_dashboard.php">Dashboard</a><a href="destinations.php">Manage Destinations</a></div>
</header>

<?php foreach ($messages['success'] as $message): ?><div class="account-alert account-success" role="status"><?= accountEscape($message) ?></div><?php endforeach; ?>
<?php foreach ($messages['error'] as $message): ?><div class="account-alert account-error" role="alert"><?= accountEscape($message) ?></div><?php endforeach; ?>

<?php if (is_array($credentials) && isset($credentials['username'], $credentials['password'], $credentials['role'])): ?>
<section class="account-card account-credentials" aria-labelledby="temporary-credentials-heading">
<h2 id="temporary-credentials-heading">Temporary Login Credentials</h2>
<p><strong>Username:</strong> <?= accountEscape($credentials['username']) ?></p>
<p><strong>Role:</strong> <?= accountEscape(ucwords(str_replace('_',' ',$credentials['role']))) ?></p>
<p><strong>Temporary password:</strong> <code><?= accountEscape($credentials['password']) ?></code></p>
<p class="account-note">Copy this password and share it securely. It is shown only in this signed-in administrator session. The account holder must change it immediately after signing in.</p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= accountEscape($_SESSION['csrf_token']) ?>">
<input type="hidden" name="action" value="dismiss_credentials">
<button class="account-button" type="submit">I have copied the credentials — dismiss</button>
</form>
</section>
<?php endif; ?>

<section class="account-card">
<h2>Create Administrator Account</h2>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= accountEscape($_SESSION['csrf_token']) ?>">
<input type="hidden" name="action" value="create_admin">
<div class="account-grid">
<div class="account-field"><label for="new_username">Username</label><input id="new_username" name="username" minlength="3" maxlength="50" pattern="[A-Za-z0-9_.-]+" autocomplete="off" required></div>
<div class="account-field"><label for="new_role">Role</label><select id="new_role" name="role" required><option value="director">Director</option><option value="receptionist">Receptionist</option><option value="destination_admin">Destination Admin</option></select></div>
<div class="account-field"><label for="new_destination">Destination (required for Director / Destination Admin)</label><select id="new_destination" name="destination_id"><option value="0">No destination / Receptionist</option><?php foreach ($destinations as $destination): ?><option value="<?= (int)$destination['id'] ?>"><?= accountEscape($destination['name']) ?></option><?php endforeach; ?></select></div>
<div><button class="account-button" type="submit">Create Account</button></div>
</div>
<p class="account-note">Director accounts must be assigned to Director’s Office. Receptionists have system-wide scope and no destination. Destination Admin accounts must be assigned to a destination other than Director’s Office.</p>
</form>
</section>

<section class="account-card">
<h2>Existing Administrator Accounts</h2>
<p class="account-note">Changing an account’s role or destination ends its current session. Super Admin accounts are protected.</p>
<div class="account-table-wrap">
<table class="account-table">
<thead><tr><th>Username</th><th>Current Role</th><th>Current Destination</th><th>Change Role / Assignment</th><th>Account Actions</th></tr></thead>
<tbody>
<?php foreach ($accounts as $account): ?>
<tr>
<td><?= accountEscape($account['username']) ?><?= (int)$account['id'] === (int)$_SESSION['user_id'] ? ' (you)' : '' ?></td>
<td><?= accountEscape(ucwords(str_replace('_',' ',$account['role']))) ?></td>
<td><?= accountEscape($account['destination_name'] ?? 'System-wide / none') ?></td>
<td>
<?php if ($account['role'] === 'super_admin' || (int)$account['id'] === (int)$_SESSION['user_id']): ?>
<span class="account-note">Protected</span>
<?php else: ?>
<form method="post" class="account-grid">
<input type="hidden" name="csrf_token" value="<?= accountEscape($_SESSION['csrf_token']) ?>">
<input type="hidden" name="action" value="update_assignment">
<input type="hidden" name="user_id" value="<?= (int)$account['id'] ?>">
<div class="account-field"><label for="role_<?= (int)$account['id'] ?>">Role</label><select id="role_<?= (int)$account['id'] ?>" name="role"><option value="director" <?= $account['role']==='director'?'selected':'' ?>>Director</option><option value="receptionist" <?= $account['role']==='receptionist'?'selected':'' ?>>Receptionist</option><option value="destination_admin" <?= $account['role']==='destination_admin'?'selected':'' ?>>Destination Admin</option></select></div>
<div class="account-field"><label for="destination_<?= (int)$account['id'] ?>">Destination</label><select id="destination_<?= (int)$account['id'] ?>" name="destination_id"><option value="0">None / Receptionist</option><?php foreach ($destinations as $destination): ?><option value="<?= (int)$destination['id'] ?>" <?= (int)$account['destination_id']===(int)$destination['id']?'selected':'' ?>><?= accountEscape($destination['name']) ?></option><?php endforeach; ?></select></div>
<button class="account-button" type="submit">Save Assignment</button>
</form>
<?php endif; ?>
</td>
<td class="account-actions-cell">
<?php if ($account['role'] !== 'super_admin' && (int)$account['id'] !== (int)$_SESSION['user_id']): ?>
<div class="account-action-stack">
<form method="post" onsubmit="return confirm('Reset this administrator’s password and end their current session?');">
<input type="hidden" name="csrf_token" value="<?= accountEscape($_SESSION['csrf_token']) ?>">
<input type="hidden" name="action" value="reset_password">
<input type="hidden" name="user_id" value="<?= (int)$account['id'] ?>">
<button class="account-button" type="submit">Reset Password</button>
</form>
<form method="post" class="account-delete-form" onsubmit="return confirmAdministratorDelete(this, <?= json_encode($account['username'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, <?= json_encode($account['destination_name'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>);">
<input type="hidden" name="csrf_token" value="<?= accountEscape($_SESSION['csrf_token']) ?>">
<input type="hidden" name="action" value="delete_admin">
<input type="hidden" name="user_id" value="<?= (int)$account['id'] ?>">
<?php if (!empty($account['destination_id']) && (int)$account['destination_id'] > 1): ?>
<label class="delete-destination-choice">
<input type="checkbox" name="delete_destination" value="1">
Also delete assigned destination
</label>
<?php elseif ((int)($account['destination_id'] ?? 0) === 1): ?>
<p class="account-note protected-destination-note">Director’s Office is protected and will not be deleted.</p>
<?php endif; ?>
<button class="account-button danger" type="submit">Delete Account</button>
</form>
</div>
<?php else: ?><span class="account-note">Protected</span><?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php if (!$accounts): ?><tr><td colspan="6">No administrator accounts found.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
</section>
</main>
</div>
</div>
<script>
function confirmAdministratorDelete(form, username, destinationName) {
  const deleteDestination = !!form.querySelector('input[name="delete_destination"]:checked');
  let message = 'Delete administrator account "' + username + '"?';
  if (deleteDestination) {
    message += '\n\nYou also selected deletion of destination "' + destinationName + '".';
    message += '\nIts unassigned keycards will also be removed. Visitor and notification history will not be deleted.';
  } else if (destinationName) {
    message += '\n\nThe destination "' + destinationName + '" will remain and can be assigned to another administrator.';
  }
  message += '\n\nAccounts or destinations linked to visitor, notification, or other protected history cannot be deleted.';
  return window.confirm(message + '\n\nThis action cannot be undone.');
}
// Success notices are temporary and are shown only for this redirect response.
document.querySelectorAll('.account-alert.account-success').forEach(function (notice) {
  window.setTimeout(function () {
    notice.style.transition = 'opacity 300ms ease';
    notice.style.opacity = '0';
    window.setTimeout(function () {
      notice.remove();
    }, 300);
  }, 4000);
});
</script>
</body>
</html>
