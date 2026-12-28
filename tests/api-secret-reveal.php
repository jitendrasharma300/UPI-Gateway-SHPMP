<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\ApiSecretRevealController;
use App\Models\User;
use App\Services\ApiSecretReveal;
use App\Services\ProfileOtpMailer;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function revealAssert(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function revealRequest(User $user, Store $session, array $data = []): Request
{
    $request = Request::create('/settings/api-secret/live/verify', 'POST', [], [], [],
        ['HTTP_ACCEPT'=>'application/json','CONTENT_TYPE'=>'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user->fresh());
    return $request;
}
function revealRejected(callable $action, string $message): void
{
    try {
        $action();
        throw new RuntimeException('Unexpected reveal acceptance: '.$message);
    } catch (ValidationException) {
        revealAssert(true, $message);
    }
}
function allowRevealResend(User $user): void
{
    DB::table('api_secret_reveal_challenges')->where('user_id', $user->id)->update(['issued_at'=>now()->subSeconds(61)]);
}
$mailer = new class extends ProfileOtpMailer {
    public string $recipient = '';
    public string $code = '';
    public string $mode = '';
    public bool $fail = false;
    public function deliverApiSecret(string $recipient, #[SensitiveParameter] string $otp, string $mode): void
    {
        $this->recipient = $recipient;
        $this->code = $otp;
        $this->mode = $mode;
        if ($this->fail) throw new RuntimeException('Synthetic delivery failure');
    }
};
app()->instance(ProfileOtpMailer::class, $mailer);
$user = User::forceCreate(['name'=>'Credential test','email'=>'secret-test@example.test','password'=>'dummy']);
$other = User::forceCreate(['name'=>'Other','email'=>'other-secret@example.test','password'=>'dummy']);
$live = $user->regenerateApiCredentials();
$sandbox = $user->regenerateSandboxApiCredentials();
$other->regenerateApiCredentials();
$session = new Store('secret-test', new ArraySessionHandler(120), str_repeat('a', 40));
$otherSession = new Store('secret-test-other', new ArraySessionHandler(120), str_repeat('b', 40));
$service = app(ApiSecretReveal::class);
$controller = app(ApiSecretRevealController::class);
$issue = fn ($mode = 'live') => $controller->issue(revealRequest($user, $session, ['email'=>'attacker@example.test']), $mode, $service)->getData(true);
$verify = fn ($id, $code, $mode = 'live', $who = null, $sessionOverride = null) => $controller->verify(
    revealRequest($who ?? $user, $sessionOverride ?? $session, ['challenge_id'=>$id, 'otp'=>$code, 'user_id'=>$other->id]),
    $mode, $service);

$challenge = $issue();
$id = $challenge['challenge_id'];
$code = $mailer->code;
$row = DB::table('api_secret_reveal_challenges')->where('user_id', $user->id)->first();
revealAssert($mailer->recipient === $user->email && $mailer->mode === 'live' && strlen($code) === 6, 'Code delivered only to registered email for Live');
revealAssert(!array_key_exists('secret', $challenge) && !array_key_exists('otp', $challenge), 'No credential returned by request endpoint');
revealAssert(strlen($row->code_digest) === 64 && $row->code_digest !== $code && !str_contains(json_encode($row), $live['secret']), 'Only OTP digest stored; no API secret in challenge');
revealRejected(fn () => $issue('sandbox'), 'Resend cooldown shared across modes');
revealRejected(fn () => $verify($id, $code, 'sandbox'), 'Cross-environment reveal rejected');
revealRejected(fn () => $verify($id, $code, 'live', $other), 'Other account rejected');
revealRejected(fn () => $verify($id, $code, 'live', $user, $otherSession), 'Other session rejected');
$wrong = $code === '000000' ? '999999' : '000000';
revealRejected(fn () => $verify($id, $wrong), 'Incorrect OTP rejected');
revealAssert((int) DB::table('api_secret_reveal_challenges')->where('user_id', $user->id)->value('attempts') === 1, 'Failed attempt counter committed');
$response = $verify($id, $code);
revealAssert($response->getData(true) === ['secret'=>$live['secret'], 'display_seconds'=>60], 'Existing Live secret returned only after verification');
revealAssert($response->headers->hasCacheControlDirective('no-store'), 'Secret response is not cacheable');
revealAssert($user->fresh()->api_key === $live['key'] && $user->fresh()->api_secret === $live['secret'], 'Reveal does not rotate Live credentials');
revealRejected(fn () => $verify($id, $code), 'OTP cannot be reused');
revealAssert(DB::table('api_secret_reveal_challenges')->where('user_id', $user->id)->value('code_digest') === null, 'Consumed digest cleared');

allowRevealResend($user);
$id = $issue('sandbox')['challenge_id']; $code = $mailer->code;
revealAssert($mailer->mode === 'sandbox', 'Sandbox OTP purpose distinct');
revealAssert($verify($id, $code, 'sandbox')->getData(true)['secret'] === $sandbox['secret'], 'Existing Sandbox secret revealed');
revealAssert($user->fresh()->sandbox_api_key === $sandbox['key'] && $user->fresh()->sandbox_api_secret === $sandbox['secret'], 'Reveal does not rotate Sandbox credentials');

allowRevealResend($user);
$id = $issue()['challenge_id']; $code = $mailer->code;
$wrong = $code === '000000' ? '999999' : '000000';
for ($i=0; $i<5; $i++) revealRejected(fn () => $verify($id, $wrong), 'Wrong code attempt rejected');
revealRejected(fn () => $verify($id, $code), 'Attempt limit enforced');

allowRevealResend($user);
$id = $issue()['challenge_id']; $code = $mailer->code;
DB::table('api_secret_reveal_challenges')->where('user_id', $user->id)->update(['expires_at'=>now()->subSecond()]);
revealRejected(fn () => $verify($id, $code), 'Expired code rejected');
allowRevealResend($user);
$id = $issue()['challenge_id']; $code = $mailer->code;
$user->fresh()->regenerateApiCredentials();
revealRejected(fn () => $verify($id, $code), 'Regenerated credentials invalidate earlier challenge');
allowRevealResend($user);
$id = $issue('sandbox')['challenge_id']; $code = $mailer->code;
$user->fresh()->revokeSandboxApiCredentials();
revealRejected(fn () => $verify($id, $code, 'sandbox'), 'Revoked credentials cannot be revealed');
allowRevealResend($user);
revealRejected(fn () => $issue('sandbox'), 'Missing Sandbox credentials cannot request a code');
$id = $issue()['challenge_id']; $code = $mailer->code;
$user->fresh()->update(['password'=>'changed-passphrase']);
revealRejected(fn () => $verify($id, $code), 'Password change invalidates code');

allowRevealResend($user);
$mailer->fail = true;
revealRejected($issue, 'Failed SMTP delivery never reports success');
revealAssert(DB::table('api_secret_reveal_challenges')->where('user_id', $user->id)->value('code_digest') === null, 'Failed delivery leaves no valid code');
revealAssert(ApiSecretReveal::pruneExpired() === 0, 'Pruner preserves cooldown marker');
allowRevealResend($user);
revealAssert(ApiSecretReveal::pruneExpired() === 1, 'Expired challenge pruned');
config(['mail.default'=>'log']);
try {
    (new ProfileOtpMailer())->deliverApiSecret('secret-test@example.test', '123456', 'live');
    throw new LogicException('Unsafe logging mailer accepted.');
} catch (RuntimeException) {
    revealAssert(true, 'Logging mailer rejected');
}
echo "API SECRET REVEAL TESTS PASSED\n";
