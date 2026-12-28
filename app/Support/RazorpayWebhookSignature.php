<?php

namespace App\Support;

use App\Models\PaymentAccount;

final class RazorpayWebhookSignature
{
    public const SECRET_RULE = 'regex:/^[\x21-\x7E]{16,200}$/D';
    public const ROTATION_GRACE_SECONDS = 86400;

    public static function verify(PaymentAccount $account, string $body, ?string $signature): bool
    {
        $secret = $account->credential('razorpay_webhook_secret');
        if (! $account->isRazorpay() || ! $secret || ! $signature
            || ! preg_match('/^[a-fA-F0-9]{64}$/D', $signature)) {
            return false;
        }

        $signature = strtolower($signature);
        // Razorpay signs the exact raw bytes, not a timestamp-prefixed or
        // JSON-reencoded body. Never use the outgoing gateway signing helper.
        if (hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
            return true;
        }

        $previous = $account->credential('razorpay_webhook_previous_secret');
        $expires = $account->credential('razorpay_webhook_previous_until');
        return $previous !== null && $previous !== '' && ctype_digit((string) $expires)
            && (int) $expires >= now()->timestamp
            && hash_equals(hash_hmac('sha256', $body, $previous), $signature);
    }
}
