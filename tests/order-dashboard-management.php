<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentAccountController;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function dashboardAssert(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

function dashboardRequest(User $user, string $path, string $method = 'GET', array $data = []): Request
{
    $request = Request::create($path, $method, $data, [], [], ['HTTP_ACCEPT' => 'application/json']);
    $request->setUserResolver(fn () => $user);
    return $request;
}

function testOrder(User $user, ?PaymentAccount $account, string $ref, string $status, string $mode = Order::LIVE, array $extra = []): Order
{
    return Order::forceCreate($extra + [
        'user_id' => $user->id, 'payment_account_id' => $account?->id,
        'order_no' => $ref, 'client_order_id' => $ref, 'environment' => $mode,
        'amount' => '10.00', 'status' => $status,
        'paid_at' => $status === Order::PAID ? now() : null,
    ]);
}

$user = User::forceCreate(['name' => 'Dashboard test', 'email'=>'dashboard-test@example.test','password'=>'dummy']);
$other = User::forceCreate(['name' => 'Other test', 'email'=>'dashboard-other@example.test','password'=>'dummy']);
$account = $user->paymentAccounts()->create(['provider'=>'manual','label'=>'First','upi_id'=>'first@bank','payee_name'=>'First','is_active'=>true,'is_default'=>true]);
$second = $user->paymentAccounts()->create(['provider'=>'manual','label'=>'Second','upi_id'=>'second@bank','payee_name'=>'Second','is_active'=>true]);
$foreign = $other->paymentAccounts()->create(['provider'=>'manual','label'=>'Foreign','upi_id'=>'foreign@bank','payee_name'=>'Foreign']);
$accounts = app(PaymentAccountController::class);
$disable = dashboardRequest($user, '/accounts/'.$account->id.'/toggle', 'POST', ['is_active'=>'0']);
$accounts->toggle($disable, $account);
$accounts->toggle($disable, $account);
dashboardAssert(! $account->fresh()->is_active, 'Explicit repeated Disable is idempotent');
$enable = dashboardRequest($user, '/accounts/'.$account->id.'/toggle', 'POST', ['is_active'=>'1']);
dashboardAssert($accounts->toggle($enable, $account)->getData(true)['message'] === 'Account enabled.' && $account->fresh()->is_active, 'Enable returns committed JSON result');
$defaultRequest = dashboardRequest($user, '/accounts/'.$second->id.'/default', 'POST');
$accounts->makeDefault($defaultRequest, $second);
$accounts->makeDefault($defaultRequest, $second);
dashboardAssert(! $account->fresh()->is_default && $second->fresh()->is_default, 'Repeated Make default does not clear the sole default');
$accounts->clearDefault($defaultRequest, $second);
dashboardAssert(! $second->fresh()->is_default, 'Remove default returns committed database state');

$controller = app(OrderController::class);
$pending = testOrder($user, $account, 'ORDPending1', Order::PENDING);
$failed = testOrder($user, $account, 'ORDFailed1', Order::FAILED);
$expired = testOrder($user, $account, 'ORDExpired1', Order::EXPIRED);
$paid = testOrder($user, $account, 'ORDPaid1', Order::PAID);
$review = testOrder($user, $account, 'ORDReview1', Order::REVIEW);
$foreignOrder = testOrder($other, $foreign, 'ORDForeign1', Order::PENDING);
$sandbox = testOrder($user, null, 'TSTOrder1', Order::PENDING, Order::SANDBOX);
$wildcard = testOrder($user, $account, 'ORDLiteral1', Order::PENDING, Order::LIVE, ['client_order_id'=>'Literal%Reference']);

$price = DB::table('plan_prices')->first();
$invoice = Invoice::create([
    'merchant_user_id'=>$user->id, 'plan_id'=>$price->plan_id, 'plan_price_id'=>$price->id,
    'billing_interval'=>$price->interval, 'status'=>'unpaid', 'currency'=>'INR',
    'subtotal_minor'=>1000, 'tax_minor'=>0, 'total_minor'=>1000,
    'tax_breakdown'=>[], 'seller_snapshot'=>[], 'buyer_snapshot'=>[],
]);
$billing = testOrder($user, $account, 'ORDBilling1', Order::PENDING, Order::LIVE, ['subscription_invoice_id'=>$invoice->id]);
$log = $pending->webhookLogs()->create(['event'=>'order.pending','url'=>'https://example.test/hook','payload'=>['example'=>true],'success'=>true]);
$archive = fn (array $ids, array $more = []) => $controller->archiveSelected(dashboardRequest($user, '/orders/archive-selected', 'POST', $more + ['environment'=>Order::LIVE, 'order_ids'=>$ids]))->getData(true);
foreach ([$foreignOrder, $sandbox] as $invalid) {
    try {
        $archive([$pending->id, $invalid->id]);
        throw new RuntimeException('Unauthorized or wrong environment accepted.');
    } catch (HttpExceptionInterface $e) {
        dashboardAssert($e->getStatusCode() === 404 && $pending->fresh()->dashboard_archived_at === null, 'Foreign/wrong-mode selection rejected atomically');
    }
}

$list = fn (array $params = []) => $controller->index(dashboardRequest($user, '/orders', 'GET', $params))->getData();
$search = $list(['q'=>'Failed']);
dashboardAssert($search['orders']->total() === 1 && $search['orders']->first()->id === $failed->id && (int) $search['counts']['failed'] === 1, 'Partial search and status counts match');
dashboardAssert($list(['q'=>'%'])['orders']->total() === 1, 'Search treats literal wildcard as text');
$filtered = $list(['status'=>Order::PENDING]);
dashboardAssert(! $filtered['eligibleIds']->contains($billing->id) && ! $filtered['eligibleIds']->contains($sandbox->id), 'Billing and Sandbox IDs excluded from Live selection');

$one = $archive([$pending->id]);
dashboardAssert($one['archived'] === 1 && $pending->fresh()->status === Order::PENDING && $pending->webhookLogs()->whereKey($log->id)->exists(), 'Single archive leaves status and webhook history untouched');
$many = $archive([$failed->id, $expired->id, $paid->id, $review->id, $billing->id]);
dashboardAssert($many['archived'] === 2 && $many['skipped'] === 3, 'Bulk archive skips paid, UTR-review and billing orders');
dashboardAssert($paid->fresh()->dashboard_archived_at === null && $review->fresh()->dashboard_archived_at === null && $billing->fresh()->dashboard_archived_at === null, 'Protected records remain current');
dashboardAssert($list(['history'=>'deleted'])['orders']->total() === 3 && $list(['q'=>'ORDPending1'])['orders']->total() === 0, 'Archive history accessible while normal search excludes deleted pending order');
dashboardAssert($archive([$pending->id])['archived'] === 0, 'Repeated archive is idempotent');
$pending->forceFill(['status'=>Order::PAID,'paid_at'=>now()])->save();
dashboardAssert($list(['q'=>'ORDPending1'])['orders']->total() === 1, 'Later paid order reappears in current list');
dashboardAssert($list(['history'=>'deleted','q'=>'ORDPending1'])['orders']->total() === 1, 'Historical marker preserved after late payment');

for ($i=0; $i<25; $i++) testOrder($user, $account, 'ORDBatch'.$i, Order::PENDING);
$batch = $list(['q'=>'ORDBatch','status'=>Order::PENDING]);
dashboardAssert($batch['orders']->count() === 20 && $batch['eligibleIds']->count() === 25, 'Select all matching includes explicit IDs across pages');
$new = testOrder($user, $account, 'ORDBatchNew', Order::PENDING);
$batchResult = $archive($batch['eligibleIds']->all(), ['status'=>Order::PENDING]);
dashboardAssert($batchResult['archived'] === 25 && $new->fresh()->dashboard_archived_at === null, 'Bulk snapshot excludes orders created after selection');
dashboardAssert($archive([$sandbox->id], ['environment'=>Order::SANDBOX])['archived'] === 1, 'Sandbox orders archive independently');
echo "DASHBOARD MANAGEMENT TESTS PASSED\n";
