<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class ApiSecretReveal
{
    private const TABLE = 'api_secret_reveal_challenges';
    private const TTL_SECONDS = 300;
    private const RESEND_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;
    public const DISPLAY_SECONDS = 60;

    public function __construct(private ProfileOtpMailer $mailer) {}

    public function issue(Request $request, string $mode): array
    {
        [$keyColumn, $secretColumn] = $this->columns($mode);
        $owner = (int) $request->user()->getKey();
        $id = bin2hex(random_bytes(16));
        $otp = sprintf('%06d', random_int(0, 999999));
        $session = $this->digest('session', $request->session()->getId());

        $email = DB::transaction(function () use ($owner, $mode, $keyColumn, $secretColumn, $id, $otp, $session) {
            $user = User::whereKey($owner)->lockForUpdate()->firstOrFail();
            abort_unless($user->is_active, 403);
            if (! $this->hasCredentials($user, $keyColumn, $secretColumn)) {
                throw ValidationException::withMessages(['reveal' => 'Generate credentials for this mode first.']);
            }
            if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['reveal' => 'Your registered email is invalid. Contact support.']);
            }
            $old = DB::table(self::TABLE)->where('user_id', $owner)->lockForUpdate()->first();
            if ($old && Carbon::parse($old->issued_at)->addSeconds(self::RESEND_SECONDS)->isFuture()) {
                throw ValidationException::withMessages(['reveal' => 'Please wait 60 seconds between verification code requests.']);
            }
            $now = now();
            DB::table(self::TABLE)->updateOrInsert(['user_id' => $owner], [
                'challenge_id' => $id,
                'environment' => $mode,
                'session_digest' => $session,
                'identity_digest' => $this->identity($user, $mode, $keyColumn, $secretColumn),
                'code_digest' => $this->digest('code:'.$id, $otp),
                'attempts' => 0,
                'issued_at' => $now,
                'sent_at' => null,
                'expires_at' => $now->copy()->addSeconds(self::TTL_SECONDS),
            ]);
            return $user->email;
        }, 3);

        try {
            $this->mailer->deliverApiSecret($email, $otp, $mode);
        } catch (Throwable $e) {
            $this->invalidate($owner, $id);
            Log::warning('api_secret_reveal_delivery_failed', ['user_id' => $owner, 'mode' => $mode, 'error_class' => get_class($e)]);
            throw ValidationException::withMessages(['reveal' => 'Could not send the verification email. Check the SMTP configuration and retry after 60 seconds.']);
        }

        $sent = DB::table(self::TABLE)->where('user_id', $owner)->where('challenge_id', $id)
            ->whereNotNull('code_digest')->where('expires_at', '>', now())->update(['sent_at' => now()]);
        if ($sent !== 1) {
            throw ValidationException::withMessages(['reveal' => 'The code is no longer active. Request a new code.']);
        }
        Log::info('api_secret_reveal_requested', ['user_id' => $owner, 'mode' => $mode]);
        return ['challenge_id' => $id, 'expires_in' => self::TTL_SECONDS];
    }

    public function verify(Request $request, string $mode, string $id, #[SensitiveParameter] string $otp): string
    {
        [$keyColumn, $secretColumn] = $this->columns($mode);
        $owner = (int) $request->user()->getKey();
        $session = $this->digest('session', $request->session()->getId());
        $result = DB::transaction(function () use ($owner, $mode, $keyColumn, $secretColumn, $id, $otp, $session) {
            $user = User::whereKey($owner)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('user_id', $owner)->lockForUpdate()->first();
            if (! $row || ! $user->is_active || $row->environment !== $mode
                || ! hash_equals($row->challenge_id, $id) || ! hash_equals($row->session_digest, $session)
                || ! $this->hasCredentials($user, $keyColumn, $secretColumn)
                || ! hash_equals($row->identity_digest, $this->identity($user, $mode, $keyColumn, $secretColumn))
                || $row->sent_at === null || $row->code_digest === null
                || (int) $row->attempts >= self::MAX_ATTEMPTS || ! Carbon::parse($row->expires_at)->isFuture()) {
                return ['error' => 'The code is expired, used, or not valid for this session or credential. Request a new code.'];
            }
            if (! hash_equals($row->code_digest, $this->digest('code:'.$id, $otp))) {
                $attempts = (int) $row->attempts + 1;
                DB::table(self::TABLE)->where('user_id', $owner)->where('challenge_id', $id)->update(['attempts' => $attempts]);
                if ($attempts >= self::MAX_ATTEMPTS) {
                    $this->invalidate($owner, $id);
                    return ['error' => 'Too many incorrect codes. Request a new code.'];
                }
                return ['error' => 'Incorrect verification code. '.(self::MAX_ATTEMPTS - $attempts).' attempt(s) remaining.'];
            }

            // Consume the challenge under the lock before returning the secret.
            // The existing credential is never modified or persisted in the challenge.
            $this->invalidate($owner, $id);
            try {
                $secret = $user->getAttribute($secretColumn);
                if (! is_string($secret) || $secret === '') {
                    return ['error' => 'This secret is unavailable. Generate credentials first.'];
                }
            } catch (Throwable $e) {
                Log::warning('api_secret_reveal_decrypt_failed', ['user_id' => $owner, 'mode' => $mode, 'error_class' => get_class($e)]);
                return ['error' => 'The stored secret could not be decrypted. Contact support.'];
            }
            return ['secret' => $secret];
        }, 3);

        if (isset($result['error'])) {
            Log::notice('api_secret_reveal_rejected', ['user_id' => $owner, 'mode' => $mode]);
            throw ValidationException::withMessages(['otp' => $result['error']]);
        }
        Log::info('api_secret_revealed', ['user_id' => $owner, 'mode' => $mode]);
        return $result['secret'];
    }

    public static function pruneExpired(): int
    {
        return DB::table(self::TABLE)->where('expires_at', '<=', now())
            ->where('issued_at', '<=', now()->subSeconds(self::RESEND_SECONDS))->delete();
    }

    private function columns(string $mode): array
    {
        return match ($mode) {
            'live' => ['api_key', 'api_secret'],
            'sandbox' => ['sandbox_api_key', 'sandbox_api_secret'],
            default => throw ValidationException::withMessages(['reveal' => 'Invalid credential mode.']),
        };
    }

    private function hasCredentials(User $user, string $keyColumn, string $secretColumn): bool
    {
        return is_string($user->getRawOriginal($keyColumn)) && $user->getRawOriginal($keyColumn) !== ''
            && is_string($user->getRawOriginal($secretColumn)) && $user->getRawOriginal($secretColumn) !== '';
    }

    private function invalidate(int $owner, string $id): void
    {
        DB::table(self::TABLE)->where('user_id', $owner)->where('challenge_id', $id)
            ->update(['code_digest' => null, 'sent_at' => null, 'expires_at' => now()]);
    }

    private function identity(User $user, string $mode, string $keyColumn, string $secretColumn): string
    {
        // Binding the encrypted credential version invalidates a challenge on
        // regeneration/revocation, password change, email change or mode change.
        return $this->digest('identity', json_encode([
            $user->getKey(), $user->email, $user->getAuthPassword(), $mode,
            $user->getRawOriginal($keyColumn), $user->getRawOriginal($secretColumn),
        ], JSON_THROW_ON_ERROR));
    }

    private function digest(string $scope, #[SensitiveParameter] string $value): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The application encryption key is not configured.');
        }
        return hash_hmac('sha256', "api-secret-reveal-otp\0".$scope."\0".$value, $key);
    }
}
