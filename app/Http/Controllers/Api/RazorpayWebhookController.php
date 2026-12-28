<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\RazorpayWebhookEvent;
use App\Services\RazorpayWebhookInbox;
use App\Services\Verifiers\RazorpayPgVerifier;
use App\Services\Verifiers\RazorpayUpiPgVerifier;
use App\Support\RazorpayWebhookSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use JsonException;

final class RazorpayWebhookController extends Controller
{
    public function receive(Request $request, string $environment, int $accountId, RazorpayWebhookInbox $inbox)
    {
        abort_unless(in_array($environment, [Order::SANDBOX, Order::LIVE], true), 404);
        $account = PaymentAccount::whereKey($accountId)->whereIn('provider', PaymentAccount::RAZORPAY_PROVIDERS)->firstOrFail();
        // Disabled accounts can still receive events for previously created
        // orders. The route, stored key mode and account must all match.
        abort_unless($account->paymentEnvironment() === $environment, 404);

        $body = $request->getContent();
        abort_if(strlen($body) > 262144, 413);
        abort_unless(RazorpayWebhookSignature::verify($account, $body, $request->header('X-Razorpay-Signature')), 401, 'Invalid webhook signature.');

        $eventId = $request->header('X-Razorpay-Event-Id');
        abort_unless(is_string($eventId) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $eventId), 400, 'Invalid webhook event ID.');

        try {
            $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400, 'Invalid webhook JSON.');
        }
        abort_unless(is_array($event) && ($event['entity'] ?? null) === 'event' && is_string($event['event'] ?? null), 400);

        $type = $event['event'];
        $isQr = $account->provider === RazorpayUpiPgVerifier::PROVIDER;
        $handled = $isQr ? ['qr_code.credited'] : ['payment.captured', 'order.paid', 'payment.authorized', 'payment.failed'];
        if (! in_array($type, $handled, true)) {
            return response()->noContent(); // Validly signed, but not a subscribed/handled event.
        }
        $payment = data_get($event, 'payload.payment.entity');
        abort_unless(is_array($payment)
            && ($payment['entity'] ?? null) === 'payment'
            && RazorpayPgVerifier::validPaymentId($payment['id'] ?? null)
            && is_int($payment['amount'] ?? null) && $payment['amount'] > 0
            && is_string($payment['currency'] ?? null), 400, 'Invalid payment payload.');
        if ($payment['currency'] !== 'INR') {
            return response()->noContent(); // This app collects INR only.
        }

        $qrId = null;
        $providerOrderId = $payment['order_id'] ?? null;
        if ($isQr) {
            $qr = data_get($event, 'payload.qr_code.entity');
            abort_unless(is_array($qr) && ($qr['entity'] ?? null) === 'qr_code'
                && RazorpayUpiPgVerifier::validQrId($qr['id'] ?? null), 400, 'Invalid QR payload.');
            // Other merchant QRs are not our fixed-amount single-use QR orders.
            if (($qr['type'] ?? null) !== 'upi_qr' || ($qr['usage'] ?? null) !== 'single_use'
                || ($qr['fixed_amount'] ?? null) !== true || ($qr['payment_amount'] ?? null) !== $payment['amount']) {
                return response()->noContent();
            }
            abort_unless(($payment['method'] ?? null) === 'upi', 400);
            $qrId = $qr['id'];
        } elseif ($providerOrderId === null) {
            return response()->noContent();
        }
        if ($providerOrderId !== null) {
            abort_unless(RazorpayPgVerifier::validOrderId($providerOrderId), 400, 'Invalid provider order ID.');
        }

        if ($isQr || in_array($type, ['payment.captured', 'order.paid'], true)) {
            abort_unless(($payment['status'] ?? null) === 'captured' && ($payment['captured'] ?? null) === true, 400);
        }
        if ($type === 'order.paid') {
            $remoteOrder = data_get($event, 'payload.order.entity');
            abort_unless(is_array($remoteOrder)
                && ($remoteOrder['id'] ?? null) === $payment['order_id']
                && ($remoteOrder['entity'] ?? null) === 'order'
                && ($remoteOrder['status'] ?? null) === 'paid'
                && ($remoteOrder['currency'] ?? null) === 'INR', 400, 'Invalid paid order payload.');
            // This gateway creates full-payment orders only. A provider account
            // used by another application may also receive partial payments.
            if (($remoteOrder['amount_paid'] ?? null) !== $payment['amount']
                || ($remoteOrder['amount'] ?? null) !== $payment['amount']) {
                return response()->noContent();
            }
        }

        $identity = [
            'payment_account_id' => $account->id,
            'environment' => $environment,
            'event_id_hash' => hash('sha256', $eventId),
        ];
        $bodyHash = hash('sha256', $body);
        try {
            // Store only minimal references and a raw-body hash, never full
            // payment payloads, card data, email, phone, VPA or signatures.
            $saved = RazorpayWebhookEvent::create($identity + [
                'event_id' => $eventId,
                'body_hash' => $bodyHash,
                'event_type' => $type,
                'provider_order_id' => $providerOrderId,
                'provider_qr_id' => $qrId,
                'provider_payment_id' => $payment['id'],
                'amount_minor' => $payment['amount'],
                'currency' => 'INR',
                'status' => 'pending',
                'available_at' => now(),
                'dispatch_after' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            $sameId = RazorpayWebhookEvent::where($identity)->first();
            if ($sameId) {
                abort_unless(hash_equals($sameId->body_hash, $bodyHash), 409, 'Event ID already used.');
                return response()->json(['accepted' => true, 'duplicate' => true], 200);
            }
            $sameBody = RazorpayWebhookEvent::where('payment_account_id', $account->id)
                ->where('environment', $environment)->where('body_hash', $bodyHash)->exists();
            if ($sameBody) {
                return response()->json(['accepted' => true, 'duplicate' => true], 200);
            }
            throw $e; // Do not acknowledge an event that was not persisted.
        }

        // With the existing database queue the fast path is a local insert,
        // not a provider API call. If publication fails, the scheduler
        // retries from the durable inbox. Other drivers are dispatched only
        // by the scheduler to avoid blocking Razorpay's five-second window.
        $inbox->dispatchFromRequest($saved->id);

        return response()->json(['accepted' => true], 202);
    }
}
