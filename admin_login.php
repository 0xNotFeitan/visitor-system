<?php
require_once __DIR__ . '/session_bootstrap.php';

require_once 'db.php';
require_once 'audit_logger.php';

// Do not cache the login page.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Check whether initial installation setup is required.
$tableCheck = $conn->query(
    "SELECT COUNT(*) AS table_count
     FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND table_name = 'installation_status'"
);

if (!$tableCheck) {
    error_log('Could not check installation status table.');
    http_response_code(503);
    exit('Login is temporarily unavailable. Please try again.');
}

$tableRow = $tableCheck->fetch_assoc();

if (!$tableRow || (int) $tableRow['table_count'] !== 1) {
    error_log('Installation status table is missing.');
    http_response_code(503);
    exit('Login is temporarily unavailable. Please contact the system administrator.');
}
    $statusResult = $conn->query(
        'SELECT setup_completed
         FROM installation_status
         WHERE id = 1
         LIMIT 1'
    );

    if (!$statusResult) {
        error_log('Could not read installation status.');
        http_response_code(503);
        exit('Login is temporarily unavailable. Please try again.');
    }

    $installationStatus = $statusResult->fetch_assoc();

    if (!$installationStatus) {
        error_log('Installation status record is missing.');
        http_response_code(503);
        exit('Login is temporarily unavailable. Please try again.');
    }

$setupCompleted = (int) $installationStatus['setup_completed'];

if ($setupCompleted === 0) {
    header('Location: setup.php');
    exit;
}

if ($setupCompleted !== 1) {
    error_log('Invalid installation setup status.');
    http_response_code(503);
    exit('Login is temporarily unavailable. Please contact the system administrator.');
}

$error = '';

/*
|--------------------------------------------------------------------------
| Login rate-limit settings
|--------------------------------------------------------------------------
*/
$accountIpLimit = 5;       // Failures for one username + IP
$accountIpWindow = 15;    // Minutes

$ipLimit = 20;            // Failures across usernames from one IP
$ipWindow = 10;            // Minutes

$accountWideLimit = 12;   // Failures for one username across IPs
$accountWideWindow = 15;  // Minutes

/*
|--------------------------------------------------------------------------
| Get the client's IP address
|--------------------------------------------------------------------------
| Do not trust X-Forwarded-For here. It can be forged unless a trusted
| reverse proxy is configured correctly.
*/
$ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';

if (
    !is_string($ipAddress) ||
    filter_var($ipAddress, FILTER_VALIDATE_IP) === false
) {
    $ipAddress = 'unknown';
}

/*
|--------------------------------------------------------------------------
| Prepare a consistent username hash
|--------------------------------------------------------------------------
*/
function getUsernameHash(string $username): string
{
    return hash('sha256', strtolower(trim($username)));
}

/*
|--------------------------------------------------------------------------
| Count recent failed login attempts
|--------------------------------------------------------------------------
*/
function countLoginAttempts(
    mysqli $conn,
    string $condition,
    string $value1,
    ?string $value2,
    int $minutes
): ?int {
    // $condition must be one of the fixed SQL conditions used below.
    $sql = "SELECT COUNT(*) AS attempt_count
            FROM login_attempts
            WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
              AND $condition";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        error_log('Could not prepare login-attempt count query.');
        return null;
    }

    if ($value2 === null) {
        $stmt->bind_param('is', $minutes, $value1);
    } else {
        $stmt->bind_param('iss', $minutes, $value1, $value2);
    }

    if (!$stmt->execute()) {
        error_log('Could not execute login-attempt count query.');
        $stmt->close();
        return null;
    }

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row ? (int) $row['attempt_count'] : null;
}

/*
|--------------------------------------------------------------------------
| Record a failed login attempt
|--------------------------------------------------------------------------
*/
function recordLoginFailure(
    mysqli $conn,
    string $usernameHash,
    string $ipAddress
): bool {
    $stmt = $conn->prepare(
        'INSERT INTO login_attempts (username_hash, ip_address)
         VALUES (?, ?)'
    );

    if (!$stmt) {
        error_log('Could not prepare login-attempt insert.');
        return false;
    }

    $stmt->bind_param('ss', $usernameHash, $ipAddress);
    $success = $stmt->execute();

    if (!$success) {
        error_log('Could not record failed login attempt.');
    }

    $stmt->close();

    if ($success) {
        // Record failed sign-in activity without storing the submitted password
        // or the username itself in the audit trail.
        writeAuditLog(
            $conn,
            'admin_login_failed',
            'A sign-in attempt was rejected by credential verification.',
            'security',
            null,
            null,
            null,
            'failure'
        );
    }

    return $success;
}

/*
|--------------------------------------------------------------------------
| Remove old login-attempt records
|--------------------------------------------------------------------------
| This runs occasionally to prevent the table growing indefinitely.
*/
if (random_int(1, 100) === 1) {
    if (!$conn->query(
        'DELETE FROM login_attempts
         WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 2 DAY)
         LIMIT 1000'
    )) {
        error_log('Login-attempt cleanup failed.');
    }
}

// Generate a CSRF token for the login form.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Process login submissions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {
        $error = 'Your session has expired. Refresh the page and try again.';
    } else {
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';

        if (
            !is_string($username) ||
            !is_string($password) ||
            trim($username) === '' ||
            $password === '' ||
            strlen($username) > 255
        ) {
            $error = 'Enter your username and password.';
        } else {
            $username = trim($username);
            $usernameHash = getUsernameHash($username);

            /*
             * Check three separate limits:
             * 1. Same username and IP.
             * 2. Same IP across usernames.
             * 3. Same username across IPs.
             */
            $accountIpAttempts = countLoginAttempts(
                $conn,
                'username_hash = ? AND ip_address = ?',
                $usernameHash,
                $ipAddress,
                $accountIpWindow
            );

            $ipAttempts = countLoginAttempts(
                $conn,
                'ip_address = ?',
                $ipAddress,
                null,
                $ipWindow
            );

            $accountAttempts = countLoginAttempts(
                $conn,
                'username_hash = ?',
                $usernameHash,
                null,
                $accountWideWindow
            );

            /*
             * If the rate-limit database checks fail, do not allow
             * authentication to continue without the protections.
             */
            if (
                $accountIpAttempts === null ||
                $ipAttempts === null ||
                $accountAttempts === null
            ) {
                $error = 'Login is temporarily unavailable. Please try again.';
                http_response_code(503);
            } elseif (
                $accountIpAttempts >= $accountIpLimit ||
                $ipAttempts >= $ipLimit ||
                $accountAttempts >= $accountWideLimit
            ) {
                // Do not add more records while the request is blocked.
                $error = 'Too many unsuccessful attempts. Please wait and try again later.';
                http_response_code(429);
            } else {
                $stmt = $conn->prepare(
                    'SELECT id, username, password, role,
                            destination_id, must_change_password
                     FROM users
                     WHERE username = ?
                     LIMIT 1'
                );

                if (!$stmt) {
                    error_log('Could not prepare the login query.');
                    $error = 'Login is temporarily unavailable. Please try again.';
                    http_response_code(503);
                } else {
                    $stmt->bind_param('s', $username);

                    if (!$stmt->execute()) {
                        error_log('Login query execution failed.');
                        $error = 'Login is temporarily unavailable. Please try again.';
                        http_response_code(503);
                    } else {
                        $result = $stmt->get_result();
                        $user = $result ? $result->fetch_assoc() : null;

                        if (
                            $user &&
                            password_verify($password, $user['password'])
                        ) {
                            // Prevent session fixation after successful login.
                            if (!session_regenerate_id(true)) {
                                error_log('Failed to regenerate session ID after login.');
                                http_response_code(500);
                                exit('A system error occurred. Please try again.');
                            }

                            // Clear pre-login session data.
$_SESSION = [];

// Generate a new unique token for this login.
$sessionToken = bin2hex(random_bytes(32));

// Save the token in the database.
// This replaces any token belonging to a previous login.
$sessionStmt = $conn->prepare(
    'UPDATE users
     SET active_session_token = ?
     WHERE id = ?
     LIMIT 1'
);

if (!$sessionStmt) {
    error_log('Could not prepare active session token update.');
    http_response_code(500);
    exit('A system error occurred. Please try again.');
}

$userId = (int) $user['id'];

$sessionStmt->bind_param('si', $sessionToken, $userId);

if (!$sessionStmt->execute() || $sessionStmt->affected_rows !== 1) {
    error_log('Could not save active session token.');
    $sessionStmt->close();
    http_response_code(500);
    exit('A system error occurred. Please try again.');
}

$sessionStmt->close();

// Store the authenticated user's details in the PHP session.
$_SESSION['admin_logged_in'] = true;
$_SESSION['user_id'] = $userId;
$_SESSION['username'] = $user['username'];
$_SESSION['role'] = $user['role'];
$_SESSION['destination_id'] =
    $user['destination_id'] !== null
        ? (int) $user['destination_id']
        : null;
$_SESSION['must_change_password'] =
    (int) $user['must_change_password'];

// Store the same token in the PHP session.
$_SESSION['active_session_token'] = $sessionToken;

// Fresh CSRF token for the authenticated session.
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

// Persist this login as a separate session-history record.
$adminSessionId = createAdminSessionRecord($conn, $user);
if ($adminSessionId === null) {
    error_log('Could not create administrator session history record.');
    http_response_code(503);
    exit('Login is temporarily unavailable. Please try again.');
}
$_SESSION['admin_session_id'] = $adminSessionId;
writeAuditLog(
    $conn,
    'admin_login',
    'Administrator signed in.',
    'admin_session',
    $adminSessionId
);

                            /*
                             * Clear failures for this username and IP.
                             * Keep other IP records briefly for detection
                             * of distributed attacks against the account.
                             */
                            $clearStmt = $conn->prepare(
                                'DELETE FROM login_attempts
                                 WHERE username_hash = ? AND ip_address = ?'
                            );

                            if ($clearStmt) {
                                $clearStmt->bind_param(
                                    'ss',
                                    $usernameHash,
                                    $ipAddress
                                );

                                if (!$clearStmt->execute()) {
                                    error_log('Could not clear login-attempt records.');
                                }

                                $clearStmt->close();
                            }

                            $stmt->close();

                            if ($_SESSION['must_change_password'] === 1) {
                                header('Location: change_password.php');
                            } else {
                                header('Location: admin_dashboard.php');
                            }

                            exit;
                        }

                        // Record only failed credentials, not CSRF failures.
                        if (!recordLoginFailure(
                            $conn,
                            $usernameHash,
                            $ipAddress
                        )) {
                            $error = 'Login is temporarily unavailable. Please try again.';
                            http_response_code(503);
                        } else {
                            $error = 'Invalid username or password.';
                        }
                    }

                    $stmt->close();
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
    <title>Admin Login | Visitor Management System</title>
    <link rel="stylesheet" href="style.css">

    <style>
        :root {
            --login-primary: #1d4ed8;
            --login-primary-hover: #1e40af;
            --login-text: #172033;
            --login-muted: #64748b;
            --login-border: #dbe2ea;
            --login-surface: #ffffff;
            --login-background: #f1f5f9;
            --login-danger: #b42318;
            --login-danger-bg: #fef3f2;
        }

        * {
            box-sizing: border-box;
        }

        body.login-page {
            margin: 0;
            min-height: 100vh;
            min-height: 100dvh;
            padding: 28px 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: Arial, Helvetica, sans-serif;
            color: var(--login-text);
            background:
                radial-gradient(
                    circle at top left,
                    #dbeafe 0,
                    transparent 42%
                ),
                var(--login-background);
        }

        .login-shell {
            width: 100%;
            max-width: 430px;
        }

        .login-brand {
            margin-bottom: 20px;
            text-align: center;
        }

        .login-logo {
            display: block;
            width: 92px;
            height: 92px;
            object-fit: contain;
            margin: 0 auto 12px;
        }

        .login-brand h1 {
            margin: 0;
            font-size: clamp(22px, 5vw, 28px);
            letter-spacing: -0.6px;
        }

        .login-brand p {
            margin: 8px 0 0;
            color: var(--login-muted);
            font-size: 14px;
            line-height: 1.5;
        }

        .login-card {
            padding: clamp(22px, 6vw, 34px);
            background: var(--login-surface);
            border: 1px solid #e5eaf0;
            border-radius: 18px;
            box-shadow: 0 18px 50px rgba(15, 23, 42, 0.09);
        }

        .login-card h2 {
            margin: 0 0 8px;
            font-size: 21px;
        }

        .login-intro {
            margin: 0 0 24px;
            color: var(--login-muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .login-error {
            margin: 0 0 20px;
            padding: 12px 14px;
            color: var(--login-danger);
            background: var(--login-danger-bg);
            border: 1px solid #fecdca;
            border-radius: 9px;
            font-size: 14px;
            line-height: 1.5;
        }

        .login-field {
            margin-bottom: 19px;
        }

        .login-field label {
            display: block;
            margin-bottom: 8px;
            font-size: 14px;
            font-weight: 700;
        }

        .login-field input {
            display: block;
            width: 100%;
            min-height: 48px;
            padding: 12px 13px;
            border: 1px solid var(--login-border);
            border-radius: 9px;
            background: #fff;
            color: var(--login-text);
            font: inherit;
            font-size: 15px;
            transition: border-color 0.15s, box-shadow 0.15s;
        }

        .login-field input::placeholder {
            color: #94a3b8;
        }

        .login-field input:focus-visible {
            outline: none;
            border-color: var(--login-primary);
            box-shadow: 0 0 0 3px rgba(29, 78, 216, 0.14);
        }

        .password-wrapper {
            position: relative;
        }

        .password-wrapper input {
            padding-right: 76px;
        }

        .password-toggle {
            position: absolute;
            top: 50%;
            right: 10px;
            transform: translateY(-50%);
            padding: 7px 5px;
            border: 0;
            border-radius: 5px;
            color: var(--login-primary);
            background: transparent;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
        }

        .password-toggle:focus-visible {
            outline: 2px solid var(--login-primary);
            outline-offset: 2px;
        }

        .login-submit {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            min-height: 49px;
            margin-top: 6px;
            padding: 13px 18px;
            border: 0;
            border-radius: 9px;
            color: #fff;
            background: var(--login-primary);
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.15s, transform 0.15s;
        }

        .login-submit:hover {
            background: var(--login-primary-hover);
        }

        .login-submit:active {
            transform: translateY(1px);
        }

        .login-submit:focus-visible {
            outline: 3px solid #93c5fd;
            outline-offset: 3px;
        }

        .login-footer {
            margin: 22px 0 0;
            color: var(--login-muted);
            font-size: 12px;
            line-height: 1.6;
            text-align: center;
        }

        @media (max-width: 480px) {
            body.login-page {
                padding: 22px 14px;
            }

            .login-logo {
                width: 76px;
                height: 76px;
            }

            .login-card {
                border-radius: 14px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                transition: none !important;
            }
        }
    </style>
</head>

<body class="login-page">
    <main class="login-shell">
        <header class="login-brand">
            <img
                src="ui_logo-removebg-preview.png"
                alt="Visitor Management System logo"
                class="login-logo"
                width="92"
                height="92"
            >
            <h1>Visitor Management</h1>
            <p>Secure access for authorized personnel</p>
        </header>

        <section class="login-card" aria-labelledby="login-heading">
            <h2 id="login-heading">Welcome back</h2>
            <p class="login-intro">
                Sign in with your administrator account to continue.
            </p>

            <?php if ($error !== ''): ?>
                <div class="login-error" role="alert" aria-live="polite">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="admin_login.php">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars(
                        $_SESSION['csrf_token'],
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                >

                <div class="login-field">
                    <label for="username">Username</label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        placeholder="Enter your username"
                        autocomplete="username"
                        maxlength="255"
                        required
                        autofocus
                    >
                </div>

                <div class="login-field">
                    <label for="password">Password</label>

                    <div class="password-wrapper">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            id="togglePassword"
                            aria-controls="password"
                            aria-pressed="false"
                        >Show</button>
                    </div>
                </div>

                <button type="submit" class="login-submit">
                    Sign in
                </button>
            </form>
        </section>

        <p class="login-footer">
            Authorized access only. Your account activity may be logged.
        </p>
    </main>

    <script>
        const passwordInput = document.getElementById('password');
        const passwordToggle = document.getElementById('togglePassword');

        passwordToggle.addEventListener('click', function () {
            const isVisible = passwordInput.type === 'text';

            passwordInput.type = isVisible ? 'password' : 'text';
            passwordToggle.textContent = isVisible ? 'Show' : 'Hide';
            passwordToggle.setAttribute('aria-pressed', String(!isVisible));
        });
    </script>
</body>
</html>
