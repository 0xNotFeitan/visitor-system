
<?php

// This script must only run from the command line.
// It must not be accessible through a web browser.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Access denied.');
}

// Connect to the visitor database.
require_once __DIR__ . '/db.php';

// Load the shared pending registration expiry function.
require_once __DIR__ . '/pending_checkin_expiry.php';

try {

    // Run the shared 30-minute expiry process.
    $expiredCount = expirePendingCheckins($conn);

    // Report the result.
    echo date('Y-m-d H:i:s') .
         " - Expiry check completed. " .
         $expiredCount .
         " registration(s) expired." .
         PHP_EOL;

} catch (Throwable $e) {

    // Record the error for troubleshooting.
    error_log(
        'Pending registration expiry error: ' . $e->getMessage()
    );

    fwrite(
        STDERR,
        'Expiry check failed: ' . $e->getMessage() . PHP_EOL
    );

    exit(1);
}

// Close the database connection.
$conn->close();
