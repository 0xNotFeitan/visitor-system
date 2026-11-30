<?php
require_once __DIR__ . '/session_bootstrap.php';

require_once 'db.php';

// Generate a CSRF token if one does not already exist.
if (empty($_SESSION['visitor_csrf_token'])) {
    $_SESSION['visitor_csrf_token'] = bin2hex(random_bytes(32));
}

// Generate a one-time visitor submission token.
if (empty($_SESSION['visitor_submission_token'])) {
    $_SESSION['visitor_submission_token'] = bin2hex(random_bytes(32));
}

// Load destinations from the database.
$destinations = [];

$result = $conn->query(
    'SELECT id, name FROM destinations ORDER BY name ASC'
);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $destinations[] = $row;
    }
}

$conn->close();

// Retrieve and consume any visitor feedback message.
$flashMessage = $_SESSION['visitor_flash'] ?? null;
unset($_SESSION['visitor_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Visitor Check-In</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="visitor_availability.css">
    <link rel="stylesheet" href="visitor-ui.css">

    <link
        href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&display=swap"
        rel="stylesheet"
    >
</head>

<body class="visitor-page">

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
        <a class="staff-login-link" href="admin_login.php">Staff Login <span aria-hidden="true">↗</span></a>
    </nav>
</header>


    </div>



<main id="main-content">
<div class="visitor-layout">

    <section class="visitor-intro">
        <span class="intro-eyebrow">
            <span class="eyebrow-line"></span>
            WELCOME TO THE UNIVERSITY
        </span>

        <h1>
            A better welcome
            <span>starts here.</span>
        </h1>

        <p class="intro-description">
            Register your visit securely and connect with the right
            office. We're here to make your arrival simple.
        </p>

        <div class="visitor-benefits">
            <div class="benefit-item">
                <span class="benefit-icon" aria-hidden="true">✓</span>
                <span>
                    <strong>Easy check-in</strong>
                    <small>A simple visitor process</small>
                </span>
            </div>

            <div class="benefit-item">
                <span class="benefit-icon" aria-hidden="true">⌑</span>
                <span>
                    <strong>Secure details</strong>
                    <small>Your information matters</small>
                </span>
            </div>

            <div class="benefit-item">
                <span class="benefit-icon" aria-hidden="true">◷</span>
                <span>
                    <strong>Office availability</strong>
                    <small>Know before you proceed</small>
                </span>
            </div>
        </div>

        <div class="intro-footer">
            <span class="intro-footer-dot"></span>
            A welcoming experience, every visit.
        </div>
    </section>

    <div class="container">

        <!-- Visitor feedback and tracking reference -->
        <?php if (is_array($flashMessage) && isset($flashMessage['message'])): ?>

            <?php
            $message = (string) $flashMessage['message'];
            $messageType = $flashMessage['type'] ?? 'error';
            $trackingReference = $flashMessage['tracking_reference'] ?? null;

            $isSuccess = ($messageType === 'success');

            $background = $isSuccess ? '#e8f5e9' : '#fdecea';
            $color = $isSuccess ? '#2e7d32' : '#b71c1c';
            ?>

            <div
                id="flashMessage"
                role="<?= $isSuccess ? 'status' : 'alert' ?>"
                style="background:<?= $background ?>;color:<?= $color ?>;padding:14px;margin-bottom:18px;border-radius:8px;text-align:center"
            >
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </div>

            <?php if ($isSuccess && is_string($trackingReference) && $trackingReference !== ''): ?>

                <div
                    id="trackingReferenceBox"
                    style="background:#f4f7fb;border:1px solid #d5dfeb;padding:18px;margin-bottom:20px;border-radius:8px;text-align:center"
                >

                    <h3 style="margin:0 0 8px">
                        Your Message Tracking Reference
                    </h3>

                    <p style="margin:0 0 12px">
                        Keep this reference safe. You will need it to track your message.
                    </p>

                    <p
                        id="trackingReference"
                        style="font-size:18px;font-weight:600;letter-spacing:1px;overflow-wrap:anywhere"
                    ><?= htmlspecialchars($trackingReference, ENT_QUOTES, 'UTF-8') ?></p>

                    <button
                        type="button"
                        id="copyTrackingReference"
                        class="btn"
                    >
                        Copy Reference
                    </button>

                </div>

            <?php endif; ?>

        <?php endif; ?>


        <!-- Main visitor form -->
        <form
            class="registration-form"
            action="submit.php"
            method="POST"
            id="checkinForm"
        >

            <!-- Existing security and availability fields -->
            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION['visitor_csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
            >
            <input
    type="hidden"
    name="submission_token"
    value="<?= htmlspecialchars($_SESSION['visitor_submission_token'], ENT_QUOTES, 'UTF-8') ?>"
>

            <input
                type="hidden"
                name="submission_mode"
                id="submission_mode"
            >

            <input
                type="hidden"
                name="admin_id"
                id="admin_id"
            >

            <input
                type="hidden"
                name="availability_snapshot"
                id="availability_snapshot"
            >

            <input
                type="hidden"
                name="status_message_snapshot"
                id="status_message_snapshot"
            >


<h2>Visitor Registration</h2>
<p class="form-subtitle">Tell us a little about your visit.</p>
            <p style="text-align:center;margin:10px 0 22px">
    Already submitted a message?
    <a href="track_message.php" style="font-weight:600">
        Track your message here
    </a>
</p>


            <!-- Destination selection -->
            <div class="form-group">

                <label for="destination">
                    Where are you visiting?
                </label>

                <select
                    name="destination"
                    id="destination"
                    required
                >

                    <option value="">-- Choose Destination --</option>

                    <?php foreach ($destinations as $d): ?>

                        <option value="<?= (int) $d['id'] ?>">
                            <?= htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <!-- Office availability banner -->
           <div
    id="adminStatusBanner"
    class="status-banner"
    role="status"
    aria-live="polite"
    aria-atomic="true"
    style="display:none"
>

                <div
                    id="statusIcon"
                    class="status-icon"
                ></div>

                <div>
                    <h3 id="statusTitle"></h3>
                    <p id="statusMessagePreview"></p>
                </div>

            </div>


            <!-- Visitor details -->
            <div
                id="visitorDetails"
                style="display:none"
            >

                <h3 id="detailsTitle">VISITOR DETAILS</h3>


                <!-- Common fields: both normal and alternate submissions -->

                <div class="form-row">

                    <div class="form-group">

                        <label for="fullname">
                            Your Name
                        </label>

                        <input
                            type="text"
                            id="fullname"
                            name="fullname"
                            data-common-required
                            maxlength="100"
                            placeholder="Enter Your Name"
                        >

                    </div>


                    <div class="form-group">

                        <label for="phone_number">
                            Phone Number
                        </label>

                        <input
                            type="tel"
                            id="phone_number"
                            name="phone_number"
                            data-common-required
                            pattern="[0-9]{7,15}"
                            maxlength="15"
                            oninput="validatePhone(this)"
                            placeholder="Enter Your Phone Number"
                        >

                    </div>

                </div>


                <!-- Normal check-in fields -->
                <div id="normalFields">

                    <div class="form-group autocomplete-container">

                        <label for="faculty">
                            Faculty/Organization
                        </label>

                       <input
    type="text"
    id="faculty"
    name="faculty"
    data-normal-required
    maxlength="150"
    autocomplete="off"
    placeholder="Faculty / Organization"
    role="combobox"
    aria-autocomplete="list"
    aria-expanded="false"
    aria-controls="facultySuggestions"
    aria-activedescendant=""
>

    <div
                         id="facultySuggestions"
                          class="suggestion-box"
                            role="listbox"
                          aria-label="Faculty and organization suggestions"
></div>

                    </div>


                    <div class="form-group">

                        <label for="purpose">
                            Purpose of Visit
                        </label>

                        <textarea
                            name="purpose"
                            id="purpose"
                            data-normal-required
                            rows="4"
                            maxlength="255"
                            placeholder="Briefly state your purpose..."
                        ></textarea>

                    </div>

                </div>


                <!-- Alternate message fields -->
                <div
                    id="alternateFields"
                    style="display:none"
                >

                    <h3>Leave a Message</h3>


                    <div class="form-group">

                        <label for="message_subject">
                            Message Subject
                        </label>

                        <input
                            type="text"
                            id="message_subject"
                            name="message_subject"
                            data-message-required
                            maxlength="150"
                            placeholder="Enter your message subject"
                            disabled
                        >

                    </div>


                    <div class="form-group">

                        <label for="visitor_message">
                            Your Message
                        </label>

                        <textarea
                            id="visitor_message"
                            name="visitor_message"
                            data-message-required
                            rows="5"
                            maxlength="2000"
                            placeholder="Write your message here..."
                            disabled
                        ></textarea>

                    </div>


                    <div class="form-group">

                        <label for="preferred_return">
                            Preferred Return Date/Time (Optional)
                        </label>

                        <input
                            type="datetime-local"
                            id="preferred_return"
                            name="preferred_return"
                            disabled
                        >

                    </div>

                </div>


                <!-- Visitor type: required in both modes -->
<fieldset class="form-group visitor-type-group">

    <legend>
        Visitor Type
    </legend>

                    <div class="visitor-type-options">

                        <label>
                            <input
                                type="radio"
                                name="visitor_type"
                                value="staff"
                                data-common-required
                            >
                            Staff
                        </label>

                        <label>
                            <input
                                type="radio"
                                name="visitor_type"
                                value="student"
                                data-common-required
                            >
                            Student
                        </label>

                        <label>
                            <input
                                type="radio"
                                name="visitor_type"
                                value="guest"
                                data-common-required
                            >
                            Guest
                        </label>

                    </div>

</fieldset>
            </div>


            <!-- Explanation shown when office is unavailable -->
            <div
                id="messageMode"
                class="message-mode-panel"
                style="display:none"
            >

                <h3>Leave a Message Instead</h3>

                <p class="availability-note">
                    This office is not currently available for normal check-in.
                    Your details and message will still be delivered to the responsible administrator.
                </p>

            </div>


            <!-- Submit button -->
            <div style="margin-top:18px">

                <button
                    type="submit"
                    class="btn"
                    id="submitButton"
                    name="checkin_type"
                    value="normal"
                >
                    Continue
                </button>
<div
    id="submissionAnnouncement"
    class="sr-only"
    role="status"
    aria-live="polite"
    aria-atomic="true"
></div>
            </div>

        </form>

    </div>

    </div><!-- /.visitor-layout -->
</main>

    <footer class="visitor-footer">
        <span>© University of Ibadan · Visitor Management System</span>
        <span class="footer-links">
            <a href="track_message.php">Track a message</a>
            <a href="admin_login.php">Staff access</a>
        </span>
    </footer>


<!-- Admin menu removed: staff login is now a direct navigation link. -->


    <!-- Existing office availability and faculty autocomplete functionality -->
    <script src="visitor_availability.js"></script>


    <!-- Flash messages, tracking reference and phone validation -->
    <script>
document.addEventListener('DOMContentLoaded', function () {

    const destination = document.getElementById('destination');

    const flashMessage = document.getElementById('flashMessage');
    const referenceBox = document.getElementById('trackingReferenceBox');

    const copyButton = document.getElementById('copyTrackingReference');
    const referenceElement = document.getElementById('trackingReference');

    // Remember the currently selected destination.
    let previousDestination = destination.value;

    // Track whether the visitor successfully copied the reference.
    let referenceCopied = false;

    // Remove the old success message and tracking reference.
    function removeTrackingFeedback() {

        if (referenceBox) {
            referenceBox.remove();
        }

        if (flashMessage) {
            flashMessage.remove();
        }

    }

    // Handle destination changes before the availability script.
    destination.addEventListener('change', function (event) {

        if (referenceBox && !referenceCopied) {

            const confirmed = window.confirm(
                'Your message tracking reference will disappear if you change destination.\n\n' +
                'Please make sure you have copied or saved it somewhere safe.\n\n' +
                'Do you want to continue?'
            );

            if (!confirmed) {

                // Restore the previous selection.
                destination.value = previousDestination;

                // Stop the availability script from processing this change.
                event.stopImmediatePropagation();

                return;

            }

        }

        // The visitor confirmed, or already copied the reference.
        removeTrackingFeedback();

        previousDestination = destination.value;

    }, true);


    // Automatically remove successful feedback after five seconds.
    if (
        flashMessage &&
        flashMessage.getAttribute('role') === 'status'
    ) {

        setTimeout(function () {
            flashMessage.remove();
        }, 5000);

    }


    // Copy the tracking reference.
    if (copyButton && referenceElement) {

        copyButton.addEventListener('click', async function () {

            const reference = referenceElement.textContent.trim();

            try {

                await navigator.clipboard.writeText(reference);

                referenceCopied = true;

                copyButton.textContent = 'Copied!';
                copyButton.disabled = true;

            } catch (error) {

                copyButton.textContent =
                    'Copy failed - please copy manually';

            }

        });

    }


    // Warn before refreshing, closing or leaving the page
    // if the tracking reference has not been copied.
    if (referenceBox && !referenceCopied) {

        window.addEventListener('beforeunload', function (event) {

            if (!referenceCopied && referenceBox.isConnected) {

                event.preventDefault();

                event.returnValue = '';

            }

        });

    }

});


// Remove non-numeric characters from phone numbers.
function validatePhone(input) {
    input.value = input.value.replace(/[^0-9]/g, '');
}
    </script>

</body>
</html>
