# Generate and save Razorpay incoming webhook secrets

This update adds a generator to **UPI Accounts → Razorpay incoming webhook**
without requiring Tinker or a manually generated secret.

## Installation

This changed-files ZIP is cumulative: it includes the earlier Razorpay
checkout and webhook integration, API & Webhooks settings persistence,
checkout return URL and account deletion/archive fixes, plus the new
secret-generation and inline feedback. Back up your project/database and
extract it into the directory containing artisan, replacing matching files.
Keep the existing .env, APP_KEY, vendor, storage and database records.

~~~powershell
php artisan optimize:clear
php artisan migrate --force
~~~

The current generator itself needs no new DB column or Composer dependency;
the earlier included migrations must be applied. Restart your PHP app and
refresh the browser.

## Set up account 4 (or your actual Razorpay account)

1. Open UPI Accounts and find the Razorpay account with ID 4. Confirm whether
   it is Live or Sandbox (Test). Use the exact mode shown on the card.
2. If the card says Not configured, click **Generate & save secret**. The
   server generates 32 cryptographically random bytes, encoded as 64 hex
   characters, saves them encrypted in the existing account credentials,
   reads back the saved value, and displays the generated secret once.
3. Copy the generated secret and the exact account-specific URL shown on the
   card. For a Live account whose ID is 4, the URL would be
   https://upi.aisolution.in.net/api/webhooks/razorpay/live/4.
4. Open Razorpay Dashboard with the provided link, choose the matching
   Test or Live mode, then Account & Settings → Webhooks → Add/Edit Webhook.
   Paste the URL and generated secret. Choose payment.captured and order.paid.
   Optionally select payment.authorized and payment.failed; save the webhook.
5. Refresh the UPI Accounts page. The card displays Secret saved and the
   generated plaintext is no longer shown. Verify an actual payment and
   use the existing webhook status command.

~~~powershell
php artisan razorpay:webhooks:status --account=4
~~~

The generator saves the secret in this application only. It does not register
or edit webhooks in Razorpay Dashboard. A saved secret does not prove an event
has arrived. Use **Save webhook secret** if you already have a secret from
the corresponding Dashboard webhook configuration.

## Rotation and protection

If a secret is already configured, the generate action becomes Regenerate &
save secret and asks for confirmation. Normal rotation retains the immediately
previous secret for 24 hours; update Razorpay Dashboard promptly. If a previous
secret is still within its grace window, further normal rotation is blocked.
Use immediate revocation only when appropriate (for example compromise).
It can invalidate delayed deliveries signed with the older secrets. Keep test
and live secrets separate and never reuse an API Key Secret. Generated secrets
are displayed only once; manually entered secrets are never returned. Avoid
sharing screenshots containing a newly generated secret.

## Test

On a disposable copy with PHP 8.6, PDO SQLite, no .env and no cached config:

~~~powershell
php tests/razorpay-webhook-secret-ui.php
~~~

This regression test verifies owner checks, first-time generation, persistence
and encryption, masked reload, normal rotation, immediate revocation and mode
isolation without contacting Razorpay or initiating transactions. PHP CLI was
unavailable in the authoring workspace, so run the PHP test and a Sandbox
payment on your server before rotating Live credentials.
