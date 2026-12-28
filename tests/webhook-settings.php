<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\SettingsController;
use App\Models\User;
use App\Support\SafeUrl;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

function assertSetting(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function saveSetting(User $user, string $method, array $data = []): array
{
    $request = Request::create('/settings', 'POST', $data, [], [], [
        'HTTP_ACCEPT' => 'application/json',
    ]);
    $request->setUserResolver(fn () => $user);
    $response = app(SettingsController::class)->$method($request);
    assertSetting($response->getStatusCode() === 200, "$method returns JSON success");
    return $response->getData(true);
}

function invalidSetting(User $user, string $method, string $field, array $data): void
{
    try {
        saveSetting($user, $method, $data);
        throw new RuntimeException("Expected $field validation failure.");
    } catch (ValidationException $e) {
        assertSetting(isset($e->errors()[$field]), "$method reports error on $field");
    }
}

// An injected DNS resolver ensures no real network requests or secrets are used.
app()->instance(SafeUrl::class, new SafeUrl(resolver: fn (string $host) =>
    str_ends_with($host, '.internal') ? ['192.168.1.7'] : ['93.184.216.34']));

$user = User::forceCreate([
    'name' => 'Settings Test', 'email' => 'settings-test@example.test', 'password' => 'dummy',
    'api_secret' => 'synthetic-live-api-secret',
    'sandbox_api_secret' => 'synthetic-sandbox-api-secret',
]);
$other = User::forceCreate(['name'=>'Other Merchant', 'email'=>'settings-other@example.test', 'password'=>'dummy']);
$live = 'https://merchant.example.com/webhook/live';
$sandbox = 'https://merchant.example.com/webhook/sandbox';

$liveResult = saveSetting($user, 'updateWebhook', ['webhook_url' => $live]);
$sandboxResult = saveSetting($user, 'updateSandboxWebhook', ['sandbox_webhook_url' => $sandbox]);
assertSetting($liveResult['endpoint'] === $live && $sandboxResult['endpoint'] === $sandbox, 'JSON returns verified endpoint');
assertSetting($user->fresh()->webhook_url === $live && $user->fresh()->sandbox_webhook_url === $sandbox, 'Both endpoints persist on reload');
assertSetting($other->fresh()->webhook_url === null, 'Another merchant remains unchanged');
invalidSetting($user, 'updateSandboxWebhook', 'sandbox_webhook_url', ['sandbox_webhook_url' => 'https://merchant.internal/hook']);
// Incoming provider routes are not valid outgoing callback destinations.
foreach ([
    ['updateSandboxWebhook', 'sandbox_webhook_url', 'https://gateway.internal/api/webhooks/razorpay/sandbox/3'],
    ['updateWebhook', 'webhook_url', 'https://gateway.example.com/api/webhooks/razorpay/live/4'],
] as [$method, $field, $incoming]) {
    try {
        saveSetting($user, $method, [$field => $incoming]);
        throw new RuntimeException('Expected incoming webhook validation failure.');
    } catch (ValidationException $e) {
        assertSetting(str_contains($e->errors()[$field][0] ?? '', 'Razorpay incoming webhook URL'),
            'Misplaced incoming webhook gets setup guidance instead of a DNS error');
    }
}

invalidSetting($user, 'updateWebhook', 'webhook_url', ['webhook_url' => $sandbox]);
invalidSetting($user, 'updateSandboxWebhook', 'sandbox_webhook_url', ['sandbox_webhook_url' => $live.'/']);
invalidSetting($user, 'updateSandboxWebhook', 'sandbox_webhook_url', []);
assertSetting($user->fresh()->sandbox_webhook_url === $sandbox && $user->fresh()->webhook_url === $live, 'Rejected and omitted inputs preserve saved URLs');

$liveSecret = 'synthetic-live-webhook-secret';
$sandboxSecret = 'synthetic-sandbox-webhook-secret';
$liveResult = saveSetting($user, 'updateWebhookSecret', ['webhook_secret' => $liveSecret]);
$sandboxResult = saveSetting($user, 'updateSandboxWebhookSecret', ['sandbox_webhook_secret' => $sandboxSecret]);
assertSetting($liveResult['configured'] && $sandboxResult['configured'], 'Both dedicated secrets configured');
assertSetting(! isset($liveResult['generated_secret']) && ! isset($sandboxResult['generated_secret']), 'Manual secrets are not echoed');
$fresh = $user->fresh();
assertSetting($fresh->getLiveWebhookSigningSecret() === $liveSecret && $fresh->getSandboxWebhookSigningSecret() === $sandboxSecret, 'Secrets persist and are used for signing');
assertSetting(! str_contains($fresh->getRawOriginal('webhook_secret'), $liveSecret)
    && ! str_contains($fresh->getRawOriginal('sandbox_webhook_secret'), $sandboxSecret), 'Secrets encrypted in database');
assertSetting(! array_key_exists('webhook_secret', $fresh->toArray())
    && ! array_key_exists('sandbox_webhook_secret', $fresh->toArray()), 'Secrets hidden from model serialization');
invalidSetting($user, 'updateSandboxWebhookSecret', 'sandbox_webhook_secret', ['sandbox_webhook_secret' => $liveSecret]);
invalidSetting($user, 'updateWebhookSecret', 'webhook_secret', ['webhook_secret' => $user->api_secret]);
invalidSetting($user, 'updateSandboxWebhookSecret', 'sandbox_webhook_secret', ['sandbox_webhook_secret' => 'short']);
assertSetting($user->fresh()->getSandboxWebhookSigningSecret() === $sandboxSecret, 'Invalid replacement leaves saved secret unchanged');

$generated = saveSetting($user, 'regenerateSandboxWebhookSecret');
assertSetting($generated['configured'] && $generated['generated_secret'] !== $sandboxSecret, 'Generation returns new secret once');
assertSetting($user->fresh()->getSandboxWebhookSigningSecret() === $generated['generated_secret'], 'Generated secret is persisted');
assertSetting($user->fresh()->getLiveWebhookSigningSecret() === $liveSecret, 'Rotating Sandbox does not change Live');
$html = view('partials.webhook-settings', ['sandbox' => true, 'user' => $user->fresh(), 'errors' => new ViewErrorBag])->render();
assertSetting(str_contains($html, $sandbox) && str_contains($html, 'Signing secret saved (encrypted).'), 'Reload displays saved URL and secret status');
assertSetting(! str_contains($html, $generated['generated_secret']) && ! str_contains($html, $liveSecret), 'Reload never exposes a saved signing secret');

$removed = saveSetting($user, 'updateSandboxWebhook', ['sandbox_webhook_url' => null]);
assertSetting($removed['endpoint'] === null && $user->fresh()->sandbox_webhook_url === null, 'Explicit blank URL disables only Sandbox notifications');
assertSetting($user->fresh()->webhook_url === $live, 'Live endpoint remains unchanged');
