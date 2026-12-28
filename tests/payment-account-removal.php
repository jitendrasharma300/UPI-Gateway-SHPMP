<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\Api\AccountApiController;
use App\Http\Controllers\BankSetupController;
use App\Http\Controllers\PaymentAccountController;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\RazorpayWebhookEvent;
use App\Models\User;
use App\Policies\PaymentAccountPolicy;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function assertRemoval(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function removalRequest(User $user): Request
{
    $request = Request::create('/accounts', 'DELETE');
    $request->setUserResolver(fn () => $user);
    return $request;
}

function bankAccount(User $user, string $label): PaymentAccount
{
    return $user->paymentAccounts()->create([
        'label' => $label, 'provider' => 'manual', 'upi_id' => 'test@bank', 'payee_name' => 'Test merchant',
        'credentials' => ['mode' => 'upi_merchant', 'bank' => 'Test bank', 'mcc' => '1234'],
        'is_active' => false, 'is_default' => false,
    ]);
}

/** Synthetic data in isolated SQLite only, never imported into a real database. */
function sampleOrder(User $user, PaymentAccount $account, string $reference, string $status): Order
{
    return Order::forceCreate([
        'user_id' => $user->id, 'payment_account_id' => $account->id,
        'order_no' => $reference, 'client_order_id' => $reference, 'environment' => Order::LIVE,
        'status' => $status, 'amount' => '10.00',
        'paid_at' => $status === Order::PAID ? now() : null,
    ]);
}

$user = User::forceCreate(['name'=>'Removal Test', 'email'=>'removal@example.test', 'password'=>'dummy']);
$other = User::forceCreate(['name'=>'Other merchant', 'email'=>'other-removal@example.test', 'password'=>'dummy']);
$controller = app(PaymentAccountController::class);
$request = removalRequest($user);
$unused = bankAccount($user, 'Unused direct bank account');
$controller->destroy($request, $unused);
assertRemoval($unused->fresh()->isArchived(), 'Even unused accounts are archived, never physically deleted');

$used = bankAccount($user, 'Used direct bank account');
$paid = sampleOrder($user, $used, 'ORDHistorical', Order::PAID);

try {
    $controller->destroy(removalRequest($other), $used);
    throw new RuntimeException('Ownership bypass.');
} catch (HttpExceptionInterface $e) {
    assertRemoval($e->getStatusCode() === 404, 'Other merchant cannot delete account');
}

$controller->destroy($request, $used);
$archived = PaymentAccount::findOrFail($used->id);
assertRemoval($archived->isArchived() && ! $archived->is_active && ! $archived->is_default, 'Used account archived and disabled');
assertRemoval($user->paymentAccounts()->whereKey($used->id)->doesntExist(), 'Archived account hidden from operational listings');
assertRemoval($paid->fresh()->paymentAccount->id === $used->id && $paid->fresh()->status === Order::PAID, 'Historical payment and account relationship retained');
assertRemoval($archived->isMerchantUpi() && $archived->credential('bank') === 'Test bank', 'Historical banking details preserved');
assertRemoval(! app(PaymentAccountPolicy::class)->update($user, $archived), 'Archived account cannot be modified through management routes');
try {
    $controller->toggle($request, $archived);
    throw new RuntimeException('Archived account could be re-enabled.');
} catch (HttpExceptionInterface $e) {
    assertRemoval($e->getStatusCode() === 404, 'Archived account cannot be enabled directly');
}
try {
    app(BankSetupController::class)->edit($request, $archived);
    throw new RuntimeException('Archived banking draft can be edited.');
} catch (HttpExceptionInterface $e) {
    assertRemoval($e->getStatusCode() === 404, 'Archived account bank setup inaccessible');
}

// Each provider has the same deletion guard. Both flags must be false.
foreach (array_keys(PaymentAccount::PROVIDERS) as $provider) {
    $account = $user->paymentAccounts()->create([
        'provider'=>$provider, 'label'=>'Original '.$provider, 'payee_name'=>'Test merchant',
        'upi_id'=>'test@bank', 'is_active'=>true, 'is_default'=>false,
        'credentials'=>['environment'=>'production', 'key_id'=>'rzp_live_Synthetic', 'key_secret'=>'synthetic-key', 'razorpay_webhook_secret'=>'synthetic-webhook-secret'],
    ]);
    $rename = Request::create('/accounts/'.$account->id.'/label', 'POST', ['label'=>'  Renamed '.$provider.'  ']);
    $rename->setUserResolver(fn () => $user);
    $before = $account->getRawOriginal('credentials');
    $controller->updateLabel($rename, $account);
    $account->refresh();
    assertRemoval($account->label === 'Renamed '.$provider && $account->getRawOriginal('credentials') === $before
        && $account->provider === $provider && $account->is_active && ! $account->is_default,
        $provider.' label edit does not change credentials or flags');
    $badLabel = Request::create('/accounts/'.$account->id.'/label', 'POST', ['label'=>'   ']);
    $badLabel->setUserResolver(fn () => $user);
    try {
        $controller->updateLabel($badLabel, $account);
        throw new RuntimeException('Empty label accepted.');
    } catch (ValidationException $e) {
        assertRemoval(isset($e->errors()['label']), $provider.' rejects empty label');
    }
    try {
        $controller->destroy($request, $account);
        throw new RuntimeException('Enabled account removed.');
    } catch (ValidationException $e) {
        assertRemoval(isset($e->errors()['account']) && ! $account->fresh()->isArchived(), $provider.' active non-default account protected');
    }
    $controller->makeDefault($request, $account);
    $controller->toggle($request, $account);
    $account->refresh();
    try {
        $controller->destroy($request, $account);
        throw new RuntimeException('Default account removed.');
    } catch (ValidationException $e) {
        assertRemoval(isset($e->errors()['account']) && ! $account->fresh()->isArchived(), $provider.' disabled default account protected');
    }
    $controller->clearDefault($request, $account);
    $account->refresh();
    assertRemoval(! $account->is_active && ! $account->is_default, $provider.' can be disabled and unset as default');
    $pendingOrder = sampleOrder($user, $account, 'ORD'.$provider.'Open', Order::PENDING);
    $paidOrder = sampleOrder($user, $account, 'ORD'.$provider.'Paid', Order::PAID);
    $event = null;
    if ($account->isRazorpay()) {
        $event = RazorpayWebhookEvent::create([
            'payment_account_id'=>$account->id, 'environment'=>Order::LIVE, 'event_id'=>'evt_test_'.$provider,
            'event_id_hash'=>hash('sha256', 'evt_'.$provider), 'body_hash'=>hash('sha256', 'body_'.$provider),
            'event_type'=>'payment.captured', 'provider_order_id'=>'order_Synthetic', 'provider_payment_id'=>'pay_Synthetic',
            'amount_minor'=>1000, 'currency'=>'INR', 'status'=>'processed', 'available_at'=>now(), 'dispatch_after'=>now(),
        ]);
    }
    $controller->destroy($request, $account);
    assertRemoval($account->fresh()->isArchived() && $account->fresh()->getRawOriginal('credentials') === $before,
        $provider.' archived with original credentials');
    assertRemoval($pendingOrder->fresh()->status === Order::PENDING && $paidOrder->fresh()->status === Order::PAID
        && $paidOrder->fresh()->paymentAccount->id === $account->id, $provider.' retains pending and paid order history');
    if ($event) {
        assertRemoval($event->fresh()->payment_account_id === $account->id && $event->fresh()->status === 'processed',
            $provider.' retains incoming event history');
    }
}
$pending = bankAccount($user, 'Account with open payment');
$order = sampleOrder($user, $pending, 'ORDOpenReference', Order::PENDING);
$review = sampleOrder($user, $pending, 'ORDReviewReference', Order::REVIEW);
$review->forceFill(['customer_utr' => '123456789012', 'utr_attempts' => 1])->save();
$retireRequest = Request::create('/accounts/'.$pending->id, 'DELETE', ['operation'=>'retire', 'recreate'=>'1']);
$retireRequest->setUserResolver(fn () => $user);
$redirect = $controller->destroy($retireRequest, $pending);
$retired = $pending->fresh();
assertRemoval($retired->isArchived() && ! $retired->is_active && ! $retired->is_default, 'Direct bank with open ordinary orders archived');
assertRemoval($order->fresh()->isPending() && $order->fresh()->paymentAccount->id === $retired->id
    && $order->fresh()->acceptsCustomerUtr(), 'Old pending link keeps original account and manual UTR eligibility');
assertRemoval($review->fresh()->status === Order::REVIEW && $review->fresh()->customer_utr === '123456789012', 'Open review and submitted UTR retained');
assertRemoval(str_contains($redirect->getTargetUrl(), '/accounts/create?provider=upi_merchant'), 'Delete and recreate opens a fresh merchant setup');
assertRemoval($user->paymentAccounts()->whereKey($retired->id)->doesntExist(), 'Archived account excluded from new order selection');
$otherAccount = bankAccount($other, 'Other merchant archived account');
$controller->destroy(removalRequest($other), $otherAccount);
$result = app(AccountApiController::class)->index($request)->getData(true);
assertRemoval($result['data'] === [], 'API excludes all archived accounts');
$viewData = $controller->index($request)->getData();
assertRemoval($viewData['accounts']->isEmpty(), 'Operational list excludes archived accounts');
$history = $viewData['archivedAccounts'];
assertRemoval($history->total() === count(PaymentAccount::PROVIDERS) + 3
    && $history->contains('id', $pending->id) && ! $history->contains('id', $otherAccount->id), 'History lists only current merchant archived accounts');
assertRemoval((int) $history->firstWhere('id', $pending->id)->open_orders_count === 2, 'History includes outstanding orders and reviews');

$create = Request::create('/accounts', 'POST', [
    'label'=>'Recreated direct bank account', 'payee_name'=>'Test merchant', 'provider'=>'upi_merchant',
    'upi_id'=>'test@bank', 'acquirer_name'=>'Test bank', 'merchant_mcc'=>'1234',
]);
$create->setUserResolver(fn () => $user);
$controller->store($create);
$replacement = $user->paymentAccounts()->where('label', 'Recreated direct bank account')->firstOrFail();
assertRemoval($replacement->id !== $retired->id && $replacement->isMerchantUpi() && ! isset($replacement->credentials['bank_setup']), 'Replacement has new ID, fresh bank setup and old orders are not reassigned');
assertRemoval($order->fresh()->paymentAccount->id === $retired->id, 'Recreation does not reassign previous orders');

// A forged retire operation cannot bypass the provider or billing safeguards.
$standard = $user->paymentAccounts()->create([
    'provider'=>'manual', 'label'=>'Other manual account', 'payee_name'=>'Test merchant', 'upi_id'=>'other@bank', 'is_active'=>false,
]);
sampleOrder($user, $standard, 'ORDOtherManual', Order::PENDING);
try {
    $controller->destroy($retireRequest, $standard);
    throw new RuntimeException('Non-merchant recreate permitted.');
} catch (HttpExceptionInterface $e) {
    assertRemoval($e->getStatusCode() === 404 && ! $standard->fresh()->isArchived(), 'Direct bank recreate action cannot be used on other providers');
}

$billing = bankAccount($user, 'Bank receiving an unsettled invoice');
$price = \Illuminate\Support\Facades\DB::table('plan_prices')->first();
\App\Models\Invoice::create([
    'merchant_user_id'=>$other->id, 'plan_id'=>$price->plan_id, 'plan_price_id'=>$price->id,
    'billing_interval'=>$price->interval, 'status'=>'unpaid', 'currency'=>'INR',
    'subtotal_minor'=>1000, 'tax_minor'=>0, 'total_minor'=>1000,
    'tax_breakdown'=>[], 'seller_snapshot'=>[], 'buyer_snapshot'=>[],
    'manual_upi_account_id'=>$billing->id, 'manual_upi_payee'=>['upi_id'=>$billing->upi_id, 'name'=>$billing->payee_name],
]);
try {
    $controller->destroy($retireRequest, $billing);
    throw new RuntimeException('Unsettled invoice guard bypassed.');
} catch (ValidationException $e) {
    assertRemoval(isset($e->errors()['account']) && ! $billing->fresh()->isArchived(), 'Retirement cannot strand an unsettled billing invoice');
}

echo "PAYMENT ACCOUNT LABEL, REMOVAL AND HISTORY TESTS PASSED\n";
