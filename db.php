
<?php

// Load local configuration when available.
$localConfig = __DIR__ . '/app_config.php';

if (file_exists($localConfig)) {
    require_once $localConfig;
} else {
    // Use environment variables for online deployment.
    define('APP_TIMEZONE', getenv('APP_TIMEZONE') ?: 'Africa/Lagos');

    define('DB_HOST', getenv('DB_HOST') ?: '');
    define('DB_USER', getenv('DB_USER') ?: '');
    define('DB_PASS', getenv('DB_PASS') ?: '');
    define('DB_NAME', getenv('DB_NAME') ?: '');

    date_default_timezone_set(APP_TIMEZONE);
}

// Prevent connection attempts with missing credentials.
if (
    DB_HOST === '' ||
    DB_USER === '' ||
    DB_NAME === ''
) {
    error_log('Database configuration is incomplete.');

    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

// Disable detailed MySQLi error reporting to visitors.
mysqli_report(MYSQLI_REPORT_OFF);

// Establish database connection.
$conn = new mysqli(
    DB_HOST,
    DB_USER,
    DB_PASS,
    DB_NAME
);

// Handle connection failure.
if ($conn->connect_error) {
    error_log('Database connection failed: ' . $conn->connect_error);

    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

// Set database character encoding.
if (!$conn->set_charset('utf8mb4')) {
    error_log('Failed to set database character set: ' . $conn->error);

    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

// Set the MySQL session timezone to Lagos (UTC+1).
if (!$conn->query("SET time_zone = '+01:00'")) {
    error_log('Failed to set database timezone: ' . $conn->error);

    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}
