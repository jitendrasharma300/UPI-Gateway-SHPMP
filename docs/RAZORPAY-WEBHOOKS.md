# Razorpay incoming webhooks — UPI Gateway

This is a cumulative changed-files update for the supplied UPI-Gateway-SHPMP
archive. It includes Standard Checkout and incoming webhooks. Existing Razorpay
accounts, other providers, API credentials, settings and outgoing merchant
webhooks are retained. The new incoming receiver needs the new
`razorpay_webhook_events` migration.

## 1. Update the Windows deployment

1. Back up your Laravel project and MySQL database. Stop your existing PHP server,
   queue worker and scheduler during the update.
2. Extract the update ZIP into the directory containing `artisan` and replace only
   matching files. Keep the existing .env, database, storage, vendor, APP_KEY and
   other local configuration. Do not regenerate APP_KEY.
3. Run PowerShell in the project directory, using the same environment your server
   normally uses:

   ```powershell
   php artisan optimize:clear
   php artisan migrate --force
   php artisan route:list --name=razorpay.webhook
   php artisan route:list --name=accounts.razorpay-webhook
   php artisan schedule:list
   ```

4. Verify APP_URL points to your public URL, normally
   `https://upi.aisolution.in.net`. Keep the existing explicit production
   GATEWAY_VERIFICATION_NODE_ID and trusted reverse-proxy configuration.
   Confirm APP_DEBUG=false and valid TLS. Never disable SSL verification.
5. Restart the PHP server and queue worker/scheduler using your existing services.
   For a local foreground test, in two separate PowerShell windows:

   ```powershell
   php artisan queue:work --tries=6 --timeout=60
   ```

   ```powershell
   php artisan schedule:work
   ```

   The default app queue is database. Run a worker for your configured queue
   connection and queue name. Do not start duplicate scheduler instances on the
   same node. A sync queue runs reconciliation in the scheduler, not in the
   receiver, but a genuine asynchronous database worker is recommended.

## 2. Set up the secret and URL in your gateway

Open UPI Accounts. You may add a new Razorpay account with an optional webhook
secret or use the webhook section on a previously saved Razorpay account. A
Razorpay API Key Secret is **not** the webhook secret.

Generate a new strong random secret locally using PHP:

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Copy the generated value privately into the Razorpay Webhook Secret field and
save it. Use a different random secret for each account and for Test vs Live.
The form requires 16–200 printable non-space characters. The same secret must
be entered in Razorpay Dashboard. Do not put it in the URL, .env or logs.

The account card shows its actual account-specific URL and counters for received,
pending and failed/needs-review notifications. "Secret saved" only indicates
local configuration; it does not prove connection to Razorpay.

Example URLs (replace 7/8 with the actual account IDs shown in the account card):

- Sandbox: https://upi.aisolution.in.net/api/webhooks/razorpay/sandbox/7
- Live: https://upi.aisolution.in.net/api/webhooks/razorpay/live/8

If the URL in the account card is HTTP or incorrect, fix your public APP_URL /
proxy configuration before registering the webhook. The receiver accepts
POST only; opening it in a browser with GET is not a connectivity test.

### Rotating secrets

Save the new secret on the gateway, then immediately update Razorpay Dashboard.
An ordinary rotation permits the previous secret for 24 hours for prior event
retries; the authorization window is checked even though encrypted metadata
remains until the next rotation. A second rotation during that overlap is
blocked unless you select immediate revocation. Check **Revoke older secret
immediately** if the prior secret is compromised and accept that older deliveries
signed with it may then fail. Existing captured orders can still be recovered
through API polling within the existing grace policy.

## 3. Razorpay Dashboard

1. Switch to Test Mode and go to Account & Settings -> Webhooks (under Website
   and app settings) -> Add New Webhook.
2. Paste the exact Sandbox URL copied from the matching gateway account card.
3. Enter the same webhook secret. Configure a monitored alert email.
4. Select `payment.captured` and `order.paid`. Optionally subscribe to
   `payment.authorized` and `payment.failed` to retain authenticated attempt
   notifications. Do not treat an individual failed attempt as failure of the
   entire gateway order. Refund, settlement and dispute workflows are not
   implemented by this update.
5. Create the webhook. When asked for an OTP in Razorpay Test Mode, use the
   public test OTP shown in its official setup documentation.
6. Enable automatic capture in Razorpay payment capture settings and create a
   test payment from Orders -> Sandbox -> Payment link. Use Razorpay's test
   payment credentials. Verify that Razorpay records successful delivery, the
   account card shows received events, and the local order becomes Paid.
7. Only after all Sandbox checks pass, switch to Live Mode and register the
   matching Live account URL and different secret.

Razorpay must be able to reach your public HTTPS URL on port 443. Private
`.internal` domains or localhost do not work for provider webhooks. Ensure
Nginx preserves the raw request body, X-Razorpay-Signature, and
X-Razorpay-Event-Id headers; exclude the path from login requirements, HTML
redirects, browser challenges and caching. Do not expose MySQL or PHP's private
upstream port. Keep the provider IP allowlist up to date if restricting access
with firewall rules; HMAC verification is required regardless.

## 4. How the code works

- The API route is stateless. It checks the specific payment account, stored API
  key mode and route environment. A separate incoming HMAC-SHA256 verifier
  authenticates the original request bytes before JSON parsing. This does not
  change the gateway's existing outgoing webhook signing format.
- The receiver accepts the two capture events and the optional authorization/
  failure attempt events. It persists only event ID, raw-body digest, account,
  environment, event type, amount/currency and provider order/payment IDs;
  it does not retain full payment payloads or customer/card/contact data.
- Database unique constraints deduplicate each provider event ID and identical
  signed body per account and environment. Identical retries receive a 2xx;
  conflicting payloads for the same event ID receive 409. A valid but unsupported
  event is acknowledged without an order transition.
- The existing database queue is used for a fast local publication attempt
  after the inbox row has been persisted. Scheduled `razorpay:webhooks:dispatch`
  recovers undelivered publications and processes due retries, including if a
  worker or queue fails. No Razorpay API call is made by the receiving HTTP
  request. Other queue drivers are published by the scheduler only.
- The queued reconciliation job claims the inbox record using a short, fenced
  database lease. It loads only a local order matching the account, environment,
  and stored provider order ID. The signed event amount must match the stored
  order. It calls the existing OrderService, which uses the verification lease,
  Razorpay order and captured-payment APIs, correct receipt, amount, INR and
  timestamp/expiry controls. The webhook cannot mark an order paid directly.
- Capture and order.paid for the same payment both reconcile safely; the
  existing OrderService only creates one outgoing order.paid event. If no local
  order matches, the event is briefly retried then ignored (Razorpay accounts
  may also be used by other applications). If an order is outside the existing
  late-payment recovery window, the event needs operator review, not an
  automatic override of the payment rules.
- API polling and checkout signature verification remain enabled. Workers use
  bounded retries; a failed inbox record can be reviewed and requeued manually.
  A stranded publication becomes eligible again after 10 minutes. Existing
  order status checks may confirm the payment sooner.

## 5. Inspect and troubleshoot

```powershell
php artisan razorpay:webhooks:status
php artisan razorpay:webhooks:status --account=7
php artisan razorpay:webhooks:dispatch
```

Use the actual account ID. The status command shows counts by inbox state and
recent failed inbox IDs and reason labels without customer data or credentials.
Retry a failed inbox event only after investigating and fixing its cause:

```powershell
php artisan razorpay:webhooks:retry 123
```

Replace 123 with the inbox event ID printed by the status command (not the
Razorpay event ID). It does not bypass the existing payment or expiry checks.

| Response / symptom | Meaning |
| --- | --- |
| 202 | Authenticated event durably accepted, processing asynchronous |
| 200 | Duplicate authenticated event, no duplicate payment transition |
| 204 | Valid signed event that this gateway does not process |
| 400 | Invalid event ID, JSON or unsupported malformed payment shape |
| 401 | Incorrect/unconfigured webhook secret or damaged raw-body signature |
| 404 | Wrong mode, URL or account |
| 409 | Same event ID with a different body |
| 413 | Request body larger than 256 KiB |
| 429 | Request rate limit exceeded |
| 500/503 | Server or database error, check logs and migration |
| 202 but order pending | Check queue worker, scheduler, provider capture status, and status command |

Razorpay expects a successful 2xx response within five seconds; non-2xx or
timeouts are retried for up to 24 hours, after which the endpoint can be
disabled. Repair the underlying issue and re-enable if needed.

## 6. Verify the update before Production

On a disposable copy with PHP 8.6, PDO SQLite, no .env and no cached config
(the test bootstrap creates an in-memory database):

```powershell
php tests/razorpay.php
php tests/razorpay-webhooks.php
```

The webhook regression test uses fake keys, fake provider HTTP and fake queue
jobs. It covers signature and raw body validation, mode and account isolation,
duplicate delivery/replay, encrypted credentials, secret rotation and revocation,
no payment transition until provider API confirmation, retry dispatch,
amount mismatch, and one paid outgoing webhook. It does not send a real payment.
PHP 8.6 is unavailable in the authoring workspace, so these runtime tests and a
real Razorpay Sandbox payment have not been executed there. Run both tests and
the Sandbox acceptance steps before enabling Live.

## Sources

- https://razorpay.com/docs/webhooks
- https://razorpay.com/docs/webhooks/setup-edit-payments
- https://razorpay.com/docs/webhooks/validate-test
- https://razorpay.com/docs/webhooks/best-practices
- https://razorpay.com/docs/webhooks/orders
- https://razorpay.com/docs/webhooks/payments
