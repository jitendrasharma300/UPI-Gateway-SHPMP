<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\PaymentAccountController;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Support\RazorpayWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function assertSecretSetting(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function secretOperation(User $user, PaymentAccount $account, array $data): array
{
    $request = Request::create('/accounts/'.$account->id.'/razorpay-webhook', 'POST', $data, [], [], ['HTTP_ACCEPT'=>'application/json']);
    $request->setUserResolver(fn () => $user);
    $response = app(PaymentAccountController::class)->updateRazorpayWebhook($request, $account);
    assertSecretSetting($response->getStatusCode() === 200
        && $response->headers->hasCacheControlDirective('no-store'), 'Authenticated operation returns no-store JSON');
    return $response->getData(true);
}

function createSecretTestAccount(User $user, string $mode): PaymentAccount
{
    return $user->paymentAccounts()->create([
        'provider'=>'razorpay_pg', 'label'=>'Synthetic '.$mode, 'payee_name'=>'Test merchant', 'is_active'=>true,
        'credentials'=>[
            'environment'=>$mode, 'key_id'=>($mode === 'production' ? 'rzp_live_' : 'rzp_test_').'SyntheticKey',
            'key_secret'=>'synthetic-api-secret-not-real',
        ],
    ]);
}

$user = User::forceCreate(['name'=>'Secret test', 'email'=>'generated-hook@example.test', 'password'=>'dummy']);
$other = User::forceCreate(['name'=>'Other merchant', 'email'=>'other-generated-hook@example.test', 'password'=>'dummy']);
$live = createSecretTestAccount($user, 'production');
$sandbox = createSecretTestAccount($user, 'sandbox');
assertSecretSetting($live->credential('razorpay_webhook_secret') === null, 'Initial account has no signing secret');

// Both mode entry points remain visible even without a configured Live account.
$overview = view('partials.razorpay-webhook-modes', ['accounts'=>collect([$sandbox])])->render();
assertSecretSetting(str_contains($overview, 'Sandbox webhook setup')
    && str_contains($overview, 'Live webhook setup')
    && str_contains($overview, 'No valid Live Razorpay account is configured')
    && str_contains($overview, 'environment=production'), 'Live setup and create shortcut visible with only a Sandbox account');
$overview = view('partials.razorpay-webhook-modes', ['accounts'=>collect([$live, $sandbox])])->render();
assertSecretSetting(str_contains($overview, '#razorpay-webhook-'.$live->id)
    && str_contains($overview, '#razorpay-webhook-'.$sandbox->id), 'Both accounts have their own webhook setup link');
foreach (['live'=>$live, 'sandbox'=>$sandbox] as $mode => $testAccount) {
    $html = view('partials.razorpay-incoming-webhook', ['account'=>$testAccount, 'errors'=>new ViewErrorBag])->render();
    assertSecretSetting(str_contains($html, '/api/webhooks/razorpay/'.$mode.'/'.$testAccount->id),
        'Correct incoming URL rendered for '.$mode.' mode and actual account ID');
}


try {
    secretOperation($other, $live, ['operation'=>'generate']);
    throw new RuntimeException('Other merchant could generate secret.');
} catch (HttpExceptionInterface $e) {
    assertSecretSetting($e->getStatusCode() === 404, 'Account ownership enforced');
}

$result = secretOperation($user, $live, ['operation'=>'generate']);
$generated = $result['generated_secret'];
assertSecretSetting($result['account_id'] === $live->id && $result['configured'] === true
    && preg_match('/^[a-f0-9]{64}$/D', $generated) === 1, 'Generated 32 random bytes as hex for correct account');
assertSecretSetting($live->fresh()->credential('razorpay_webhook_secret') === $generated, 'Generated secret persisted');
assertSecretSetting(! str_contains($live->fresh()->getRawOriginal('credentials'), $generated), 'Encrypted credentials do not contain plaintext');
assertSecretSetting($sandbox->fresh()->credential('razorpay_webhook_secret') === null, 'Sandbox account remains unchanged');

$body = '{"entity":"event","event":"diagnostic.ping"}';
assertSecretSetting(RazorpayWebhookSignature::verify($live->fresh(), $body, hash_hmac('sha256', $body, $generated)), 'Generated secret verifies signatures');

$reloaded = view('partials.razorpay-incoming-webhook', ['account'=>$live->fresh(), 'errors'=>new ViewErrorBag])->render();
assertSecretSetting(str_contains($reloaded, 'Secret saved') && ! str_contains($reloaded, $generated), 'Reload shows saved status without revealing secret');

$manual = 'synthetic-webhook-manual-secret';
$manualResult = secretOperation($user, $live->fresh(), ['razorpay_webhook_secret'=>$manual]);
assertSecretSetting(! isset($manualResult['generated_secret']) && ! str_contains(json_encode($manualResult), $manual), 'Manual save never echoes secret');
assertSecretSetting($live->fresh()->credential('razorpay_webhook_secret') === $manual, 'Manual operation remains backward compatible');
assertSecretSetting(RazorpayWebhookSignature::verify($live->fresh(), $body, hash_hmac('sha256', $body, $generated)), 'Old secret retained for retry window');

try {
    secretOperation($user, $live->fresh(), ['operation'=>'generate']);
    throw new RuntimeException('Additional rotation accepted inside retry window.');
} catch (ValidationException $e) {
    assertSecretSetting(isset($e->errors()['razorpay_webhook_secret']), 'Unexpired previous secret blocks another normal rotation');
}
assertSecretSetting($live->fresh()->credential('razorpay_webhook_secret') === $manual, 'Blocked rotation preserves current secret');

$revoked = secretOperation($user, $live->fresh(), ['operation'=>'generate', 'revoke_previous'=>'1'])['generated_secret'];
assertSecretSetting($live->fresh()->credential('razorpay_webhook_secret') === $revoked
    && $live->fresh()->credential('razorpay_webhook_previous_secret') === null, 'Explicit immediate revocation followed by generation');
assertSecretSetting(! RazorpayWebhookSignature::verify($live->fresh(), $body, hash_hmac('sha256', $body, $manual)), 'Revoked secret rejected');
assertSecretSetting(! RazorpayWebhookSignature::verify($live->fresh(), $body, hash_hmac('sha256', $body, $generated)), 'Older revoked secret rejected');
assertSecretSetting($sandbox->fresh()->credential('razorpay_webhook_secret') === null, 'Other mode still not configured');
