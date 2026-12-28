# Verify by email OTP before saving profile

## Install

Back up the project and database. Extract this cumulative source update into
the existing Laravel root. Keep .env, APP_KEY, vendor, storage and existing data.
Run these commands in the project directory:

~~~powershell
php artisan optimize:clear
php artisan migrate --force
php artisan queue:restart
php artisan route:list --name=settings.profile
~~~

The new migration creates profile_update_challenges. The scheduler prunes
expired challenges every 15 minutes. If no scheduler runs, invoke
`php artisan profile:prune-otp` periodically.

## Email delivery

The OTP uses the **existing application mail configuration**, not Razorpay
or PhonePe. Configure a direct delivery transport; for your Stalwart setup,
use your actual SMTP host and TLS port with the correct account credentials.
For example (replace placeholders and use the port your server exposes):

~~~dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=mail.aisolution.in.net
MAIL_PORT=587
MAIL_USERNAME=your-sender-address
MAIL_PASSWORD=your-smtp-password
MAIL_FROM_ADDRESS=your-sender-address
MAIL_FROM_NAME="UPI Gateway"
~~~

For implicit TLS on port 465 use the server's correct smtps configuration.
Keep certificates verified. If your SMTP certificate is signed by your own CA,
set MAIL_CA_FILE to the PEM file of the trusted CA, which the app reads from
config/reset_mail.php. Do not set verify_peer=false. Do not use log, array or
failover mailers for OTP. Production password reset also refuses composite or
logging transports to avoid disclosure of reset links. Clear config cache after
changing .env; restart long-running services. Actual email delivery is untested.

## Use the Profile page

1. Change name, business name or mobile number and click Save Profile.
2. A 6-digit code goes to the account's registered read-only email. Your
   profile is not yet updated. Enter the code and click Verify OTP & Save.
3. The profile header and sidebar update only after the server commits.
   The pending changes are read-only until verified or canceled.
4. Resend OTP is available after a 60-second cooldown; only the latest
   challenge is valid. Cancel pending change discards unverified changes.
5. The code expires in five minutes. Five incorrect attempts invalidate it.
   Requests are limited to five sends and twenty verification submissions per
   fifteen minutes per authenticated account (shared cache required).
6. The profile photo upload/removal workflow is unchanged. Verification
   covers the Save Profile account-details action only. This is not full MFA
   for login or other sensitive payment operations.

The code is not returned in HTML/JSON, flashed into session, stored plaintext
or written to application logs. The database retains only the HMAC digest and
encrypted proposed details until expiry, completion or cancellation. User,
session, current email, password hash and original profile details are
bound cryptographically; a code cannot verify a different proposed update.
The verified save and challenge invalidation use the same database transaction.

## Testing

Use a clean disposable project copy with vendor installed, no .env, no cached
config and PDO SQLite (the test uses an in-memory database and fake mailer).

~~~powershell
php tests/profile-email-otp.php
php tests/order-dashboard-management.php
php tests/payment-account-removal.php
node tests/dashboard-ui.test.cjs
~~~

Test real mail on staging with your own account: valid code, wrong code,
resend, expired code, cancel, reload and two browser sessions. Confirm the
database does not change before verification. The code tests are included but
PHP CLI was unavailable in the editing workspace; do not execute regression
fixtures against live production data.
