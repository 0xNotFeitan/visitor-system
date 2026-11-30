# Visitor Management System

A web-based Visitor Management System built with **PHP, MySQL, HTML, CSS, and JavaScript**. The application supports visitor registration, front-desk check-in and check-out, keycard allocation, destination-based administration, visitor messaging, notifications, and administrative oversight.

This is an ongoing software development project. The repository contains the application source code and a fresh-install database schema.

## Project at a Glance

- **Application:** Visitor Management System
- **Backend:** PHP
- **Database:** MySQL
- **Local development:** XAMPP
- **Deployment platform:** Vercel (remote Preview/production environments are configured separately)
- **Repository:** [0xNotFeitan/visitor-system](https://github.com/0xNotFeitan/visitor-system)
- **Status:** Active development; testing and deployment hardening are ongoing

## Main Features

### Visitor operations
- Visitor registration for normal and alternate/queued visits
- Visitor confirmation and tracking references
- Receptionist review of pending registrations
- Keycard issuance for eligible normal visits
- Check-out and keycard release
- Visitor record filtering and export

### Administration
- Role-based administrator authentication
- First-time setup for the initial Super Admin account
- Destination management
- Keycard inventory and assignment management
- Destination availability/status management
- Visitor messages and message tracking
- Notifications for authorized destination administrators
- Administrative dashboards

### Security and access control
- Password hashing and verification
- Prepared database statements
- CSRF protection on protected operations
- Session authentication and active-session-token checks
- Login rate limiting
- Input validation and output escaping
- Role- and destination-scoped access restrictions
- Local configuration excluded from version control

Security features are implemented in the application, but they should not be treated as a substitute for a complete security assessment. The project must be tested before being used with real visitor information.

## Administrative Roles

The application currently defines four roles:

| Role | Main responsibilities |
|---|---|
| **Super Admin** | System-level administration, administrator accounts, and destination management |
| **Director** | Oversight of the Director's Office and its visitor activity |
| **Destination Admin** | Administration and visitor activity for an assigned destination |
| **Receptionist** | Front-desk visitor processing, pending check-in review, keycard issuance, and checkout |

Access to records and administrative actions is restricted according to the user's role and destination assignment. Receptionists have a focused front-desk workflow rather than access to administrator notification history or the Messages inbox.

## Screenshots

### Visitor Check-In Form

![Visitor Check-In Form](screenshots/visitor-checkin.png)

### Check-In Confirmation

![Check-In Success Confirmation](screenshots/checkin-success.png)

## Technology Stack

- **PHP** — Server-side application logic
- **MySQL** — Relational database
- **HTML5** — Page structure
- **CSS3** — Responsive interface styling
- **JavaScript** — Client-side interactions
- **XAMPP** — Local Apache, PHP, and MySQL development environment
- **Vercel** — Remote deployment environment

## Repository Structure

The repository is organized around PHP application pages, shared stylesheets, database installation files, and screenshots. Key files include:

| File or directory | Purpose |
|---|---|
| `index.php`, `submit.php` | Visitor registration |
| `confirmation.php` | Visitor confirmation and status display |
| `admin_login.php`, `admin_auth.php` | Administrator login and authorization |
| `admin_dashboard.php` | Role-aware administration dashboard |
| `checkout.php` | Visitor checkout and related export response |
| `issue_keycard.php`, `process_keycard_issuance.php` | Keycard issuance workflow |
| `destinations.php` | Destination administration |
| `messages.php`, `message_details.php`, `track_message.php` | Visitor message workflows |
| `admin_notifications.php`, `mark_notifications.php` | Notification history and read actions |
| `database/visitor_system.sql` | Fresh-install database schema |
| `screenshots/` | Project screenshots |

## Local Installation (XAMPP)

These instructions are for a **fresh local development installation**.

### 1. Install and start XAMPP

Install XAMPP with Apache, PHP, and MySQL. Start Apache and MySQL from the XAMPP Control Panel.

### 2. Clone the repository

```bash
git clone https://github.com/0xNotFeitan/visitor-system.git
```

Place the project in your XAMPP `htdocs` directory. For example:

```text
C:\xampp\htdocs\visitor-system
```

### 3. Create a fresh database

Open phpMyAdmin at:

```text
http://localhost/phpmyadmin/
```

Create an empty database named:

```text
visitor_db
```

Import:

```text
database/visitor_system.sql
```

**Important:** The installation SQL is intended for a fresh database. Do not import it over an existing database containing visitor records. Back up any existing data before performing database maintenance.

### 4. Configure the application

Create or configure `app_config.php` in the project root with the database connection settings for your local environment.

The local configuration file is intentionally excluded from version control. Never commit database passwords, API keys, session secrets, or other environment-specific credentials.

### 5. Create the first Super Admin

After the database and configuration are ready, open:

```text
http://localhost/visitor-system/setup.php
```

Use the setup page to create the initial Super Admin account. There are no default administrator credentials in the installation database. The setup process is designed to be completed once.

### 6. Open the application

Visit:

```text
http://localhost/visitor-system/
```

Use the administrator login page to access the management interface.

## Database

The default local database name is `visitor_db`. The installation schema is maintained at:

```text
database/visitor_system.sql
```

The schema includes the core application tables for users, visitors, destinations, keycards, notifications, login attempts, availability logs, and installation status.

The SQL file is an installation schema, **not a backup of a live or production database**. Do not use it to overwrite a database containing real visitor records.

## Deployment and Environments

Local XAMPP development is kept separate from remote deployment environments. The remote application uses environment-specific configuration and services; local credentials and remote secrets must not be committed to this repository.

The project has a Preview development workflow so changes can be reviewed before they are considered for production. A successful GitHub commit does not, by itself, mean that the corresponding Vercel deployment has completed successfully.

Do not use a Preview environment with real visitor data. Use test accounts and test records for demonstrations and reviews.

## Development Status and Next Steps

The application has working implementations across its main visitor and administration workflows. Development is continuing, with remaining work focused on:

- End-to-end functional and role-based testing
- Responsive interface review across mobile, tablet, and desktop
- Security and deployment checks
- Documentation for installation and deployment
- Final staging and production-readiness review

Features and deployment status may change as development progresses. This README describes the project at a high level and is not a guarantee that every workflow has completed final acceptance testing.

## Responsible Use

Before using the application in a real organization:

- Complete functional, authorization, and security testing.
- Use secure production credentials and environment variables.
- Configure backups and a tested recovery process.
- Protect visitor personal information and limit access to authorized staff.
- Do not publish real visitor records, credentials, database dumps, or private deployment secrets.

## License

No open-source license has been specified for this repository. Unless a license is added, do not assume that the source code is licensed for reuse, redistribution, or commercial use.
