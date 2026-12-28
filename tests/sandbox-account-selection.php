<?php
if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\Api\AccountApiController;
use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

function selectionAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function selectionRequest(User $user, string $mode, array $data = []): Request
{
    $r = Request::create('/orders', 'POST', $data, [], [], ['HTTP_ACCEPT'=>'application/json']);
    $r->setUserResolver(fn () => $user);
    $r->attributes->set('payment_environment', $mode);
    return $r;
}
function selectionAccount(User $user, string $label, string $mode, string $provider='razorpay_pg', bool $active=true)
{
    return $user->paymentAccounts()->create([
        'label'=>$label, 'provider'=>$provider, 'payee_name'=>'Test merchant',
        'credentials'=>['environment'=>$mode, 'key_id'=>($mode==='sandbox'?'rzp_test_':'rzp_live_').'SyntheticCheck', 'key_secret'=>'synthetic-not-real'],
        'is_active'=>$active,
    ]);
}
$user=User::forceCreate(['name'=>'Selection test','email'=>'selection@example.test','password'=>'dummy']);
$other=User::forceCreate(['name'=>'Other test','email'=>'other-selection@example.test','password'=>'dummy']);
$target=selectionAccount($user,'SHOP-SANDBOX-AISOLUTION','sandbox');
$live=selectionAccount($user,'Live','production');
$qr=selectionAccount($user,'QR','sandbox','razorpay_upi_pg');
$off=selectionAccount($user,'Disabled','sandbox','razorpay_pg',false);
$archived=selectionAccount($user,'Archived','sandbox');
$archived->forceFill(['archived_at'=>now(),'is_active'=>false])->save();
$foreign=selectionAccount($other,'Foreign','sandbox');
$api=app(AccountApiController::class);
$test=$api->index(selectionRequest($user,Order::SANDBOX))->getData(true);
$ids=array_column($test['data'],'id');
selectionAssert(in_array($target->id,$ids,true) && in_array($qr->id,$ids,true) && in_array($off->id,$ids,true),'Sandbox metadata includes owned test accounts');
selectionAssert(!in_array($live->id,$ids,true) && !in_array($archived->id,$ids,true) && !in_array($foreign->id,$ids,true),'Live, foreign and archived accounts excluded from Sandbox');
selectionAssert(!str_contains(json_encode($test),'synthetic-not-real'),'Credentials not exposed');
$liveData=$api->index(selectionRequest($user,Order::LIVE))->getData(true);
selectionAssert(array_column($liveData['data'],'id')===[$live->id],'Live API excludes Sandbox accounts');
selectionAssert(OrderController::preferredSandboxAccount(collect([$target,$live,$qr,$off]))===$target->id,'Only active Standard Checkout Sandbox account selected');
$second=selectionAccount($user,'Another test Standard','sandbox');
selectionAssert(OrderController::preferredSandboxAccount(collect([$target,$second]))===null,'Multiple Standard Checkout accounts require explicit choice');
$target->is_default=true;
selectionAssert(OrderController::preferredSandboxAccount(collect([$target,$second]))===$target->id,'Explicit default preferred');
$orders=app(OrderService::class);
$hosted=$orders->create($user,['amount'=>'1.00','payment_account_id'=>$target->id,'client_order_id'=>'trial_synthetic'],Order::SANDBOX)->toApiArray();
selectionAssert($hosted['payment_account_id']===$target->id && $hosted['provider']==='razorpay_pg' && str_contains($hosted['payment_url'],'/pay/TST') && !str_contains($hosted['payment_url'],'/sandbox/pay/'),'Hosted order includes exact provider and account');
$simulator=$orders->create($user,['amount'=>'1.00','client_order_id'=>'sim_synthetic'],Order::SANDBOX)->toApiArray();
selectionAssert($simulator['provider']===null && $simulator['payment_account_id']===null && str_contains($simulator['payment_url'],'/sandbox/pay/'),'Simulator remains distinct');
try {
    app(OrderController::class)->store(selectionRequest($user,Order::SANDBOX,['environment'=>'sandbox','amount'=>'1.00']));
    throw new RuntimeException('Missing account was accepted.');
} catch (ValidationException $e) {
    selectionAssert(isset($e->errors()['payment_account_id']),'Dashboard missing account cannot silently select simulator');
}
