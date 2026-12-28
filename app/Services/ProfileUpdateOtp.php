<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class ProfileUpdateOtp
{
    private const TABLE = 'profile_update_challenges';
    private const MAX_ATTEMPTS = 5;
    private const TTL_MINUTES = 5;
    private const RESEND_SECONDS = 60;

    public function __construct(private ProfileOtpMailer $mailer) {}

    /** Issue a code only to the signed-in account's saved email. */
    public function issue(Request $request, array $profile): array
    {
        $id = bin2hex(random_bytes(16));
        $code = sprintf('%06d', random_int(0, 999999));
        $session = $this->digest('session', $request->session()->getId());
        $owner = $request->user()->getKey();
        $email = DB::transaction(function () use ($owner, $profile, $id, $code, $session) {
            $user = User::whereKey($owner)->lockForUpdate()->firstOrFail();
            abort_unless($user->is_active, 403);
            if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['profile_otp' => 'Your account email is invalid. Contact support.']);
            }
            $old = DB::table(self::TABLE)->where('user_id', $owner)->lockForUpdate()->first();
            if ($old && Carbon::parse($old->issued_at)->addSeconds(self::RESEND_SECONDS)->isFuture()) {
                throw ValidationException::withMessages(['profile_otp' => 'Please wait 60 seconds between code requests.']);
            }
            $now = now();
            DB::table(self::TABLE)->updateOrInsert(['user_id' => $owner], [
                'challenge_id' => $id,
                'session_digest' => $session,
                'identity_digest' => $this->identity($user),
                'code_digest' => $this->digest('code:'.$id, $code),
                'pending_profile' => Crypt::encryptString(json_encode($profile, JSON_THROW_ON_ERROR)),
                'attempts' => 0, 'issued_at' => $now, 'sent_at' => null,
                'expires_at' => $now->copy()->addMinutes(self::TTL_MINUTES),
            ]);

            return $user->email;
        }, 3);

        // Never hold a database transaction open for a remote SMTP connection.
        try {
            $this->mailer->deliver($email, $code);
        } catch (Throwable $e) {
            $this->invalidate($owner, $id);
            // SMTP exceptions and traces may contain the email or code. Never
            // report the exception text, message body, or raw OTP.
            Log::warning('profile_otp_delivery_failed', ['user_id' => $owner, 'error_class' => get_class($e)]);
            throw ValidationException::withMessages(['profile_otp' => 'Could not send the verification email. Check your mail configuration and try again after 60 seconds.']);
        }
        $sent = DB::table(self::TABLE)->where('user_id', $owner)->where('challenge_id', $id)
            ->whereNotNull('code_digest')->where('expires_at', '>', now())
            ->update(['sent_at' => now()]);
        if ($sent !== 1) {
            throw ValidationException::withMessages(['profile_otp' => 'The code is no longer active. Request a new code.']);
        }
        Log::info('profile_otp_requested', ['user_id' => $owner]);

        return ['challenge_id' => $id, 'expires_in' => self::TTL_MINUTES * 60];
    }

    /** Retrieve own, currently pending details for a page reload; no OTP data is returned. */
    public function pending(Request $request): ?array
    {
        $user = $request->user();
        $row = DB::table(self::TABLE)->where('user_id', $user->getKey())->first();
        if (! $this->matches($request, $user, $row) || ! $this->usable($row)) {
            return null;
        }

        return [
            'challenge_id' => $row->challenge_id,
            'profile' => $this->decryptProfile($row->pending_profile),
        ];
    }

    /** Verify, commit the exact encrypted proposal, and consume the code atomically. */
    public function verify(Request $request, string $id, #[SensitiveParameter] string $code): User
    {
        $owner = $request->user()->getKey();
        $result = DB::transaction(function () use ($request, $owner, $id, $code) {
            $user = User::whereKey($owner)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('user_id', $owner)->lockForUpdate()->first();
            if (! $row || ! hash_equals($row->challenge_id, $id)
                || ! $this->matches($request, $user, $row) || ! $this->usable($row)) {
                return ['error' => 'This code is expired, used or not valid for this session. Request a new code.'];
            }
            if (! hash_equals($row->code_digest, $this->digest('code:'.$id, $code))) {
                $attempts = (int) $row->attempts + 1;
                DB::table(self::TABLE)->where('user_id', $owner)->where('challenge_id', $id)->update(['attempts' => $attempts]);
                if ($attempts >= self::MAX_ATTEMPTS) {
                    $this->invalidate($owner, $id);
                    return ['error' => 'Too many incorrect codes. Request a new one.'];
                }

                // Return, not throw, so the failed-attempt counter commits.
                return ['error' => 'Incorrect verification code. '.(self::MAX_ATTEMPTS - $attempts).' attempt(s) remaining.'];
            }
            $profile = $this->decryptProfile($row->pending_profile);
            if (! $user->fill($profile)->save()) {
                throw new RuntimeException('Profile could not be saved.');
            }
            $this->invalidate($owner, $id);

            return ['user' => $user];
        }, 3);
        if (isset($result['error'])) {
            Log::notice('profile_otp_verification_rejected', ['user_id' => $owner]);
            throw ValidationException::withMessages(['otp' => $result['error']]);
        }
        Log::info('profile_otp_verified_and_saved', ['user_id' => $owner]);

        return $result['user'];
    }

    public function cancel(Request $request, string $id): void
    {
        $session = $this->digest('session', $request->session()->getId());
        $owner = $request->user()->getKey();
        DB::transaction(function () use ($owner, $id, $session) {
            User::whereKey($owner)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('user_id', $owner)->lockForUpdate()->first();
            if ($row && hash_equals($row->challenge_id, $id) && hash_equals($row->session_digest, $session)) {
                $this->invalidate($owner, $id);
            }
        }, 3);
    }

    public static function pruneExpired(): int
    {
        return DB::table(self::TABLE)->where('expires_at', '<=', now())
            ->where('issued_at', '<=', now()->subSeconds(self::RESEND_SECONDS))->delete();
    }

    private function invalidate(int $owner, string $id): void
    {
        // Keep only the cooldown marker; discard pending data and code digest.
        DB::table(self::TABLE)->where('user_id', $owner)->where('challenge_id', $id)->update([
            'code_digest' => null, 'pending_profile' => null,
            'sent_at' => null, 'expires_at' => now(),
        ]);
    }

    private function matches(Request $request, User $user, ?object $row): bool
    {
        return $row !== null && $user->is_active
            && hash_equals($row->session_digest, $this->digest('session', $request->session()->getId()))
            && hash_equals($row->identity_digest, $this->identity($user));
    }

    private function usable(?object $row): bool
    {
        return $row !== null && $row->sent_at !== null && $row->code_digest !== null
            && $row->pending_profile !== null && (int) $row->attempts < self::MAX_ATTEMPTS
            && Carbon::parse($row->expires_at)->isFuture();
    }

    private function identity(User $user): string
    {
        // Password reset, email change or an intervening edit invalidates a
        // pending proposal. Never store a raw password hash in the challenge.
        return $this->digest('identity', json_encode([
            $user->getKey(), $user->email, $user->getAuthPassword(), $user->name, $user->business_name, $user->phone,
        ], JSON_THROW_ON_ERROR));
    }

    private function digest(string $scope, #[SensitiveParameter] string $value): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The application encryption key is not configured.');
        }
        return hash_hmac('sha256', "profile-update-otp\0".$scope."\0".$value, $key);
    }

    private function decryptProfile(string $encrypted): array
    {
        $profile = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
        // Only these fields may be written, even if other inputs were supplied.
        if (! is_array($profile) || array_keys($profile) !== ['name', 'business_name', 'phone']
            || ! is_string($profile['name']) || ! is_string($profile['business_name'])
            || ! is_string($profile['phone']) || ! preg_match('/^[+]91[0-9]{10}$/D', $profile['phone'])) {
            throw new RuntimeException('Invalid pending profile data.');
        }

        return $profile;
    }
}
