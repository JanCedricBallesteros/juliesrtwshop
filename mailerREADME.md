# _Capstone Email Verification and Password Reset

This project now supports secure email verification and password reset flows.

## Quick start (local/dev)

1. Copy `config.example.env` to `.env` in the project root.
2. Leave `APP_ENV=local` and `MAIL_DRIVER=file` to log emails to `logs/mail.log`.
3. Register a user at `/auth/register.php`. The verification link will be logged to `logs/mail.log` and also shown on-page in local/dev.
4. Forgot password at `/auth/forgot_password.php`. The reset link will be logged similarly.

## Production setup

1. Set environment: `APP_ENV=production`
2. Use SMTP mail delivery:
   - `MAIL_DRIVER=smtp`
   - `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_SECURE`
   - `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`
3. Disable dev token display:
   - In production, the app will NOT show raw token links on pages; links are delivered via email only.
4. Secure your logs and .env:
   - The `logs/.htaccess` denies web access to the logs folder (Apache 2.4+)
   - Add a server rule to deny access to `.env` files (example Apache snippet below)

### Apache snippet to block .env files

```
<FilesMatch "^\.env">
  Require all denied
</FilesMatch>
```

## PHPMailer (optional)

To send real emails via SMTP, install PHPMailer with Composer:

- Install Composer (Windows): https://getcomposer.org
- In the project root, run:

```
composer require phpmailer/phpmailer
```

Set your SMTP values in `.env` (see `config.example.env`).

## Behavior notes

- New passwords use `password_hash`/`password_verify`.
- Legacy `sha256` hashes are auto-migrated on successful login.
- Tokens expire (verification: 24h, reset: 1h) and are cleared upon use.
- Login is blocked until `email_verified = 1`.
- In local/dev with `MAIL_DRIVER=file`, emails are written to `logs/mail.log`.
