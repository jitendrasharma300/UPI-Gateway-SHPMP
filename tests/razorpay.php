<?php

// Run only in an isolated disposable checkout with SQLite, no .env/config cache.
if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    fwrite(STDERR, "Use a disposable clean copy only.\n");
    exit(1);
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\PaymentAccountController;
use App\Models\Order;
use App\Models\User;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\Verifiers\RazorpayPgVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

function assertRzp(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function checkoutRequest(string $method, string $path, array $data = [])
{
    global $kernel;
    $request = Request::create('https://localhost'.$path, $method, $data);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
}

$user = User::forceCreate(['name' => 'Razorpay test', 'email' => 'rzp@example.test', 'password' => 'dummy']);
$key = 'rzp_test_FakeExample123';
$secret = 'fake-only-test-secret-not-a-real-key';

$accountData = [
    'provider' => 'razorpay_pg', 'label' => 'Razorpay test', 'payee_name' => 'Test store',
    'environment' => 'sandbox', 'key_id' => $key, 'key_secret' => $secret,
];
$controller = app(PaymentAccountController::class);
$invalid = Request::create('/accounts', 'POST', array_replace($accountData, ['environment' => 'production']));
$invalid->setUserResolver(fn () => $user);
try {
    $controller->store($invalid);
    throw new RuntimeException('Mode mismatch accepted');
} catch (ValidationException) {
    assertRzp(true, 'Test keys rejected for Production');
}
$request = Request::create('/accounts', 'POST', $accountData);
$request->setUserResolver(fn () => $user);
$controller->store($request);
$account = $user->paymentAccounts()->firstOrFail();
assertRzp($account->credential('key_secret') === $secret && ! str_contains($account->getRawOriginal('credentials'), $secret), 'Credentials encrypted at rest');
assertRzp(! array_key_exists('credentials', $account->toArray()) && $account->upi_id === null, 'Secret hidden and no UPI ID required');
assertRzp($account->isHosted() && $account->supportsStatusVerification() && $account->paymentEnvironment() === Order::SANDBOX, 'Razorpay registered as hosted Sandbox provider');

$orders = app(OrderService::class);
try {
    $orders->create($user, ['amount' => '29.50', 'payment_account_id' => $account->id], Order::LIVE);
    throw new RuntimeException('Live order accepted test account');
} catch (ValidationException) {
    assertRzp(true, 'Live order cannot use Sandbox account');
}
$order = $orders->create($user, ['amount' => '29.50', 'payment_account_id' => $account->id], Order::SANDBOX);
$base = '/pay/'.$order->order_no;
$providerOrderId = 'order_FakeRzp123';
$paymentId = 'pay_FakeRzp123';
$orderCreatedCount = 0;
$providerStatus = 'attempted';
$orderOverrides = [];
$paymentOverrides = [];
$timestamp = now()->timestamp;
$failStatusRequest = false;
Http::preventStrayRequests();
Http::fake(function (ClientRequest $req) use ($order, $key, $secret, $providerOrderId, $paymentId, &$orderCreatedCount, &$providerStatus, &$orderOverrides, &$paymentOverrides, &$failStatusRequest, $timestamp) {
    if (! $req->hasHeader('Authorization', 'Basic '.base64_encode($key.':'.$secret))) {
        throw new RuntimeException('Missing provider authentication');
    }
    $orderEntity = [
        'id' => $providerOrderId, 'entity' => 'order', 'receipt' => $order->order_no,
        'currency' => 'INR', 'amount' => 2950, 'amount_paid' => $providerStatus === 'paid' ? 2950 : 0,
        'amount_due' => $providerStatus === 'paid' ? 0 : 2950, 'status' => $providerStatus,
    ];
    if ($req->method() === 'POST' && $req->url() === RazorpayPgVerifier::API.'/orders') {
        $orderCreatedCount++;
        if ($req['amount'] !== 2950 || $req['receipt'] !== $order->order_no || $req['currency'] !== 'INR' || $req['partial_payment'] !== false) {
            throw new RuntimeException('Invalid server order payload');
        }
        return Http::response(array_replace($orderEntity, ['status' => 'created']));
    }
    if ($failStatusRequest) {
        return Http::response(['error' => 'temporarily unavailable'], 503);
    }
    if ($req->url() === RazorpayPgVerifier::API.'/orders/'.$providerOrderId) {
        return Http::response(array_replace($orderEntity, $orderOverrides));
    }
    if ($req->url() === RazorpayPgVerifier::API.'/orders/'.$providerOrderId.'/payments') {
        $payment = [
            'id' => $paymentId, 'entity' => 'payment', 'order_id' => $providerOrderId,
            'status' => 'captured', 'captured' => true, 'amount' => 2950, 'currency' => 'INR',
            'amount_refunded' => 0, 'method' => 'upi', 'created_at' => $timestamp,
            'acquirer_data' => ['rrn' => '123456789012'], 'email' => 'private@example.test',
        ];
        return Http::response(['entity' => 'collection', 'count' => 1, 'items' => [array_replace($payment, $paymentOverrides)]]);
    }
    throw new RuntimeException('Unexpected HTTP request');
});

$res = checkoutRequest('POST', $base.'/start');
assertRzp($res->getStatusCode() === 200 && str_contains($res->getContent(), 'checkout.razorpay.com/v1/checkout.js'), 'Standard Checkout page rendered');
assertRzp(str_contains($res->getContent(), $key) && ! str_contains($res->getContent(), $secret), 'Checkout contains only public key, never secret');
assertRzp(str_contains((string) $res->headers->get('Content-Security-Policy'), 'https://checkout.razorpay.com'), 'Checkout route CSP permits Razorpay');
$show = checkoutRequest('GET', $base);
assertRzp(! str_contains((string) $show->headers->get('Content-Security-Policy'), 'razorpay.com'), 'Other routes retain restrictive CSP');
checkoutRequest('POST', $base.'/start');
assertRzp($orderCreatedCount === 1 && $order->refresh()->provider_checkout['provider_order_id'] === $providerOrderId, 'Reopening reuses same provider order');

$verifier = app(RazorpayPgVerifier::class);
$signature = hash_hmac('sha256', $providerOrderId.'|'.$paymentId, $secret);
$callback = ['razorpay_order_id' => $providerOrderId, 'razorpay_payment_id' => $paymentId, 'razorpay_signature' => $signature];
assertRzp($verifier->verifySignature($order, $providerOrderId, $paymentId, $signature), 'Valid HMAC accepted');
assertRzp(! $verifier->verifySignature($order, 'order_Wrong', $paymentId, $signature), 'Different provider order rejected');
checkoutRequest('POST', $base.'/razorpay/verify', array_replace($callback, ['razorpay_signature' => str_repeat('0', 64)]));
assertRzp(! isset($order->refresh()->provider_checkout['verified_callback']) && $order->isPending(), 'Forged callback does not mark paid');

checkoutRequest('POST', $base.'/razorpay/verify', $callback);
assertRzp(isset($order->refresh()->provider_checkout['verified_callback']) && $order->isPending(), 'Valid signature alone is not payment capture');

$providerStatus = 'paid';
foreach ([['receipt' => 'other'], ['amount' => 100], ['currency' => 'USD'], ['amount_paid' => 100]] as $overrides) {
    $orderOverrides = $overrides;
    assertRzp(! $verifier->check($order)->paid, 'Reject mismatched order: '.array_key_first($overrides));
}
$orderOverrides = [];
foreach ([
    ['status' => 'authorized', 'captured' => false], ['status' => 'failed'], ['order_id' => 'order_Wrong'],
    ['amount' => 100], ['currency' => 'USD'], ['amount_refunded' => 1], ['created_at' => null],
] as $overrides) {
    $paymentOverrides = $overrides;
    assertRzp(! $verifier->check($order)->paid, 'Reject payment evidence: '.array_key_first($overrides));
}
$paymentOverrides = [];
$failStatusRequest = true;
assertRzp(! $verifier->check($order)->paid, 'Provider outage stays pending');
$failStatusRequest = false;
$result = $verifier->check($order);
assertRzp($result->paid && $result->txnId === $paymentId && $result->utr === null && ! isset($result->raw['email']), 'Captured matched payment accepted; test RRN and PII not stored');

$paid = $orders->check($order, force: true);
assertRzp($paid->status === Order::PAID && $paid->verified_by === 'provider' && $paid->provider_txn_id === $paymentId, 'Existing OrderService paid transition');
$orders->check($paid, force: true);
assertRzp(WebhookOutbox::where('order_id', $paid->id)->where('event', 'order.paid')->count() === 1, 'Repeated verification produces one paid event');
assertRzp($paid->toApiArray()['provider_txn_id'] === $paymentId && $paid->toApiArray()['test'] === true, 'Payment reference returned in Sandbox API');
echo "RAZORPAY TESTS PASSED\n";
