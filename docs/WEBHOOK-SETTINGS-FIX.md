# API & Webhooks settings persistence and feedback

Install this changed-files ZIP **after the Razorpay Standard Checkout and
webhooks update**. Back up the existing project and database first. Extract the
files into the directory containing `artisan`, preserving the existing .env,
APP_KEY, database, vendor and storage. No new schema migration or Composer
dependency is needed by this patch. Do not regenerate APP_KEY.

~~~powershell
php artisan optimize:clear
php artisan route:list --name=settings.webhook
php artisan route:list --name=settings.sandbox.webhook
~~~

Restart any long-running PHP application process. If you use the built-in
server, stop and start it again. The patch does not require rebuilding Vite.

## Verify

1. Open **API & Webhooks**. In Sandbox, enter the public HTTPS endpoint of
   your receiving application, and click Save Sandbox webhook. A green success
   message appears below the button, aligned left, only after the saved value
   has been read back. On failure, the error appears at that same location.
2. Refresh the page: the endpoint remains in the input. Save a different
   Live endpoint in the Webhook section; refresh and confirm both values.
3. Under each mode's signing secret, enter a separate random secret (16–200
   printable non-space characters), or click Regenerate. Confirm the change
   if replacing an existing secret. The result is shown immediately under
   the buttons. Generated values can be copied once. Manually entered secrets
   are never echoed. On refresh the persisted secret is masked and the status
   displays "Signing secret saved (encrypted)." The old secret stops signing
   new outgoing events on replacement; update the receiving application.
4. Try an invalid endpoint (e.g. a private host), or the same URL as the other
   mode: the save must fail and the old database value remains intact. The
   existing public DNS, HTTPS, allowed port, SSRF and CSRF protections remain
   enforced. A blank URL explicitly saved disables that environment's
   outgoing notifications.
5. For existing accounts using API secret fallback, no signing credentials are
   changed until the user explicitly saves or generates a dedicated secret.

These are **outgoing** UPI Gateway webhooks. They send notifications to your
own downstream system. They are not the **incoming** Razorpay webhooks,
whose account-specific URL and separate signing secret are in UPI Accounts.
Do not paste the Razorpay receiver URL into the outgoing endpoint field.

For a local regression test on a disposable copy with PHP 8.6, PDO SQLite,
no .env and no cached config:

~~~powershell
php tests/webhook-settings.php
~~~

The test uses an in-memory database and fake DNS, checks both modes,
validation and isolation, URL persistence, dedicated secret encryption,
rotation, masked reload, and explicit removal. It does not initiate
transactions, send webhooks or require real credentials. The authoring
workspace has no PHP CLI; runtime tests must be run on the target environment.
