<?php
// confirmation.php
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
include 'db.php';

if (!isset($_GET['token'])) {
    header("Location: index.php");
    exit();
}

$token = $_GET['token'];

// fetch visitor by token
$sql = "SELECT
    v.fullname,
    d.name AS destination,
    v.keycard_id,
    v.is_alternate,
    k.card_number AS keycard,
    v.expires_at,
    v.checkin_reference,
    v.checkin_status,
    v.issued_at
FROM visitors v
JOIN destinations d ON v.destination = d.id
LEFT JOIN keycards k ON v.keycard_id = k.id
WHERE v.token = ?";
$stmt = $conn->prepare($sql);
$stmt->bind_param("s", $token);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Record Not Found | University of Ibadan</title>
        <link rel="stylesheet" href="style.css">
        <link rel="stylesheet" href="visitor-ui.css">
        <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    </head>

    <body class="confirmation-page">

        <header class="visitor-header">
            <a class="university-brand" href="index.php">
                <span class="brand-mark">UI</span>
                <span class="brand-copy">
                    <strong>UNIVERSITY OF IBADAN</strong>
                    <small>VISITOR MANAGEMENT PORTAL</small>
                </span>
            </a>
        </header>

        <main class="confirmation-main">
            <div class="confirmation-error-card">
                <div class="confirmation-error-icon">!</div>

                <span class="confirmation-eyebrow">VISITOR PORTAL</span>

                <h1>Record Not Found</h1>

                <p>
                    We could not find a registration associated with this
                    confirmation link. Please check the link or return
                    to the visitor portal.
                </p>

                <a href="index.php" class="confirmation-home-btn">
                    Back to Home <span aria-hidden="true">→</span>
                </a>
            </div>
        </main>

        <footer class="visitor-footer">
            <span>© University of Ibadan · Visitor Management System</span>
        </footer>

    </body>
    </html>
    <?php
    exit();
}

$visitor = $result->fetch_assoc();
if (strtotime($visitor['expires_at']) < time()) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Confirmation Expired | University of Ibadan</title>
        <link rel="stylesheet" href="style.css">
        <link rel="stylesheet" href="visitor-ui.css">
        <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    </head>

    <body class="confirmation-page">

        <header class="visitor-header">
            <a class="university-brand" href="index.php">
                <span class="brand-mark">UI</span>
                <span class="brand-copy">
                    <strong>UNIVERSITY OF IBADAN</strong>
                    <small>VISITOR MANAGEMENT PORTAL</small>
                </span>
            </a>
        </header>

        <main class="confirmation-main">
            <div class="confirmation-error-card">
                <div class="confirmation-error-icon">!</div>

                <span class="confirmation-eyebrow">VISITOR PORTAL</span>

                <h1>Confirmation Link Expired</h1>

                <p>
                    This confirmation link is no longer valid.
                    Please return to the visitor portal to continue.
                </p>

                <a href="index.php" class="confirmation-home-btn">
                    Back to Home <span aria-hidden="true">→</span>
                </a>
            </div>
        </main>

        <footer class="visitor-footer">
            <span>© University of Ibadan · Visitor Management System</span>
        </footer>

    </body>
    </html>
    <?php
    exit();
}
$stmt->close();
$conn->close();

// Convenience variables.
$fullname = $visitor['fullname'];
$destination = $visitor['destination'];
$keycard = $visitor['keycard'];
$is_alternate = (int)$visitor['is_alternate'];
$checkinReference = $visitor['checkin_reference'];
$checkinStatus = $visitor['checkin_status'];
$issuedAt = $visitor['issued_at'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Check-In Confirmation | University of Ibadan</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="visitor-ui.css">

    <link
        href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap"
        rel="stylesheet"
    >
</head>

<body class="confirmation-page">

<header class="visitor-header">
    <a class="university-brand" href="index.php" aria-label="University of Ibadan Visitor Portal">
        <span class="brand-mark">UI</span>
        <span class="brand-copy">
            <strong>UNIVERSITY OF IBADAN</strong>
            <small>VISITOR MANAGEMENT PORTAL</small>
        </span>
    </a>

    <nav class="visitor-nav" aria-label="Main navigation">
        <a class="nav-current" href="index.php">Home</a>
        <a href="track_message.php">Track a Message</a>
        <a class="staff-login-link" href="admin_login.php">
            Staff Login <span aria-hidden="true">↗</span>
        </a>
    </nav>
</header>

<main class="confirmation-main">

    <div class="confirmation-card">

        <div class="confirmation-card-top">
            <div class="check-circle" aria-hidden="true">
                <svg class="check-svg" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"
                     xmlns="http://www.w3.org/2000/svg">
                    <path d="M20 6L9 17l-5-5"
                          stroke="currentColor"
                          stroke-width="2.2"
                          stroke-linecap="round"
                          stroke-linejoin="round"/>
                </svg>
            </div>

            <span class="confirmation-eyebrow">
                UNIVERSITY OF IBADAN · VISITOR PORTAL
            </span>

            <?php if ($is_alternate): ?>

                <h1 id="confirmTitle">MESSAGE SUBMITTED</h1>
                <p class="confirmation-subtitle">
                    Your message has been received successfully.
                </p>

            <?php else: ?>

                <?php if ($checkinStatus === 'pending'): ?>

                    <h1 id="confirmTitle">REGISTRATION RECEIVED</h1>
                    <p class="confirmation-subtitle">
                        Your registration is awaiting receptionist verification.
                    </p>

                <?php elseif ($checkinStatus === 'checked_in'): ?>

                    <h1 id="confirmTitle">CHECK-IN APPROVED</h1>
                    <p class="confirmation-subtitle">
                        Your registration has been verified and your keycard has been issued.
                    </p>

                <?php elseif ($checkinStatus === 'checked_out'): ?>

                    <h1 id="confirmTitle">CHECK-OUT COMPLETED</h1>
                    <p class="confirmation-subtitle">
                        Your visit has been completed successfully.
                    </p>

                <?php elseif ($checkinStatus === 'cancelled'): ?>

                    <h1 id="confirmTitle">REGISTRATION CANCELLED</h1>
                    <p class="confirmation-subtitle">
                        Your registration has been cancelled. Please contact reception if you need assistance.
                    </p>

                <?php elseif ($checkinStatus === 'expired'): ?>

                    <h1 id="confirmTitle">REGISTRATION EXPIRED</h1>
                    <p class="confirmation-subtitle">
                        Your registration has expired. Please submit a new registration.
                    </p>

                <?php else: ?>

                    <h1 id="confirmTitle">REGISTRATION STATUS UNAVAILABLE</h1>
                    <p class="confirmation-subtitle">
                        We could not determine your registration status. Please contact reception.
                    </p>

                <?php endif; ?>

            <?php endif; ?>
        </div>

        <div class="confirmation-details">

            <div class="confirmation-section-heading">
                <span class="details-heading-icon" aria-hidden="true">i</span>
                <h2>Registration Details</h2>
            </div>

            <div class="confirmation-info">
                <span class="confirmation-label">Visitor Name</span>
                <strong>
                    <?php echo htmlspecialchars($fullname, ENT_QUOTES, 'UTF-8'); ?>
                </strong>
            </div>

            <div class="confirmation-info">
                <span class="confirmation-label">Destination</span>
                <strong>
                    <?php echo htmlspecialchars($destination, ENT_QUOTES, 'UTF-8'); ?>
                </strong>
            </div>

            <?php if (!$is_alternate): ?>

                <div class="confirmation-info">
                    <span class="confirmation-label">Registration Reference</span>
                    <strong class="confirmation-reference">
                        <?php echo htmlspecialchars($checkinReference, ENT_QUOTES, 'UTF-8'); ?>
                    </strong>
                </div>

                <?php if ($checkinStatus === 'pending'): ?>

                    <div class="confirmation-status-note pending-note">
                        <span class="status-note-icon" aria-hidden="true">!</span>
                        <div>
                            <strong>Awaiting Verification</strong>
                            <p>
                                Please present your registration reference to the receptionist.
                                Your keycard will be assigned after your identity and registration
                                details have been verified.
                            </p>
                        </div>
                    </div>

                <?php elseif ($checkinStatus === 'checked_in' && !empty($keycard)): ?>

                    <div class="confirmation-keycard">
                        <span class="confirmation-label">Your Assigned Keycard</span>

                        <strong class="keycard-pill">
                            <?php
                            echo htmlspecialchars(
                                str_pad((string)$keycard, 6, '0', STR_PAD_LEFT),
                                ENT_QUOTES,
                                'UTF-8'
                            );
                            ?>
                        </strong>

                        <p>
                            Your keycard has been issued. Please keep it with you during your visit.
                        </p>
                    </div>

                <?php endif; ?>

            <?php endif; ?>

        </div>

        <div class="confirmation-actions">
            <a href="index.php" class="confirmation-home-btn">
                Back to Home
                <span aria-hidden="true">→</span>
            </a>
        </div>

        <div class="confirmation-security-note">
            <span aria-hidden="true">✓</span>
            Thank you for using the University of Ibadan Visitor Management Portal.
        </div>

    </div>

</main>

<footer class="visitor-footer">
    <span>© University of Ibadan · Visitor Management System</span>

    <span class="footer-links">
        <a href="index.php">Visitor Check-In</a>
        <a href="admin_login.php">Staff access</a>
    </span>
</footer>

<?php if (!$is_alternate && $checkinStatus === 'pending'): ?>
<script>
// Refresh pending registrations so receptionist approval appears automatically.
// Cache is disabled above so each refresh retrieves the latest database status.
window.setTimeout(function () {
    window.location.reload();
}, 10000);
</script>
<?php endif; ?>

</body>
</html>
