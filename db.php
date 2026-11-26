<?php

// Load central application configuration.
require_once __DIR__ . '/app_config.php';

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
    error_log(
        "Database connection failed: " . $conn->connect_error
    );

    http_response_code(500);
    exit("A system error occurred. Please try again later.");
}

// Set database character encoding.
if (!$conn->set_charset("utf8mb4")) {
    error_log(
        "Failed to set database character set: " . $conn->error
    );

    http_response_code(500);
    exit("A system error occurred. Please try again later.");
}
// Set the MySQL session timezone to Lagos (UTC+1).
if (!$conn->query("SET time_zone = '+01:00'")) {
    error_log(
        "Failed to set database timezone: " . $conn->error
    );

    http_response_code(500);
    exit("A system error occurred. Please try again later.");
}
