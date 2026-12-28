<?php

if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
require __DIR__.'/smoke.php';

use App\Http\Controllers\SettingsController;
use App\Models\User;
use App\Services\ProfileOtpMailer;
use App\Services\ProfileUpdateOtp;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function otpAssert(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function otpRequest(User $user, Store $session, array $data): Request
{
    $request = Request::create('/settings/profile', 'POST', $data, [], [], ['HTTP_ACCEPT'=>'application/json']);
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user->fresh());
    return $request;
}
function rejected(callable $action, string $message): void
{
    try {
        $action();
        throw new RuntimeException('Unexpected OTP acceptance: '.$message);
    } catch (ValidationException) {
        otpAssert(true, $message);
    }
}
function allowResend(User $user): void
{
    // Simulate time passing without waiting or contacting a mail provider.
    DB::table('profile_update_challenges')->where('user_id',$user->id)->update(['issued_at'=>now()->subSeconds(61)]);
}

$mailer = new class extends ProfileOtpMailer {
    public string $recipient = '';
    public string $code = '';
    public bool $fail = false;
    public function deliver(string $recipient, #[SensitiveParameter] string $otp): void
    {
        $this->recipient = $recipient;
        $this->code = $otp;
        if ($this->fail) throw new RuntimeException('Synthetic transport failure');
    }
};
app()->instance(ProfileOtpMailer::class, $mailer);
$user = User::forceCreate(['name'=>'Original','business_name'=>'Original shop','phone'=>'+919999999999','email'=>'profile@example.test','password'=>'dummy']);
$other = User::forceCreate(['name'=>'Other','email'=>'other-profile@example.test','password'=>'dummy']);
$session = new Store('profile-test',new ArraySessionHandler(120),str_repeat('a',40));
$otherSession = new Store('profile-test-other',new ArraySessionHandler(120),str_repeat('b',40));
$controller = app(SettingsController::class);
$service = app(ProfileUpdateOtp::class);
$proposal = ['name'=>'New name','business_name'=>'New shop','phone'=>'9876543210','email'=>'attacker@example.test'];
$issue = fn () => $controller->updateProfile(otpRequest($user,$session,$proposal))->getData(true);
$verify = fn ($id,$code,$sessionOverride=null,$who=null) => $controller->verifyProfileOtp(otpRequest($who ?? $user,$sessionOverride ?? $session,[
    'challenge_id'=>$id,'otp'=>$code,'name'=>'Unverified override','email'=>'attacker@example.test'
]))->getData(true);

$challenge = $issue();
$id = $challenge['challenge_id'];
$code = $mailer->code;
$row = DB::table('profile_update_challenges')->where('user_id',$user->id)->first();
otpAssert($mailer->recipient === 'profile@example.test' && strlen($code) === 6, 'Code sent only to registered email');
otpAssert($user->fresh()->name === 'Original' && ! isset($challenge['otp']), 'Issuing OTP does not save data or return the code');
otpAssert(strlen($row->code_digest) === 64 && $row->code_digest !== $code && ! str_contains($row->pending_profile,'New shop'), 'Digest and encrypted proposal stored');
otpAssert($service->pending(otpRequest($user,$session,[]))['challenge_id'] === $id, 'Pending state available after same-session refresh');
rejected($issue,'Resend cooldown enforced');
rejected(fn () => $verify($id,$code,$otherSession), 'Different browser session rejected');
rejected(fn () => $verify($id,$code,$session,$other), 'Different user rejected');
$wrong = $code === '000000' ? '999999' : '000000';
rejected(fn () => $verify($id,$wrong), 'Incorrect OTP rejected');
otpAssert((int) DB::table('profile_update_challenges')->where('user_id',$user->id)->value('attempts') === 1,'Failed attempt committed');
$result = $verify($id,$code);
otpAssert($result['profile']['name'] === 'New name' && $user->fresh()->phone === '+919876543210' && $user->fresh()->email === 'profile@example.test','Only the original authorized proposal committed');
rejected(fn () => $verify($id,$code), 'OTP cannot be reused');
otpAssert(DB::table('profile_update_challenges')->where('user_id',$user->id)->value('code_digest') === null,'Consumed code digest cleared');

allowResend($user);
$challenge = $issue(); $id = $challenge['challenge_id']; $code = $mailer->code;
$wrong = $code === '000000' ? '999999' : '000000';
for ($i=0; $i<5; $i++) rejected(fn () => $verify($id,$wrong),'Incorrect attempt '.($i+1).' rejected');
rejected(fn () => $verify($id,$code),'Correct code rejected after attempt limit');
allowResend($user);
$challenge = $issue(); $id = $challenge['challenge_id']; $code = $mailer->code;
DB::table('profile_update_challenges')->where('user_id',$user->id)->update(['expires_at'=>now()->subSecond()]);
rejected(fn () => $verify($id,$code),'Expired OTP rejected');

allowResend($user);
$first = $issue(); $oldCode = $mailer->code;
allowResend($user);
$second = $issue();
rejected(fn () => $verify($first['challenge_id'],$oldCode),'New challenge invalidates previous code');
$secondCode = $mailer->code;
$controller->cancelProfileOtp(otpRequest($user,$session,['challenge_id'=>$second['challenge_id']]));
rejected(fn () => $verify($second['challenge_id'],$secondCode),'Cancelled code rejected');

allowResend($user);
$third = $issue(); $thirdCode = $mailer->code;
$user->fresh()->update(['password'=>'changed-password']);
rejected(fn () => $verify($third['challenge_id'],$thirdCode),'Password change invalidates pending challenge');

allowResend($user);
$mailer->fail = true;
rejected($issue,'Failed email never reports success');
otpAssert($service->pending(otpRequest($user,$session,[])) === null,'Failed delivery leaves no active code');

config(['mail.default'=>'log']);
try {
    (new ProfileOtpMailer())->deliver('profile@example.test','123456');
    throw new LogicException('Logging transport accepted.');
} catch (RuntimeException) {
    otpAssert(true,'OTP cannot be sent to a logging mailer');
}
echo "PROFILE EMAIL OTP TESTS PASSED\n";
