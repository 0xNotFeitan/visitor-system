
<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Ensure the CSRF token exists.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrfToken = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_token']) ||
        !is_string($submittedCsrfToken) ||
        !hash_equals($_SESSION['csrf_token'], $submittedCsrfToken)
    ) {
        $error = 'Invalid security token. Refresh the page and try again.';
    } else {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $userId = (int) $_SESSION['user_id'];

        if (
            !is_string($currentPassword) ||
            !is_string($newPassword) ||
            !is_string($confirmPassword)
        ) {
            $error = 'Invalid password input. Please try again.';
        } elseif (strlen($newPassword) < 12) {
            $error = 'Your new password must be at least 12 characters long.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'The new passwords do not match.';
        } else {
            $stmt = $conn->prepare(
                'SELECT password, must_change_password
                 FROM users
                 WHERE id = ?
                 LIMIT 1'
            );

            if (!$stmt) {
                error_log('Could not prepare password verification query.');
                $error = 'A system error occurred. Please try again.';
            } else {
                $stmt->bind_param('i', $userId);

                if (!$stmt->execute()) {
                    error_log('Could not execute password verification query.');
                    $stmt->close();
                    $error = 'A system error occurred. Please try again.';
                } else {
                    $result = $stmt->get_result();
                    $user = $result ? $result->fetch_assoc() : null;
                    $stmt->close();

                    if (!$user) {
                        $error = 'Your current password is incorrect.';
                    } elseif (!password_verify($currentPassword, $user['password'])) {
                        $error = 'Your current password is incorrect.';
                    } elseif (password_verify($newPassword, $user['password'])) {
                        $error = 'Choose a password different from your current password.';
                    } else {
$newPasswordHash = password_hash(
    $newPassword,
    PASSWORD_DEFAULT
);

$stmt = $conn->prepare(
                                'UPDATE users
                                 SET password = ?, must_change_password = 0
                                 WHERE id = ?'
                            );

                            if (!$stmt) {
                                error_log('Could not prepare password update query.');
                                $error = 'The password could not be updated. Please try again.';
                            } else {
                                $stmt->bind_param(
                                    'si',
                                    $newPasswordHash,
                                    $userId
                                );

                                if ($stmt->execute() && $stmt->affected_rows === 1) {
                                    $stmt->close();

                                    $_SESSION['must_change_password'] = 0;
                                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                                    header('Location: admin_dashboard.php');
                                    exit;
                                }

                                error_log('Could not update administrator password.');
                                $stmt->close();

                                $error = 'The password could not be updated. Please try again.';
                            }
                        }
                    }
                }
            }
        }
    }

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Change Password</title>
    <link rel="stylesheet" href="style.css">
    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f4f7fb;
            margin: 0;
            padding: 24px;
            color: #222;
        }
        .password-card {
            max-width: 440px;
            margin: 60px auto;
            padding: 28px;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(12, 30, 63, .08);
        }
        .password-card h1 {
            margin-top: 0;
            color: #1a3a6b;
            font-size: 24px;
        }
        .password-card label {
            display: block;
            margin: 16px 0 6px;
            font-weight: 600;
        }
        .password-card input {
            box-sizing: border-box;
            width: 100%;
            padding: 11px;
            border: 1px solid #cfd8e3;
            border-radius: 6px;
        }
        .password-card button {
            width: 100%;
            margin-top: 20px;
            padding: 12px;
            border: 0;
            border-radius: 6px;
            background: #1a3a6b;
            color: #fff;
            font-weight: 600;
            cursor: pointer;
        }
        .message {
            padding: 10px;
            border-radius: 6px;
            margin-bottom: 14px;
        }
        .error {
            background: #f8d7da;
            color: #721c24;
        }
    </style>
</head>
<body>
    <main class="password-card">
        <h1>Change Your Password</h1>
        <p>Choose a new password with at least 12 characters.</p>

        <?php if ($error !== ''): ?>
            <div class="message error">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

    <form method="POST">           
                <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
            >

            <label for="current_password">Current or temporary password</label>
            <input
                id="current_password"
                type="password"
                name="current_password"
                autocomplete="current-password"
                required
            >

            <label for="new_password">New password</label>
            <input
                id="new_password"
                type="password"
                name="new_password"
                minlength="12"
                autocomplete="new-password"
                required
            >

            <label for="confirm_password">Confirm new password</label>
            <input
                id="confirm_password"
                type="password"
                name="confirm_password"
                minlength="12"
                autocomplete="new-password"
                required
            >

            <button type="submit">Update Password</button>
        </form>
    </main>
</body>
</html>
