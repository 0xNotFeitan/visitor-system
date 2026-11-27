<?php

// Load local configuration when available.
$localConfig = __DIR__ . '/app_config.php';
$useRemoteDatabase = !file_exists($localConfig);

if (!$useRemoteDatabase) {
    require_once $localConfig;
    $dbPort = defined('DB_PORT') ? (int) DB_PORT : 3306;
} else {
    // Online deployment settings are supplied through environment variables.
    define('APP_TIMEZONE', getenv('APP_TIMEZONE') ?: 'Africa/Lagos');
    define('DB_HOST', getenv('DB_HOST') ?: '');
    define('DB_USER', getenv('DB_USER') ?: '');
    define('DB_PASS', getenv('DB_PASS') ?: '');
    define('DB_NAME', getenv('DB_NAME') ?: '');
    $dbPort = (int) (getenv('DB_PORT') ?: 4000);
    $dbCaPath = getenv('DB_SSL_CA') ?: '/etc/ssl/cert.pem';

    date_default_timezone_set(APP_TIMEZONE);
}

// Fail closed if required connection settings are missing.
if (
    DB_HOST === '' ||
    DB_USER === '' ||
    DB_NAME === '' ||
    $dbPort < 1 ||
    ($useRemoteDatabase && !is_readable($dbCaPath))
) {
    error_log('Database configuration is incomplete or the TLS CA bundle is unavailable.');
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

// Do not expose detailed database errors to visitors.
mysqli_report(MYSQLI_REPORT_OFF);

if ($useRemoteDatabase) {
    // TiDB Cloud Starter requires TLS. Verify the server certificate
    // against the trusted system CA bundle before connecting.
    $conn = mysqli_init();

    if (
        !$conn ||
        !$conn->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true) ||
        !$conn->ssl_set(null, null, $dbCaPath, null, null)
    ) {
        error_log('Unable to initialize verified TLS for the database connection.');
        http_response_code(500);
        exit('A system error occurred. Please try again later.');
    }

    $connected = $conn->real_connect(
        DB_HOST,
        DB_USER,
        DB_PASS,
        DB_NAME,
        $dbPort,
        null,
        MYSQLI_CLIENT_SSL
    );
} else {
    // Preserve the existing local XAMPP connection behavior.
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, $dbPort);
    $connected = !$conn->connect_error;
}

if (!$connected) {
    error_log('Database connection failed: ' . $conn->connect_error);
    http_response_code(500);
    exit('A system error occurred. Please try again later.');
}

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
