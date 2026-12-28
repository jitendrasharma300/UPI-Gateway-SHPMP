# Razorpay Standard Checkout integration

This update is for the supplied UPI-Gateway-SHPMP source archive. It adds
`razorpay_pg` as an official hosted payment-account provider. No additional
Composer package or environment variable is required. The cumulative webhook
update includes one new migration for the incoming event inbox; the existing
Laravel HTTP client, encrypted credentials and order data are used. The API scope is INR, full payment only.

## Deploy (Windows 11 / PowerShell)

1. Back up the application and database. Extract **UPI-Gateway-Razorpay-Webhooks-Update.zip**
   into the project root (the folder containing `artisan`). Preserve relative
   paths and replace only the included files. Do not replace your existing
   `.env`, `APP_KEY`, database, storage, vendor folder or public assets.
2. From the root, run:
   ```powershell
   php artisan optimize:clear
   php artisan migrate --force
   php artisan route:list --name=pay.razorpay.verify
   php artisan route:list --name=razorpay.webhook
   ```
   Restart the PHP application/server and any long-running scheduler or queue
   worker using your normal deployment process. Keep a queue worker running
   (`php artisan queue:work` with the existing database queue). Do not regenerate APP_KEY:
   existing encrypted credentials depend on it.
3. Keep the scheduler running (`php artisan schedule:work`, or the existing
   production Windows scheduled task running `php artisan schedule:run` every
   minute). Existing production verification-node configuration must still be
   valid. Keep TLS certificate verification enabled and APP_DEBUG=false in
   production. Your server must reach api.razorpay.com over HTTPS (443).

## Add your account

- Go to **UPI Accounts → Add UPI account → Razorpay Standard Checkout**.
- Supply an account label and the actual business/payee name.
- Select **Sandbox (test)** with the matching Razorpay `rzp_test_...` API Key ID
  and its Key Secret; select **Production (live)** with `rzp_live_...` and its
  matching secret. The UI validates the key format/mode, but the first checkout
  creation validates the credentials with Razorpay.
- The Key Secret is encrypted using the existing Laravel encrypted account
  credentials cast. Never paste the secret into a customer payment link,
  client-side JavaScript, support messages or source files.
- Use Razorpay Dashboard payment capture settings to enable automatic capture.
  An authorised but not captured payment stays pending.

## Test in the dashboard

1. Save a Sandbox Razorpay account and note its payment account ID.
2. Open Orders → Sandbox · TEST → Payment link, choose the Razorpay test account,
   enter an INR amount (for example ₹10), and create the link. The internal
   simulator is a separate option, not Razorpay.
3. Open checkout. Click Pay with Razorpay and pay using Razorpay's published test
   payment options, not real payment credentials. Confirm the merchant order
   becomes Paid only after Razorpay indicates the payment was captured. Check
   the provider transaction ID (pay_...) in the order detail.
4. Try an unsuccessful test payment, close the modal, retry the same order, and
   confirm it remains pending unless captured/verified. For a missed callback,
   verify the pending-order scheduler eventually reconciles the captured order.
5. Repeat with a small authorised live transaction only after Sandbox checks
   pass and your Razorpay account, domain and payment methods are approved.

## Use from your existing API

POST /api/v1/orders using your **UPI Gateway** API key and secret headers, not
the Razorpay secret. For Sandbox, use the gateway's separate Sandbox credentials
from Settings. For Live, use its Live credentials and a Live Razorpay account ID.

```json
{
  "amount": 10.00,
  "client_order_id": "rzp-test-001",
  "payment_account_id": 7,
  "note": "Test payment"
}
```

Replace 7 with the actual Razorpay payment account ID. Open the returned
`data.payment_url`. Check `GET /api/v1/orders/{order_id}`. The order API and
existing outgoing merchant webhook data include `provider_txn_id`. A valid
12-digit UPI RRN is saved as UTR when provided for a Live UPI transaction;
card/netbanking and Sandbox payments use the provider payment ID instead.
The existing merchant webhook outbox emits `order.paid` after verification.

## Verification and reconciliation

- Create a Razorpay order server-to-server with the merchant's credentials,
  exact amount in paise, INR, and a unique local order receipt. Persist the
  returned Razorpay order ID. Reopening a successfully stored checkout uses
  the same order ID. The browser receives only the public API Key ID.
- Razorpay Standard Checkout is loaded on the dedicated checkout page. The
  provider-specific CSP permissions apply only to this page. If Nginx adds an
  additional CSP, it must allow the same Razorpay origins on that route; do not
  disable CSP globally.
- The signed response is submitted to a CSRF-protected endpoint. The server
  verifies HMAC-SHA256 over its stored order ID and the payment ID; signature
  mismatches do not establish payment evidence.
- The server independently fetches the Razorpay order and its payments. It
  accepts only the correct paid order and captured, non-refunded payment
  matching the exact order, receipt, INR currency and amount.
- Verification uses the existing database verification lease, timestamp and
  expiry policy, idempotent paid transition and merchant webhook outbox.
  Razorpay's payment creation timestamp is used as the available provider
  transaction time; it is not necessarily the capture time.
- This cumulative update supports incoming Razorpay webhooks and retains API polling
  as a fallback. See [Razorpay webhook setup](RAZORPAY-WEBHOOKS.md).
  The existing outbound merchant webhooks continue to work. Keep the scheduler
  and queue worker operational. Refund/dispute synchronisation is not implemented. Razorpay's
  remote order itself is not revoked by the local expiry; the local checkout
  stops initiating payment at expiry and the existing late-payment grace policy
  governs reconciliation. If an order-creation request has an ambiguous timeout,
  check the matching receipt in Razorpay Dashboard before further action.
- The provider's captured status is not a guarantee of bank settlement; settlement,
  refund and dispute handling remain with Razorpay.

## Automated regression test

Run on an isolated copy of the application with PHP 8.6 and PDO SQLite, with
no .env and no cached config (the harness provisions an in-memory SQLite DB).
Do not run against the installed production copy.

```powershell
php tests/razorpay.php
php tests/razorpay-webhooks.php
```

The included test uses synthetic credentials and mocked HTTP responses and
checks key/environment validation, encryption, checkout reuse, scope of CSP,
callback signature checks, captured status, matching amount/currency/order,
refunded payments, provider failure and single paid webhook intent.
PHP 8.6 was not installed in the authoring environment, so the PHP tests
and a real payment have not been executed here. Run the test suite and a
Razorpay Sandbox transaction before deploying Live.

## Official reference

- https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/integration-steps
- https://razorpay.com/docs/api/orders/fetch-with-id/
- https://razorpay.com/docs/api/orders/fetch-payments/
