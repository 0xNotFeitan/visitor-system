
<?php

require_once __DIR__ . '/session_bootstrap.php';
require_once 'db.php';

// Prevent the tracking page from being cached.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Generate a CSRF token for this visitor session.
if (
    empty($_SESSION['track_message_csrf']) ||
    !is_string($_SESSION['track_message_csrf'])
) {
    $_SESSION['track_message_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['track_message_csrf'];

$error = '';
$result = null;

// Only process submitted tracking requests.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postedToken = $_POST['csrf_token'] ?? '';
    $trackingReference = $_POST['tracking_reference'] ?? '';
    $phone = $_POST['phone_number'] ?? '';

    // Reject malformed POST values.
    if (
        !is_string($postedToken) ||
        !is_string($trackingReference) ||
        !is_string($phone)
    ) {
        $error = 'We could not verify your message. Check your details and try again.';
    } else {

        $trackingReference = strtoupper(trim($trackingReference));
        $phone = trim($phone);

        // Validate the CSRF token.
        if (
            !hash_equals($csrfToken, $postedToken)
        ) {
            $error = 'Your session expired. Please refresh the page and try again.';
        }

        // Validate the tracking reference and phone number.
        elseif (
            !preg_match('/^MSG-[A-F0-9]{32}$/', $trackingReference) ||
            !preg_match('/^[0-9]{7,15}$/', $phone)
        ) {
            $error = 'We could not verify your message. Check your details and try again.';
        } else {

            // Find the alternate message using both the reference and phone.
            // Expired references are not accepted.
            $stmt = $conn->prepare("
                SELECT
                    registered_at,
                    message_read_at,
                    queue_status
                FROM visitors
                WHERE tracking_reference = ?
                  AND phone_number = ?
                  AND is_alternate = 1
                  AND expires_at > NOW()
                LIMIT 1
            ");

            if (!$stmt) {
                error_log('Message tracking query preparation failed: ' . $conn->error);
                $error = 'Unable to check your message right now. Please try again later.';
            } else {

                $stmt->bind_param(
                    'ss',
                    $trackingReference,
                    $phone
                );

                if (!$stmt->execute()) {
                    error_log('Message tracking query execution failed: ' . $stmt->error);
                    $error = 'Unable to check your message right now. Please try again later.';
                } else {

                    $stmt->bind_result(
                        $registeredAt,
                        $messageReadAt,
                        $queueStatus
                    );

                    if ($stmt->fetch()) {

                        // Determine the public message status.
                        if ($queueStatus === 'resolved') {
                            $publicStatus = 'Message resolved';
                            $publicDescription = 'Your message has been resolved.';
                        } elseif ($queueStatus === 'scheduled') {
                            $publicStatus = 'Message scheduled';
                            $publicDescription = 'Your message has been scheduled for attention.';
                        } elseif ($messageReadAt !== null) {
                            $publicStatus = 'Message read';
                            $publicDescription = 'Your message has been read and is awaiting further attention.';
                        } else {
                            $publicStatus = 'Message submitted';
                            $publicDescription = 'Your message has been received and is awaiting review.';
                        }

                        $result = [
                            'status' => $publicStatus,
                            'description' => $publicDescription,
                            'registered_at' => $registeredAt,
                            'message_read_at' => $messageReadAt
                        ];

                    } else {
                        // Same response for an incorrect phone, unknown reference,
                        // or expired reference.
                        $error = 'We could not verify your message. Check your details and try again.';
                    }
                }

                $stmt->close();
            }
        }
    }
}

// Escape output before displaying it.
function escapeOutput($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Track Your Message | University of Ibadan</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="visitor-ui.css">

    <link
        href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap"
        rel="stylesheet"
    >
</head>

<body class="tracking-page">

<header class="visitor-header">
    <a class="university-brand" href="index.php" aria-label="University of Ibadan Visitor Portal">
        <span class="brand-mark">UI</span>
        <span class="brand-copy">
            <strong>UNIVERSITY OF IBADAN</strong>
            <small>VISITOR MANAGEMENT PORTAL</small>
        </span>
    </a>

    <nav class="visitor-nav" aria-label="Main navigation">
        <a href="index.php">Home</a>
        <a class="nav-current" href="track_message.php">Track a Message</a>
        <a class="staff-login-link" href="admin_login.php">
            Staff Login <span aria-hidden="true">↗</span>
        </a>
    </nav>
</header>

<main class="tracking-main">

    <section class="tracking-intro">
        <span class="intro-eyebrow">
            <span class="eyebrow-line"></span>
            MESSAGE FOLLOW-UP
        </span>

        <h1>
            Stay informed.
            <span>Know your status.</span>
        </h1>

        <p>
            Check the progress of a message you previously submitted
            to a University office.
        </p>
    </section>

    <div class="tracking-card">

        <div class="tracking-card-heading">
            <div class="tracking-heading-icon" aria-hidden="true">
                <span>↗</span>
            </div>

            <div>
                <h2>Track your message</h2>
                <p>Enter your details to check your message status.</p>
            </div>
        </div>

        <?php if ($error !== ''): ?>

            <div class="tracking-error" role="alert">
                <span class="feedback-icon" aria-hidden="true">!</span>
                <p><?= escapeOutput($error) ?></p>
            </div>

        <?php endif; ?>

        <?php if ($result !== null): ?>

            <div class="tracking-result" role="status">

                <div class="result-status-icon" aria-hidden="true">
                    ✓
                </div>

                <div class="result-status-content">
                    <span class="result-label">CURRENT MESSAGE STATUS</span>
                    <h3><?= escapeOutput($result['status']) ?></h3>
                    <p><?= escapeOutput($result['description']) ?></p>
                </div>

            </div>

            <div class="tracking-dates">

                <div class="tracking-date-item">
                    <span class="date-label">Date submitted</span>
                    <strong>
                        <?= escapeOutput($result['registered_at']) ?>
                    </strong>
                </div>

                <?php if ($result['message_read_at'] !== null): ?>

                    <div class="tracking-date-item">
                        <span class="date-label">Date read</span>
                        <strong>
                            <?= escapeOutput($result['message_read_at']) ?>
                        </strong>
                    </div>

                <?php endif; ?>

            </div>

            <a class="tracking-primary-link" href="track_message.php">
                Track another message
                <span aria-hidden="true">→</span>
            </a>

        <?php else: ?>

            <form
                method="POST"
                action="track_message.php"
                class="tracking-form"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escapeOutput($csrfToken) ?>"
                >

                <div class="tracking-form-group">

                    <label for="tracking_reference">
                        Tracking Reference
                    </label>

                    <input
                        type="text"
                        id="tracking_reference"
                        name="tracking_reference"
                        placeholder="MSG-XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX"
                        maxlength="36"
                        required
                        autocomplete="off"
                        autocapitalize="characters"
                        spellcheck="false"
                    >

                    <small>
                        Enter the reference provided when you submitted your message.
                    </small>

                </div>

                <div class="tracking-form-group">

                    <label for="phone_number">
                        Phone Number
                    </label>

                    <input
                        type="tel"
                        id="phone_number"
                        name="phone_number"
                        placeholder="Enter your submitted phone number"
                        minlength="7"
                        maxlength="15"
                        pattern="[0-9]{7,15}"
                        inputmode="numeric"
                        required
                        autocomplete="tel"
                    >

                    <small>
                        Use the same phone number you provided with your message.
                    </small>

                </div>

                <button type="submit" class="tracking-submit">
                    Track Message
                    <span aria-hidden="true">→</span>
                </button>

            </form>

        <?php endif; ?>

        <div class="tracking-card-footer">
            <span class="footer-shield" aria-hidden="true">✓</span>
            Your tracking details are verified securely.
        </div>

    </div>

    <a class="tracking-back-link" href="index.php">
        <span aria-hidden="true">←</span>
        Back to Visitor Check-In
    </a>

</main>

<footer class="visitor-footer">
    <span>© University of Ibadan · Visitor Management System</span>

    <span class="footer-links">
        <a href="index.php">Visitor Check-In</a>
        <a href="admin_login.php">Staff access</a>
    </span>
</footer>

</body>
</html>

