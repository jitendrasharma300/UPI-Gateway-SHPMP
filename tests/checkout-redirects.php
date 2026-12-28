<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\Api\OrderApiController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\SettingsController;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Support\CheckoutReturnUrl;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

function assertRedirect(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function redirectRequest(User $user, array $data, string $environment = Order::SANDBOX): Request
{
    $request = Request::create('/settings/redirect-domains', 'POST', $data, [], [], ['HTTP_ACCEPT' => 'application/json']);
    $request->setUserResolver(fn () => $user);
    $request->attributes->set('payment_environment', $environment);
    return $request;
}

$user = User::forceCreate(['name' => 'Redirect Test', 'email' => 'redirect@example.test', 'password' => 'dummy']);
$other = User::forceCreate(['name' => 'Other Merchant', 'email' => 'other-return@example.test', 'password' => 'dummy']);
$settings = app(SettingsController::class);
$api = app(OrderApiController::class);
$live = 'https://shop.example.com/paid';
$sandbox = 'https://sandbox.example.com/paid?source=checkout&status=old#receipt';
$account = $user->paymentAccounts()->create([
    'provider' => 'razorpay_pg', 'label' => 'Test Razorpay', 'payee_name' => 'Test merchant',
    'credentials' => ['environment' => 'sandbox', 'key_id' => 'rzp_test_SyntheticReturn', 'key_secret' => 'synthetic-key-not-real'],
    'is_active' => true,
]);
$oldOrder = app(OrderService::class)->create($user, ['amount' => '10.00', 'payment_account_id' => $account->id], Order::SANDBOX);
$response = $settings->updateRedirectDomains(redirectRequest($user, [
    'redirect_domains' => "shop.example.com\nsandbox.example.com",
    'default_redirect_url' => $live, 'sandbox_default_redirect_url' => $sandbox,
]));
assertRedirect($response->getStatusCode() === 200, 'Settings save returns success');
assertRedirect($user->fresh()->defaultReturnUrl(Order::LIVE) === $live, 'Live default saved');
assertRedirect($user->fresh()->defaultReturnUrl(Order::SANDBOX) === $sandbox, 'Sandbox default saved independently');
assertRedirect($oldOrder->fresh()->redirect_url === null, 'Old order is not modified retroactively');
assertRedirect($other->fresh()->defaultReturnUrl(Order::SANDBOX) === null, 'Other merchant untouched');

$fields = ['amount' => '10.00', 'payment_account_id' => $account->id, 'client_order_id' => 'return_default'];
$api->store(redirectRequest($user->fresh(), $fields));
$order = $user->orders()->where('client_order_id', 'return_default')->firstOrFail();
assertRedirect($order->redirect_url === $sandbox, 'API order stores default if redirect_url omitted');
assertRedirect(CheckoutReturnUrl::forOrder($order) === null, 'Pending order cannot return as paid');
$order->status = Order::PAID; // In-memory only; no actual payment or database status modification.
$url = CheckoutReturnUrl::forOrder($order);
assertRedirect(is_string($url) && str_starts_with($url, 'https://sandbox.example.com/paid?source=checkout&')
    && str_contains($url, 'order_id='.$order->order_no)
    && str_contains($url, 'client_order_id=return_default')
    && str_ends_with($url, '&status=paid#receipt') && substr_count($url, 'status=') === 1,
    'Verified paid return preserves query and fragment without duplicate status');

$fields['client_order_id'] = 'return_disabled';
$fields['redirect_url'] = null;
$api->store(redirectRequest($user->fresh(), $fields));
assertRedirect($user->orders()->where('client_order_id', 'return_disabled')->firstOrFail()->redirect_url === null, 'Explicit null opts out');
$override = 'https://sandbox.example.com/other';
$fields['client_order_id'] = 'return_override';
$fields['redirect_url'] = $override;
$api->store(redirectRequest($user->fresh(), $fields));
assertRedirect($user->orders()->where('client_order_id', 'return_override')->firstOrFail()->redirect_url === $override, 'Explicit URL overrides default');

app(OrderController::class)->store(redirectRequest($user->fresh(), [
    'amount' => '11.00', 'environment' => 'sandbox', 'payment_account_id' => $account->id,
    'redirect_url' => $override, 'note' => 'dashboard-return-test',
]));
assertRedirect($user->orders()->where('note', 'dashboard-return-test')->firstOrFail()->redirect_url === $override, 'Dashboard payment link persists its selected URL');

foreach (['http://shop.example.com/paid', 'https://shop.example.com.evil.example.net/',
    'https://user:pass@shop.example.com/', 'https://evil.example.net/'] as $invalid) {
    assertRedirect(! $user->fresh()->isRedirectUrlAllowed($invalid), 'Unsafe or unapproved destination rejected');
}
assertRedirect($user->fresh()->isRedirectUrlAllowed('https://test.shop.example.com/ok'), 'Allowed subdomain remains supported');

try {
    $settings->updateRedirectDomains(redirectRequest($user, [
        'redirect_domains' => 'shop.example.com',
        'default_redirect_url' => $live,
        'sandbox_default_redirect_url' => 'https://evil.example.net/',
    ]));
    throw new RuntimeException('Unapproved default accepted.');
} catch (ValidationException $e) {
    assertRedirect(isset($e->errors()['sandbox_default_redirect_url']), 'Invalid default rejected with field-specific error');
}
assertRedirect($user->fresh()->defaultReturnUrl(Order::SANDBOX) === $sandbox, 'Invalid settings do not overwrite saved values');

$fields['client_order_id'] = 'return_bad';
$fields['redirect_url'] = 'https://evil.example.net/';
try {
    $api->store(redirectRequest($user->fresh(), $fields));
    throw new RuntimeException('Unapproved API destination accepted.');
} catch (ValidationException $e) {
    assertRedirect(isset($e->errors()['redirect_url']), 'Unapproved order destination is rejected');
}
$settings->updateRedirectDomains(redirectRequest($user, [
    'redirect_domains' => 'shop.example.com', 'default_redirect_url' => $live, 'sandbox_default_redirect_url' => null,
]));
$order->setRelation('user', $user->fresh());
assertRedirect(CheckoutReturnUrl::forOrder($order) === null, 'Removing allowed host blocks existing order return');
assertRedirect($user->fresh()->defaultReturnUrl(Order::SANDBOX) === null, 'Clearing Sandbox default does not change Live');
assertRedirect($user->fresh()->defaultReturnUrl(Order::LIVE) === $live, 'Live default remains intact');
