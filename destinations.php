<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Destination management is restricted to Super Admin and Director.
if (!in_array($_SESSION['role'] ?? '', ['super_admin', 'director'], true)) {
    header('Location: admin_dashboard.php');
    exit;
}

// Create a CSRF token for sensitive actions.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Message arrays.
$messages = ['success' => [], 'error' => []];

function add_success($msg) {
    global $messages;
    $messages['success'][] = $msg;
}

function add_error($msg) {
    global $messages;
    $messages['error'][] = $msg;
}
function perform_keycard_action($conn, $card_id, $action, $value = null) {
    if (!$conn->begin_transaction()) {
        error_log('Keycard transaction start failed: ' . $conn->error);
        return [false, 'Unable to process the keycard right now.'];
    }

    try {
        $stmt = $conn->prepare(
            "SELECT id, card_number, destination_id, is_assigned
             FROM keycards
             WHERE id = ?
             LIMIT 1
             FOR UPDATE"
        );

        if (!$stmt) {
            throw new RuntimeException($conn->error);
        }

        $stmt->bind_param('i', $card_id);

        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error);
        }

        $card = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$card) {
            throw new DomainException('Keycard not found.');
        }

        if ((int)$card['is_assigned'] === 1) {
            throw new DomainException('This keycard is assigned and cannot be changed.');
        }

        $stmt = $conn->prepare(
            "SELECT id FROM visitors WHERE keycard_id = ? LIMIT 1"
        );

        if (!$stmt) {
            throw new RuntimeException($conn->error);
        }

        $stmt->bind_param('i', $card_id);

        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error);
        }

        $stmt->store_result();
        $has_history = $stmt->num_rows > 0;
        $stmt->close();

        if ($has_history) {
            throw new DomainException(
                'This keycard has visitor history and cannot be changed or deleted.'
            );
        }

        if ($action === 'edit') {
            $stmt = $conn->prepare(
                "UPDATE keycards SET card_number = ? WHERE id = ?"
            );

            if (!$stmt) {
                throw new RuntimeException($conn->error);
            }

            $stmt->bind_param('ii', $value, $card_id);
        } elseif ($action === 'reassign') {
            $stmt = $conn->prepare(
                "SELECT id FROM destinations WHERE id = ? LIMIT 1 FOR UPDATE"
            );

            if (!$stmt) {
                throw new RuntimeException($conn->error);
            }

            $stmt->bind_param('i', $value);

            if (!$stmt->execute()) {
                throw new RuntimeException($stmt->error);
            }

            $stmt->store_result();
            $destination_exists = $stmt->num_rows > 0;
            $stmt->close();

            if (!$destination_exists) {
                throw new DomainException('The selected destination does not exist.');
            }

            $stmt = $conn->prepare(
                "UPDATE keycards SET destination_id = ? WHERE id = ?"
            );

            if (!$stmt) {
                throw new RuntimeException($conn->error);
            }

            $stmt->bind_param('ii', $value, $card_id);
        } elseif ($action === 'delete') {
            $stmt = $conn->prepare(
                "DELETE FROM keycards WHERE id = ?"
            );

            if (!$stmt) {
                throw new RuntimeException($conn->error);
            }

            $stmt->bind_param('i', $card_id);
        } else {
            throw new RuntimeException('Invalid keycard action.');
        }

        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error);
        }

        if ($action === 'delete' && $stmt->affected_rows !== 1) {
            throw new DomainException('Keycard could not be deleted.');
        }

        $stmt->close();

        $newState = null;
        if ($action === 'delete') {
            $newState = ['deleted' => true];
        } elseif ($action === 'edit') {
            $newState = [
                'card_number' => (int)$value,
                'destination_id' => (int)$card['destination_id'],
                'is_assigned' => (int)$card['is_assigned']
            ];
        } elseif ($action === 'reassign') {
            $newState = [
                'card_number' => (int)$card['card_number'],
                'destination_id' => (int)$value,
                'is_assigned' => (int)$card['is_assigned']
            ];
        }

        if (!writeAuditLog(
            $conn,
            'keycard_' . $action,
            'Super Admin / Director performed keycard ' . $action . ' action.',
            'keycard',
            (int)$card_id,
            [
                'card_number' => (int)$card['card_number'],
                'destination_id' => (int)$card['destination_id'],
                'is_assigned' => (int)$card['is_assigned']
            ],
            $newState
        )) {
            throw new RuntimeException('Could not record keycard action in audit log.');
        }

        if (!$conn->commit()) {
            throw new RuntimeException($conn->error);
        }

        $success_message = [
            'edit' => 'Keycard number updated successfully.',
            'reassign' => 'Keycard reassigned successfully.',
            'delete' => 'Keycard deleted successfully.'
        ];

        return [true, $success_message[$action]];

    } catch (DomainException $e) {
        $conn->rollback();
        return [false, $e->getMessage()];

    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Keycard action failed: ' . $e->getMessage());

        return [false, 'The keycard operation failed. Please try again.'];
    }
}
// Handle all destination and keycard actions in one POST handler.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    // Validate CSRF for every POST action.
    if (
        !is_string($csrf_token) ||
        !isset($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        add_error('Invalid or expired security token. Please try again.');
    } else {
        switch ($action) {

            // ---------------------------------------------------------
            // Create destination and its destination administrator.
            // ---------------------------------------------------------
            case 'dismiss_credentials':
                unset($_SESSION['reset_credentials']);
                add_success('Temporary credentials panel dismissed.');
                break;

            case 'create_dest':
                $name = trim((string)($_POST['name'] ?? ''));

                if ($name === '' || mb_strlen($name) > 100) {
                    add_error('Enter a destination name between 1 and 100 characters.');
                    break;
                }

                // Build a safe, predictable username from the destination name.
                $username_base = strtolower($name);
                $username_base = preg_replace('/[^a-z0-9]+/', '_', $username_base);
                $username_base = trim($username_base, '_');

                if ($username_base === '') {
                    add_error('The destination name cannot be used to create an administrator username.');
                    break;
                }

                $username = substr($username_base, 0, 38) . '_admin';

                // Check username uniqueness before starting the transaction.
                $user_check = $conn->prepare(
                    "SELECT id FROM users WHERE username = ? LIMIT 1"
                );

                if (!$user_check) {
                    error_log('Create destination username check prepare failed: ' . $conn->error);
                    add_error('Unable to create the destination right now.');
                    break;
                }

                $user_check->bind_param('s', $username);

                if (!$user_check->execute()) {
                    error_log('Create destination username check failed: ' . $user_check->error);
                    $user_check->close();
                    add_error('Unable to create the destination right now.');
                    break;
                }

                $user_check->store_result();
                $username_exists = $user_check->num_rows > 0;
                $user_check->close();

                if ($username_exists) {
                    add_error('That administrator username already exists. Rename the destination or resolve the username conflict first.');
                    break;
                }

try {
    $temporary_password = bin2hex(random_bytes(12));
    $password_hash = password_hash($temporary_password, PASSWORD_DEFAULT);
} catch (Throwable $e) {
    error_log('Create destination password generation or hashing failed: ' . $e->getMessage());
    add_error('Unable to create the administrator account.');
    break;
}

                if (!$conn->begin_transaction()) {
                    error_log('Create destination transaction start failed: ' . $conn->error);
                    add_error('Unable to create the destination right now.');
                    break;
                }

                $transaction_ok = true;
                $destination_id = 0;

                // A new destination has no configured keycard range yet.
                $destination_stmt = $conn->prepare(
                    "INSERT INTO destinations (name, range_start, range_end)
                     VALUES (?, 0, 0)"
                );

                if (!$destination_stmt) {
                    error_log('Create destination prepare failed: ' . $conn->error);
                    $transaction_ok = false;
                } else {
                    $destination_stmt->bind_param('s', $name);

                    if (!$destination_stmt->execute()) {
                        error_log('Create destination execute failed: ' . $destination_stmt->error);
                        $transaction_ok = false;
                    } else {
                        $destination_id = (int)$conn->insert_id;
                    }

                    $destination_stmt->close();
                }

                if ($transaction_ok && $destination_id > 0) {
                    $admin_stmt = $conn->prepare(
                        "INSERT INTO users
                            (username, password, role, destination_id, must_change_password)
                         VALUES (?, ?, 'destination_admin', ?, 1)"
                    );

                    if (!$admin_stmt) {
                        error_log('Create destination admin prepare failed: ' . $conn->error);
                        $transaction_ok = false;
                    } else {
                        $admin_stmt->bind_param(
                            'ssi',
                            $username,
                            $password_hash,
                            $destination_id
                        );

                        if (!$admin_stmt->execute()) {
                            error_log('Create destination admin execute failed: ' . $admin_stmt->error);
                            $transaction_ok = false;
                        }

                        $admin_stmt->close();
                    }
                }

                if ($transaction_ok && !writeAuditLog(
                    $conn,
                    'destination_created',
                    'Created destination ' . $name . ' and its initial administrator.',
                    'destination',
                    $destination_id,
                    null,
                    ['name' => $name]
                )) {
                    $transaction_ok = false;
                }

                if ($transaction_ok && $conn->commit()) {
                    $_SESSION['reset_credentials'] = [
                        'username' => $username,
                        'password' => $temporary_password
                    ];

                    add_success('Destination and administrator account created successfully. Copy the temporary credentials below.');
                } else {
                    $conn->rollback();
                    add_error('The destination could not be created. No changes were saved.');
                }

                break;


            // ---------------------------------------------------------
            // Edit a keycard number.
            // ---------------------------------------------------------
                       case 'edit_card':
                $card_id = filter_var($_POST['card_id'] ?? null, FILTER_VALIDATE_INT);
                $card_number = filter_var($_POST['card_number'] ?? null, FILTER_VALIDATE_INT);

                if (!$card_id || $card_id < 1 ||
                    !$card_number || $card_number < 1 || $card_number > 999999) {
                    add_error('Enter a valid keycard and a number between 1 and 999999.');
                    break;
                }

                [$success, $message] = perform_keycard_action(
                    $conn,
                    $card_id,
                    'edit',
                    $card_number
                );

                $success ? add_success($message) : add_error($message);
                break;


            case 'reassign_card':
                $card_id = filter_var($_POST['card_id'] ?? null, FILTER_VALIDATE_INT);
                $new_dest_id = filter_var($_POST['new_dest_id'] ?? null, FILTER_VALIDATE_INT);

                if (!$card_id || $card_id < 1 || !$new_dest_id || $new_dest_id < 1) {
                    add_error('Select a valid keycard and destination.');
                    break;
                }

                [$success, $message] = perform_keycard_action(
                    $conn,
                    $card_id,
                    'reassign',
                    $new_dest_id
                );

                $success ? add_success($message) : add_error($message);
                break;


            case 'delete_card':
                $card_id = filter_var($_POST['card_id'] ?? null, FILTER_VALIDATE_INT);

                if (!$card_id || $card_id < 1) {
                    add_error('Select a valid keycard.');
                    break;
                }

                [$success, $message] = perform_keycard_action(
                    $conn,
                    $card_id,
                    'delete'
                );

                $success ? add_success($message) : add_error($message);
                break;

            // ---------------------------------------------------------
            // Edit destination name.
            // ---------------------------------------------------------
            case 'edit_dest':
                $dest_id = filter_var($_POST['dest_id'] ?? null, FILTER_VALIDATE_INT);
                $name = trim((string)($_POST['name'] ?? ''));

                if (!$dest_id || $dest_id < 1 || $name === '' || mb_strlen($name) > 100) {
                    add_error('Enter a valid destination name between 1 and 100 characters.');
                    break;
                }

                try {
                    if (!$conn->begin_transaction()) {
                        throw new RuntimeException('Could not start destination update transaction.');
                    }

                    // Lock the destination before checking history or updating it.
                    $destination_check = $conn->prepare(
                        "SELECT id, name
                         FROM destinations
                         WHERE id = ?
                         LIMIT 1
                         FOR UPDATE"
                    );

                    if (!$destination_check) {
                        throw new RuntimeException('Destination check prepare failed: ' . $conn->error);
                    }

                    $destination_check->bind_param('i', $dest_id);

                    if (!$destination_check->execute()) {
                        throw new RuntimeException('Destination check execute failed: ' . $destination_check->error);
                    }

                    $destination_row = $destination_check->get_result()->fetch_assoc();
                    $destination_check->close();

                    if (!$destination_row) {
                        throw new DomainException('Destination not found.');
                    }

                    $history_name = (string)$destination_row['name'];
                    $history_id = (string)$dest_id;

                    // Check both name-based and numeric-ID-based visitor history.
                    $history_check = $conn->prepare(
                        "SELECT id
                         FROM visitors
                         WHERE BINARY destination = BINARY ?
                            OR BINARY destination = BINARY ?
                         LIMIT 1"
                    );

                    if (!$history_check) {
                        throw new RuntimeException('Destination history prepare failed: ' . $conn->error);
                    }

                    $history_check->bind_param('ss', $history_name, $history_id);

                    if (!$history_check->execute()) {
                        throw new RuntimeException('Destination history execute failed: ' . $history_check->error);
                    }

                    $history_check->store_result();
                    $has_history = $history_check->num_rows > 0;
                    $history_check->close();

                    if ($has_history && $name !== $history_name) {
                        throw new DomainException(
                            'This destination has visitor history and cannot be renamed without preserving those historical references.'
                        );
                    }

                    // Prevent duplicate destination names.
                    $duplicate_check = $conn->prepare(
                        "SELECT id
                         FROM destinations
                         WHERE name = ? AND id <> ?
                         LIMIT 1"
                    );

                    if (!$duplicate_check) {
                        throw new RuntimeException('Destination duplicate check prepare failed: ' . $conn->error);
                    }

                    $duplicate_check->bind_param('si', $name, $dest_id);

                    if (!$duplicate_check->execute()) {
                        throw new RuntimeException('Destination duplicate check execute failed: ' . $duplicate_check->error);
                    }

                    $duplicate_check->store_result();
                    $duplicate_exists = $duplicate_check->num_rows > 0;
                    $duplicate_check->close();

                    if ($duplicate_exists) {
                        throw new DomainException('Another destination already has that name.');
                    }

                    // Update the destination name.
                    $update_dest = $conn->prepare(
                        "UPDATE destinations
                         SET name = ?
                         WHERE id = ?"
                    );

                    if (!$update_dest) {
                        throw new RuntimeException('Destination update prepare failed: ' . $conn->error);
                    }

                    $update_dest->bind_param('si', $name, $dest_id);

                    if (!$update_dest->execute()) {
                        throw new RuntimeException('Destination update execute failed: ' . $update_dest->error);
                    }

                    $update_dest->close();

                    if (!writeAuditLog(
                        $conn,
                        'destination_updated',
                        'Updated destination name.',
                        'destination',
                        (int)$dest_id,
                        ['name' => $history_name],
                        ['name' => $name]
                    )) {
                        throw new RuntimeException('Could not record destination update in audit log.');
                    }

                    if (!$conn->commit()) {
                        throw new RuntimeException('Destination update commit failed: ' . $conn->error);
                    }

                    add_success('Destination updated successfully.');

                } catch (DomainException $e) {
                    $conn->rollback();
                    add_error($e->getMessage());

                } catch (Throwable $e) {
                    $conn->rollback();
                    error_log('Edit destination failed: ' . $e->getMessage());
                    add_error('Unable to update the destination right now.');
                }

                break;


             // ---------------------------------------------------------
            // Delete destination only when no administrators, visitors,
            // or keycards are associated with it.
            // ---------------------------------------------------------
            case 'delete_dest':
                $dest_id = filter_var($_POST['dest_id'] ?? null, FILTER_VALIDATE_INT);
                $deleteKeycards = true;

                // Destination deletion is a Super Admin-only operation.
                if (($_SESSION['role'] ?? '') !== 'super_admin') {
                    add_error('Only the Super Admin can delete destinations.');
                    break;
                }

                if (!$dest_id || $dest_id < 1 || $dest_id === 1) {
                    add_error('Select a valid destination. Director’s Office is protected.');
                    break;
                }

                try {
                    if (!$conn->begin_transaction()) {
                        throw new RuntimeException('Could not start destination deletion transaction.');
                    }

                    $destinationCheck = $conn->prepare(
                        'SELECT id, name FROM destinations WHERE id = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$destinationCheck) throw new RuntimeException($conn->error);
                    $destinationCheck->bind_param('i', $dest_id);
                    if (!$destinationCheck->execute()) throw new RuntimeException($destinationCheck->error);
                    $destinationRow = $destinationCheck->get_result()->fetch_assoc();
                    $destinationCheck->close();
                    if (!$destinationRow) throw new DomainException('Destination not found.');

                    // Never remove administrators or their accounts as a side effect.
                    $adminCheck = $conn->prepare(
                        'SELECT id FROM users WHERE destination_id = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$adminCheck) throw new RuntimeException($conn->error);
                    $adminCheck->bind_param('i', $dest_id);
                    if (!$adminCheck->execute()) throw new RuntimeException($adminCheck->error);
                    $adminCheck->store_result();
                    $hasAdmins = $adminCheck->num_rows > 0;
                    $adminCheck->close();
                    if ($hasAdmins) {
                        throw new DomainException('This destination still has assigned administrators. Reassign them or delete the accounts in Administrator Accounts. When deleting the final administrator, you can also choose to delete this destination.');
                    }

                    // Never delete or rewrite visitor records.
                    $destinationName = (string)$destinationRow['name'];
                    $destinationIdString = (string)$dest_id;
                    $visitorCheck = $conn->prepare(
                        'SELECT id FROM visitors WHERE destination = ? OR destination = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$visitorCheck) throw new RuntimeException($conn->error);
                    $visitorCheck->bind_param('ss', $destinationIdString, $destinationName);
                    if (!$visitorCheck->execute()) throw new RuntimeException($visitorCheck->error);
                    $visitorCheck->store_result();
                    $hasVisitors = $visitorCheck->num_rows > 0;
                    $visitorCheck->close();
                    if ($hasVisitors) {
                        throw new DomainException('This destination has visitor records. They must be preserved, so the destination cannot be deleted.');
                    }

                    // Notifications are retained as historical records too.
                    $notificationCheck = $conn->prepare(
                        'SELECT id FROM notifications WHERE destination_id = ? LIMIT 1 FOR UPDATE'
                    );
                    if (!$notificationCheck) throw new RuntimeException($conn->error);
                    $notificationCheck->bind_param('i', $dest_id);
                    if (!$notificationCheck->execute()) throw new RuntimeException($notificationCheck->error);
                    $notificationCheck->store_result();
                    $hasNotifications = $notificationCheck->num_rows > 0;
                    $notificationCheck->close();
                    if ($hasNotifications) {
                        throw new DomainException('This destination is referenced by notification history. Preserve those records before deleting it.');
                    }

                    $cardCheck = $conn->prepare(
                        'SELECT id, is_assigned FROM keycards WHERE destination_id = ? FOR UPDATE'
                    );
                    if (!$cardCheck) throw new RuntimeException($conn->error);
                    $cardCheck->bind_param('i', $dest_id);
                    if (!$cardCheck->execute()) throw new RuntimeException($cardCheck->error);
                    $cardResult = $cardCheck->get_result();
                    $hasCards = false;
                    $hasAssignedCards = false;
                    while ($card = $cardResult->fetch_assoc()) {
                        $hasCards = true;
                        if ((int)$card['is_assigned'] === 1) $hasAssignedCards = true;
                    }
                    $cardCheck->close();

                    if ($hasAssignedCards) {
                        throw new DomainException('One or more keycards are currently assigned. Check them in or release them before deleting this destination.');
                    }

                    if ($hasCards && $deleteKeycards) {
                        $cardHistoryCheck = $conn->prepare(
                            'SELECT v.id
                             FROM visitors v
                             INNER JOIN keycards k ON k.id = v.keycard_id
                             WHERE k.destination_id = ?
                             LIMIT 1 FOR UPDATE'
                        );
                        if (!$cardHistoryCheck) throw new RuntimeException($conn->error);
                        $cardHistoryCheck->bind_param('i', $dest_id);
                        if (!$cardHistoryCheck->execute()) throw new RuntimeException($cardHistoryCheck->error);
                        $cardHistoryCheck->store_result();
                        $hasCardHistory = $cardHistoryCheck->num_rows > 0;
                        $cardHistoryCheck->close();
                        if ($hasCardHistory) {
                            throw new DomainException('Keycards from this destination are linked to visitor history and cannot be deleted.');
                        }

                        $deleteCards = $conn->prepare(
                            'DELETE FROM keycards WHERE destination_id = ? AND is_assigned = 0'
                        );
                        if (!$deleteCards) throw new RuntimeException($conn->error);
                        $deleteCards->bind_param('i', $dest_id);
                        if (!$deleteCards->execute()) throw new RuntimeException($deleteCards->error);
                        $deleteCards->close();
                    }

                    $deleteDestination = $conn->prepare('DELETE FROM destinations WHERE id = ?');
                    if (!$deleteDestination) throw new RuntimeException($conn->error);
                    $deleteDestination->bind_param('i', $dest_id);
                    if (!$deleteDestination->execute() || $deleteDestination->affected_rows !== 1) {
                        throw new RuntimeException('Destination delete did not affect exactly one row.');
                    }
                    $deleteDestination->close();

                    if (!writeAuditLog(
                        $conn,
                        'destination_deleted',
                        'Deleted destination ' . $destinationName . ' and its eligible unassigned keycards.',
                        'destination',
                        (int)$dest_id,
                        ['name' => $destinationName],
                        ['deleted' => true]
                    )) {
                        throw new RuntimeException('Could not record destination deletion in audit log.');
                    }

                    if (!$conn->commit()) throw new RuntimeException('Could not commit destination deletion.');
                    add_success('Destination “' . $destinationName . '” and its eligible unassigned keycards were deleted.');
                } catch (DomainException $e) {
                    $conn->rollback();
                    add_error($e->getMessage());
                } catch (Throwable $e) {
                    $conn->rollback();
                    error_log('Delete destination failed: ' . $e->getMessage());
                    add_error('Unable to delete this destination right now. No changes were saved.');
                }
                break;

            // ---------------------------------------------------------
            // Assign a new keycard range to a destination.
            // ---------------------------------------------------------
            case 'assign_range':
                $dest_id = filter_var($_POST['destination_id'] ?? null, FILTER_VALIDATE_INT);
                $start_number = filter_var($_POST['start_number'] ?? null, FILTER_VALIDATE_INT);
                $count = filter_var($_POST['count'] ?? null, FILTER_VALIDATE_INT);

                if (
                    !$dest_id || $dest_id < 1 ||
                    !$start_number || $start_number < 1 || $start_number > 999999 ||
                    !$count || $count < 1
                ) {
                    add_error('Enter a valid destination, starting number, and card count.');
                    break;
                }

                if ($count > (999999 - $start_number + 1)) {
                    add_error('The requested range exceeds the maximum six-digit keycard number.');
                    break;
                }

                $end_number = $start_number + $count - 1;

                if (!$conn->begin_transaction()) {
                    error_log('Assign range transaction start failed: ' . $conn->error);
                    add_error('Unable to assign the range right now.');
                    break;
                }

                try {
                    // Lock the destination before checking or changing its card pool.
                    $destination_check = $conn->prepare(
                        "SELECT id FROM destinations WHERE id = ? LIMIT 1 FOR UPDATE"
                    );

                    if (!$destination_check) {
                        throw new RuntimeException($conn->error);
                    }

                    $destination_check->bind_param('i', $dest_id);

                    if (!$destination_check->execute()) {
                        throw new RuntimeException($destination_check->error);
                    }

                    $destination_check->store_result();
                    $destination_exists = $destination_check->num_rows > 0;
                    $destination_check->close();

                    if (!$destination_exists) {
                        throw new DomainException('Destination not found.');
                    }

                    // Do not replace an existing keycard pool.
                    $existing_cards = $conn->prepare(
                        "SELECT id FROM keycards
                         WHERE destination_id = ?
                         LIMIT 1 FOR UPDATE"
                    );

                    if (!$existing_cards) {
                        throw new RuntimeException($conn->error);
                    }

                    $existing_cards->bind_param('i', $dest_id);

                    if (!$existing_cards->execute()) {
                        throw new RuntimeException($existing_cards->error);
                    }

                    $existing_cards->store_result();
                    $destination_has_cards = $existing_cards->num_rows > 0;
                    $existing_cards->close();

                    if ($destination_has_cards) {
                        throw new DomainException(
                            'This destination already has keycards. The range cannot be replaced automatically.'
                        );
                    }

                    // Check for globally used numbers inside the transaction.
                    $conflict_stmt = $conn->prepare(
                        "SELECT card_number FROM keycards
                         WHERE card_number BETWEEN ? AND ?
                         LIMIT 1 FOR UPDATE"
                    );

                    if (!$conflict_stmt) {
                        throw new RuntimeException($conn->error);
                    }

                    $conflict_stmt->bind_param('ii', $start_number, $end_number);

                    if (!$conflict_stmt->execute()) {
                        throw new RuntimeException($conflict_stmt->error);
                    }

                    $conflict_stmt->store_result();
                    $has_conflict = $conflict_stmt->num_rows > 0;
                    $conflict_stmt->close();

                    if ($has_conflict) {
                        throw new DomainException(
                            'One or more numbers in this range are already used by another keycard.'
                        );
                    }

                    // Create the requested number of cards.
                    $insert_card = $conn->prepare(
                        "INSERT INTO keycards (card_number, destination_id, is_assigned)
                         VALUES (?, ?, 0)"
                    );

                    if (!$insert_card) {
                        throw new RuntimeException($conn->error);
                    }

                    for ($number = $start_number; $number <= $end_number; $number++) {
                        $insert_card->bind_param('ii', $number, $dest_id);

                        if (!$insert_card->execute()) {
                            $insert_error = $insert_card->error;
                            $insert_card->close();
                            throw new RuntimeException($insert_error);
                        }
                    }

                    $insert_card->close();

                    // Save the configured range.
                    $range_update = $conn->prepare(
                        "UPDATE destinations
                         SET range_start = ?, range_end = ?
                         WHERE id = ?"
                    );

                    if (!$range_update) {
                        throw new RuntimeException($conn->error);
                    }

                    $range_update->bind_param(
                        'iii',
                        $start_number,
                        $end_number,
                        $dest_id
                    );

                    if (!$range_update->execute()) {
                        $update_error = $range_update->error;
                        $range_update->close();
                        throw new RuntimeException($update_error);
                    }

                    $range_update->close();

                    if (!$conn->commit()) {
                        throw new RuntimeException($conn->error);
                    }

                    add_success('Keycard range assigned and cards created successfully.');

                } catch (DomainException $e) {
                    $conn->rollback();
                    add_error($e->getMessage());

                } catch (Throwable $e) {
                    $conn->rollback();
                    error_log('Assign range failed: ' . $e->getMessage());
                    add_error('The keycard range could not be assigned. No changes were saved.');
                }

                break;


            // ---------------------------------------------------------
            // Ensure at least 20 total keycards exist for a destination.
            // ---------------------------------------------------------
case 'ensure_min':
    $dest_id = filter_input(INPUT_POST, 'dest_id', FILTER_VALIDATE_INT);

    if (!$dest_id || $dest_id < 1) {
        add_error('Invalid destination selected.');
        break;
    }

    try {
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('Could not start transaction.');
        }

        // Lock the destination before checking or changing its keycards.
        $dest_stmt = $conn->prepare(
            "SELECT range_start, range_end
             FROM destinations
             WHERE id = ?
             LIMIT 1
             FOR UPDATE"
        );

        if (!$dest_stmt) {
            throw new RuntimeException('Could not prepare destination lookup.');
        }

        $dest_stmt->bind_param("i", $dest_id);

        if (!$dest_stmt->execute()) {
            throw new RuntimeException('Could not execute destination lookup.');
        }

        $destination = $dest_stmt->get_result()->fetch_assoc();
        $dest_stmt->close();

        if (!$destination) {
            throw new DomainException('Destination not found.');
        }

        $range_start = (int) $destination['range_start'];
        $range_end = (int) $destination['range_end'];

        if (
            $range_start < 1 ||
            $range_end < $range_start ||
            $range_end > 999999
        ) {
            throw new DomainException('This destination does not have a valid keycard range.');
        }

        // Lock the destination's existing keycards.
        $cards_stmt = $conn->prepare(
            "SELECT id
             FROM keycards
             WHERE destination_id = ?
             FOR UPDATE"
        );

        if (!$cards_stmt) {
            throw new RuntimeException('Could not prepare keycard count lookup.');
        }

        $cards_stmt->bind_param("i", $dest_id);

        if (!$cards_stmt->execute()) {
            throw new RuntimeException('Could not execute keycard count lookup.');
        }

        $cards_result = $cards_stmt->get_result();
        $total_cards = $cards_result->num_rows;
        $cards_stmt->close();

        $needed = max(0, 20 - $total_cards);

        if ($needed === 0) {
            $conn->commit();
            add_success('This destination already has at least 20 keycards.');
            break;
        }

        // Lock and collect numbers already used within this range.
        $used_stmt = $conn->prepare(
            "SELECT card_number
             FROM keycards
             WHERE card_number BETWEEN ? AND ?
             FOR UPDATE"
        );

        if (!$used_stmt) {
            throw new RuntimeException('Could not prepare used-number lookup.');
        }

        $used_stmt->bind_param("ii", $range_start, $range_end);

        if (!$used_stmt->execute()) {
            throw new RuntimeException('Could not execute used-number lookup.');
        }

        $used_result = $used_stmt->get_result();
        $used_numbers = [];

        while ($row = $used_result->fetch_assoc()) {
            $used_numbers[(int) $row['card_number']] = true;
        }

        $used_stmt->close();

        $available_numbers = [];

        for ($number = $range_start; $number <= $range_end && count($available_numbers) < $needed; $number++) {
            if (!isset($used_numbers[$number])) {
                $available_numbers[] = $number;
            }
        }

        if (count($available_numbers) < $needed) {
            throw new DomainException(
                'There are not enough unused numbers in this destination range. Update the range first.'
            );
        }

        $insert_stmt = $conn->prepare(
            "INSERT INTO keycards (card_number, destination_id, is_assigned)
             VALUES (?, ?, 0)"
        );

        if (!$insert_stmt) {
            throw new RuntimeException('Could not prepare keycard insertion.');
        }

        foreach ($available_numbers as $card_number) {
            $insert_stmt->bind_param("ii", $card_number, $dest_id);

            if (!$insert_stmt->execute()) {
                throw new RuntimeException('Could not insert a keycard.');
            }
        }

        $insert_stmt->close();

        if (!$conn->commit()) {
            throw new RuntimeException('Could not commit keycard changes.');
        }

        add_success(count($available_numbers) . ' keycard(s) added successfully.');

    } catch (DomainException $e) {
        $conn->rollback();
        add_error($e->getMessage());

    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Ensure minimum keycards failed: ' . $e->getMessage());
        add_error('Unable to add keycards right now. No changes were saved.');
    }

    break;


            // ---------------------------------------------------------
            // Reset a destination administrator's login.
            // ---------------------------------------------------------
            case 'reset_login':
                $dest_id = filter_var($_POST['dest_id'] ?? null, FILTER_VALIDATE_INT);

                if (!$dest_id || $dest_id < 1) {
                    add_error('Select a valid destination.');
                    break;
                }

                $admin_stmt = $conn->prepare(
                    "SELECT id, username
                     FROM users
                     WHERE destination_id = ?
                       AND role = 'destination_admin'
                     LIMIT 1"
                );

                if (!$admin_stmt) {
                    error_log('Reset login prepare failed: ' . $conn->error);
                    add_error('Unable to reset the administrator login right now.');
                    break;
                }

                $admin_stmt->bind_param('i', $dest_id);

                if (!$admin_stmt->execute()) {
                    error_log('Reset login execute failed: ' . $admin_stmt->error);
                    $admin_stmt->close();
                    add_error('Unable to reset the administrator login right now.');
                    break;
                }

                $admin_row = $admin_stmt->get_result()->fetch_assoc();
                $admin_stmt->close();

                if (!$admin_row) {
                    add_error('No destination administrator account was found.');
                    break;
                }

                try {
                    $temporary_password = bin2hex(random_bytes(6));
                    $password_hash = password_hash($temporary_password, PASSWORD_DEFAULT);
                } catch (Throwable $e) {
                    error_log('Reset login password generation or hashing failed: ' . $e->getMessage());
                    add_error('Unable to generate a temporary password.');
                    break;
                }

                $reset_stmt = $conn->prepare(
                    "UPDATE users
                     SET password = ?, must_change_password = 1,
                         active_session_token = NULL
                     WHERE id = ?"
                );

                if (!$reset_stmt) {
                    error_log('Reset login update prepare failed: ' . $conn->error);
                    add_error('Unable to reset the administrator login right now.');
                    break;
                }

                $admin_id = (int)$admin_row['id'];
                $reset_stmt->bind_param('si', $password_hash, $admin_id);

                if ($reset_stmt->execute() && $reset_stmt->affected_rows === 1) {
                    $_SESSION['reset_credentials'] = [
                        'username' => $admin_row['username'],
                        'password' => $temporary_password
                    ];

                    add_success('Administrator login reset successfully. Copy the temporary credentials below.');
                } else {
                    error_log('Reset login update failed: ' . $reset_stmt->error);
                    add_error('Administrator login could not be reset.');
                }

                $reset_stmt->close();
                break;


            // ---------------------------------------------------------
            // Delete all keycards for a destination only if safe.
            // ---------------------------------------------------------
case 'batch_delete_keycards':
    $dest_id = filter_input(INPUT_POST, 'dest_id', FILTER_VALIDATE_INT);

    if (!$dest_id || $dest_id < 1) {
        add_error('Invalid destination selected.');
        break;
    }

    try {
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('Could not start transaction.');
        }

        // Lock the destination first.
        $dest_stmt = $conn->prepare(
            "SELECT id
             FROM destinations
             WHERE id = ?
             LIMIT 1
             FOR UPDATE"
        );

        if (!$dest_stmt) {
            throw new RuntimeException('Could not prepare destination lookup.');
        }

        $dest_stmt->bind_param("i", $dest_id);

        if (!$dest_stmt->execute()) {
            throw new RuntimeException('Could not execute destination lookup.');
        }

        $destination = $dest_stmt->get_result()->fetch_assoc();
        $dest_stmt->close();

        if (!$destination) {
            throw new DomainException('Destination not found.');
        }

        // Lock every keycard belonging to this destination.
        $cards_stmt = $conn->prepare(
            "SELECT id, is_assigned
             FROM keycards
             WHERE destination_id = ?
             FOR UPDATE"
        );

        if (!$cards_stmt) {
            throw new RuntimeException('Could not prepare keycard lookup.');
        }

        $cards_stmt->bind_param("i", $dest_id);

        if (!$cards_stmt->execute()) {
            throw new RuntimeException('Could not execute keycard lookup.');
        }

        $cards_result = $cards_stmt->get_result();
        $card_ids = [];
        $has_assigned_cards = false;

        while ($card = $cards_result->fetch_assoc()) {
            $card_ids[] = (int) $card['id'];

            if ((int) $card['is_assigned'] === 1) {
                $has_assigned_cards = true;
            }
        }

        $cards_stmt->close();

        if ($has_assigned_cards) {
            throw new DomainException(
                'Cannot delete this keycard pool because one or more keycards are assigned.'
            );
        }

        if (count($card_ids) === 0) {
            $conn->commit();
            add_success('There are no keycards to delete for this destination.');
            break;
        }

        // Check visitor history before deleting any cards.
        $history_stmt = $conn->prepare(
            "SELECT id
             FROM visitors
             WHERE keycard_id IN (
                 SELECT id
                 FROM keycards
                 WHERE destination_id = ?
             )
             LIMIT 1
             FOR UPDATE"
        );

        if (!$history_stmt) {
            throw new RuntimeException('Could not prepare visitor history lookup.');
        }

        $history_stmt->bind_param("i", $dest_id);

        if (!$history_stmt->execute()) {
            throw new RuntimeException('Could not execute visitor history lookup.');
        }

        $has_history = $history_stmt->get_result()->num_rows > 0;
        $history_stmt->close();

        if ($has_history) {
            throw new DomainException(
                'Cannot delete this keycard pool because visitor records are linked to its keycards.'
            );
        }

        // Delete only after all checks have passed.
        $delete_stmt = $conn->prepare(
            "DELETE FROM keycards
             WHERE destination_id = ?
             AND is_assigned = 0"
        );

        if (!$delete_stmt) {
            throw new RuntimeException('Could not prepare keycard deletion.');
        }

        $delete_stmt->bind_param("i", $dest_id);

        if (!$delete_stmt->execute()) {
            throw new RuntimeException('Could not delete keycards.');
        }

        $deleted_count = $delete_stmt->affected_rows;
        $delete_stmt->close();

        if (!$conn->commit()) {
            throw new RuntimeException('Could not commit keycard deletion.');
        }

        add_success($deleted_count . ' keycard(s) deleted successfully.');

    } catch (DomainException $e) {
        $conn->rollback();
        add_error($e->getMessage());

    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Batch keycard deletion failed: ' . $e->getMessage());
        add_error('Unable to delete keycards right now. No changes were saved.');
    }

    break;


            default:
                add_error('Unknown or invalid action.');
                break;
        }
    }

    // Post/Redirect/Get prevents accidental form resubmission.
    $_SESSION['messages'] = $messages;
    header('Location: destinations.php');
    exit;
}

if (isset($_SESSION['messages'])) {
    $messages = $_SESSION['messages'];
    unset($_SESSION['messages']);
}

if (isset($_SESSION['destination_flash']) && is_array($_SESSION['destination_flash'])) {
    $destinationFlash = $_SESSION['destination_flash'];
    unset($_SESSION['destination_flash']);
    $flashText = (string)($destinationFlash['message'] ?? '');
    if (($destinationFlash['type'] ?? '') === 'success') {
        add_success($flashText);
    } else {
        add_error($flashText);
    }
}

// fetch destinations
$destinations = [];
$res = $conn->query("SELECT id, name FROM destinations ORDER BY name ASC");
if ($res) while ($r = $res->fetch_assoc()) $destinations[] = $r;

// Helper to get keycard counts per destination.
function get_keycard_counts($conn, $dest_id) {
    $stmt = $conn->prepare(
        "SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN is_assigned = 0 THEN 1 ELSE 0 END) AS available
         FROM keycards
         WHERE destination_id = ?"
    );

    if (!$stmt) {
        error_log('Keycard counts prepare failed: ' . $conn->error);
        return null;
    }

    $stmt->bind_param("i", $dest_id);

    if (!$stmt->execute()) {
        error_log('Keycard counts execute failed: ' . $stmt->error);
        $stmt->close();
        return null;
    }

    $result = $stmt->get_result();
    $counts = $result->fetch_assoc();
    $stmt->close();

    if (!$counts) {
        error_log('Keycard counts returned no result.');
        return null;
    }

    return [
        'total' => (int) $counts['total'],
        'available' => (int) $counts['available']
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Destinations — Management</title>
  <link rel="stylesheet" href="style.css">
  <link rel="stylesheet" href="admin-ui.css">
</head>
<body class="admin-layout destinations-page">
  <aside class="admin-sidebar">
    <div class="admin-brand">
      <img src="ui_logo-removebg-preview.png" alt="Visitor Management logo">
      <span>Visitor Management</span>
    </div>
    <nav class="admin-nav" aria-label="Administrator navigation">
      <a href="admin_dashboard.php"><span class="nav-icon" aria-hidden="true">▦</span><span class="nav-label">Dashboard</span></a>
      <a href="destinations.php" class="active" aria-current="page"><span class="nav-icon" aria-hidden="true">⌂</span><span class="nav-label">Manage Destinations</span></a>
      <?php if (($_SESSION['role'] ?? '') === 'super_admin'): ?>
      <a href="admin_management.php"><span class="nav-icon" aria-hidden="true">♙</span><span class="nav-label">Administrator Accounts</span></a>
      <?php endif; ?>
      <a href="backup_records.php"><span class="nav-icon" aria-hidden="true">⇩</span><span class="nav-label">Export Records</span></a>
      <a href="logout.php" class="nav-logout"><span class="nav-icon" aria-hidden="true">↪</span><span class="nav-label">Logout</span></a>
    </nav>
  </aside>
  <div class="admin-main">
    <header class="admin-topbar">
      <div>
        <span class="topbar-eyebrow">ADMINISTRATION</span>
        <strong>Visitor Management System</strong>
      </div>
      <div class="topbar-account">
        <span class="account-avatar" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr((string)($_SESSION['username'] ?? 'A'), 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
        <span><strong><?= htmlspecialchars((string)($_SESSION['username'] ?? 'Administrator'), ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)($_SESSION['role'] ?? 'administrator'))), ENT_QUOTES, 'UTF-8') ?></small></span>
      </div>
    </header>
    <div class="admin-content">
    <main class="container destinations-main">
    <div class="top-actions">
      <div>
        <h2>Destinations Management</h2>
<div class="muted">Manage destinations and their keycard pools (super admin and director)</div>
      </div>
      <div class="toolbar">
        <?php if (($_SESSION['role'] ?? '') === 'super_admin'): ?>
        <a href="admin_management.php" class="small-btn">Administrator Accounts</a>
        <?php endif; ?>
        <a href="admin_dashboard.php" class="small-btn">Dashboard</a>
      </div>
    </div>

    <div class="messages">
  <?php foreach ($messages['success'] as $m): ?>
<div class="ok"><?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endforeach; ?>

  <?php foreach ($messages['error'] as $m): ?>
    <div class="err"><?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endforeach; ?>
</div>

<?php if (isset($_SESSION['reset_credentials'])):
    $resetCredentials = $_SESSION['reset_credentials'];
?>
  <div class="card" style="margin-bottom:14px;border:1px solid #bfe6c7;">
    <h3 style="margin-top:0;color:#117a37;">Temporary Login Credentials</h3>

    <p>
      Username:
      <strong><?= htmlspecialchars($resetCredentials['username'], ENT_QUOTES, 'UTF-8') ?></strong>
    </p>

    <label for="temporaryPassword">Temporary password</label>

    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:6px;">
      <input
        id="temporaryPassword"
        type="text"
        value="<?= htmlspecialchars($resetCredentials['password'], ENT_QUOTES, 'UTF-8') ?>" aria-label="Temporary password"
        readonly
        autocomplete="off"
        spellcheck="false"
        style="padding:10px;font-family:monospace;font-size:16px;width:220px;max-width:100%;"
      >

      <button
        type="button"
        class="small-btn success"
        onclick="copyTemporaryPassword()"
      >Copy password</button>
    </div>

    <p class="muted">
      Copy and share securely. The administrator must change this password after signing in.
      This panel remains available in this signed-in session until you dismiss it.
    </p>

    <span id="copyStatus" role="status" aria-live="polite"></span>
    <form method="POST" style="margin-top:10px;">
      <input type="hidden" name="action" value="dismiss_credentials">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
      <button type="submit" class="small-btn">Dismiss credentials</button>
    </form>
  </div>
<?php endif; ?>

    <div class="card">
      <!-- Create new destination -->
      <form method="POST" style="display:flex; gap:8px; align-items:center; margin-bottom:12px;">
        <input type="hidden" name="action" value="create_dest">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
        <input name="name" placeholder="Create A New Destination" style="flex:1;padding:8px;border-radius:6px;border:1px solid #ddd" required aria-label="Create A New Destination">
        <button type="submit" class="small-btn success">Create</button>
      </form>

      <table>
        <thead>
          <tr>
            <th style="width:50px">#</th>
            <th style="width:25%">Destination</th>
            <th>Keycard Pool</th>
            <th style="width:320px">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (count($destinations) === 0): ?>
            <tr><td colspan="4" class="muted" style="padding:20px">No destinations yet.</td></tr>
          <?php endif; ?>

          <?php foreach ($destinations as $i => $dest):
            $counts = get_keycard_counts($conn, $dest['id']);
          ?>
            <tr>
              <td><?= $i+1 ?></td>
              <td>
                <strong><?= htmlspecialchars($dest['name']) ?></strong>
                <div class="muted">ID: <?= $dest['id'] ?></div>
              </td>
              <td>
<?php if ($counts === null): ?>
    <div class="muted" style="margin-bottom:8px; color:#b02a37;">
        Unable to load keycard counts. Please reload the page.
    </div>
<?php else: ?>
    <div style="margin-bottom:8px">
        <strong>Total:</strong> <?= $counts['total'] ?>
        &nbsp;
        <strong>Available:</strong> <?= $counts['available'] ?>
    </div>
<?php endif; ?>
                <details>
                  <summary>View / Manage Keycards</summary>

                  <table class="keycard-table" role="grid" style="margin-top:8px;">
                    <tr style="background:#f7f9fc;">
                      <th style="width:120px;padding:8px">Card #</th>
                      <th style="width:120px;padding:8px">Status</th>
                      <th style="width:260px;padding:8px">Edit</th>
                      <th style="padding:8px">Other actions</th>
                    </tr>

<?php
$stmt = $conn->prepare(
    "SELECT id, card_number, is_assigned
     FROM keycards
     WHERE destination_id = ?
     ORDER BY card_number ASC
     LIMIT 200"
);

if (!$stmt) {
    error_log('Keycard listing prepare failed: ' . $conn->error);
?>
    <tr>
        <td colspan="4" class="muted" style="padding:10px;">
            Unable to load keycards. Please reload the page.
        </td>
    </tr>
<?php
} else {
    $stmt->bind_param("i", $dest['id']);

    if (!$stmt->execute()) {
        error_log('Keycard listing execute failed: ' . $stmt->error);
?>
        <tr>
            <td colspan="4" class="muted" style="padding:10px;">
                Unable to load keycards. Please reload the page.
            </td>
        </tr>
<?php
    } else {
        $res = $stmt->get_result();

        while ($r = $res->fetch_assoc()):
?>
                      <tr>
                        <td style="padding:8px;"><?= str_pad($r['card_number'], 6, "0", STR_PAD_LEFT) ?></td>
                        <td style="padding:8px;"><?= $r['is_assigned'] ? '<span style="color:#b02a37;font-weight:600">Assigned</span>' : '<span style="color:#117a37;font-weight:600">Available</span>' ?></td>

<!-- inline edit form (card number only) -->
                         <td style="padding:8px">
                          <form method="POST" class="inline-form" style="display:flex; gap:6px; align-items:center;">
                            <input type="hidden" name="action" value="edit_card">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="card_id" value="<?= $r['id'] ?>">
                            <input name="card_number" value="<?= htmlspecialchars(str_pad($r['card_number'],6,"0",STR_PAD_LEFT)) ?>" aria-label="Card number" pattern="\d{1,6}" title="1 to 6 digits" style="width:90px;padding:6px;border:1px solid #ddd;border-radius:6px;">
                            <button type="submit" class="small-btn">Save</button>
                          </form>
                        </td>

                        <td style="padding:8px">
                          <!-- Reassign -->
                          <form method="POST" style="display:inline-block; margin-right:6px;">
                            <input type="hidden" name="action" value="reassign_card">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="card_id" value="<?= $r['id'] ?>">
                            <select name="new_dest_id" aria-label="New destination" style="padding:6px;border:1px solid #ddd;border-radius:6px;">
                              <?php foreach ($destinations as $d): ?>
                                <option value="<?= $d['id'] ?>" <?= $d['id']==$dest['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                              <?php endforeach; ?>
                            </select>
                            <button type="submit" class="small-btn">Move</button>
                          </form>

                          <!-- Delete -->
                          <form method="POST" style="display:inline-block;" onsubmit="return confirm('Delete this card?');">
                            <input type="hidden" name="action" value="delete_card">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="card_id" value="<?= $r['id'] ?>">
                            <button type="submit" class="small-btn danger">Delete</button>
                          </form>

<?php if (($_SESSION['role'] ?? '') === 'super_admin' && (int)$r['is_assigned'] === 1): ?>
                          <form method="POST" action="superadmin_keycard_checkout.php"
                                style="display:block;margin-top:8px;padding-top:8px;border-top:1px solid #eee;"
                                onsubmit="return confirm('Confirm the physical keycard has been returned before checking out the visitor and releasing this card.');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="keycard_id" value="<?= (int)$r['id'] ?>">
                            <label style="display:block;font-size:12px;margin-bottom:4px;">
                              <input type="checkbox" name="physical_returned" value="yes" required>
                              Physical card returned
                            </label>
                            <input type="text" name="reason" minlength="10" maxlength="255"
                                   placeholder="Reason for recovery checkout" required
                                   style="width:100%;box-sizing:border-box;padding:6px;border:1px solid #ddd;border-radius:6px;">
                            <button type="submit" class="small-btn danger" style="margin-top:5px;">
                              Recover &amp; Check Out
                            </button>
                          </form>
<?php endif; ?>
                        </td>
                      </tr>
<?php
        endwhile;
    }

    $stmt->close();
}
?>
                  </table>

                  <div class="muted" style="margin-top:8px">Showing up to 200 cards; use the pool / ranges to create more.</div>
                </details>
              </td>

              <td>
                <form method="POST" class="inline-form" style="margin-bottom:6px;">
                  <input type="hidden" name="action" value="edit_dest">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="dest_id" value="<?= (int)$dest['id'] ?>">
                  <input type="text" name="name" value="<?= htmlspecialchars($dest['name']) ?>" aria-label="Destination name" style="padding:6px;border:1px solid #ddd;border-radius:6px;">
                  <button type="submit" class="small-btn">Save</button>
                </form>

                <?php if (($_SESSION['role'] ?? '') === 'super_admin' && (int)$dest['id'] !== 1): ?>
                <form method="POST" class="destination-delete-form" onsubmit="return confirmDestinationDelete(this, <?= json_encode($dest['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>);" style="margin-bottom:8px;">
                  <input type="hidden" name="action" value="delete_dest">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="dest_id" value="<?= (int)$dest['id'] ?>">
                  <button type="submit" class="small-btn danger">Delete Destination</button>
                </form>
                <?php endif; ?>

                <form method="POST" style="margin-bottom:6px;">
                  <input type="hidden" name="action" value="assign_range">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="destination_id" value="<?= (int)$dest['id'] ?>">
                  <div class="form-row">
                    <input name="start_number" aria-label="Starting keycard number" placeholder="000100" pattern="\d{1,6}" required style="padding:6px;border:1px solid #ddd;border-radius:6px;" title="1 to 6 digits">
                    <input name="count" aria-label="Number of keycards" type="number" value="20" min="1" style="width:70px;padding:6px;border:1px solid #ddd;border-radius:6px;">
                    <button type="submit" class="small-btn success">Assign</button>
                  </div>
                </form>

                <form method="POST">
                  <input type="hidden" name="action" value="ensure_min">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="dest_id" value="<?= (int)$dest['id'] ?>">
                  <button type="submit" class="small-btn">Ensure 20</button>
</form>
<form method="POST"
      onsubmit="return confirm('Reset this destination administrator’s password? Their current password will stop working.');"
      style="margin-bottom:6px;">
    <input type="hidden" name="action" value="reset_login">
    <input type="hidden" name="dest_id" value="<?= (int)$dest['id'] ?>">
    <input type="hidden" name="csrf_token"
           value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <button type="submit" class="small-btn">Reset Login</button>
</form>


                <!-- Batch Delete Keycards Form -->
                <form method="POST" onsubmit="return confirm('Are you sure you want to delete ALL keycards for this destination?');" style="margin-bottom:6px;">
                  <input type="hidden" name="action" value="batch_delete_keycards">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="dest_id" value="<?= (int)$dest['id'] ?>">
<button type="submit" class="small-btn danger">Delete All Keycards</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>

      <div style="margin-top:12px;">
        <a href="admin_dashboard.php" class="back-link">&larr; Back to Dashboard</a>
      </div>
    </main>
    </div>
  </div>

  <script>
  function confirmDestinationDelete(form, destinationName) {
    return window.confirm(
      'Delete destination "' + destinationName + '"?' +
      '\n\nThis removes the destination and its unassigned keycards.' +
      '\nVisitor records, notifications, assigned administrators and assigned keycards are protected. If any protected records or assignments remain, deletion will be blocked.' +
      '\nDirector’s Office is protected and will not be deleted.' +
      '\n\nThis action cannot be undone.'
    );
  }
  setTimeout(function() {
    document.querySelectorAll('.messages .ok, .messages .err').forEach(function(el) {
      el.classList.add('fade-out');
      setTimeout(function() {
        el.style.display = 'none';
      }, 700); // Match the CSS transition duration
    });
  }, 4000); // 4 seconds before fade starts

  setTimeout(function() {
    document.querySelectorAll('.confirmation-popup').forEach(function(el) {
      el.classList.add('fade-out');
      setTimeout(function() {
        el.style.display = 'none';
      }, 700);
    });
  }, 4000);
  async function copyTemporaryPassword() {
    const passwordField = document.getElementById('temporaryPassword');
    const status = document.getElementById('copyStatus');

    if (!passwordField) return;

    try {
        await navigator.clipboard.writeText(passwordField.value);
        status.textContent = 'Password copied!';
    } catch (error) {
        passwordField.focus();
        passwordField.select();

        const copied = document.execCommand('copy');
        status.textContent = copied
            ? 'Password copied!'
            : 'Copy failed. Select the password and press Ctrl+C.';
    }
}
  </script>
</body>
</html>
