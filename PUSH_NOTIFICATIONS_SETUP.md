# Browser push notifications (Preview)

Push notifications are opt-in and are sent to Directors and Destination Admins after the Receptionist completes keycard issuance/check-in. The existing in-app notification history remains the source of truth.

## 1. Apply the database migration

In the TiDB Cloud SQL editor, select the Preview database `visitor_db_preview` and run the complete contents of:

`database/migrations/2026_11_29_push_subscriptions.sql`

Do not run this against Production.

## 2. Generate VAPID keys

From the project root on a PHP installation with OpenSSL enabled, run:

```powershell
C:\xampp\php\php.exe .\tools\generate_vapid_keys.php
```

The command prints three environment variable values. Use your own administrator contact address for `VAPID_SUBJECT` (for example, `mailto:admin@example.com`). Never commit the generated private key.

## 3. Configure Vercel Preview environment variables

Add these variables to the Preview environment only:

- `VAPID_PUBLIC_KEY`
- `VAPID_PRIVATE_KEY` (mark as sensitive)
- `VAPID_SUBJECT`

Redeploy the Preview branch after adding them. The Docker build installs the PHP Web Push library.

## 4. Enable notifications in the browser

Sign in as a Director or Destination Admin using the Preview URL. On the dashboard, click **Enable push notifications** and allow notifications in the browser. Each administrator/browser/device must opt in separately.

When a Receptionist completes **Verify & Issue Keycard**, the server commits the check-in and in-app notification first, then attempts Web Push delivery to subscribed administrators assigned to that destination. A push delivery failure does not undo a successful check-in.

Push notifications require HTTPS and a browser that supports Service Workers and Push API. Localhost is also treated as a secure context by modern browsers.

## Privacy and safety

- Only the authenticated Director or Destination Admin can register or remove their own browser subscription.
- Subscription changes require the existing session CSRF token.
- The VAPID private key is stored only as a Vercel Preview environment variable.
- Push payloads contain the visitor's name, destination context and check-in confirmation; avoid sharing browser lock-screen notifications on shared devices.
- The Super Admin and Receptionist do not receive destination arrival pushes.
