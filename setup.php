
<?php
require_once __DIR__ . '/session_bootstrap.php';

require_once __DIR__ . '/db.php';

// Prevent browsers from caching the setup page.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$error = '';
$success = false;

// Generate a CSRF token.
if (empty($_SESSION['setup_csrf_token'])) {
    $_SESSION['setup_csrf_token'] = bin2hex(random_bytes(32));
}

/*
|--------------------------------------------------------------------------
| Check whether initial setup is still available
|--------------------------------------------------------------------------
*/
function isSetupAvailable(mysqli $conn): ?bool
{
    $result = $conn->query(
        'SELECT setup_completed
         FROM installation_status
         WHERE id = 1
         LIMIT 1'
    );

    if (!$result) {
        error_log('Could not check installation status.');
        return null;
    }

    $status = $result->fetch_assoc();

    if (!$status) {
        error_log('Installation status record is missing.');
        return null;
    }

    $setupCompleted = (int) $status['setup_completed'];

     if ($setupCompleted !== 0 && $setupCompleted !== 1) {
        error_log('Invalid installation setup status.');
        return null;
    }

    return $setupCompleted === 0;
    }

    $setupAvailable = isSetupAvailable($conn);

    if ($setupAvailable === null) {
    http_response_code(500);
    exit('Setup is temporarily unavailable. Please contact the system administrator.');
    }

    if (!$setupAvailable) {
    http_response_code(403);
    exit('Initial setup has already been completed.');
    }

/*
|--------------------------------------------------------------------------
| Process initial Super Admin creation
|--------------------------------------------------------------------------
*/
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        empty($_SESSION['setup_csrf_token']) ||
        !hash_equals($_SESSION['setup_csrf_token'], $submittedToken)
    ) {
        $error = 'Your session has expired. Refresh the page and try again.';
    } else {
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (
            !is_string($username) ||
            !is_string($password) ||
            !is_string($confirmPassword)
        ) {
            $error = 'Invalid form submission.';
        } else {
            $username = trim($username);

            if (
                strlen($username) < 3 ||
                strlen($username) > 50
            ) {
                $error = 'Username must be between 3 and 50 characters.';
            } elseif (preg_match('/^[a-zA-Z0-9_.-]+$/', $username) !== 1) {
                $error = 'Username may only contain letters, numbers, dots, underscores, and hyphens.';
            } elseif (strlen($password) < 12) {
                $error = 'Password must contain at least 12 characters.';
            } elseif (strlen($password) > 4096) {
                $error = 'Password is too long.';
            } elseif ($password !== $confirmPassword) {
                $error = 'The passwords do not match.';
            } else {
                if (!$conn->begin_transaction()) {
                    error_log('Could not start initial setup transaction.');
                    $error = 'Setup is temporarily unavailable. Please try again.';
                } else {
                    $transactionStarted = true;

                    try {
                        $passwordHash = password_hash(
                            $password,
                            PASSWORD_DEFAULT
                        );
                        if (!is_string($passwordHash)) {
                            throw new RuntimeException(
                                'Could not hash the initial administrator password.'
                            );
                        }
                        /*
                         * Lock the installation status record.
                         * This prevents simultaneous setup requests.
                         */
                        $statusStmt = $conn->prepare(
                            'SELECT setup_completed
                             FROM installation_status
                             WHERE id = 1
                             FOR UPDATE'
                        );

                        if (!$statusStmt || !$statusStmt->execute()) {
                            throw new RuntimeException(
                                'Could not lock installation status.'
                            );
                        }

                        $statusResult = $statusStmt->get_result();
                        $status = $statusResult
                            ? $statusResult->fetch_assoc()
                            : null;

                        $statusStmt->close();

                        if (
                            !$status ||
                            (int) $status['setup_completed'] !== 0
                        ) {
                            throw new RuntimeException(
                                'Initial setup is no longer available.'
                            );
                        }

                        // Confirm that no administrator account exists.
                        $userCheck = $conn->query(
                            'SELECT id FROM users LIMIT 1'
                        );

                        if (!$userCheck) {
                            throw new RuntimeException(
                                'Could not check existing administrator accounts.'
                            );
                        }

                        if ($userCheck->num_rows > 0) {
                            throw new RuntimeException(
                                'An administrator account already exists.'
                            );
                        }

                        // Create the initial Super Admin account.
                        $userStmt = $conn->prepare(
                            "INSERT INTO users
                                (username, password, role, destination_id,
                                 must_change_password)
                             VALUES (?, ?, 'super_admin', NULL, 0)"
                        );

                        if (!$userStmt) {
                            throw new RuntimeException(
                                'Could not prepare administrator creation.'
                            );
                        }

                        $userStmt->bind_param(
                            'ss',
                            $username,
                            $passwordHash
                        );

                        if (!$userStmt->execute()) {
                            $userStmt->close();
                            throw new RuntimeException(
                                'Could not create the initial administrator.'
                            );
                        }

                        $userStmt->close();

                        // Permanently mark initial setup as completed.
                        $updateStmt = $conn->prepare(
                            'UPDATE installation_status
                             SET setup_completed = 1,
                                 completed_at = NOW()
                             WHERE id = 1
                               AND setup_completed = 0'
                        );

                        if (!$updateStmt || !$updateStmt->execute()) {
                            throw new RuntimeException(
                                'Could not complete installation status update.'
                            );
                        }

                        if ($updateStmt->affected_rows !== 1) {
                            $updateStmt->close();
                            throw new RuntimeException(
                                'Installation status could not be confirmed.'
                            );
                        }

                        $updateStmt->close();

                        if (!$conn->commit()) {
                            throw new RuntimeException(
                                'Could not commit initial setup.'
                            );
                        }

                        $transactionStarted = false;
                        $success = true;

                        // Remove the setup CSRF token.
                        unset($_SESSION['setup_csrf_token']);

                    } catch (Throwable $exception) {
                        if ($transactionStarted) {
                            $conn->rollback();
                        }

                        error_log(
                            'Initial setup failed: ' . $exception->getMessage()
                        );

                        $error = 'Setup could not be completed. Please refresh the page and try again.';
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
<title>Initial Setup | Visitor Management System</title>

    <style>
        :root {
            --primary: #1d4ed8;
            --primary-hover: #1e40af;
            --text: #172033;
            --muted: #64748b;
            --border: #dbe2ea;
            --background: #f1f5f9;
            --danger: #b42318;
            --danger-bg: #fef3f2;
            --success: #067647;
            --success-bg: #ecfdf3;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100dvh;
            padding: 28px 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
            background:
                radial-gradient(circle at top left, #dbeafe 0, transparent 42%),
                var(--background);
        }

        .setup-shell {
            width: 100%;
            max-width: 460px;
        }

        .setup-brand {
            margin-bottom: 20px;
            text-align: center;
        }

        .setup-brand h1 {
            margin: 0;
            font-size: 27px;
        }

        .setup-brand p {
            margin: 8px 0 0;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.5;
        }

        .setup-card {
            padding: clamp(22px, 6vw, 34px);
            background: #fff;
            border: 1px solid #e5eaf0;
            border-radius: 18px;
            box-shadow: 0 18px 50px rgba(15, 23, 42, 0.09);
        }

        .setup-card h2 {
            margin: 0 0 9px;
            font-size: 21px;
        }

        .setup-intro {
            margin: 0 0 23px;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .setup-notice,
        .setup-error,
        .setup-success {
            margin-bottom: 19px;
            padding: 12px 14px;
            border-radius: 9px;
            font-size: 14px;
            line-height: 1.6;
        }

        .setup-notice {
            color: #1e40af;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
        }

        .setup-error {
            color: var(--danger);
            background: var(--danger-bg);
            border: 1px solid #fecdca;
        }

        .setup-success {
            color: var(--success);
            background: var(--success-bg);
            border: 1px solid #abefc6;
        }

        .setup-field {
            margin-bottom: 19px;
        }

        .setup-field label {
            display: block;
            margin-bottom: 8px;
            font-size: 14px;
            font-weight: 700;
        }

        .setup-field input {
            display: block;
            width: 100%;
            min-height: 48px;
            padding: 12px 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fff;
            color: var(--text);
            font: inherit;
            font-size: 15px;
        }

        .setup-field input:focus-visible {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(29, 78, 216, 0.14);
        }

        .setup-hint {
            display: block;
            margin-top: 7px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .setup-submit,
        .setup-login-link {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            min-height: 49px;
            padding: 13px 18px;
            border: 0;
            border-radius: 9px;
            color: #fff;
            background: var(--primary);
            font-size: 15px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .setup-submit:hover,
        .setup-login-link:hover {
            background: var(--primary-hover);
        }

        .setup-footer {
            margin: 22px 0 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
            text-align: center;
        }

        @media (max-width: 480px) {
            body {
                padding: 22px 14px;
            }

            .setup-card {
                border-radius: 14px;
            }
        }
    </style>
</head>

<body>
    <main class="setup-shell">
        <header class="setup-brand">
            <h1>Visitor Management</h1>
            <p>Initial system configuration</p>
        </header>

        <section class="setup-card" aria-labelledby="setup-heading">

            <?php if ($success): ?>

                <h2 id="setup-heading">Setup completed</h2>

                <div class="setup-success" role="status">
                    Your initial Super Admin account has been created successfully.
                    Initial setup is now permanently disabled.
                </div>

                <p class="setup-intro">
                    Sign in using the username and password you just created.
                </p>

                <a href="admin_login.php" class="setup-login-link">
                    Go to Admin Login
                </a>

            <?php else: ?>

                <h2 id="setup-heading">Create Super Admin</h2>

                <p class="setup-intro">
                    Create the first administrator account for this Visitor
                    Management System. This account will have full administrative
                    privileges.
                </p>

                <div class="setup-notice">
                    Choose a strong password and keep your login details secure.
                    This setup page will be disabled after successful completion.
                </div>

                <?php if ($error !== ''): ?>
                    <div class="setup-error" role="alert" aria-live="polite">
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="setup.php">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars(
                            $_SESSION['setup_csrf_token'],
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>"
                    >

                    <div class="setup-field">
                        <label for="username">Username</label>
                        <input
                            type="text"
                            id="username"
                            name="username"
                            minlength="3"
                            maxlength="50"
                            pattern="[a-zA-Z0-9_.-]+"
                            autocomplete="username"
                            placeholder="Choose a username"
                            required
                        >
                        <span class="setup-hint">
                            3–50 characters. Letters, numbers, dots,
                            underscores, and hyphens only.
                        </span>
                    </div>

                    <div class="setup-field">
                        <label for="password">Password</label>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            minlength="12"
                            maxlength="4096"
                            autocomplete="new-password"
                            placeholder="Create a strong password"
                            required
                        >
                        <span class="setup-hint">
                            Use at least 12 characters.
                        </span>
                    </div>

                    <div class="setup-field">
                        <label for="confirm_password">Confirm Password</label>
                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            minlength="12"
                            maxlength="4096"
                            autocomplete="new-password"
                            placeholder="Enter your password again"
                            required
                        >
                    </div>

                    <button type="submit" class="setup-submit">
                        Create Super Admin Account
                    </button>

                </form>

            <?php endif; ?>

        </section>

        <p class="setup-footer">
            Authorized system installation only.
        </p>
    </main>
</body>
</html>
