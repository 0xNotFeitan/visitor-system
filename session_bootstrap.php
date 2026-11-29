<?php

// Use Redis-backed sessions only in the remote deployment.
// Local XAMPP continues to use PHP's normal file-based sessions.
$isRemoteDeployment = !is_file(__DIR__ . '/app_config.php');

// Do not restart an active session.
if (session_status() === PHP_SESSION_ACTIVE) {
    return;
}

// Session settings and cookies must be configured before any output is sent.
if (headers_sent($outputFile, $outputLine)) {
    error_log('Session bootstrap loaded after output began at ' . $outputFile . ':' . $outputLine . '.');
    exit('The system is temporarily unavailable. Please try again later.');
}

// Apply secure session defaults before starting any session.
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.gc_maxlifetime', '1800');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isRemoteDeployment,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if ($isRemoteDeployment) {
    $redisHost = getenv('REDIS_HOST') ?: '';
    $redisPort = getenv('REDIS_PORT') ?: '6379';
    $redisPassword = getenv('REDIS_PASSWORD');
    $redisCaFile = '/etc/ssl/cert.pem';

    if (
        !extension_loaded('redis') ||
        $redisHost === '' ||
        !ctype_digit((string) $redisPort) ||
        (int) $redisPort < 1 ||
        (int) $redisPort > 65535 ||
        !is_string($redisPassword) ||
        $redisPassword === '' ||
        !is_readable($redisCaFile)
    ) {
        error_log('Remote session configuration is incomplete or the Redis extension/CA bundle is unavailable.');
        http_response_code(503);
        exit('The system is temporarily unavailable. Please try again later.');
    }

    // Upstash requires TLS. Keep certificate and host-name verification enabled.
    $sessionSavePath = 'tls://' . $redisHost . ':' . (int) $redisPort
        . '?auth=' . rawurlencode($redisPassword)
        . '&prefix=' . rawurlencode('visitor_system_session:')
        . '&timeout=2.5&read_timeout=2.5'
        . '&stream[verify_peer]=1'
        . '&stream[verify_peer_name]=1'
        . '&stream[cafile]=' . rawurlencode($redisCaFile);

    $redisSessionSettings = [
        'session.save_handler' => 'redis',
        'session.save_path' => $sessionSavePath,
        'redis.session.locking_enabled' => '1',
        'redis.session.lock_expire' => '60',
        'redis.session.lock_wait_time' => '50000',
        'redis.session.lock_retries' => '300',
    ];

    foreach ($redisSessionSettings as $setting => $value) {
        if (ini_set($setting, $value) === false) {
            error_log('Unable to configure Redis session setting: ' . $setting);
            http_response_code(503);
            exit('The system is temporarily unavailable. Please try again later.');
        }
    }
}

// Start the session using the configured handler.
if (!session_start()) {
    error_log('PHP session startup failed.');
    http_response_code(503);
    exit('The system is temporarily unavailable. Please try again later.');
}
