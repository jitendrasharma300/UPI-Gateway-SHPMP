<?php

namespace App\Services\Verifiers;

use App\Models\Order;
use App\Models\PaymentAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class RazorpayUpiPgVerifier implements HostedCheckout, Verifier
{
    public const PROVIDER = 'razorpay_upi_pg';
    public const API = RazorpayPgVerifier::API.'/payments/qr_codes';
    public const TYPE = 'razorpay_upi_qr';

    public static function validQrId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^qr_[A-Za-z0-9]{1,80}$/D', $id) === 1;
    }

    public static function imageUrl(mixed $url): ?string
    {
        // Razorpay documents rzp.io image links (including historical HTTP
        // examples). Require HTTPS at display time and only provider hosts.
        if (! is_string($url) || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) || ! ($host === 'rzp.io' || $host === 'razorpay.com' || str_ends_with($host, '.razorpay.com'))) {
            return null;
        }
        return preg_replace('~^http://~i', 'https://', $url);
    }

    public function startCheckout(Order $order, string $returnUrl): array
    {
        $account = $this->account($order);
        $amount = $this->paise($order);
        $deadline = min($order->expires_at->timestamp, now()->timestamp + 7200);
        // Allow processing/network delay over Razorpay's two-minute minimum.
        if ($deadline < now()->timestamp + 150) {
            throw new RuntimeException('Too little time remains to generate a QR. Create a new payment order.');
        }

        try {
            $response = $this->http($account)->post(self::API, [
                'type' => 'upi_qr',
                'name' => $order->order_no,
                'usage' => 'single_use',
                'fixed_amount' => true,
                'payment_amount' => $amount,
                'description' => 'Payment for '.$order->order_no,
                'close_by' => $deadline,
                'notes' => ['gateway_order_no' => $order->order_no],
            ]);
            $data = $response->json();
        } catch (Throwable) {
            throw new RuntimeException('RazorPay QR creation is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($data)
            || ! self::validQrId($data['id'] ?? null)
            || ! $this->matchesRemoteQr($data, $order)
            || ($data['status'] ?? null) !== 'active'
            || ! is_int($data['created_at'] ?? null) || $data['created_at'] <= 0
            || ! is_int($data['close_by'] ?? null) || $data['close_by'] <= now()->timestamp
            || $data['close_by'] > $deadline
            || ! ($url = self::imageUrl($data['image_url'] ?? null))) {
            throw new RuntimeException('Razorpay could not create this QR. Check QR API activation and credentials.');
        }

        return [
            'type' => self::TYPE,
            'url' => $url,
            'provider_qr_id' => $data['id'],
            'qr_created_at' => $data['created_at'],
            'expires_at' => $data['close_by'],
        ];
    }

    public function matchesCheckout(Order $order): bool
    {
        $checkout = $order->provider_checkout ?? [];
        return ($checkout['provider'] ?? null) === self::PROVIDER
            && ($checkout['type'] ?? null) === self::TYPE
            && ($checkout['payment_account_id'] ?? null) === $order->payment_account_id
            && ($checkout['payment_environment'] ?? null) === $order->environment
            && self::validQrId($checkout['provider_qr_id'] ?? null)
            && self::imageUrl($checkout['url'] ?? null) === ($checkout['url'] ?? false)
            && is_int($checkout['qr_created_at'] ?? null)
            && is_int($checkout['expires_at'] ?? null)
            && $checkout['qr_created_at'] < $checkout['expires_at'];
    }

    public function check(Order $order): VerificationResult
    {
        try {
            $account = $this->account($order);
            if (! $this->matchesCheckout($order)) {
                return VerificationResult::pending();
            }
            $checkout = $order->provider_checkout;
            $qrId = $checkout['provider_qr_id'];
            $amount = $this->paise($order);
            $http = $this->http($account);
            // Confirm the QR is issued for this local order, then independently
            // retrieve payments on this exact QR (not a merchant-wide search).
            $remoteResponse = $http->get(self::API.'/'.$qrId);
            $remote = $remoteResponse->json();
            if (! $remoteResponse->successful() || ! is_array($remote)
                || ($remote['id'] ?? null) !== $qrId
                || ! $this->matchesRemoteQr($remote, $order)
                || ($remote['created_at'] ?? null) !== $checkout['qr_created_at']
                || ($remote['close_by'] ?? null) !== $checkout['expires_at']
                || ($remote['payments_count_received'] ?? null) !== 1
                || ($remote['payments_amount_received'] ?? null) !== $amount) {
                return VerificationResult::pending();
            }

            $response = $http->get(self::API.'/'.$qrId.'/payments');
            $items = $response->json('items');
            if (! $response->successful() || ! is_array($items)) {
                return VerificationResult::pending();
            }
            foreach ($items as $payment) {
                if (! is_array($payment) || ! RazorpayPgVerifier::validPaymentId($payment['id'] ?? null)
                    || ($payment['entity'] ?? null) !== 'payment'
                    || ($payment['method'] ?? null) !== 'upi'
                    || ($payment['status'] ?? null) !== 'captured'
                    || ($payment['captured'] ?? null) !== true
                    || ($payment['currency'] ?? null) !== 'INR'
                    || ($payment['amount'] ?? null) !== $amount
                    || ($payment['amount_refunded'] ?? null) !== 0) {
                    continue;
                }
                $timestamp = $payment['created_at'] ?? null;
                if (! is_int($timestamp) || $timestamp < $checkout['qr_created_at']
                    || $timestamp > $checkout['expires_at']) {
                    continue;
                }
                $occurredAt = VerificationResult::parseProviderTimestamp($timestamp);
                if ($occurredAt === null) {
                    continue;
                }
                $rrn = $payment['acquirer_data']['rrn'] ?? null;
                $utr = $order->environment === Order::LIVE && is_string($rrn)
                    && preg_match('/^\d{12}$/D', $rrn) ? $rrn : null;
                return VerificationResult::fromRazorpayUpiPg(
                    order: $order,
                    amount: $amount / 100,
                    utr: $utr,
                    txnId: $payment['id'],
                    raw: [
                        'provider_qr_id' => $qrId, 'payment_id' => $payment['id'],
                        'status' => 'captured', 'amount' => $amount, 'currency' => 'INR',
                        'created_at' => $timestamp,
                    ],
                    occurredAt: $occurredAt,
                );
            }
        } catch (Throwable) {
            return VerificationResult::pending(['error' => 'RazorPay QR status request unavailable']);
        }
        return VerificationResult::pending();
    }

    private function matchesRemoteQr(array $qr, Order $order): bool
    {
        return ($qr['entity'] ?? null) === 'qr_code'
            && ($qr['type'] ?? null) === 'upi_qr'
            && ($qr['usage'] ?? null) === 'single_use'
            && ($qr['fixed_amount'] ?? null) === true
            && ($qr['payment_amount'] ?? null) === $this->paise($order)
            && ($qr['notes']['gateway_order_no'] ?? null) === $order->order_no;
    }

    private function account(Order $order): PaymentAccount
    {
        $account = $order->paymentAccount;
        if (! $account) {
            throw new RuntimeException('A RazorPay QR payment account is required.');
        }
        $account->assertLiveProviderOrder($order, self::PROVIDER);
        return $account;
    }

    private function http(PaymentAccount $account): PendingRequest
    {
        return Http::withBasicAuth($account->credential('key_id'), $account->credential('key_secret'))
            ->acceptJson()->asJson()->connectTimeout(5)->timeout(15)
            ->withOptions(['allow_redirects' => false]);
    }

    private function paise(Order $order): int
    {
        return (int) round((float) $order->amount * 100);
    }
}
