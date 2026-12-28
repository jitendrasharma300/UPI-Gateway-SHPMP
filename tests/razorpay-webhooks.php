<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    fwrite(STDERR, "Use a disposable clean copy only.\n");
    exit(1);
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\PaymentAccountController;
use App\Jobs\ProcessRazorpayWebhook;
use App\Models\Order;
use App\Models\RazorpayWebhookEvent;
use App\Models\User;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\RazorpayWebhookInbox;
use App\Services\Verifiers\RazorpayPgVerifier;
use App\Support\RazorpayWebhookSignature;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function assertHook(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function sendHook(string $url, string $body, string $secret, string $id, ?string $signature = null)
{
    global $kernel;
    $request = Request::create('https://localhost'.$url, 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, $secret),
        'HTTP_X_RAZORPAY_EVENT_ID' => $id,
    ], $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
}

function createAccount(User $user, string $environment, string $webhookSecret, string $label)
{
    $request = Request::create('/accounts', 'POST', [
        'provider' => 'razorpay_pg', 'label' => $label, 'payee_name' => 'Demo shop',
        'environment' => $environment,
        'key_id' => ($environment === 'sandbox' ? 'rzp_test_' : 'rzp_live_').'SyntheticExample',
        'key_secret' => 'synthetic-api-secret-not-real',
        'razorpay_webhook_secret' => $webhookSecret,
    ]);
    $request->setUserResolver(fn () => $user);
    app(PaymentAccountController::class)->store($request);
    return $user->paymentAccounts()->where('label', $label)->firstOrFail();
}

function rotateAccount(User $user, $account, string $secret, bool $revoke = false): void
{
    $request = Request::create('/accounts/'.$account->id.'/razorpay-webhook', 'POST', [
        'razorpay_webhook_secret' => $secret, 'revoke_previous' => $revoke ? '1' : '0',
    ]);
    $request->setUserResolver(fn () => $user);
    app(PaymentAccountController::class)->updateRazorpayWebhook($request, $account);
}

config(['queue.default' => 'database']);
Queue::fake();
Http::preventStrayRequests();

$user = User::forceCreate(['name' => 'Webhook Test', 'email' => 'hook@example.test', 'password' => 'dummy']);
$other = User::forceCreate(['name' => 'Other Merchant', 'email' => 'other-hook@example.test', 'password' => 'dummy']);
$secret = 'synthetic-test-webhook-secret';
$liveSecret = 'synthetic-live-webhook-secret';
$sandbox = createAccount($user, 'sandbox', $secret, 'Razorpay Sandbox');
$live = createAccount($user, 'production', $liveSecret, 'Razorpay Live');
assertHook(! str_contains($sandbox->getRawOriginal('credentials'), $secret) && $sandbox->credential('razorpay_webhook_secret') === $secret, 'Encrypted webhook secret saved');
assertHook(! array_key_exists('credentials', $sandbox->toArray()), 'Webhook secret hidden in API serialization');
try {
    rotateAccount($other, $sandbox, 'untrusted-merchant-secret');
    throw new RuntimeException('Account ownership bypass');
} catch (HttpExceptionInterface $e) {
    assertHook($e->getStatusCode() === 404, 'Other merchant cannot edit secret');
}
try {
    rotateAccount($user, $sandbox, $sandbox->credential('key_secret'));
    throw new RuntimeException('API secret reuse accepted');
} catch (ValidationException) {
    assertHook(true, 'API Key Secret cannot be reused as webhook secret');
}

$service = app(OrderService::class);
$inbox = app(RazorpayWebhookInbox::class);
$providerOrder = 'order_HookSynthetic';
$paymentId = 'pay_HookSynthetic';
$order = $service->create($user, ['amount' => '29.50', 'payment_account_id' => $sandbox->id], Order::SANDBOX);
// A different environment can never be updated by a Sandbox notification,
// even if a synthetic remote order ID happens to be identical.
$liveOrder = $service->create($user, ['amount' => '29.50', 'payment_account_id' => $live->id], Order::LIVE);
foreach ([[$order, $sandbox], [$liveOrder, $live]] as [$local, $account]) {
    $local->forceFill(['provider_checkout' => [
        'type' => 'razorpay', 'url' => RazorpayPgVerifier::CHECKOUT,
        'provider_order_id' => $providerOrder, 'expires_at' => $local->expires_at->timestamp,
        'payment_account_id' => $account->id, 'payment_environment' => $local->environment,
        'provider' => 'razorpay_pg',
    ]])->save();
}

$url = '/api/webhooks/razorpay/sandbox/'.$sandbox->id;
$liveUrl = '/api/webhooks/razorpay/live/'.$live->id;
$timestamp = now()->timestamp;
$payment = [
    'id' => $paymentId, 'entity' => 'payment', 'order_id' => $providerOrder,
    'amount' => 2950, 'currency' => 'INR', 'captured' => true, 'status' => 'captured',
    'amount_refunded' => 0, 'created_at' => $timestamp, 'method' => 'upi',
    'acquirer_data' => ['rrn' => '123456789012'], 'email' => 'private@example.test',
];
$entity = [
    'id' => $providerOrder, 'entity' => 'order', 'receipt' => $order->order_no,
    'amount' => 2950, 'amount_paid' => 2950, 'amount_due' => 0, 'currency' => 'INR', 'status' => 'paid',
];
$makeBody = function (string $event, array $pay = [], array $remote = []) use ($payment, $entity, $timestamp) {
    $payload = ['payment' => ['entity' => array_replace($payment, $pay)]];
    if ($event === 'order.paid') {
        $payload['order'] = ['entity' => array_replace($entity, $remote)];
    }
    return json_encode(['entity' => 'event', 'event' => $event, 'payload' => $payload, 'created_at' => $timestamp], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
};
$body = $makeBody('payment.captured');

assertHook(sendHook($url, $body, $secret, 'bad_sig', str_repeat('0', 64))->getStatusCode() === 401, 'Forged HMAC rejected');
assertHook(sendHook($url, $body, $secret, 'raw_change', hash_hmac('sha256', trim($body)."\n", $secret))->getStatusCode() === 401, 'Changed raw bytes rejected');
assertHook(sendHook($liveUrl, $body, $secret, 'wrong_mode')->getStatusCode() === 401, 'Test secret cannot authenticate Live endpoint');
assertHook(sendHook('/api/webhooks/razorpay/live/'.$sandbox->id, $body, $secret, 'wrong_route')->getStatusCode() === 404, 'Account mode must match endpoint');
assertHook(sendHook($url, $body, $secret, '')->getStatusCode() === 400, 'Missing event ID rejected');
assertHook(RazorpayWebhookEvent::count() === 0, 'Invalid notifications did not create inbox rows');

$remoteStatus = 'attempted';
$apiCalls = 0;
Http::fake(function (ClientRequest $request) use ($sandbox, $entity, $payment, $providerOrder, &$remoteStatus, &$apiCalls) {
    $apiCalls++;
    if (! $request->hasHeader('Authorization', 'Basic '.base64_encode($sandbox->credential('key_id').':'.$sandbox->credential('key_secret')))) {
        throw new RuntimeException('Wrong provider credentials');
    }
    if ($request->url() === RazorpayPgVerifier::API.'/orders/'.$providerOrder) {
        return Http::response(array_replace($entity, [
            'status' => $remoteStatus,
            'amount_paid' => $remoteStatus === 'paid' ? 2950 : 0,
            'amount_due' => $remoteStatus === 'paid' ? 0 : 2950,
        ]));
    }
    if ($request->url() === RazorpayPgVerifier::API.'/orders/'.$providerOrder.'/payments') {
        return Http::response(['entity' => 'collection', 'count' => 1, 'items' => [$payment]]);
    }
    throw new RuntimeException('Unexpected provider request');
});

assertHook(sendHook($url, $body, $secret, 'evt_capture')->getStatusCode() === 202, 'Authentic captured event acknowledged after persistence');
$event = RazorpayWebhookEvent::where('event_id', 'evt_capture')->firstOrFail();
assertHook($event->status === 'pending' && $apiCalls === 0 && $order->refresh()->isPending(), 'Webhook request never marks paid or calls provider API');
assertHook(Queue::pushed(ProcessRazorpayWebhook::class)->count() === 1, 'Database queue fast path published a job');
assertHook(! str_contains(json_encode($event->toArray()), 'private@example.test'), 'Customer payment payload not retained');
assertHook(sendHook($url, $body, $secret, 'evt_capture')->getStatusCode() === 200, 'Duplicate event ID acknowledged');
assertHook(sendHook($url, $body, $secret, 'evt_replay')->getStatusCode() === 200, 'Identical body with changed header deduplicated');
assertHook(sendHook($url, $makeBody('payment.captured', ['amount' => 3000]), $secret, 'evt_capture')->getStatusCode() === 409, 'Conflicting event ID rejected');
assertHook(RazorpayWebhookEvent::count() === 1, 'No duplicate inbox rows');
$inbox->process($event->id);
assertHook($order->refresh()->isPending() && $event->refresh()->status === 'pending' && $event->attempts === 1, 'Signed capture alone is not trusted; API must confirm');
$inbox->process($event->id);
assertHook($event->refresh()->attempts === 1, 'Early duplicate job cannot bypass retry delay');

$authorized = $makeBody('payment.authorized', ['status' => 'authorized', 'captured' => false]);
assertHook(sendHook($url, $authorized, $secret, 'evt_authorized')->getStatusCode() === 202, 'Authorized event accepted');
$inbox->process(RazorpayWebhookEvent::where('event_id', 'evt_authorized')->firstOrFail()->id);
assertHook(RazorpayWebhookEvent::where('event_id', 'evt_authorized')->value('status') === 'observed' && $order->refresh()->isPending(), 'Authorized event never marks paid');

assertHook(sendHook($url, $makeBody('payment.failed', ['status' => 'failed', 'captured' => false]), $secret, 'evt_failed')->getStatusCode() === 202, 'Failed attempt event accepted');
$inbox->process(RazorpayWebhookEvent::where('event_id', 'evt_failed')->firstOrFail()->id);
assertHook($order->refresh()->isPending(), 'Failed attempt does not fail entire order');

assertHook(sendHook($url, $makeBody('payment.captured', ['amount' => 100]), $secret, 'evt_wrong_amount')->getStatusCode() === 202, 'Signed mismatched amount recorded for review');
$wrong = RazorpayWebhookEvent::where('event_id', 'evt_wrong_amount')->firstOrFail();
$inbox->process($wrong->id);
assertHook($wrong->refresh()->status === 'failed' && $order->refresh()->isPending(), 'Amount mismatch fails safely');

$remoteStatus = 'paid';
$event->forceFill(['available_at' => now()->subSecond(), 'dispatch_after' => now()->subSecond()])->save();
assertHook($inbox->dispatchDue() >= 1, 'Due persisted retry can be dispatched by scheduler');
$inbox->process($event->id);
assertHook($event->refresh()->status === 'processed' && $order->refresh()->status === Order::PAID, 'Captured payment independently verified and committed');
assertHook($liveOrder->refresh()->isPending(), 'Live order untouched by Sandbox events');
assertHook($order->provider_txn_id === $paymentId, 'Real provider reference recorded');

assertHook(sendHook($url, $makeBody('order.paid'), $secret, 'evt_order_paid')->getStatusCode() === 202, 'Order paid event accepted');
$event2 = RazorpayWebhookEvent::where('event_id', 'evt_order_paid')->firstOrFail();
$inbox->process($event2->id);
$inbox->process($event2->id);
assertHook($event2->refresh()->status === 'processed' && WebhookOutbox::where('order_id', $order->id)->where('event', 'order.paid')->count() === 1, 'Captured plus order.paid yield a single merchant paid event');

$new = 'new-synthetic-webhook-secret';
rotateAccount($user, $sandbox->refresh(), $new);
$sandbox->refresh();
assertHook(RazorpayWebhookSignature::verify($sandbox, $body, hash_hmac('sha256', $body, $secret))
    && RazorpayWebhookSignature::verify($sandbox, $body, hash_hmac('sha256', $body, $new)), 'Previous secret honored during retry window');
rotateAccount($user, $sandbox, $new, true);
assertHook(! RazorpayWebhookSignature::verify($sandbox->refresh(), $body, hash_hmac('sha256', $body, $secret)), 'Immediate old-secret revocation works');

echo "RAZORPAY WEBHOOK REGRESSION TESTS PASSED\n";
