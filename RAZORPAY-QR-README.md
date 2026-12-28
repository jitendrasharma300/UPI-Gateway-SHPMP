# RazorPay QR — UPI Gateway Integration

Deployment, account setup, payment links, checkout, cURL, webhook verification
and operational troubleshooting for the AI Solution UPI Gateway Laravel application.

| Item | Value |
| --- | --- |
| Gateway | https://upi.example.in.net |
| Account option | **RazorPay QR** |
| Internal provider code | `razorpay_upi_pg` |
| Currency | INR |
| QR type | Dynamic, fixed amount, single use |
| Razorpay API | `https://api.razorpay.com/v1/payments/qr_codes` |
| Incoming payment webhook | `qr_code.credited` |
| Environments | Sandbox (Test) and Live |
| Code reference | Cumulative UPI Gateway source through the API Secret Reveal OTP update |
| Guide date | 28 December 2026 |

> Start in Sandbox. Account IDs in examples are not your actual QR account
> IDs. Use the IDs returned by your installation, which can differ from your
> Razorpay Standard Checkout accounts. Never use live payment credentials in
> Sandbox, or share API keys, signing secrets or customer payment data.

## 1. How RazorPay QR works

```mermaid
flowchart TD
    A[Merchant website or UPI Gateway dashboard] --> B[Create local order and payment link]
    B --> C[Customer opens gateway checkout]
    C --> D[Gateway creates fixed-amount single-use QR at Razorpay]
    D --> E[Gateway stores QR ID and displays provider image]
    E --> F[Customer pays with UPI in Live mode]
    F --> G[Razorpay sends qr_code.credited]
    G --> H[Signed event saved in durable inbox]
    H --> I[Worker checks exact QR and captured payment via Razorpay API]
    I --> J[Order marked paid after verification]
    J --> K[Optional signed outgoing order.paid webhook]
    J --> L[Customer return URL or payment result]
    E --> M[Checkout polling and scheduled reconciliation]
    M --> I
```

The app creates a Razorpay-issued QR for each gateway order, not a static QR
derived from a UPI ID. QR generation happens on the server when checkout starts.
The same stored, valid QR is reused when checkout is reopened.

RazorPay QR differs from **Razorpay Standard Checkout** (`razorpay_pg`).
Standard Checkout uses a Razorpay order and browser checkout script.
RazorPay QR uses a provider QR ID (`qr_...`) and verifies the payment on that
specific QR. No manual UTR entry or Standard Checkout signature endpoint is
needed for this provider.

A generated QR, a QR scan, a successful redirect, or an incoming webhook alone
does not prove payment. The gateway verifies the exact provider QR, fixed amount,
INR currency, single-use setting, stored order reference, captured non-refunded
UPI payment and payment timestamp before recording the payment.

## 2. Prerequisites and deployment

- Your installed UPI Gateway Laravel project, with its existing PHP runtime,
  Composer dependencies and MySQL database.
- A Razorpay merchant account with QR Codes API access. Test or Live API keys
  by themselves do not guarantee QR activation; contact Razorpay if necessary.
- Public HTTPS, correct DNS and Nginx reverse-proxy routing, and outbound
  HTTPS connectivity from the gateway to Razorpay.
- A working queue worker and scheduler for webhook and payment reconciliation.
- Back up the application and database before upgrading. Keep your existing
  `.env` (or `.env.production`), APP_KEY, credentials, storage, TLS configuration
  and vendor directory. Do not regenerate APP_KEY.

Open a Windows PowerShell terminal in your project root (the directory
containing `artisan`).

```powershell
Set-Location "C:\Users\JITENDRA\Music\UPI-Gateway-SVC"
php artisan migrate:status
php artisan optimize:clear
php artisan route:list --name=razorpay.webhook
php artisan route:list --name=pay.start
php artisan schedule:list
```

If installing the QR code feature or a cumulative update that you have not yet
migrated, back up the database and deploy the code in maintenance mode, then run:

```powershell
php artisan migrate --force
php artisan optimize:clear
php artisan queue:restart
```

Relevant migrations included in the earlier updates:

| Migration | Purpose |
| --- | --- |
| `2026_12_26_000001_create_razorpay_webhook_events_table.php` | Incoming event inbox |
| `2026_12_26_000002_add_default_checkout_return_urls.php` | Environment-specific default return URLs |
| `2026_12_26_000004_add_provider_qr_id_to_razorpay_webhook_events.php` | Stores QR ID and permits nullable Razorpay order ID for QR payments |

Only pending migrations run. **This README by itself requires no new database
migration or code change.**

Use the existing supervised worker and scheduler. If testing manually and
they are not already running, open separate PowerShell terminals in the
project root:

```powershell
php artisan queue:work --tries=6 --timeout=60
```

```powershell
php artisan schedule:work
```

Do not start duplicate scheduler processes. In production, maintain the
project's existing worker/scheduler service configuration and unique
`GATEWAY_VERIFICATION_NODE_ID`. Use `APP_DEBUG=false` and correct
`APP_URL=https://upi.example.in.net`. Keep TLS verification enabled.

## 3. Create Razorpay Test and Live accounts

1. Open [Razorpay Dashboard](https://dashboard.razorpay.com/).
2. Switch to Test mode and generate API credentials in the API Keys settings.
3. If necessary, request QR Codes API access for the account.
4. Open UPI Gateway → **UPI Accounts → Add account → RazorPay QR**.
5. Enter an account label, e.g. `QR-SANDBOX-AISOLUTION`, and the actual
   payee/business name. Set the daily limit if appropriate.
6. Choose **Sandbox (test)** and enter the Razorpay `rzp_test_...` Key ID with
   its matching Key Secret.
7. Save the account and ensure it is enabled. Note the displayed account ID.
8. Create a separate Production (Live) RazorPay QR account with its own
   label and `rzp_live_...` credentials only when the Live capability is
   approved. Do not convert an existing Sandbox account by editing its database.

No raw UPI ID is required by this provider. The Razorpay API Key Secret is
stored securely on the gateway, not embedded into customer checkout.

### Which credentials go where?

| Credential | Where to obtain / configure | Used for |
| --- | --- | --- |
| Razorpay Test Key ID and Key Secret | Razorpay Dashboard Test mode; save on Sandbox QR account | Gateway-to-Razorpay API |
| Razorpay Live Key ID and Key Secret | Razorpay Dashboard Live mode; save on Live QR account | Gateway-to-Razorpay API |
| UPI Gateway Sandbox API key (`test_key_...`) and secret | Gateway API & Webhooks, Sandbox | Your app-to-gateway API calls |
| UPI Gateway Live API key (`key_...`) and secret | Gateway API & Webhooks, Live | Your app-to-gateway API calls |
| Razorpay incoming webhook secret | QR account card and matching Razorpay webhook | Authenticate Razorpay-to-Gateway events |
| Gateway outgoing webhook secret | Gateway API & Webhooks and receiving app | Authenticate Gateway-to-your-app events |

These are distinct credentials. Do not confuse the Razorpay API secret with
the signing secret. In the cumulative API Secret Reveal update, the gateway
API secret can be viewed/copied through **Show Secret** / **Copy Secret** after
the required email OTP verification. Regenerating API keys invalidates the old
pair; it is not necessary simply to copy an existing secret.

### Find the account ID

The actual ID is displayed on the RazorPay QR account's incoming webhook card.
The authenticated `GET /api/v1/accounts` also returns the merchant's own accounts
in the mode determined by the gateway API key. See Section 5.

Server operator only, without dumping any secrets:

```powershell
php artisan tinker
```

At the Tinker prompt:

```php
App\Models\PaymentAccount::where('provider','razorpay_upi_pg')->get()->map(fn ($a) => ['id'=>$a->id,'label'=>$a->label,'mode'=>$a->paymentEnvironment(),'active'=>$a->is_active,'webhook_secret_saved'=>filled($a->credential('razorpay_webhook_secret'))])->all();
```

Type `exit` to leave Tinker. This lists accounts across the installation,
so use it only as an authorized server operator.

## 4. Configure Razorpay incoming webhook

Each RazorPay QR account has its own generated URL:

| Environment | Incoming Razorpay URL pattern |
| --- | --- |
| Sandbox | `https://upi.example.in.net/api/webhooks/razorpay/sandbox/{QR_SANDBOX_ACCOUNT_ID}` |
| Live | `https://upi.example.in.net/api/webhooks/razorpay/live/{QR_LIVE_ACCOUNT_ID}` |

Replace the placeholders by actual numeric account IDs. Copy the exact URL
from the QR account card. The route is POST-only; a browser GET is not a
valid delivery test.

1. In UPI Accounts, use **Generate & save secret** on the correct RazorPay QR
   account card and copy the one-time displayed value. Or use **Save webhook
   secret** if you already have an appropriate dedicated secret (16–200
   printable ASCII non-space characters).
2. In Razorpay Dashboard, switch to the corresponding Test or Live mode.
3. Open the webhook settings and add the generated public HTTPS URL.
4. Paste the identical signing secret and select the event
   **`qr_code.credited`**. Enter an alert email if requested and save/enable.
5. Verify delivery after a supported provider test payment.

| Razorpay QR event | Gateway behaviour |
| --- | --- |
| `qr_code.credited` | Persist valid event and verify the corresponding captured payment |
| `qr_code.created` | Not payment evidence; valid signed event is acknowledged without processing |
| `qr_code.closed` | Not payment evidence; valid signed event is acknowledged without processing |

Do not subscribe to Standard Checkout events as the only QR payment
notification. The application's QR handler expects the QR-specific event.

Normal replacement of the incoming secret accepts the prior secret for 24
hours for retries. Use **Revoke older secret immediately** only if you intend
to reject deliveries signed with the old secret, such as after compromise.
Update the matching provider webhook immediately after rotation.

**Do not enter the incoming Razorpay endpoint under the gateway's outgoing
webhook settings.** The incoming webhook URL is generated automatically;
saving a local secret does not register a webhook inside Razorpay.

## 5. Gateway API cURL — create a Sandbox payment link

The following commands are for Windows PowerShell (use `curl.exe`, not the
older PowerShell alias `curl`). The example assumes the two actual Sandbox
gateway credentials have been loaded privately into the indicated process
environment variables. Do not paste real secrets into this README or shell
transcripts. cURL arguments may be visible to local process inspection;
run these examples only on a trusted machine. Prefer a trusted server-side secret store for applications.

### 5.1 Load credentials and list Sandbox accounts

```powershell
$base = "https://upi.example.in.net"
$apiKey = $env:UPI_GATEWAY_SANDBOX_API_KEY
$apiSecret = $env:UPI_GATEWAY_SANDBOX_API_SECRET

if (-not $apiKey -or $apiKey -notlike "test_key_*" -or -not $apiSecret) {
    throw "Load the UPI Gateway Sandbox API credentials first."
}

$headers = @(
    "-H", "X-Api-Key: $apiKey",
    "-H", "X-Api-Secret: $apiSecret",
    "-H", "Accept: application/json"
)

$accounts = curl.exe -sS "$base/api/v1/accounts" @headers | ConvertFrom-Json
if (-not $accounts.success -or $accounts.environment -ne "sandbox") {
    throw "Sandbox account API authentication failed."
}
$qrAccounts = @($accounts.data | Where-Object {
    $_.provider -eq "razorpay_upi_pg" -and $_.is_active -eq $true
})
$qrAccounts | Select-Object id,label,provider,environment,is_active,remaining_today
```

### 5.2 Select the account and create the order

```powershell
$accountId = [int](Read-Host "Enter the enabled Sandbox RazorPay QR account ID")
if (-not ($qrAccounts | Where-Object { $_.id -eq $accountId })) {
    throw "Select an enabled RazorPay QR account from the Sandbox list."
}

$clientRef = "QR-TEST-" + [Guid]::NewGuid().ToString("N")
$body = @{
    amount = 10.00
    client_order_id = $clientRef
    payment_account_id = $accountId
    note = "RazorPay QR test"
} | ConvertTo-Json -Compress

Write-Host "Store this client reference before sending: $clientRef"
$created = $body | curl.exe -sS -X POST "$base/api/v1/orders" @headers `
    -H "Content-Type: application/json" --data-binary "@-" |
    ConvertFrom-Json

if (-not $created.success -or $created.data.provider -ne "razorpay_upi_pg" -or
    $created.data.environment -ne "sandbox" -or $created.data.payment_account_id -ne $accountId) {
    throw "Order creation failed or selected an unexpected provider/mode."
}

$orderId = $created.data.order_id
$paymentUrl = $created.data.payment_url
$created.data | Select-Object order_id,client_order_id,payment_account_id,provider,amount,status,environment,payment_url,expires_at
```

Expected API response includes `success: true`, a gateway `order_id`,
`client_order_id`, `provider: razorpay_upi_pg`, `environment: sandbox`,
the selected account ID, `status: pending`, `payment_url` and `expires_at`.
The create endpoint returns HTTP 201 on success.

**Amount units:** Gateway API takes INR major units (e.g. `10.00` = ₹10;
allowed ₹1–₹100,000, maximum two decimal places). The Razorpay provider API
takes integer paise (₹10 = `1000`). The gateway does the conversion.
Never submit `1000` to the gateway to request a ₹10 payment.

Use the same stored client reference when checking for an ambiguous timeout.
Do not blindly create another order if you did not receive the first response:

```powershell
curl.exe -sS "$base/api/v1/orders/$clientRef" @headers
```

The client order reference is unique per merchant and environment; repeating
a create request for an existing reference is rejected rather than silently
creating another order. An application should recover using the original
reference before generating a fresh one.

### 5.3 Open the payment link / checkout

```powershell
Start-Process $paymentUrl
```

For a provider-backed Sandbox order, the URL uses `/pay/{order_id}` (not
`/sandbox/pay/{order_id}`). When opened in a JavaScript-enabled browser,
the pending RazorPay QR page automatically submits the CSRF-protected
checkout form. If necessary, press **Generate QR** manually. The official
Razorpay QR image is displayed with its exact amount and expiry.

Read-only checkout GET for debugging:

```powershell
curl.exe -sS -i "$paymentUrl"
```

This returns HTML. cURL does not execute the auto-submit JavaScript.

### 5.4 Optional cURL checkout start (Sandbox only)

Prefer opening the link in the browser. If you need to debug the checkout
POST with cURL itself, first obtain the real session cookie and CSRF token
from the GET response. Do not bypass CSRF. Use a fresh pending Sandbox QR
order created in 5.2; never use another user's order. These commands create a
provider QR if no valid one already exists.

```powershell
$cookieFile = Join-Path $env:TEMP ("qr-cookie-" + [Guid]::NewGuid().ToString("N") + ".txt")
try {
    $html = (curl.exe -sS -c "$cookieFile" "$base/pay/$orderId") -join "`n"
    $token = [regex]::Match($html, 'name="_token"\s+value="([^"]+)"').Groups[1].Value
    if (-not $token) { throw "No CSRF form found. Use the browser or check order state." }

    # POST starts QR generation; the gateway redirects back to checkout.
    curl.exe -sS -i -b "$cookieFile" -c "$cookieFile" `
        -X POST "$base/pay/$orderId/start" `
        --data-urlencode "_token=$token"

    # Fetch the resulting QR checkout HTML using the same browser session.
    curl.exe -sS -b "$cookieFile" "$base/pay/$orderId"
} finally {
    Remove-Item "$cookieFile" -Force -ErrorAction SilentlyContinue
}
```

A successful QR start returns HTTP 303 back to the payment page. Use the
browser to confirm the QR is visible. Cookie files, HTML and payment links
can contain sensitive session/order information. Do not share the output.

### 5.5 Check payment status

```powershell
$status = curl.exe -sS "$base/api/v1/orders/$orderId" @headers | ConvertFrom-Json
$status.data | Select-Object order_id,client_order_id,provider,amount,currency,status,verified_by,environment,test,provider_txn_id,utr,paid_at
```

You may also request the checkout's public polling endpoint for your own
order:

```powershell
curl.exe -sS "$base/pay/$orderId/status" -H "Accept: application/json"
```

The merchant API uses the account owner's credentials and includes the
complete order details. The public status endpoint has limited status and
redirect information. Do not use a public redirect as proof of payment.

A confirmed QR payment has `status: paid`, `verified_by: provider` and
a Razorpay `provider_txn_id: pay_...`. Live UPI UTR/RRN appears only when
Razorpay provides a valid 12-digit value. Sandbox orders have `test: true`
and no persisted real UTR.

## 6. Create a payment link from the dashboard

### Sandbox

1. Open Orders → Sandbox / Test → Create Sandbox payment link.
2. Under **Receive in**, choose an enabled Sandbox **RazorPay QR** account,
   not the internal payment simulator or Standard Checkout.
3. Enter the amount, customer reference and optional customer details.
4. Create the link and open it in the browser to generate the QR.
5. Use only the testing facilities supported for your QR account.

If no account is selected and the internal simulator is chosen, the app
uses `/sandbox/pay/...`. Its simulated success does not generate a Razorpay
QR, call Razorpay, or produce a real provider webhook. It is useful for testing
your own integration's downstream status handling, not Razorpay capture.

A QR created with test credentials is **not for a real UPI scan**. Confirm
supported QR payment simulation with Razorpay. If QR test payments are
unavailable for your account, the API creation and webhook connectivity may
be tested separately; do not manufacture a successful payment.

### Live

1. Confirm approved QR access and set up the Live QR account and webhook.
2. Use **New payment link**, select the Live RazorPay QR account in Receive in,
   create the order, and open its link.
3. The payer scans the QR from a UPI app and authorizes the payment.
4. Keep the checkout page open, check verified status and verify your payment
   receipt. Do not repeat payment if a debit occurred.
5. Confirm the signed outgoing event if you configured a merchant webhook.

## 7. Live Gateway API cURL

**These commands create a real Live payment order.** Only use this after
testing, approval and explicit readiness for Live transactions. The example
checks that the Live key and selected account are correct. Creating the QR
does not itself debit money; payment is authorized by the payer.

```powershell
$base = "https://upi.example.in.net"
$apiKey = $env:UPI_GATEWAY_LIVE_API_KEY
$apiSecret = $env:UPI_GATEWAY_LIVE_API_SECRET

if (-not $apiKey -or $apiKey -notlike "key_*" -or -not $apiSecret) {
    throw "Load the UPI Gateway Live API credentials."
}
$headers = @(
    "-H", "X-Api-Key: $apiKey",
    "-H", "X-Api-Secret: $apiSecret",
    "-H", "Accept: application/json"
)
$accounts = curl.exe -sS "$base/api/v1/accounts" @headers | ConvertFrom-Json
if (-not $accounts.success -or $accounts.environment -ne "live") {
    throw "Live account API authentication failed."
}

$qrAccounts = @($accounts.data | Where-Object {
    $_.provider -eq "razorpay_upi_pg" -and $_.is_active -eq $true
})
$qrAccounts | Select-Object id,label,provider,environment,is_active
$accountId = [int](Read-Host "Enter the enabled Live RazorPay QR account ID")
if (-not ($qrAccounts | Where-Object { $_.id -eq $accountId })) {
    throw "Select an enabled Live RazorPay QR account."
}
if ((Read-Host "Type LIVE to create a real payment link") -cne "LIVE") {
    throw "Live order cancelled."
}

$clientRef = "QR-LIVE-" + [Guid]::NewGuid().ToString("N")
Write-Host "Store this client reference before sending: $clientRef"
$body = @{
    amount = 10.00
    client_order_id = $clientRef
    payment_account_id = $accountId
    note = "RazorPay QR payment"
} | ConvertTo-Json -Compress
$created = $body | curl.exe -sS -X POST "$base/api/v1/orders" @headers `
    -H "Content-Type: application/json" --data-binary "@-" |
    ConvertFrom-Json
if (-not $created.success -or $created.data.provider -ne "razorpay_upi_pg" -or
    $created.data.environment -ne "live" -or $created.data.payment_account_id -ne $accountId) {
    throw "Unexpected order response; check the original client reference."
}
$orderId = $created.data.order_id
Start-Process $created.data.payment_url
```

Check after the customer confirms payment:

```powershell
curl.exe -sS "$base/api/v1/orders/$orderId" @headers
```

If sending the create request from another backend, keep the Live keys only
on that backend. Never embed them in HTML or JavaScript.

## 8. Razorpay direct QR API — diagnostics and reference

The actual application already performs provider calls automatically.
**Do not create a separate direct Razorpay QR and expect a gateway order to be
marked paid.** A provider QR must be created by the gateway and persisted
against its local order. A standalone provider QR has no such binding.

For a read-only inspection of a QR already created by your gateway, use the
matching Razorpay credentials (not gateway API keys):

```powershell
$qrId = Read-Host "Enter the actual Razorpay QR ID (qr_...)"
$rzpKey = $env:RAZORPAY_KEY_ID
$rzpSecret = $env:RAZORPAY_KEY_SECRET
if (-not $rzpKey -or -not $rzpSecret -or $qrId -notmatch '^qr_[A-Za-z0-9]+$') {
    throw "Missing matching Razorpay credentials or invalid QR ID."
}
$auth = "$($rzpKey):$rzpSecret"

# Fetch a specific QR
curl.exe -sS -u "$auth" "https://api.razorpay.com/v1/payments/qr_codes/$qrId"

# Fetch payments made using this QR
curl.exe -sS -u "$auth" "https://api.razorpay.com/v1/payments/qr_codes/$qrId/payments"
```

The QR ID is not returned by the merchant order API. Look it up from your
authorized Razorpay Dashboard, or on the gateway server using Tinker without
dumping the entire checkout or encrypted credentials:

```powershell
php artisan tinker
```

At the Tinker prompt, replace the order reference:

```php
$o = App\Models\Order::where('order_no','REPLACE_WITH_GATEWAY_ORDER_ID')->firstOrFail();
dump(['order_no'=>$o->order_no,'environment'=>$o->environment,'qr_id'=>$o->provider_checkout['provider_qr_id'] ?? null,'status'=>$o->status,'provider_txn_id'=>$o->provider_txn_id]);
```

Type `exit`. A null QR ID indicates checkout may not yet have generated one.

### Direct create request (provider API example, isolated Test only)

This documents the payload shape; it is not needed for normal gateway
integration. If explicitly testing the direct API, use Test credentials and
a separate standalone reference. Never scan a Test QR with a real UPI app.

```powershell
if ($env:RAZORPAY_KEY_ID -notlike "rzp_test_*" -or -not $env:RAZORPAY_KEY_SECRET) {
    throw "Use Razorpay Test credentials only."
}
$rzpAuth = "$($env:RAZORPAY_KEY_ID):$($env:RAZORPAY_KEY_SECRET)"
$qrBody = @{
    type = "upi_qr"
    name = "QR API test"
    usage = "single_use"
    fixed_amount = $true
    payment_amount = 1000
    description = "Standalone provider test"
    close_by = [DateTimeOffset]::UtcNow.AddMinutes(15).ToUnixTimeSeconds()
    notes = @{ purpose = "Standalone QR test, not linked to a gateway order" }
} | ConvertTo-Json -Compress -Depth 4

$qrBody | curl.exe -sS -u "$rzpAuth" -X POST `
    "https://api.razorpay.com/v1/payments/qr_codes" `
    -H "Content-Type: application/json" --data-binary "@-"
```

The actual gateway sends `notes.gateway_order_no` with its persisted order
number. Its QR expiry uses the remaining local order time, capped at two
hours; it refuses new QR generation if less than 150 seconds remain.
Razorpay returns the QR ID, image URL, status, creation timestamp and expiry.

Read-only diagnostics do not confirm that your local order was paid. If
Razorpay debited the customer, reconcile before initiating any replacement.
Refunds, disputes and bank settlement are handled separately by Razorpay;
this integration does not automatically implement refund/dispute sync.
Do not manually close or refund a QR from a diagnostics script unless
you are authorized and understand the impact on the associated order.

## 9. Incoming webhook verification and diagnostics

Razorpay delivers the exact JSON body with `X-Razorpay-Signature` and
`X-Razorpay-Event-Id`. The gateway verifies HMAC-SHA256 of the raw body
using the matching per-account incoming signing secret, validates the
mode and event, and deduplicates deliveries in the database. It then
queues provider verification and only marks the correct order paid after
the independent provider API check.

### 9.1 Reachability check without a signature

Only test your own Sandbox endpoint. This deliberately invalid request
must not be accepted as a successful payment.

```powershell
$accountId = [int](Read-Host "Your Sandbox RazorPay QR account ID")
$webhook = "https://upi.example.in.net/api/webhooks/razorpay/sandbox/$accountId"
curl.exe -i -X POST "$webhook" -H "Accept: application/json" `
    -H "Content-Type: application/json" -d "{}"
```

Expected HTTP 401 for a valid account/mode with no valid signature.
This verifies routing and rejection, not provider delivery. A wrong mode or
ID returns 404.

### 9.2 Signed non-payment connectivity test (optional)

This signs an unhandled `qr_code.created` probe using your actual Sandbox
incoming secret, not the Razorpay API secret. It intentionally does not
create a payment, mark an order paid or persist an inbox event. Use a
temporary file so the bytes signed are exactly the bytes sent.

```powershell
$secret = $env:RAZORPAY_SANDBOX_WEBHOOK_SECRET
if (-not $secret) { throw "Load the saved Sandbox incoming webhook secret." }
$raw = '{"entity":"event","event":"qr_code.created"}'
$bytes = [Text.Encoding]::UTF8.GetBytes($raw)
$hmac = New-Object System.Security.Cryptography.HMACSHA256
$eventFile = Join-Path $env:TEMP ("qr-event-" + [Guid]::NewGuid().ToString("N") + ".json")
try {
    $hmac.Key = [Text.Encoding]::UTF8.GetBytes($secret)
    $signature = -join ($hmac.ComputeHash($bytes) | ForEach-Object { $_.ToString("x2") })
    [IO.File]::WriteAllBytes($eventFile, $bytes)
    $eventId = "probe_" + [Guid]::NewGuid().ToString("N")
    curl.exe -i -X POST "$webhook" `
        -H "Content-Type: application/json" `
        -H "Accept: application/json" `
        -H "X-Razorpay-Signature: $signature" `
        -H "X-Razorpay-Event-Id: $eventId" `
        --data-binary "@$eventFile"
} finally {
    $hmac.Dispose()
    Remove-Item "$eventFile" -Force -ErrorAction SilentlyContinue
}
```

Expected HTTP 204. No payment or inbox record is created; this is a
self-generated connectivity probe, not a delivery from Razorpay.

### 9.3 Inspect the actual webhook inbox

From your Laravel project directory:

```powershell
php artisan razorpay:webhooks:status
php artisan razorpay:webhooks:status --account=YOUR_NUMERIC_QR_ACCOUNT_ID
php artisan razorpay:webhooks:dispatch
```

Replace `YOUR_NUMERIC_QR_ACCOUNT_ID` with the actual ID.
Check Razorpay Dashboard delivery history and the application status.

| Result | Meaning |
| --- | --- |
| HTTP 202 | A valid handled event has been durably accepted for reconciliation; not necessarily Paid yet |
| HTTP 200 | Duplicate delivery already accepted |
| HTTP 204 | Valid signed event ignored; not a payment confirmation |
| HTTP 400 | Invalid event ID, JSON or required payload |
| HTTP 401 | Invalid/missing incoming webhook secret or signature |
| HTTP 404 | Account ID/mode or route does not match |
| HTTP 409 | Reused event ID with different raw content |
| Empty inbox | No persisted handled delivery; an unsigned or ignored test does not produce records |
| `pending` / `processed` / `failed` inbox status | Awaiting verification / processed / needs investigation |

After correcting the cause of a failed event, retry its actual inbox record:

```powershell
php artisan razorpay:webhooks:retry YOUR_NUMERIC_INBOX_ID
php artisan razorpay:webhooks:dispatch
```

Retry does not directly mark the order paid. Keep the worker and scheduler
running. The normal polling/scheduler can also reconcile captured payments
when incoming webhook delivery is delayed.

## 10. Outgoing webhook to your website

In UPI Gateway → **API & Webhooks**, configure each environment's outgoing
endpoint and separate signing secret. For the AI Solution PHP integration,
the latest AI Solution PHP source exposes these receiver paths:

```text
https://www.example.in.net/webhooks/upi-gateway/sandbox
https://www.example.in.net/webhooks/upi-gateway/live
```

**Important for the AI Solution PHP plan checkout:** the current separate
AI Solution PHP project selects and validates only the Standard Checkout
provider (`razorpay_pg`). Its current receiver paths do not by themselves
enable the QR provider. To use RazorPay QR in that project's paid-plan flow,
the account selection and payment validation must be extended and tested
for `razorpay_upi_pg`. This README does not change that code.

Confirm your receiving application's actual deployed routes first. Do not
copy the Razorpay incoming `/api/webhooks/razorpay/...` URL into these fields.
HTTPS and a publicly routable host are required by the gateway's outgoing
webhook safety checks. Saving the endpoint does not validate a payment.

The gateway emits `order.paid` after provider verification. Other state
events may include `order.expired`. The outgoing event includes the
order-data API shape, its unique event ID and additional outbox metadata.

**The outgoing signing scheme differs from Razorpay's incoming scheme.**

| Direction | Signature |
| --- | --- |
| Razorpay → Gateway | `X-Razorpay-Signature`: hex HMAC-SHA256(raw_body, incoming_secret) |
| Gateway → your backend | `X-Signature: t=timestamp,v1=hex_digest`, HMAC-SHA256(timestamp + "." + raw_body, outgoing_secret) |

The gateway also provides `X-Event`, `X-Event-Id` and timestamp headers.
Verify the signed timestamp within 300 seconds, compare in constant time
and deduplicate by event ID. The timestamp is Unix seconds, not IST text.
Use the appropriate Sandbox or Live outgoing secret based on the receiving
route. Do not use re-encoded JSON instead of the raw request bytes.

In your application, after signature verification, check the original
merchant order, environment, INR amount, currency, expected account,
`provider`, `status` and `provider_txn_id`. Query
`GET /api/v1/orders/{order_id}` with mode-matched gateway credentials if
needed before granting access to services. Never activate a Live service
on a Sandbox `test: true` event. Record the event/order idempotently and return
a 2xx response after durable processing.

The signature code in the current gateway is
`app/Support/WebhookSignature.php`; it signs the timestamp plus exact body.
Use that implementation as authoritative if older documentation describes
a raw-body-only outgoing signature. Outgoing and incoming webhook secrets
are independent.

## 11. Optional customer redirect after payment

In API & Webhooks → **Allowed redirect domains**, enter trusted hostnames
(one per line), for example `www.example.in.net`. Save the independent
Sandbox and Live default return URLs, or include a valid HTTPS
`redirect_url` when creating the order.

Example: before sending the order JSON, add the return URL to the body
(only use a receiver endpoint deployed and configured for this order):

```powershell
$bodyData = $body | ConvertFrom-Json
$bodyData | Add-Member -NotePropertyName redirect_url `
    -NotePropertyValue "https://www.example.in.net/dashboard/plans/return/" -Force
$body = $bodyData | ConvertTo-Json -Compress
# Send the modified body using the create command in Section 5.2 or 7.
```

That is the current AI Solution PHP return route for its Standard Checkout
plan integration; QR support in the PHP application would require the code
changes described in Section 10. For a different receiving application,
replace the URL with its own deployed order-status return page.

Do not allowlist an untrusted domain or use an HTTP URL. The allowlist only
permits the redirect; it does not select a return destination on its own.
The redirect can also happen after expiry; your receiving page must check
the authenticated order status and not assume payment succeeded. For
existing orders, use the saved return URL and verify the current allowlist.

## 12. Troubleshooting

| Problem | Action |
| --- | --- |
| QR API unavailable | Confirm QR Codes API activation, correct Razorpay key mode/secret, account enablement, INR amount, server HTTPS connectivity and remaining order time. |
| Selecting the wrong provider | List accounts with correct gateway API key, explicitly choose `razorpay_upi_pg` and verify the returned provider. |
| Internal Sandbox simulator opens | A provider-backed QR account was not selected; select the matching QR account ID under Receive in. |
| Invalid UPI QR in Test mode | Never use real-money UPI apps on Test QRs; check supported QR Sandbox simulation with Razorpay. |
| QR image does not embed | Use the provider QR page's Open QR image link; inspect CSP and image origin. Keep HTTPS/CSP protection enabled. |
| QR expired | Check original order status and whether the customer was debited before creating another order. |
| Webhook signature invalid | Copy the saved account signing secret into the correct Razorpay Dashboard mode; do not use the API secret. Check raw-body preservation. |
| Webhook URL resolves to private/reserved IP | Correct DNS/hosts configuration and public routing. Do not disable SSRF or TLS checks. |
| Pending despite payment | Confirm exact QR, captured UPI payment amount/currency/refund status, provider event, queue, scheduler and inbox reason. Do not mark paid manually based on a screenshot. |
| Missing UTR | Only a verified Live UPI payment with a provider-supplied valid 12-digit RRN is saved as UTR. The Razorpay payment ID is a different identifier. |
| `Could not open input file: artisan` | Change into the Laravel project root containing `artisan` before running commands. |
| Webhook table missing | Back up and apply pending migrations using `php artisan migrate --force` in the correct installation. |
| API returns 401 / 403 / 422 / 429 | Check gateway credentials / active merchant privileges / validated payload, account and redirect settings / API rate limits respectively. |
| Paid but no website redirect | Verify actual selected return URL, allowlist, mode and the status response. The customer's browser redirect is separate from outgoing webhook delivery. |

For your Windows DNS diagnosis:

```powershell
Resolve-DnsName upi.example.in.net -Type A -DnsOnly -NoHostsFile
Resolve-DnsName www.example.in.net -Type A -DnsOnly -NoHostsFile
php -r "print_r(dns_get_record('www.example.in.net', DNS_A | DNS_AAAA));"
```

Both relevant hosts must resolve correctly from the machines that use them.
Check the Windows hosts file if PHP disagrees with Unbound; the Windows
resolver can use a hosts override even when a DNS-only lookup reports the
public IP. Correct stale overrides rather than weakening network validation.
Do not use curl `-k` or disable certificate verification to work around TLS
errors.

## 13. Verification checklist

- [ ] Razorpay QR Codes API enabled for the correct mode.
- [ ] Sandbox and Live payment-account IDs independently verified.
- [ ] QR account enabled, selected explicitly and returned provider correct.
- [ ] Incoming secret saved locally and at Razorpay, event
      `qr_code.credited` enabled, correct public URL.
- [ ] Application migrations applied and worker/scheduler operating.
- [ ] Test gateway API credentials call `GET /api/v1/accounts`.
- [ ] Sandbox order returns an actual provider checkout, not the simulator.
- [ ] QR displays the correct INR amount, uses its fixed single-use mode and
      saved QR reused on refresh.
- [ ] Valid signature probe is accepted, invalid signature rejected.
- [ ] Provider test capture, where available, is reconciled; duplicate
      delivery does not double-credit the order.
- [ ] Correct outgoing webhook and return URL for the relevant mode.
- [ ] Live verification with authorized small payment after approval;
      compare gateway status, Razorpay payment ID and provider receipt.
- [ ] Existing payment history, TLS, CSRF and secret protections remain intact.

The supplied project includes mock regression tests. Use them only on an
isolated disposable development copy with no production `.env` or cached
production config and the required PHP/PDO SQLite dependencies:

```powershell
php tests/razorpay-upi-pg.php
php tests/razorpay.php
php tests/razorpay-webhooks.php
```

This document was checked against source code and official provider docs;
no real API requests, payment, webhook delivery or PHP test execution was
performed while authoring it. Actual Sandbox capability and Live payment
readiness must be verified with your account.

## 14. Source code reference

| File | Role |
| --- | --- |
| `app/Services/Verifiers/RazorpayUpiPgVerifier.php` | Create QR, fetch QR/payment, verify capture |
| `app/Http/Controllers/CheckoutController.php` | Start checkout, reuse stored QR and poll status |
| `resources/views/pay-razorpay-upi.blade.php` | Customer QR and payment status display |
| `app/Http/Controllers/Api/OrderApiController.php` | Merchant create / status API |
| `app/Http/Controllers/Api/AccountApiController.php` | Merchant account list |
| `app/Http/Controllers/Api/RazorpayWebhookController.php` | Incoming provider webhook |
| `app/Services/RazorpayWebhookInbox.php` | Event reconciliation and deduplication |
| `app/Support/RazorpayWebhookSignature.php` | Incoming signature and rotation validation |
| `app/Support/WebhookSignature.php` | Outgoing timestamped signature |
| `routes/api.php`, `routes/web.php`, `routes/console.php` | API, checkout and operations commands |
| `docs/RAZORPAY-UPI-PG.md` | Existing QR integration notes |

## 15. Official Razorpay documentation

- [Create QR Code API](https://razorpay.com/docs/api/qr-codes/create/)
- [Fetch payments for a QR Code](https://razorpay.com/docs/api/qr-codes/fetch-payments/)
- [QR Codes webhook events](https://razorpay.com/docs/webhooks/qr-codes/)
- [Validate and test webhooks](https://razorpay.com/docs/webhooks/validate-test/)
- [Razorpay webhook documentation](https://razorpay.com/docs/webhooks/)

Use the official Dashboard and API documentation for current product
activation, supported tests, account-specific limits and settlement policies.
