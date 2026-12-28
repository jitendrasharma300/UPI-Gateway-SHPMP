<?php

namespace App\Services\Verifiers;

use App\Models\Order;
use App\Models\PaymentAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class RazorpayPgVerifier implements HostedCheckout, Verifier
{
    public const API = 'https://api.razorpay.com/v1';
    public const CHECKOUT = 'https://checkout.razorpay.com/v1/checkout.js';

    public static function keyMatchesEnvironment(?string $key, ?string $environment): bool
    {
        $prefix = match ($environment) {
            'sandbox' => 'rzp_test_',
            'production' => 'rzp_live_',
            default => null,
        };

        return $prefix !== null && is_string($key)
            && preg_match('/^'.preg_quote($prefix, '/').'[A-Za-z0-9]+$/D', $key) === 1;
    }

    public static function validOrderId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^order_[A-Za-z0-9]{1,80}$/D', $id) === 1;
    }

    public static function validPaymentId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^pay_[A-Za-z0-9]{1,80}$/D', $id) === 1;
    }

    public function startCheckout(Order $order, string $returnUrl): array
    {
        $account = $this->account($order);
        $amount = $this->paise($order);

        try {
            // No automatic retries for order creation. The controller persists
            // one provider order per local order under the existing row lock.
            $response = $this->http($account)->post(self::API.'/orders', [
                'amount' => $amount,
                'currency' => 'INR',
                'receipt' => $order->order_no,
                'partial_payment' => false,
            ]);
            $data = $response->json();
        } catch (Throwable) {
            throw new RuntimeException('Razorpay order creation is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($data)
            || ! self::validOrderId($data['id'] ?? null)
            || ($data['entity'] ?? null) !== 'order'
            || ($data['receipt'] ?? null) !== $order->order_no
            || ($data['amount'] ?? null) !== $amount
            || ($data['currency'] ?? null) !== 'INR'
            || ($data['status'] ?? null) !== 'created') {
            throw new RuntimeException('Razorpay could not create this order. Check the account and credentials.');
        }

        return [
            'type' => 'razorpay',
            'url' => self::CHECKOUT,
            'provider_order_id' => $data['id'],
            'expires_at' => $order->expires_at->timestamp,
        ];
    }

    /** Only use the provider order id saved on the server, never the browser's as evidence. */
    public function matchesCheckout(Order $order): bool
    {
        $checkout = $order->provider_checkout ?? [];
        return ($checkout['provider'] ?? null) === 'razorpay_pg'
            && ($checkout['type'] ?? null) === 'razorpay'
            && ($checkout['url'] ?? null) === self::CHECKOUT
            && ($checkout['payment_account_id'] ?? null) === $order->payment_account_id
            && ($checkout['payment_environment'] ?? null) === $order->environment
            && self::validOrderId($checkout['provider_order_id'] ?? null);
    }

    public function verifySignature(Order $order, string $providerOrderId, string $paymentId, string $signature): bool
    {
        $account = $this->account($order);
        if (! $this->matchesCheckout($order) || ! self::validPaymentId($paymentId)
            || ! hash_equals($order->provider_checkout['provider_order_id'], $providerOrderId)) {
            return false;
        }

        $expected = hash_hmac('sha256', $order->provider_checkout['provider_order_id'].'|'.$paymentId, $account->credential('key_secret'));
        return hash_equals($expected, $signature);
    }

    public function check(Order $order): VerificationResult
    {
        try {
            $account = $this->account($order);
        } catch (RuntimeException) {
            return VerificationResult::pending(['error' => 'Razorpay payment account is not configured correctly']);
        }
        if (! $this->matchesCheckout($order)) {
            return VerificationResult::pending();
        }

        $providerOrderId = $order->provider_checkout['provider_order_id'];
        $amount = $this->paise($order);

        try {
            $http = $this->http($account);
            $orderResponse = $http->get(self::API.'/orders/'.$providerOrderId);
            $remote = $orderResponse->json();
            if (! $orderResponse->successful() || ! is_array($remote)
                || ($remote['id'] ?? null) !== $providerOrderId
                || ($remote['entity'] ?? null) !== 'order'
                || ($remote['receipt'] ?? null) !== $order->order_no
                || ($remote['status'] ?? null) !== 'paid'
                || ($remote['amount'] ?? null) !== $amount
                || ($remote['amount_paid'] ?? null) !== $amount
                || ($remote['amount_due'] ?? null) !== 0
                || ($remote['currency'] ?? null) !== 'INR') {
                return VerificationResult::pending();
            }

            $paymentResponse = $http->get(self::API.'/orders/'.$providerOrderId.'/payments');
            $items = $paymentResponse->json('items');
            if (! $paymentResponse->successful() || ! is_array($items)) {
                return VerificationResult::pending();
            }

            foreach ($items as $payment) {
                if (! is_array($payment) || ! self::validPaymentId($payment['id'] ?? null)
                    || ($payment['entity'] ?? null) !== 'payment'
                    || ($payment['order_id'] ?? null) !== $providerOrderId
                    || ($payment['status'] ?? null) !== 'captured'
                    || ($payment['captured'] ?? null) !== true
                    || ($payment['currency'] ?? null) !== 'INR'
                    || ($payment['amount'] ?? null) !== $amount
                    || ($payment['amount_refunded'] ?? null) !== 0) {
                    continue;
                }

                // Razorpay supplies payment creation time as a Unix timestamp,
                // not a guaranteed capture timestamp; preserve that evidence.
                $timestamp = $payment['created_at'] ?? null;
                if (! is_int($timestamp) || $timestamp <= 0) {
                    continue;
                }
                $occurredAt = VerificationResult::parseProviderTimestamp($timestamp);
                if ($occurredAt === null) {
                    continue;
                }
                $rrn = $payment['acquirer_data']['rrn'] ?? null;
                $utr = $order->environment === Order::LIVE
                    && ($payment['method'] ?? null) === 'upi'
                    && is_string($rrn) && preg_match('/^\d{12}$/D', $rrn) ? $rrn : null;

                // Deliberately omit full provider responses (card/contact/UPI data).
                return VerificationResult::fromRazorpayPg(
                    order: $order,
                    amount: $amount / 100,
                    utr: $utr,
                    txnId: $payment['id'],
                    raw: [
                        'provider_order_id' => $providerOrderId,
                        'payment_id' => $payment['id'],
                        'status' => 'captured',
                        'amount' => $amount,
                        'currency' => 'INR',
                        'created_at' => $timestamp,
                    ],
                    occurredAt: $occurredAt,
                );
            }
        } catch (Throwable) {
            // Never log authentication headers, secrets or full provider responses.
            return VerificationResult::pending(['error' => 'Razorpay status request unavailable']);
        }

        return VerificationResult::pending();
    }

    private function account(Order $order): PaymentAccount
    {
        $account = $order->paymentAccount;
        if (! $account) {
            throw new RuntimeException('A Razorpay payment account is required.');
        }
        $account->assertLiveProviderOrder($order, 'razorpay_pg');
        if (! self::keyMatchesEnvironment($account->credential('key_id'), $account->credential('environment'))
            || ! $account->credential('key_secret')) {
            throw new RuntimeException('Razorpay credentials do not match the payment environment.');
        }
        return $account;
    }

    private function http(PaymentAccount $account): PendingRequest
    {
        // Both Test and Live use the same official endpoints; keys select mode.
        return Http::withBasicAuth($account->credential('key_id'), $account->credential('key_secret'))
            ->acceptJson()->asJson()->connectTimeout(5)->timeout(15)
            ->withOptions(['allow_redirects' => false]);
    }

    private function paise(Order $order): int
    {
        return (int) round((float) $order->amount * 100);
    }
}
