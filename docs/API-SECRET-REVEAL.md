# Live and Sandbox API secret reveal

Both sections of **API & Webhooks** now always show **Show Secret** and **Copy Secret** controls.
Copy is enabled only after the account holder verifies the selected mode with an email code.
If credentials have not been generated, generate the pair first. Generating/regenerating
a pair still invalidates its previous pair, but revealing or copying existing credentials
never changes their keys or secrets.

## Update

Back up the application/database and retain your current `.env`, APP_KEY and uploaded
files. Extract the update at the Laravel project root. Run:

```powershell
php artisan optimize:clear
php artisan migrate --force
php artisan migrate:status
```

The new migration creates `api_secret_reveal_challenges`. Existing payment,
credential and history records are unchanged. No npm build is necessary.
The app's usual scheduler should be running; it prunes expired reveal challenges every
15 minutes. For manual cleanup use `php artisan credentials:prune-otp`.

## Use

1. Sign in and visit API & Webhooks. Choose Live or Sandbox.
2. Click Show Secret. An OTP is delivered to your account's registered email.
3. Enter the six-digit code within five minutes and click Verify & Show Secret.
4. Click Copy Secret (or select the displayed text and use Ctrl+C if browser
   clipboard access is unavailable). Save it securely in your server environment.
5. Click Hide Secret, or wait 60 seconds. Leaving the tab/page also clears the field.

Email delivery must be configured, e.g. a working SMTP mailer with TLS and a trusted CA.
The logging and array mailers are intentionally rejected for OTP delivery. Newly generated
credentials also use this verified reveal flow instead of displaying the secret automatically.
The browser clipboard may still contain the copied secret after the display hides; clear it
after saving the secret. The server must never log the response body of the reveal endpoint.

## Security design

- Authenticated POST requests with Laravel CSRF protection and no-store responses.
- One outstanding challenge per account, bound to the signed-in session, environment,
  password/email identity and encrypted credential version.
- Single-use keyed OTP digest; no OTP or plaintext API secret is stored in the challenge table.
- Five-minute validity, five incorrect attempts, 60-second resend cooldown and per-account
  rate limits. A password change, email change or credential regeneration/revocation
  invalidates the challenge.
- A normal page render, or an OTP request, does not return the API secret.
- The verified response necessarily returns plaintext to the authenticated user's browser
  over HTTPS. No local/session storage or HTML data attribute is used. Browser developer
  tools and clipboard are not under server control, so hiding the field is a UI protection,
  not a way to revoke a credential or erase an already copied value.
- No actual secret or OTP is included in application audit messages.

## Tests

```powershell
node tests/api-secret-ui.test.cjs
```

For PHP tests use a **disposable clean project copy without a .env or cached config**,
with PHP, Composer dependencies and PDO SQLite installed:

```powershell
php tests/api-secret-reveal.php
php tests/profile-email-otp.php
```

The PHP regression script uses synthetic accounts, isolated in-memory SQLite and a fake
delivery service. Never run the test scripts against your production database.
