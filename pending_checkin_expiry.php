
<?php

/**
 * Expire normal visitor registrations that have remained
 * pending for 30 minutes or longer.
 *
 * Uses the application's configured PHP timezone.
 *
 * @param mysqli $conn Active database connection.
 * @return int Number of registrations expired.
 * @throws RuntimeException If the database operation fails.
 */
function expirePendingCheckins(mysqli $conn): int
{
    // Calculate the expiry cutoff using PHP's configured timezone.
    $expiryCutoff = date(
        'Y-m-d H:i:s',
        strtotime('-30 minutes')
    );

    $stmt = $conn->prepare("
        UPDATE visitors
        SET checkin_status = 'expired'
        WHERE is_alternate = 0
          AND checkin_status = 'pending'
          AND registered_at IS NOT NULL
          AND registered_at <= ?
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare pending expiry query: ' . $conn->error
        );
    }

    $stmt->bind_param('s', $expiryCutoff);

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();

        throw new RuntimeException(
            'Pending expiry query failed: ' . $error
        );
    }

    $expiredCount = $stmt->affected_rows;

    $stmt->close();

    return $expiredCount;
}
