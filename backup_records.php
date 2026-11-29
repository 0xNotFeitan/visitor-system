<?php
// Verify authentication and active session token.
require_once 'admin_auth.php';

// Get the authenticated user's role.
$role = $_SESSION['role'] ?? '';

// Create a CSRF token for the export form.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Load destination options for Super Admin and Director.
$destinationOptions = [];

if (in_array($role, ['super_admin', 'director'], true)) {
    $destinationResult = $conn->query(
        "SELECT id, name FROM destinations ORDER BY name ASC"
    );

    if ($destinationResult === false) {
        error_log(
            'Export form destinations query failed: ' . $conn->error
        );

        http_response_code(500);
        exit('Unable to load destinations. Please try again later.');
    }

    while ($row = $destinationResult->fetch_assoc()) {
        $destinationOptions[] = $row;
    }

    $destinationResult->free();
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Export Visitor Records</title>
  <link rel="stylesheet" href="style.css">
  <link rel="stylesheet" href="admin-ui.css">

</head>


<body class="admin-layout export-page">
  <aside class="admin-sidebar">
    <div class="admin-brand">
      <img src="ui_logo-removebg-preview.png" alt="Logo">
      <span>Visitor Management</span>
    </div>

    <nav class="admin-nav">
      <a href="admin_dashboard.php">
        <span class="nav-icon">▦</span>
        <span class="nav-label">Dashboard</span>
      </a>

      <a href="backup_records.php" class="active">
        <span class="nav-icon">⇩</span>
        <span class="nav-label">Export Records</span>
      </a>

      <a href="logout.php" class="nav-logout">
        <span class="nav-icon">↪</span>
        <span class="nav-label">Logout</span>
      </a>
    </nav>
  </aside>

  <div class="admin-main">
    <header class="admin-topbar">
      <div>
        <span class="topbar-label">ADMINISTRATION</span>
        <h2>Visitor Management System</h2>
      </div>
    </header>

    <main class="admin-content">
      <h2 class="admin-page-title">EXPORT VISITOR RECORDS</h2>

      <section class="export-card">
<p class="export-description">
  <?php if ($role === 'receptionist'): ?>
    Export today's visitors who are currently checked in.
  <?php else: ?>
    Select a date range and choose the format for your visitor records.
  <?php endif; ?>
</p>

        <form class="export-form" action="export_data.php" method="POST">
          <input
    type="hidden"
    name="csrf_token"
    value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>"
>
<?php if ($role !== 'receptionist'): ?>
  <label for="start_date">Start Date</label>
  <input type="date" id="start_date" name="start_date" required>

  <label for="end_date">End Date</label>
  <input type="date" id="end_date" name="end_date" required>
<?php endif; ?>
                    <?php if (in_array($role, ['super_admin', 'director'], true)): ?>
            <label for="destination_id">Destination</label>
            <select id="destination_id" name="destination_id">
              <option value="">All Destinations</option>

              <?php foreach ($destinationOptions as $destination): ?>
                <option value="<?= (int) $destination['id'] ?>">
                  <?= htmlspecialchars(
                      $destination['name'],
                      ENT_QUOTES,
                      'UTF-8'
                  ) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>

          <label for="format">Export Format</label>
          <select id="format" name="format" required>
            <option value="csv">CSV</option>
            <option value="json">JSON</option>
          </select>

          <button type="submit">Export Data</button>
        </form>
      </section>
    </main>
  </div>

</body>

</html>
