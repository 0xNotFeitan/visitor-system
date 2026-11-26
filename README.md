# Visitor Management System

A web-based Visitor Management System built with PHP and MySQL to streamline visitor registration, check-in, check-out, keycard allocation, visitor tracking, and administrative management.

The application uses role-based access control to ensure administrators can access only the functions and records appropriate to their responsibilities.

## Features

- Visitor registration and check-in
- Token-based visitor confirmation
- Visitor check-out and keycard release
- Visitor record management and export
- Destination management
- Administrator account and role management
- Destination-specific administration
- Administrator availability management
- Visitor messages and message tracking
- Notification management
- Visitor activity tracking
- Visitor record export (CSV and JSON)
- Administrative dashboards
- First-time Super Admin account setup
- Secure password hashing and verification
- Session-based authentication

## Screenshots

### 1. Visitor Check-In Form

![Visitor Check-In Form](screenshots/visitor-checkin.png)

### 2. Check-In Success Confirmation

![Check-In Success Confirmation](screenshots/checkin-success.png)

## User Roles and Access

The system implements four administrative roles:

### Super Admin
- Highest level of system administration.
- Manages administrator accounts and system-level functions.
- Can manage destinations.
- Does not have access to visitor notification history or the Messages inbox.

### Director
- Manages and oversees the Director's Office.
- Has destination management privileges.
- Can access notifications and visitor messages belonging to Director's Office (destination ID 1).

### Destination Admin
- Manages activities associated with an assigned destination.
- Can manage availability for their destination.
- Can access notifications and visitor messages belonging to their assigned destination.

### Receptionist
- Handles front-desk visitor operations.
- Issues keycards and checks visitors out.
- Does not have access to notification history or the Messages inbox.

Access restrictions are enforced by the application and are not intended to rely solely on hiding interface elements.

## Technology Stack

- **PHP** — Server-side application logic
- **MySQL** — Database management
- **HTML5** — Application structure
- **CSS3** — Styling and interface
- **JavaScript** — Client-side functionality
- **XAMPP** — Local development environment

## Project Structure

```text
visitor-system/
├── admin_auth.php
├── admin_dashboard.php
├── admin_login.php
├── admin_notifications.php
├── admin-ui.css
├── backup_records.php
├── change_password.php
├── checkout.php
├── confirmation.php
├── db.php
├── destinations.php
├── expire_pending_checkins.php
├── export_data.php
├── get_destination_availability.php
├── index.php
├── issue_keycard.php
├── logout.php
├── mark_notifications.php
├── message_details.php
├── messages.php
├── pending_checkin_expiry.php
├── process_keycard_issuance.php
├── setup.php
├── submit.php
├── track_message.php
├── update_availability.php
├── visitor-ui.css
├── visitor_availability.css
├── visitor_availability.js
├── style.css
├── ui_logo-removebg-preview.png
├── Picture2.png
├── .gitignore
├── database/
│   └── visitor_system.sql
└── screenshots/
    ├── checkin-success.png
    └── visitor-checkin.png
```

`app_config.php` is a local configuration file and is intentionally excluded from version control. Create or retain it in the project root on each development or deployment environment.

## Database

The application uses a MySQL database named:

```text
visitor_db
```

The database installation script is:

```text
database/visitor_system.sql
```

The schema includes the following tables:

- `users`
- `visitors`
- `destinations`
- `keycards`
- `notifications`
- `login_attempts`
- `admin_availability_log`
- `installation_status`

The SQL file provides the database structure and initial installation data. It does not contain default administrator login credentials.

## Installation

The following instructions describe a local XAMPP installation.

### 1. Install XAMPP

Install XAMPP with Apache and MySQL.

### 2. Clone the Repository

```bash
git clone https://github.com/0xNotFeitan/visitor-system.git
```

Place the project inside the XAMPP `htdocs` directory.

Example:

```text
C:\xampp\htdocs\visitor-system
```

### 3. Start Apache and MySQL

Open the XAMPP Control Panel and start:

- Apache
- MySQL

### 4. Create a Database

Open phpMyAdmin:

```text
http://localhost/phpmyadmin/
```

Create a new, empty database named:

```text
visitor_db
```

Import the SQL file:

```text
database/visitor_system.sql
```

Select the newly created database before importing.

**Important:** The installation SQL is intended for a fresh database. Do not import it into an existing database containing visitor records.

### 5. Configure the Database Connection

Database connection settings are maintained in:

```text
app_config.php
```

Configure the database host, username, password, and database name for your local MySQL environment.

Keep local configuration and credentials out of version control.

### 6. Create the First Super Admin Account

After importing the database and configuring the connection, open:

```text
http://localhost/visitor-system/setup.php
```

The setup page allows you to choose the initial Super Admin username and password.

The password is securely hashed before storage. After successful initialization, the setup process is disabled.

There are no default administrator credentials in the database seed.

The initial Super Admin can subsequently create other administrator accounts through the application.

### 7. Open the Application

Visit:

```text
http://localhost/visitor-system/
```

Administrators can access the management interface through the administrator login page.

## Security

The application includes security-related measures such as:

- Prepared SQL statements for database operations
- Password hashing and verification
- Role-based access control
- Session-based authentication
- Active session token verification
- CSRF protection on protected operations
- Login rate limiting
- Input validation and output escaping
- Destination-based access restrictions
- Sanitized database installation data
- Local configuration excluded from version control

These measures are part of the application's implementation and should be independently tested before production deployment.

### Sensitive Data

Real visitor records, database credentials, and generated backup files must not be committed to the repository.

The `.gitignore` file excludes sensitive local configuration and generated data files.

The database SQL supplied with the project is intended for installation and development, not as a production database backup.

## Local Development

The project is developed using a local XAMPP environment.

The local development environment includes:

- Apache
- MySQL
- PHP
- phpMyAdmin

Local development should remain separate from any future online staging or production deployment.

## Project Status

**Development status:** Ongoing development / Academic Project

The application implements visitor management, administrator authentication, role-based access control, destination management, keycard management, visitor messaging, notifications, availability management, and CSV/JSON visitor record export.

Further interface improvements, comprehensive testing, and deployment preparation remain part of the development roadmap.

## License

This project is provided for educational and project-development purposes.