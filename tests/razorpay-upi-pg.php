<?php

// Run only in an isolated clean checkout. No network or real payments.
if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    fwrite(STDERR, "Use a disposable clean copy only.\n");
    exit(1);
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\PaymentAccountController;
use App\Models\Order;
use App\Models\RazorpayWebhookEvent;
use App\Models\User;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\RazorpayWebhookInbox;
use App\Services\Verifiers\RazorpayUpiPgVerifier;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

function assertQr(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}
function qrRequest(string $method, string $path, ?string $body = null, array $headers = [])
{
    global $kernel;
    $request = Request::create('https://localhost'.$path, $method, [], [], [], $headers, $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
}

$user = User::forceCreate(['name' => 'QR Test', 'email' => 'qr@example.test', 'password' => 'dummy']);
$key = 'rzp_test_SyntheticQR123';
$apiSecret = 'synthetic-api-secret';
$hookSecret = 'synthetic-qr-hook-secret';
$data = [
    'provider' => 'razorpay_upi_pg', 'label' => 'QR test', 'payee_name' => 'QR shop',
    'environment' => 'sandbox', 'key_id' => $key, 'key_secret' => $apiSecret,
    'razorpay_webhook_secret' => $hookSecret,
];
$controller = app(PaymentAccountController::class);
$invalid = Request::create('/accounts', 'POST', array_replace($data, ['environment' => 'production']));
$invalid->setUserResolver(fn () => $user);
try {
    $controller->store($invalid);
    throw new RuntimeException('Mode mismatch was accepted');
} catch (ValidationException) {
    assertQr(true, 'Test credentials cannot be used in Live mode');
}
$request = Request::create('/accounts', 'POST', $data);
$request->setUserResolver(fn () => $user);
$controller->store($request);
$account = $user->paymentAccounts()->firstOrFail();
assertQr($account->isRazorpay() && $account->isHosted() && $account->upi_id === null
    && $account->paymentEnvironment() === Order::SANDBOX, 'QR provider registered as a separate official account');
assertQr(! str_contains($account->getRawOriginal('credentials'), $apiSecret), 'API credentials encrypted');
$orders = app(OrderService::class);
$order = $orders->create($user, ['amount' => '29.50', 'payment_account_id' => $account->id], Order::SANDBOX);
$path = '/pay/'.$order->order_no;
$created = 0;
$qrId = 'qr_Synthetic123';
$paymentId = 'pay_SyntheticQR123';
$remote = [];
$qrOverrides = [];
$paymentOverrides = [];
$timestamp = now()->timestamp;
$confirmed = false;

config(['queue.default' => 'database']);
Queue::fake();
Http::preventStrayRequests();
Http::fake(function (ClientRequest $request) use ($order, $key, $apiSecret, $qrId, $paymentId, $timestamp, &$created, &$remote, &$qrOverrides, &$paymentOverrides, &$confirmed) {
    if (! $request->hasHeader('Authorization', 'Basic '.base64_encode($key.':'.$apiSecret))) {
        throw new RuntimeException('Wrong provider credentials');
    }
    if ($request->method() === 'POST' && $request->url() === RazorpayUpiPgVerifier::API) {
        $created++;
        assertQr($request['payment_amount'] === 2950 && $request['usage'] === 'single_use'
            && $request['fixed_amount'] === true && $request['type'] === 'upi_qr'
            && $request['close_by'] <= $order->expires_at->timestamp, 'Fixed amount, single-use, bounded expiry sent');
        $remote = array_replace($request->data(), [
            'id' => $qrId, 'entity' => 'qr_code', 'created_at' => $timestamp,
            'image_url' => 'https://rzp.io/i/SyntheticQR', 'status' => 'active',
            'payments_count_received' => 0, 'payments_amount_received' => 0,
        ]);
        return Http::response($remote);
    }
    if ($request->url() === RazorpayUpiPgVerifier::API.'/'.$qrId) {
        return Http::response(array_replace($remote, [
            'payments_count_received' => $confirmed ? 1 : 0,
            'payments_amount_received' => $confirmed ? 2950 : 0,
            'status' => $confirmed ? 'closed' : 'active',
        ], $qrOverrides));
    }
    if ($request->url() === RazorpayUpiPgVerifier::API.'/'.$qrId.'/payments') {
        $payment = [
            'id' => $paymentId, 'entity' => 'payment', 'order_id' => null,
            'method' => 'upi', 'status' => 'captured', 'captured' => true,
            'amount' => 2950, 'currency' => 'INR', 'amount_refunded' => 0,
            'created_at' => $timestamp, 'acquirer_data' => ['rrn' => '123456789012'],
        ];
        return Http::response(['entity' => 'collection', 'count' => 1, 'items' => [array_replace($payment, $paymentOverrides)]]);
    }
    throw new RuntimeException('Unexpected provider request');
});

assertQr($account->providerLabel() === 'RazorPay QR', 'Renamed display label; provider identifier unchanged');
$initialPage = qrRequest('GET', $path);
assertQr($initialPage->getStatusCode() === 200
    && preg_match('/<form[^>]*id="pg-start"[^>]*\sdata-auto-razorpay-qr(?:\s|>)/s', $initialPage->getContent()) === 1
    && str_contains($initialPage->getContent(), 'qrForm.requestSubmit()')
    && $created === 0, 'Fresh payment page opts into automatic CSRF POST without mutating on GET');
assertQr(qrRequest('POST', $path.'/start')->getStatusCode() === 303, 'QR generation redirects to local status page');
$order->refresh();
assertQr($order->provider_checkout['provider_qr_id'] === $qrId, 'Saved exact QR reference');
$page = qrRequest('GET', $path);
assertQr($page->getStatusCode() === 200 && str_contains($page->getContent(), 'https://rzp.io/i/SyntheticQR')
    && ! str_contains($page->getContent(), $apiSecret)
    && ! str_contains($page->getContent(), 'data-auto-razorpay-qr'), 'Saved QR renders without secrets or auto-generation form');
assertQr(str_contains((string) $page->headers->get('Content-Security-Policy'), 'https://rzp.io')
    && ! str_contains((string) $page->headers->get('Content-Security-Policy'), 'https://checkout.razorpay.com'), 'QR page has image-only provider CSP');
qrRequest('POST', $path.'/start');
assertQr($created === 1, 'Reopening never creates a second QR');
$verifier = app(RazorpayUpiPgVerifier::class);
assertQr(! $verifier->check($order)->paid, 'Unpaid QR remains pending');
assertQr(RazorpayUpiPgVerifier::imageUrl('https://rzp.io.evil.test/qr') === null
    && RazorpayUpiPgVerifier::imageUrl('http://rzp.io/i/test') === 'https://rzp.io/i/test', 'Image origin allowlist and HTTPS');

$event = [
    'entity' => 'event', 'event' => 'qr_code.credited',
    'payload' => [
        'qr_code' => ['entity' => $remote],
        'payment' => ['entity' => [
            'entity' => 'payment', 'id' => $paymentId, 'order_id' => null,
            'amount' => 2950, 'currency' => 'INR', 'method' => 'upi',
            'status' => 'captured', 'captured' => true,
        ]],
    ],
];
$body = json_encode($event, JSON_THROW_ON_ERROR);
$headers = [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_QRSynthetic',
    'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $hookSecret),
];
$hook = '/api/webhooks/razorpay/sandbox/'.$account->id;
assertQr(qrRequest('POST', $hook, $body, array_replace($headers, ['HTTP_X_RAZORPAY_SIGNATURE' => str_repeat('0', 64)]))->getStatusCode() === 401, 'Invalid HMAC rejected');
assertQr(qrRequest('POST', '/api/webhooks/razorpay/live/'.$account->id, $body, $headers)->getStatusCode() === 404, 'Wrong webhook environment rejected');
assertQr(qrRequest('POST', $hook, $body, $headers)->getStatusCode() === 202, 'Signed QR event accepted without order_id');
assertQr(qrRequest('POST', $hook, $body, $headers)->getStatusCode() === 200 && RazorpayWebhookEvent::count() === 1, 'Repeated event deduplicated');
$inboxEvent = RazorpayWebhookEvent::firstOrFail();
assertQr($inboxEvent->provider_qr_id === $qrId && $inboxEvent->provider_order_id === null
    && $order->refresh()->isPending(), 'QR identity stored; signature alone is not payment proof');

$confirmed = true;
foreach ([['amount' => 100], ['status' => 'authorized'], ['captured' => false], ['currency' => 'USD'], ['amount_refunded' => 1], ['method' => 'card'], ['created_at' => $order->expires_at->timestamp + 1]] as $paymentOverrides) {
    assertQr(! $verifier->check($order)->paid, 'Invalid payment evidence rejected: '.array_key_first($paymentOverrides));
}
$paymentOverrides = [];
$qrOverrides = ['notes' => ['gateway_order_no' => 'not-our-order']];
assertQr(! $verifier->check($order)->paid, 'Other order QR rejected');
$qrOverrides = [];
$result = $verifier->check($order);
assertQr($result->paid && $result->txnId === $paymentId && $result->utr === null, 'Matched captured test payment verified');
app(RazorpayWebhookInbox::class)->process($inboxEvent->id);
assertQr($order->refresh()->status === Order::PAID && $inboxEvent->refresh()->status === 'processed', 'Webhook reconciled through OrderService');
app(RazorpayWebhookInbox::class)->process($inboxEvent->id);
assertQr(WebhookOutbox::where('order_id', $order->id)->where('event', 'order.paid')->count() === 1, 'One outgoing paid event');
echo "RAZORPAY QR TESTS PASSED\n";
