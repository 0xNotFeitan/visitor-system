<?php
// Run from a terminal: php tools/generate_vapid_keys.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$key = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_EC,
    'curve_name' => 'prime256v1'
]);
if ($key === false) {
    fwrite(STDERR, "Could not generate an EC P-256 key pair.\n");
    exit(1);
}

$details = openssl_pkey_get_details($key);
$ec = $details['ec'] ?? [];
if (!isset($ec['x'], $ec['y'], $ec['d'])) {
    fwrite(STDERR, "OpenSSL did not return the required P-256 key values.\n");
    exit(1);
}

$base64Url = static function (string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
};

$publicKey = $base64Url("\x04" . $ec['x'] . $ec['y']);
$privateKey = $base64Url($ec['d']);

echo "VAPID_PUBLIC_KEY=" . $publicKey . PHP_EOL;
echo "VAPID_PRIVATE_KEY=" . $privateKey . PHP_EOL;
echo "VAPID_SUBJECT=mailto:replace-with-your-admin-email@example.com" . PHP_EOL;
echo PHP_EOL;
echo "Keep VAPID_PRIVATE_KEY secret. Do not commit these values to Git.\n";
