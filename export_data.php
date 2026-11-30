
<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Get the authenticated user's role.
$role = $_SESSION['role'] ?? '';

$allowedRoles = [
    'super_admin',
    'director',
    'destination_admin',
    'receptionist'
];

if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    exit('You are not authorized to export visitor records.');
}
// --------------------------------------------------
// 2. Validate request method
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Invalid request method.');
}

// --------------------------------------------------
// 3. Verify CSRF token
// --------------------------------------------------

if (
    empty($_SESSION['csrf_token']) ||
    !isset($_POST['csrf_token']) ||
    !is_string($_POST['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
) {
    http_response_code(403);
    exit('Invalid security token. Please refresh the page and try again.');
}

// --------------------------------------------------
// 4. Validate dates and export format
// --------------------------------------------------

$formatInput = $_POST['format'] ?? null;

if (!is_string($formatInput)) {
    http_response_code(400);
    exit('Invalid export format.');
}

$format = $formatInput;
// Only Super Admin and Director may submit a destination filter.
if (
    !in_array($role, ['super_admin', 'director'], true) &&
    isset($_POST['destination_id'])
) {
    http_response_code(403);
    exit('You are not authorized to select an export destination.');
}

if ($role === 'receptionist') {

    // Receptionists do not submit dates.
    // Their export is restricted to today's records below.
    $startDate = date('Y-m-d');
    $endDate = $startDate;

} else {

    $startDateInput = $_POST['start_date'] ?? null;
    $endDateInput = $_POST['end_date'] ?? null;

    if (
        !is_string($startDateInput) ||
        !is_string($endDateInput)
    ) {
        http_response_code(400);
        exit('Invalid export dates.');
    }

    $startDate = $startDateInput;
    $endDate = $endDateInput;
}

function validDate(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $parts = explode('-', $value);

    return checkdate(
        (int) $parts[1],
        (int) $parts[2],
        (int) $parts[0]
    );
}

if (!validDate($startDate) || !validDate($endDate)) {
    http_response_code(400);
    exit('Please provide valid start and end dates.');
}

if ($startDate > $endDate) {
    http_response_code(400);
    exit('The start date cannot be after the end date.');
}

if (!in_array($format, ['csv', 'json'], true)) {
    http_response_code(400);
    exit('Invalid export format.');
}

// --------------------------------------------------
// 4. Apply role-specific restrictions
// --------------------------------------------------

// Start with the approved export columns only.
// Resolve destination IDs to their display names where possible.
$sql = "
    SELECT
        v.id,
        v.fullname,
        v.faculty_organization,
        v.phone_number,
        v.purpose,
        COALESCE(d.name, v.destination) AS destination,
        v.time_in,
        v.time_out,
        v.date
    FROM visitors v
    LEFT JOIN destinations d
        ON (
v.destination COLLATE utf8mb4_general_ci =
    CAST(d.id AS CHAR) COLLATE utf8mb4_general_ci
OR
v.destination COLLATE utf8mb4_general_ci =
    d.name COLLATE utf8mb4_general_ci
        )
    WHERE
        (v.is_alternate = 0 OR v.is_alternate IS NULL)
        AND (
            v.checkin_status IS NULL
            OR v.checkin_status IN ('checked_in', 'checked_out')
        )
";

$types = '';
$params = [];

// Apply date restrictions.
if ($role === 'receptionist') {

    // Receptionists can export only today's currently checked-in visitors.
    $today = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime('tomorrow'));

    $startDate = $today;
    $endDate = $today;

    $sql .= "
        AND v.time_in >= ?
        AND v.time_in < ?
        AND (
            v.time_out IS NULL
            OR v.time_out = ''
            OR v.time_out = '0000-00-00 00:00:00'
        )
    ";

    $types .= 'ss';
    $params[] = $today . ' 00:00:00';
    $params[] = $tomorrow . ' 00:00:00';

} else {

$sql .= " AND v.date BETWEEN ? AND ?";
    $types .= 'ss';
    $params[] = $startDate;
    $params[] = $endDate;
}

// Resolve and apply destination restrictions.
if (in_array($role, ['super_admin', 'director'], true)) {

    $destinationInput = $_POST['destination_id'] ?? '';

    if (!is_string($destinationInput)) {
        http_response_code(400);
        exit('Invalid destination selection.');
    }

    // An empty destination means all destinations.
    if ($destinationInput !== '') {

        if (
            !ctype_digit($destinationInput) ||
            (int) $destinationInput <= 0
        ) {
            http_response_code(400);
            exit('Invalid destination selection.');
        }

        $destinationId = (int) $destinationInput;

        $destinationStmt = $conn->prepare(
            "SELECT name FROM destinations WHERE id = ? LIMIT 1"
        );

        if (!$destinationStmt) {
            error_log('Could not prepare destination lookup.');
            http_response_code(500);
            exit('Unable to prepare the export. Please try again.');
        }

        $destinationStmt->bind_param('i', $destinationId);

        if (!$destinationStmt->execute()) {
            $destinationStmt->close();
            error_log('Destination lookup failed.');
            http_response_code(500);
            exit('Unable to verify the selected destination.');
        }

        $destinationResult = $destinationStmt->get_result();
        $destinationRow = $destinationResult
            ? $destinationResult->fetch_assoc()
            : null;

        $destinationStmt->close();

        if (!$destinationRow) {
            http_response_code(400);
            exit('The selected destination does not exist.');
        }

        $destinationName = $destinationRow['name'];

        $sql .= "
            AND (
                v.destination = CAST(? AS CHAR)
                OR v.destination = ?
            )
        ";

        $types .= 'ss';
        $params[] = (string) $destinationId;
        $params[] = $destinationName;
    }

} elseif ($role === 'destination_admin') {

    $destinationId = (int) ($_SESSION['destination_id'] ?? 0);

    if ($destinationId <= 0) {
        http_response_code(403);
        exit('No valid destination is assigned to your account.');
    }

    $destinationStmt = $conn->prepare(
        "SELECT name FROM destinations WHERE id = ? LIMIT 1"
    );

    if (!$destinationStmt) {
        error_log('Could not prepare assigned destination lookup.');
        http_response_code(500);
        exit('Unable to prepare the export. Please try again.');
    }

    $destinationStmt->bind_param('i', $destinationId);

    if (!$destinationStmt->execute()) {
        $destinationStmt->close();
        error_log('Assigned destination lookup failed.');
        http_response_code(500);
        exit('Unable to verify your assigned destination.');
    }

    $destinationResult = $destinationStmt->get_result();
    $destinationRow = $destinationResult
        ? $destinationResult->fetch_assoc()
        : null;

    $destinationStmt->close();

    if (!$destinationRow) {
        http_response_code(403);
        exit('Your assigned destination could not be verified.');
    }

    $sql .= "
        AND (
            v.destination = CAST(? AS CHAR)
            OR v.destination = ?
        )
    ";

    $types .= 'ss';
    $params[] = (string) $destinationId;
    $params[] = $destinationRow['name'];
}
// --------------------------------------------------
// 5. Fetch authorized records using a prepared query
// --------------------------------------------------

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('Could not prepare visitor export query.');
    http_response_code(500);
    exit('Unable to prepare the export. Please try again.');
}

$stmt->bind_param($types, ...$params);

if (!$stmt->execute()) {
    $stmt->close();
    error_log('Visitor export query failed.');
    http_response_code(500);
    exit('Unable to retrieve visitor records.');
}

$result = $stmt->get_result();

if ($result === false) {
    $stmt->close();

    error_log('Could not retrieve visitor export results.');

    http_response_code(500);
    exit('Unable to retrieve visitor records.');
}

// Record export activity without storing exported visitor details.
$exportCount = (int)$result->num_rows;
$exportDestination = isset($destinationId) && (int)$destinationId > 0
    ? (int)$destinationId
    : null;
if (!writeAuditLog(
    $conn,
    'visitor_records_exported',
    'Exported ' . $exportCount . ' visitor record(s) in ' . strtoupper($format) . ' format.',
    'visitor_export',
    null,
    null,
    [
        'start_date' => $startDate,
        'end_date' => $endDate,
        'format' => $format,
        'destination_id' => $exportDestination,
        'record_count' => $exportCount
    ]
)) {
    error_log('Visitor export completed but audit record could not be saved.');
}

// --------------------------------------------------
// 6. Protect CSV values from spreadsheet formulas
// --------------------------------------------------

function safeCsvCell($value): string
{
    $value = (string) ($value ?? '');

    // Spreadsheet applications may interpret cells beginning
    // with these characters as formulas. Also detect leading
    // whitespace/control characters before formula markers.
    if (preg_match('/^[\s\x00-\x1F]*[=+\-@]/', $value)) {
        return "'" . $value;
    }

    return $value;
}

// --------------------------------------------------
// 7. Export CSV or JSON
// --------------------------------------------------

$filename = 'visitor_backup_' . $startDate . '_to_' . $endDate;

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header(
        'Content-Disposition: attachment; filename="' .
        $filename . '.csv"'
    );
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, private');

    $output = fopen('php://output', 'w');

    if ($output === false) {
        $stmt->close();
        http_response_code(500);
        exit('Unable to create the CSV export.');
    }

    fputcsv($output, [
        'ID',
        'Fullname',
        'Faculty/Organization',
        'Phone Number',
        'Purpose',
        'Destination',
        'Time In',
        'Time Out',
        'Date'
    ]);

    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            safeCsvCell($row['id'] ?? ''),
            safeCsvCell($row['fullname'] ?? ''),
            safeCsvCell($row['faculty_organization'] ?? ''),
            safeCsvCell($row['phone_number'] ?? ''),
            safeCsvCell($row['purpose'] ?? ''),
            safeCsvCell($row['destination'] ?? ''),
            safeCsvCell($row['time_in'] ?? ''),
            safeCsvCell($row['time_out'] ?? ''),
            safeCsvCell($row['date'] ?? '')
        ]);
    }

    fclose($output);
    $stmt->close();
    $conn->close();
    exit;
}

if ($format === 'json') {
    header('Content-Type: application/json; charset=UTF-8');
    header(
        'Content-Disposition: attachment; filename="' .
        $filename . '.json"'
    );
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, private');

    $data = [];

    while ($row = $result->fetch_assoc()) {
        $data[] = $row;
    }

$jsonOutput = json_encode(
    $data,
    JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE
);

if ($jsonOutput === false) {
    $stmt->close();
    $conn->close();

    error_log('JSON visitor export encoding failed: ' . json_last_error_msg());

    http_response_code(500);
    exit('Unable to generate the JSON export.');
}

echo $jsonOutput;

    $stmt->close();
    $conn->close();
    exit;
}
