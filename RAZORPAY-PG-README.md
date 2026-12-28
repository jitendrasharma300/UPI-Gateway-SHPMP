# Razorpay Standard Checkout — Payment Gateway

<img src="./screenshots/RazorPay-API-KEY-Secret.png" width="26" height="24" alt=""/> RazorPay API KEY & Secret
<img src="./screenshots/RazorPay-Webhook-Add.png" width="26" height="20" alt=""/> RazorPay Webhook Add
<img src="./screenshots/RazorPay-Set.png" width="26" height="24" alt=""/> RazorPay Webhook Set
<img src="./screenshots/Webhook-Url-Secret.png" width="26" height="24" alt=""/> For RazorPay Webhook Add


Deployment and integration guide for the **UPI-Gateway-SHPMP** Laravel application, including Windows PowerShell and cURL examples.

- Gateway: [upi.example.in.net](https://upi.example.in.net)
- Provider: Razorpay Standard Checkout (`razorpay_pg`)
- Currency: INR; full-payment orders
- Scope: Sandbox and Live accounts, order creation, checkout, incoming Razorpay webhooks, outgoing merchant webhooks and troubleshooting.

> **Start with Sandbox.** All account IDs, order IDs and URLs shown as examples must be replaced by the values in your installation. Never share real secrets, put them into source code or reuse a Test credential in Live mode.

## 1. How payment processing works

```text
External merchant website or UPI Gateway dashboard
                   |
                   | Create local order
                   v
UPI Gateway (Laravel) -- Orders API --> Razorpay
                   |
                   | Hosted payment link / Standard Checkout
                   v
               Customer pays
                   |
                   | Checkout signature + Razorpay incoming webhook
                   v
UPI Gateway verifies the provider order and captured payment
                   |
                   | order.paid (signed outgoing webhook, optional)
                   v
External merchant website / application
```

The gateway creates the Razorpay order on the server and stores the provider order ID. Checkout receives the public Razorpay Key ID, not the Key Secret. A checkout callback or incoming event is evidence for verification; it must not itself make an unverified payment successful. The gateway reconciles the exact order, amount, INR currency and captured/non-refunded payment through Razorpay's API. Provider capture is not the same as bank settlement.

## 2. Prerequisites and deployment

- An installed UPI Gateway application, a working MySQL database and the project's PHP/Composer runtime (the supplied project specifies PHP 8.6).
- A Razorpay account that can generate Test keys; approved Live payment capabilities before production.
- Valid public HTTPS on `upi.example.in.net`, an operational reverse proxy, and outbound HTTPS access to `api.razorpay.com`.
- A queue worker and scheduler configured for the deployment. The supplied app defaults to a database queue.

Back up the application and MySQL database. During a code update, stop the existing app, worker and scheduler through your normal service manager. Extract the cumulative update to the directory containing `artisan`, keeping your existing `.env`, `APP_KEY`, database, storage, vendor and deployment configuration. Do **not** regenerate APP_KEY; existing encrypted secrets depend on it.

In PowerShell:

```powershell
Set-Location "UPI-Gateway-SHPMP"
php artisan optimize:clear
php artisan migrate --force
php artisan migrate:status
php artisan route:list --name=razorpay.webhook
php artisan route:list --name=pay.razorpay.verify
php artisan route:list --name=accounts.razorpay-webhook
php artisan schedule:list
```

The cumulative update includes these migrations (only pending migrations run):

| Migration | Purpose |
| --- | --- |
| `2026_12_26_000001_create_razorpay_webhook_events_table.php` | Durable incoming event inbox |
| `2026_12_26_000002_add_default_checkout_return_urls.php` | Mode-specific default browser return URLs |
| `2026_12_26_000003_add_archived_at_to_payment_accounts.php` | Archive payment accounts while preserving history |

The most recent UI-only fix adds no migration or Composer dependency of its own.

Check your existing configuration:

- `APP_URL=https://upi.example.in.net`
- `APP_DEBUG=false` in production.
- Keep your explicitly unique `GATEWAY_VERIFICATION_NODE_ID` and trusted proxy settings; do not trust all proxies indiscriminately.
- Nginx must pass the original webhook body and signature/event headers unchanged, and must not redirect provider POST requests to a login or HTML page.
- Keep HTTPS verification, CSRF protections for browser forms, SSRF protections for outgoing URLs and checkout-specific CSP in place.

Restart the PHP application and the existing production queue/scheduler services. For a manual test, run these in **two separate PowerShell windows** in the project root:

```powershell
php artisan queue:work --tries=6 --timeout=60
```

```powershell
php artisan schedule:work
```

Do not launch duplicate schedulers or workers simply because this guide lists them. In production, supervise workers and run the scheduler continuously (or schedule `php artisan schedule:run` every minute).

## 3. Set up Razorpay API credentials

1. Log in to [Razorpay Dashboard](https://dashboard.razorpay.com/).
2. Select **Test Mode**. Open **Account & Settings → API Keys** (the exact navigation may vary).
3. Generate Test credentials. Save the matching Key ID and Key Secret privately.
4. In UPI Gateway, open **UPI Accounts → Add UPI account → Razorpay Standard Checkout**.
5. Set a label, payee/business name and daily limit as appropriate.
6. Select **Sandbox (test)**; enter the Test Key ID (`rzp_test_...`) and Key Secret. Save the account.
7. Note the account ID on its card. Use it for subsequent Test orders.
8. Configure automatic payment capture in Razorpay Dashboard. Authorized-only payments are not considered paid by the gateway.

After testing, use **Add Live Razorpay account**, select **Production (live)** and enter a matching `rzp_live_...` Key ID and Key Secret. A Live account has its own database account ID. Never change an existing Sandbox account to Live by manually editing its ID or database mode.

### Know which credentials to use

| Credential | Where configured | Purpose |
| --- | --- | --- |
| Razorpay Test/Live Key ID + Key Secret | UPI Accounts → Razorpay | Gateway-to-Razorpay API calls (HTTP Basic authentication) |
| UPI Gateway Sandbox API key + secret | API & Webhooks → Sandbox credentials | External app-to-gateway requests (`X-Api-Key`, `X-Api-Secret`) |
| UPI Gateway Live API key + secret | API & Webhooks → API credentials | External app-to-gateway Live requests |
| Razorpay incoming webhook signing secret | Razorpay account card + matching Razorpay Dashboard webhook | Razorpay authenticates its incoming event body |
| UPI Gateway outgoing signing secret | API & Webhooks, separate per environment | External merchant app verifies outgoing messages |

The incoming Razorpay webhook secret is **not** the Razorpay API Key Secret. The outgoing webhook secret is a different credential again. Configure separate, random secrets for every mode and direction. Saved credentials are encrypted; a generated secret is revealed once. Do not regenerate a working secret unless you intend to rotate it.

If you need to confirm the account IDs from your own database without dumping credentials, open the interactive Tinker console (avoids PowerShell quoting issues):

```powershell
php artisan tinker
```

At the Tinker prompt, enter:

```php
App\Models\PaymentAccount::where('provider', 'razorpay_pg')->get()->map(fn ($a) => ['id' => $a->id, 'label' => $a->label, 'mode' => $a->paymentEnvironment(), 'secret_saved' => filled($a->credential('razorpay_webhook_secret'))])->all();
```

Type `exit` to leave Tinker. Run this only on your authorized server; it is an operator-wide listing. Merchants should use their own account cards.

## 4. Configure incoming Razorpay webhooks

In UPI Accounts, open the correct account under **Sandbox webhook setup** or **Live webhook setup**.

| Mode | Example incoming URL |
| --- | --- |
| Sandbox (example account ID 3) | `https://upi.example.in.net/api/webhooks/razorpay/sandbox/3` |
| Live (example account ID 4) | `https://upi.example.in.net/api/webhooks/razorpay/live/4` |

The IDs 3 and 4 are examples discussed for this deployment, not guaranteed IDs. Copy the actual generated URL from the account card. The receiver accepts only POST requests.

1. Click **Generate & save secret** on a new account, or use **Save webhook secret** with the existing dedicated secret if you already know it.
2. Copy the generated value before refreshing. Do not expose it in logs/screenshots.
3. Open Razorpay Dashboard in the corresponding Test or Live mode.
4. Navigate to the webhook settings and add/edit a webhook with the exact generated URL and the same secret. Enter a monitored alert email if requested.
5. Subscribe to:
   - `payment.captured`
   - `order.paid`
   - Optionally `payment.authorized` and `payment.failed` for attempt observations.
6. Enable/save the webhook, then make an appropriate test payment. Check delivery in Razorpay Dashboard and inspect your gateway's inbox.

The gateway generates URLs automatically. **Never paste these incoming URLs into the gateway's outgoing webhook form.** Saving a local secret does not register the webhook automatically with Razorpay.

Normal rotation retains the immediately previous incoming secret for 24 hours; update the matching Razorpay Dashboard entry promptly. Another normal rotation may be blocked until this window expires. Select **Revoke older secret immediately** only when appropriate (e.g. compromise); older delayed deliveries may then fail.

## 5. Configure optional outgoing webhooks and browser redirects

An outgoing webhook is sent from **UPI Gateway to your merchant application**. It is optional if you manage payments only inside UPI Gateway.

Under **API & Webhooks**, save your own working public HTTPS receiving endpoints, separately for Sandbox and Live, for example:

| Setting | Example — create this route on your website first |
| --- | --- |
| Sandbox outgoing webhook endpoint | `https://www.example.in.net/webhooks/payment/sandbox` |
| Live outgoing webhook endpoint | `https://www.example.in.net/webhooks/payment/live` |

Generate a separate outgoing signing secret for each mode. Configure the same secret on the corresponding receiving server. A blank saved endpoint disables outgoing delivery for that mode.

The merchant receiver must:

- Accept POST with JSON without requiring a browser login or CSRF token.
- Verify the `X-Signature` header, formatted as `t=timestamp,v1=hex_hmac`. Compute HMAC-SHA256 over the exact raw bytes of `timestamp + "." + body` with the corresponding outgoing secret. Apply a 300-second timestamp tolerance.
- Verify the signed event ID, deduplicate transactionally, respect per-order `event_sequence`, check environment, order ID, expected amount, currency and status, and fulfill at most once. Respond with 2xx only after durable acceptance or when acknowledging an already processed event.
- Do not fulfill an order based solely on a redirect, an unsigned body or a failed/authorized attempt.

The app sends `X-Event`, `X-Event-Id` and timestamp headers as well. Delivery can retry and arrive out of order. The app's outgoing events include `order.paid`, `order.expired`, `order.under_review` and internal Sandbox simulation events `order.failed`, `order.pending`, `order.timeout`.

For customer redirection, go to **API & Webhooks → Allowed redirect domains**. Add the host of your actual external HTTPS return page, e.g. `www.example.in.net`, and optionally save separate mode-specific default return URLs. API orders can explicitly specify `redirect_url`, omit it to use the mode default, or send `null` to opt out. The gateway appends order identifiers and status to the allowed return destination for paid/expired orders. That browser redirect is not proof of payment: verify order status on the server.

## 6. Test from the dashboard

1. Open **Orders → New payment link** and select Sandbox.
2. Choose the **Razorpay Sandbox payment account**, not the internal simulator. Create a test order (e.g. ₹10).
3. Open the returned payment URL (hosted Razorpay orders use `/pay/...`).
4. Click **Pay with Razorpay**.
5. Use Razorpay's documented Test Mode options. If the test UPI ID input is offered:
   - `success@razorpay`: successful test payment.
   - `failure@razorpay`: failed test payment.
   - If UPI is unavailable or rejected, use a supported test card/method from the official integration guide. Never use real payment details in a test or test credentials in Live.
6. Check that the order becomes Paid only after verified capture. An authorization, failure or closed modal does not imply a captured payment.
7. Verify a failed attempt and retry flow, the inbox status and (if configured) outgoing delivery.

**Internal simulator vs provider Sandbox:** A Sandbox order without a payment account ID uses the internal `/sandbox/pay/...` simulator. To invoke actual Razorpay Test Checkout, explicitly provide the Sandbox Razorpay account ID. No real money moves when testing with Razorpay Test Mode credentials.

## 7. Gateway API using cURL (Windows PowerShell)

Use `curl.exe`, not PowerShell's `curl` alias. The examples use curl 7.76 or later for `--fail-with-body`. These examples use JSON files to avoid Windows quoting issues. Use a trusted administrative machine; do not enable verbose logging of credential headers. Credentials are prompted, not placed in shell history, but may be visible as process arguments while curl is running. For production integrations, use a server-side HTTP client and a protected secret store.

### API and checkout endpoint reference

| Purpose | Method and path | Authentication |
| --- | --- | --- |
| **New payment link** — create a gateway payment order | `POST /api/v1/orders` | Gateway API key and secret for the chosen mode |
| List payment accounts (Live; Sandbox currently returns an empty list) | `GET /api/v1/accounts` | Gateway API key and secret |
| **Payment link** — open an existing hosted link | `GET /pay/{order_id}` | Order link; starts a browser session |
| **Checkout** — initialize Razorpay for an existing order | `POST /pay/{order_id}/start` | Same browser session + CSRF token |
| Check payment from the checkout page | `GET /pay/{order_id}/status` | Order link |
| Submit genuine Razorpay Checkout result | `POST /pay/{order_id}/razorpay/verify` | Same browser session + CSRF token and genuine signed Razorpay response |
| Check order status from an external application's server | `GET /api/v1/orders/{order_id or client_order_id}` | Matching Gateway API key and secret |
| Receive Razorpay events | `POST /api/webhooks/razorpay/{environment}/{accountId}` | Razorpay raw-body HMAC and event ID |

`order_id` in the gateway paths means the gateway order number (`TST...` or `ORD...`), not the Razorpay `order_...` identifier. The URLs below use the example domain from this README; substitute your actual public Gateway URL before running commands.

### 7.1 Set Sandbox credentials

Generate/copy Sandbox credentials from **UPI Gateway → API & Webhooks** — not the Razorpay API keys.

```powershell
$base = 'https://upi.example.in.net'
$gwKey = Read-Host 'UPI Gateway Sandbox API key'
if ($gwKey -notlike 'test_key_*') { throw 'Use a Gateway Sandbox key (test_key_...)' }
$gwSecret = [System.Net.NetworkCredential]::new('', (Read-Host 'UPI Gateway Sandbox API secret' -AsSecureString)).Password
$sandboxId = [int](Read-Host 'Actual Razorpay Sandbox payment account ID')
curl.exe --version
```

### 7.2 New payment link — create a Razorpay Sandbox payment link (cURL)

**Dashboard equivalent:** New payment link → select Sandbox → choose the Razorpay payment account → create. The authenticated dashboard page is `GET /orders/create`; its form submits `POST /orders` with a browser session and CSRF token. For an external application or cURL, use the authenticated JSON endpoint below instead of automating the dashboard form.

- **Method:** `POST`
- **URL:** `https://upi.example.in.net/api/v1/orders`
- **Body:** amount in rupees, a unique `client_order_id`, and the actual Razorpay `payment_account_id`.
- **Returns:** the gateway order number and `payment_url` (HTTP 201).

The following copy-paste script creates **one new link** using the credentials from section 7.1. The cURL command is inside the script; run it once for each new order.

```powershell
$clientId = 'rzp-test-' + [guid]::NewGuid().ToString('N')
$body = @{
    amount = 10.00
    client_order_id = $clientId
    payment_account_id = $sandboxId
    note = 'Razorpay Sandbox test'
    redirect_url = $null
} | ConvertTo-Json -Compress

$orderFile = Join-Path $env:TEMP ('rzp-order-' + [guid]::NewGuid().ToString('N') + '.json')
[IO.File]::WriteAllText($orderFile, $body, [Text.UTF8Encoding]::new($false))
try {
    $reply = curl.exe --silent --show-error --fail-with-body `
        -X POST "$base/api/v1/orders" `
        -H "X-Api-Key: $gwKey" `
        -H "X-Api-Secret: $gwSecret" `
        -H 'Accept: application/json' `
        -H 'Content-Type: application/json' `
        --data-binary "@$orderFile"
    if ($LASTEXITCODE -ne 0) { throw ($reply -join "`n") }
    $result = ($reply -join "`n") | ConvertFrom-Json
    if (-not $result.success -or $result.data.environment -ne 'sandbox') { throw 'Unexpected order response' }
    $gatewayOrderId = $result.data.order_id
    $result.data | Select-Object order_id,client_order_id,amount,status,environment,payment_url
} finally {
    Remove-Item $orderFile -ErrorAction SilentlyContinue
}
```

A successful create returns HTTP **201**. Example response (only selected fields shown):

```json
{
  "success": true,
  "data": {
    "order_id": "TSTEXAMPLEONLY",
    "client_order_id": "rzp-test-example",
    "amount": "10.00",
    "currency": "INR",
    "status": "pending",
    "environment": "sandbox",
    "test": true,
    "provider_txn_id": null,
    "payment_url": "https://upi.example.in.net/pay/TSTEXAMPLEONLY"
  }
}
```

This example opts out of browser redirects; omit `redirect_url` to use your saved default or pass an actual allowed HTTPS destination.

### 7.2.1 Payment link — retrieve and open an existing payment link (cURL)

**Method:** `GET /pay/{order_id}`. For Razorpay, the returned link looks like `https://upi.example.in.net/pay/TSTEXAMPLEONLY` (illustrative Sandbox order number). Opening it does **not** create a new local order or authorize a payment.

If you have just created a new link in section 7.2, use its actual returned URL:

```powershell
$payUrl = $result.data.payment_url

# Test the existing payment link without printing the HTML/session tokens.
curl.exe --silent --show-error --request GET `
    --output NUL --write-out 'HTTP %{http_code}' `
    "$payUrl"
```

Expected: HTTP 200 for a reachable payment page. This is an HTML page, not an API response or a payment confirmation. Some expired, missing or otherwise unavailable orders can return a different status.

If you already have the order ID but lost the link, retrieve the order from the gateway API using the same environment credentials (the customer-facing link requires no API secret):

```powershell
$existingId = Read-Host 'Existing gateway Sandbox order ID (TST...)'
if ($existingId -notmatch '^TST[A-Z0-9]+$') { throw 'Enter a real Sandbox gateway order ID.' }

$existingReply = curl.exe --silent --show-error --fail-with-body `
    -X GET "$base/api/v1/orders/$existingId" `
    -H "X-Api-Key: $gwKey" `
    -H "X-Api-Secret: $gwSecret" `
    -H 'Accept: application/json'
if ($LASTEXITCODE -ne 0) { throw 'Existing order could not be retrieved.' }
$existingOrder = ($existingReply -join "`n") | ConvertFrom-Json
if (-not $existingOrder.success -or $existingOrder.data.environment -ne 'sandbox') {
    throw 'Unexpected order response.'
}
$existingOrder.data | Select-Object order_id,status,amount,payment_url
```

Use the returned `payment_url` for the existing order. Never call the create-order API again simply to retrieve a link.

For the new Sandbox link from section 7.2, open the page in the customer's browser:

```powershell
Start-Process $result.data.payment_url
```

For a real payment, redirect the customer to the existing returned link and let the browser display the Razorpay UI. **cURL does not replace the interactive checkout or customer authorization.**

### 7.2.2 Checkout — initialize the existing Razorpay checkout with cURL (optional diagnostic)

The normal production integration needs only `POST /api/v1/orders`, then redirects the customer's browser to the returned `payment_url`. Opening that link displays the payment page. Clicking its Pay with Razorpay button submits `POST /pay/{order_id}/start`. **That POST, not order creation by the merchant API or a simple GET of the payment page, initializes and stores the provider `order_...` ID.**

**Checkout cURL endpoint:** `POST https://upi.example.in.net/pay/{order_id}/start` with its real session cookie and `_token` form value. It is not a public JSON API endpoint, and passing Gateway API keys alone does not authorize this browser-session form.

To diagnose the checkout-start endpoint without pressing the button, use a fresh unpaid Sandbox order from section 7.2. Retain its session cookie and real CSRF token. This example does not charge a customer, perform a payment or submit a fake payment signature. The returned page requires JavaScript and an interactive browser for payment authorization.

```powershell
if ($result.data.environment -ne 'sandbox' -or $gatewayOrderId -notmatch '^TST[A-Z0-9]+$') {
    throw 'Create a new Sandbox Razorpay order using section 7.2 first.'
}

$payUrl = "$base/pay/$gatewayOrderId"
$workDir = Join-Path $env:TEMP ('rzp-checkout-' + [guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($workDir)
$cookieJar = Join-Path $workDir 'cookies.txt'
$payPage = Join-Path $workDir 'payment.html'
$checkoutPage = Join-Path $workDir 'checkout.html'

try {
    # GET the payment page to obtain the session cookie and hidden CSRF field.
    curl.exe --silent --show-error --fail-with-body `
        --cookie-jar $cookieJar `
        --output $payPage `
        "$payUrl"
    if ($LASTEXITCODE -ne 0) { throw 'Could not load the payment page.' }

    $html = [IO.File]::ReadAllText($payPage)
    $form = [regex]::Match($html, '(?is)<form\b[^>]*\bid="pg-start"[^>]*>.*?</form>')
    $token = [regex]::Match($form.Value, 'name="_token"\s+value="([^"]+)"')
    if (-not $form.Success -or -not $token.Success) {
        throw 'Checkout-start form or CSRF token missing. Check the order is pending and not expired.'
    }
    $csrfToken = $token.Groups[1].Value

    # POST the same form using the same session; do not follow redirects.
    $httpCode = curl.exe --silent --show-error `
        -X POST --cookie $cookieJar --cookie-jar $cookieJar `
        --data-urlencode "_token=$csrfToken" `
        --output $checkoutPage `
        --write-out '%{http_code}' `
        "$payUrl/start"
    if ($LASTEXITCODE -ne 0) { throw 'Checkout initialization failed at the network level.' }
    "Checkout start HTTP status: $httpCode"

    if ($httpCode -ne '200') {
        throw 'Checkout did not return HTTP 200. Check expiry, credentials, CSRF session and gateway logs.'
    }

    $checkoutHtml = [IO.File]::ReadAllText($checkoutPage)
    if ($checkoutHtml -notmatch 'checkout\.razorpay\.com/v1/checkout\.js') {
        throw 'Response is not the expected Razorpay Checkout page.'
    }

    # Display only the provider order ID, never print the session or whole HTML.
    $providerId = [regex]::Match($checkoutHtml, '(?:\\u0022|")order_id(?:\\u0022|")\s*:\s*(?:\\u0022|")(order_[A-Za-z0-9]{1,80})(?:\\u0022|")')
    if ($providerId.Success) {
        $rzpOrderId = $providerId.Groups[1].Value
        "Razorpay provider order ID: $rzpOrderId"
    }
    'Checkout initialized; complete the payment using the hosted browser link.'
} finally {
    Remove-Item $workDir -Recurse -Force -ErrorAction SilentlyContinue
    Remove-Variable csrfToken,html,form,token,checkoutHtml,providerId -ErrorAction SilentlyContinue
}
```

Expected: HTTP 200 with the dedicated Razorpay Checkout HTML and a stored Razorpay provider order ID. A 302/303 may indicate that checkout is no longer pending or could not be initialized. A 419 usually indicates a missing/mismatched CSRF token or session cookie. **Do not exempt this endpoint from CSRF protection.** If the request times out, check the existing order and Razorpay receipt before retrying; do not create unrelated duplicate provider orders.

Then continue in the browser:

```powershell
Start-Process $payUrl
```

Click Pay with Razorpay using the **same gateway order link**. The app reuses its saved provider order for an eligible pending Razorpay checkout. Do not open a new order simply to retry the same payment. A browser session is independent of the temporary cURL session, which was deleted in the diagnostic above.

### 7.3 Check the order status

```powershell
curl.exe -i "$base/api/v1/orders/$gatewayOrderId" `
    -H "X-Api-Key: $gwKey" `
    -H "X-Api-Secret: $gwSecret" `
    -H 'Accept: application/json'
```

You can also check by the original client order ID:

```powershell
curl.exe -i "$base/api/v1/orders/$clientId" `
    -H "X-Api-Key: $gwKey" `
    -H "X-Api-Secret: $gwSecret" `
    -H 'Accept: application/json'
```

The customer-facing checkout page also has a read-only status endpoint (the merchant backend should prefer the authenticated API shown above):

```powershell
curl.exe -i "$base/pay/$gatewayOrderId/status" `
    -H 'Accept: application/json'
```

It returns the local `status` and an allowed `redirect` URL when applicable. Treat payment links and order identifiers as sensitive.

**Checkout verification:** The embedded Razorpay JavaScript automatically submits the following fields with the genuine session CSRF token to `POST /pay/{order_id}/razorpay/verify`:

| Form field | Source |
| --- | --- |
| `_token` | The current gateway browser session |
| `razorpay_payment_id` | Successful genuine Razorpay Checkout response |
| `razorpay_order_id` | Successful genuine Razorpay Checkout response |
| `razorpay_signature` | Signature from Razorpay Checkout |

There is no extra cURL payment-completion request required for the merchant. Do not generate, paste fabricated values or replay a made-up successful callback. The browser handler completes that step, while the server validates the signature against the stored provider order and independently checks capture. If the browser callback was missed, query order status and allow the authentic webhook/scheduler to reconcile it.

Use the same mode credentials as the order. Check `data.status`, `data.environment`, `data.amount`, `data.currency` and `data.provider_txn_id` (Razorpay `pay_...` after verification). Do not blindly retry order creation using a different client ID after a timeout: first query the existing client order ID.

### 7.4 New Live payment link — create with cURL (only after testing)

The API path is identical for both modes. Live credentials choose Live processing; the account ID must refer to an active, owned Live Razorpay account. Generating a Live order creates a real payment link; a customer who completes it can be charged.

```powershell
$liveKey = Read-Host 'UPI Gateway Live API key'
if ($liveKey -notlike 'key_*') { throw 'Use a Gateway Live key (key_...)' }
$liveSecret = [System.Net.NetworkCredential]::new('', (Read-Host 'UPI Gateway Live API secret' -AsSecureString)).Password
$liveId = [int](Read-Host 'Actual Razorpay Live payment account ID')
```

List accounts using Live credentials (the current Sandbox accounts API returns an empty list; use the account card for the Sandbox ID):

```powershell
curl.exe -i "$base/api/v1/accounts" `
    -H "X-Api-Key: $liveKey" `
    -H "X-Api-Secret: $liveSecret" `
    -H 'Accept: application/json'
```

Explicitly confirm the intent before creating the Live link:

```powershell
if ((Read-Host 'Type CREATE-LIVE to create a real INR 10 payment link') -cne 'CREATE-LIVE') { throw 'Cancelled' }
$liveClientId = 'rzp-live-' + [guid]::NewGuid().ToString('N')
$liveBody = @{
    amount = 10.00
    client_order_id = $liveClientId
    payment_account_id = $liveId
    note = 'Live payment'
} | ConvertTo-Json -Compress

$liveFile = Join-Path $env:TEMP ('rzp-live-' + [guid]::NewGuid().ToString('N') + '.json')
[IO.File]::WriteAllText($liveFile, $liveBody, [Text.UTF8Encoding]::new($false))
try {
    curl.exe -i -X POST "$base/api/v1/orders" `
        -H "X-Api-Key: $liveKey" `
        -H "X-Api-Secret: $liveSecret" `
        -H 'Accept: application/json' `
        -H 'Content-Type: application/json' `
        --data-binary "@$liveFile"
} finally {
    Remove-Item $liveFile -ErrorAction SilentlyContinue
}
```

Check the Live response with the returned `order_id` or `$liveClientId`, using Live API headers. Only share the returned link with the intended customer. A Live hosted payment link is also `GET /pay/{order_id}` (the order number begins with `ORD`). The browser's Pay button starts checkout with `POST /pay/{order_id}/start`. Do not run the Sandbox-only checkout initialization script with a Live order.

```powershell
curl.exe -i "$base/api/v1/orders/$liveClientId" `
    -H "X-Api-Key: $liveKey" `
    -H "X-Api-Secret: $liveSecret" `
    -H 'Accept: application/json'
```

Clear prompt-derived variables when finished (this does not guarantee erasure from process memory):

```powershell
Remove-Variable gwKey,gwSecret,liveKey,liveSecret -ErrorAction SilentlyContinue
```

## 8. Direct Razorpay Orders API cURL diagnostics

### 8.1 Create a standalone Razorpay Test order (optional; not the gateway workflow)

The app already calls Razorpay's `POST https://api.razorpay.com/v1/orders` when the customer starts checkout. The correct way to create a **gateway-connected** checkout is section 7: the gateway creates its local order, starts checkout, and saves the provider order ID and receipt under its own payment-account binding.

Use the following only to diagnose the standalone Razorpay **Test** Orders API, independently of all existing gateway orders. It creates a new provider test order but does not authorize/capture payment and cannot be used to mark a gateway order paid. Do not use it with Live keys. Curl prompts for the Razorpay **Test Key Secret** (not a gateway API secret).

```powershell
$rzpTestKeyId = Read-Host 'Razorpay Test API Key ID'
if ($rzpTestKeyId -notmatch '^rzp_test_[A-Za-z0-9]+$') {
    throw 'Stopped: use Razorpay Test Mode credentials only.'
}

$receipt = 'diag-' + [guid]::NewGuid().ToString('N')
$rzpBody = @{
    amount = 1000
    currency = 'INR'
    receipt = $receipt
    partial_payment = $false
} | ConvertTo-Json -Compress

$rzpOrderFile = Join-Path $env:TEMP ('rzp-direct-' + [guid]::NewGuid().ToString('N') + '.json')
[IO.File]::WriteAllText($rzpOrderFile, $rzpBody, [Text.UTF8Encoding]::new($false))
try {
    $rzpReply = curl.exe --silent --show-error --fail-with-body `
        --user $rzpTestKeyId `
        -X POST 'https://api.razorpay.com/v1/orders' `
        -H 'Accept: application/json' `
        -H 'Content-Type: application/json' `
        --data-binary "@$rzpOrderFile"
    if ($LASTEXITCODE -ne 0) { throw ($rzpReply -join "`n") }
    $standaloneOrder = ($rzpReply -join "`n") | ConvertFrom-Json
    $standaloneOrder | Select-Object id,entity,amount,currency,receipt,status
} finally {
    Remove-Item $rzpOrderFile -ErrorAction SilentlyContinue
}
```

Example response (selected fields; illustrative ID):

```json
{
  "id": "order_TestExampleOnly",
  "entity": "order",
  "amount": 1000,
  "currency": "INR",
  "receipt": "diag-example",
  "status": "created"
}
```

Expected: successful HTTP response, a new provider `order_...` ID and `status: created`. INR amounts use **paise** on the Razorpay API: 1000 paise equals ₹10. The gateway order creation API uses **rupees** instead. Do not confuse "created" with "paid" or attempt to attach this standalone diagnostic ID to a gateway order.

### 8.2 Fetch Razorpay order and payment details (read-only)

These go directly to Razorpay, not to UPI Gateway. Use the Razorpay Key ID of the matching account; curl prompts for its Key Secret when `--user` is supplied without a password.

```powershell
$rzpKeyId = Read-Host 'Razorpay matching Test or Live Key ID'
$rzpOrderId = Read-Host 'Actual Razorpay provider order ID (order_...)'
$rzpPaymentId = Read-Host 'Actual Razorpay payment ID (pay_...)'

curl.exe -i --user $rzpKeyId "https://api.razorpay.com/v1/orders/$rzpOrderId"
curl.exe -i --user $rzpKeyId "https://api.razorpay.com/v1/orders/$rzpOrderId/payments"
curl.exe -i --user $rzpKeyId "https://api.razorpay.com/v1/payments/$rzpPaymentId"
```

Razorpay reports transaction amounts in paise for INR (₹10 = 1000 paise). The Gateway API uses rupees. Obtain the actual Razorpay order ID from your Razorpay Dashboard or the local order's `provider_checkout['provider_order_id']`; the gateway order ID (`TST...` or `ORD...`) is a different identifier. Do not create/capture a separate Razorpay order directly for an existing gateway order; it will not be associated with that local order automatically.

## 9. Incoming webhook cURL connectivity and signature tests

Run these against your **own Sandbox endpoint**. Test unsigned rejection first, then a harmless signed diagnostic. Replace the account ID with the one displayed on your account card. Do not manufacture `payment.captured` or `order.paid` events.

### 9.1 Test HTTP reachability and unsigned rejection

```powershell
$base = 'https://upi.example.in.net'
$sandboxId = [int](Read-Host 'Actual Razorpay Sandbox account ID')
$incoming = "$base/api/webhooks/razorpay/sandbox/$sandboxId"

curl.exe -i -X POST $incoming `
    -H 'Accept: application/json' `
    -H 'Content-Type: application/json' `
    --data-binary '{}'
```

Expected: **HTTP 401** with an invalid webhook signature message. This demonstrates that a correctly routed request reaches the signature guard; it does not prove that the signing secret is saved, that a real webhook arrived or that a payment was verified.

### 9.2 Signed diagnostic (no payment event; expected 204)

The current receiver authenticates HMAC-SHA256 over the exact raw body using the saved incoming Razorpay webhook secret. This diagnostic uses an unhandled event type, intentionally performs no payment transition and should not create an inbox event. PowerShell constructs a UTF-8 file without a BOM so the sent bytes are identical to the signed bytes.

```powershell
$hookSecret = [System.Net.NetworkCredential]::new('', (Read-Host 'Saved Sandbox Razorpay webhook signing secret' -AsSecureString)).Password
$diagnostic = '{"entity":"event","event":"diagnostic.ping"}'
$encoding = [Text.UTF8Encoding]::new($false)
$payloadFile = Join-Path $env:TEMP ('rzp-diagnostic-' + [guid]::NewGuid().ToString('N') + '.json')
[IO.File]::WriteAllText($payloadFile, $diagnostic, $encoding)
$hmac = [System.Security.Cryptography.HMACSHA256]::new($encoding.GetBytes($hookSecret))
try {
    $signature = ([BitConverter]::ToString($hmac.ComputeHash([IO.File]::ReadAllBytes($payloadFile)))).Replace('-', '').ToLowerInvariant()
    $eventId = 'diagnostic_' + [guid]::NewGuid().ToString('N')
    curl.exe -i -X POST $incoming `
        -H 'Content-Type: application/json' `
        -H 'Accept: application/json' `
        -H "X-Razorpay-Signature: $signature" `
        -H "X-Razorpay-Event-Id: $eventId" `
        --data-binary "@$payloadFile"
} finally {
    $hmac.Dispose()
    Remove-Item $payloadFile -ErrorAction SilentlyContinue
    Remove-Variable hookSecret,signature -ErrorAction SilentlyContinue
}
```

Expected: **HTTP 204 No Content**. The status command can remain empty after the diagnostic by design. For end-to-end testing, complete an actual Test Mode checkout and allow Razorpay to send its own signed payment events.

### 9.3 Inspect incoming delivery

```powershell
php artisan razorpay:webhooks:status
php artisan razorpay:webhooks:status --account=3
php artisan razorpay:webhooks:dispatch
```

Replace 3 with the actual Sandbox account ID. The status command reports state counts and failed event details; the dispatcher queues due events. Run the queue worker and scheduler as described above. After investigating and correcting a specific failed event, retry using its **local inbox ID**:

```powershell
php artisan razorpay:webhooks:retry 123
```

Do not substitute a Razorpay event ID or force an order paid.

Check outgoing deliveries under **Orders → Select order → Webhook deliveries**. For due outgoing intents:

```powershell
php artisan webhooks:dispatch
php artisan tinker --execute="dump(App\Models\WebhookOutbox::selectRaw('status, COUNT(*) as total')->groupBy('status')->get()->toArray());"
```

After investigating an undelivered outgoing event, `php artisan webhooks:retry EVENT_ID` schedules the existing event for delivery. Use the actual outgoing event UUID; it is not the incoming Razorpay inbox ID.

### Incoming webhook responses

| HTTP / symptom | Meaning and next step |
| --- | --- |
| 401 on unsigned test | Expected: the signature guard rejected it |
| 401 on valid Razorpay delivery | Check matching mode/account secret, raw bytes and signature header |
| 404 | Check actual account ID, provider, environment and route |
| 405 | Use POST, not browser GET |
| 400 | Event ID, body or event schema rejected |
| 202 | Event accepted into durable inbox; processing is asynchronous |
| 200 | Duplicate signed event acknowledged; no duplicate paid transition |
| 204 | Authenticated unsupported/irrelevant event acknowledged without payment transition |
| 409 | Event ID reused with different body |
| 413 | Body exceeds 256 KiB |
| 429 | Rate limit; follow retry guidance |
| 500/503 | Check logs, migrations, database and app configuration |
| Inbox empty after 204 diagnostic | Expected; no real payment event was stored |

### Gateway API and checkout troubleshooting

| Symptom | Action |
| --- | --- |
| API 401 Invalid API key or secret | Use Gateway API credentials, not Razorpay credentials |
| API 422 | Correct amount, unique client_order_id, allowed return URL, or account/mode mismatch |
| Internal payment simulator shown | Provide Sandbox Razorpay account ID instead of omitting it |
| Invalid UPI ID in Test | Confirm Test keys, use official supported test methods; don't submit real UPI PINs |
| Missing `razorpay_webhook_events` table | Back up and run pending migrations from the application root |
| Could not open input file: artisan | cd into the project folder that contains artisan |
| Payment captured at Razorpay but order not paid | Check provider order match, inbox, queue worker, scheduler and expiry/reconciliation rules |
| Payment success but no browser redirect | Check allowlist, saved default or explicit redirect URL, and the order's actual status |
| Outgoing URL resolves to private/reserved IP | Check public DNS, Windows hosts file and PHP resolution; do not disable SSRF protection |
| Outgoing 404/401/500 | Create the external receiving route; check its signing secret, request verification and server logs |
| CSP blocks checkout | Review checkout-specific gateway/Nginx CSP and browser console; don't globally disable CSP |

To investigate safely:

```powershell
php artisan route:list --name=razorpay.webhook
php artisan route:list --name=pay.razorpay.verify -vv
php artisan route:list --name=settings.webhook -vv
php artisan schedule:list
php artisan queue:failed
Get-ChildItem .\storage\logs
```

Inspect logs only on your authorized server. Redact secrets, signatures, customer details and full payloads before sharing.

## 10. Security and production checklist

- [ ] Test and Live Razorpay accounts and IDs are separate.
- [ ] Sandbox and Live gateway API credentials are separate.
- [ ] Incoming and outgoing signing secrets are separate, encrypted at rest and never exposed to client JavaScript.
- [ ] Public TLS, reverse proxy, callback URL and external DNS verified.
- [ ] Browser forms and checkout signature submission remain CSRF protected; the stateless incoming Razorpay API route authenticates its raw-body HMAC instead.
- [ ] Queue worker, scheduler and unique production verification-node identity configured.
- [ ] Test successful and failed checkout with Razorpay; confirm verified capture, order status, webhook inbox and outgoing merchant delivery.
- [ ] Verify idempotency and avoid duplicate fulfillment; check status from the server rather than trusting redirect query parameters.
- [ ] Treat failed/authorized attempt events as observations, not automatically terminal failed/paid orders.
- [ ] Handle refunds, disputes and settlements in Razorpay. This gateway update does not implement their synchronization.
- [ ] Run regression tests on an isolated clean copy with compatible PHP and PDO SQLite. Do not run the scripts against the installed production database.

```powershell
# Disposable clean copy only, without .env or cached config:
php tests/razorpay.php
php tests/razorpay-webhooks.php
php tests/razorpay-webhook-secret-ui.php
php tests/webhook-settings.php
```

This README was prepared from the supplied project source and official provider documentation; the commands have not been run against your live server or a real Razorpay account. Complete the Sandbox acceptance test before using Live.

## 11. Official reference links

- [Razorpay Standard Checkout — Web integration](https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/integration-steps)
- [Webhook setup and management](https://razorpay.com/docs/webhooks/setup-edit-payments/)
- [Webhook testing and signature validation](https://razorpay.com/docs/webhooks/validate-test/)
- [Create a Razorpay order](https://razorpay.com/docs/api/orders/create/)
- [Fetch a Razorpay order](https://razorpay.com/docs/api/orders/fetch-with-id/)
- [Fetch payments for an order](https://razorpay.com/docs/api/orders/fetch-payments/)
- [Fetch a payment](https://razorpay.com/docs/api/payments/fetch-with-id/)
- [Gateway API & Webhooks settings](https://upi.example.in.net/settings)
