<?php

namespace App\Services;

use App\Jobs\ProcessRazorpayWebhook;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\RazorpayWebhookEvent;
use App\Services\Verifiers\RazorpayUpiPgVerifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RazorpayWebhookInbox
{
    private const CLAIM_SECONDS = 120;
    private const PUBLICATION_SECONDS = 600;
    private const MAX_ATTEMPTS = 16;

    public function __construct(private readonly OrderService $orders) {}

    public function dispatchFromRequest(int $id): void
    {
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'database') {
            return;
        }
        try {
            $this->dispatchOne($id);
        } catch (Throwable) {
            // Incoming event has already committed. Keep it recoverable
            // regardless of transient queue/claim errors.
            Log::warning('Razorpay inbox fast publication unavailable', ['inbox_id' => $id]);
        }
    }

    public function dispatchDue(): int
    {
        $ids = RazorpayWebhookEvent::readyForDispatch()->orderBy('dispatch_after')->orderBy('id')->limit(100)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            try {
                if ($this->dispatchOne($id)) {
                    $count++;
                }
            } catch (Throwable) {
                Log::warning('Razorpay inbox publication unavailable', ['inbox_id' => $id]);
            }
        }
        return $count;
    }

    public function dispatchOne(int $id): bool
    {
        // An atomic publication reservation avoids repeated queue inserts
        // while a worker has not yet started. A crashed publisher becomes
        // eligible again automatically.
        $reservation = now()->addSeconds(self::PUBLICATION_SECONDS);
        $changed = RazorpayWebhookEvent::readyForDispatch()->whereKey($id)
            ->update(['dispatch_after' => $reservation, 'updated_at' => now()]);
        if (! $changed) {
            return false;
        }

        try {
            if (in_array(config('queue.connections.'.config('queue.default').'.driver'), ['null', null], true)) {
                throw new RuntimeException('No usable queue connection.');
            }
            Queue::push((new ProcessRazorpayWebhook($id))->beforeCommit());
            return true;
        } catch (Throwable) {
            // Never delete a successfully recorded inbound event.
            RazorpayWebhookEvent::whereKey($id)->where('status', 'pending')
                ->where('dispatch_after', $reservation)
                ->where(fn ($query) => $query->whereNull('processing_until')->orWhere('processing_until', '<=', now()))
                ->update(['dispatch_after' => now()->addSeconds(30), 'last_error' => 'queue_unavailable', 'updated_at' => now()]);
            return false;
        }
    }

    public function process(int $id): void
    {
        $token = (string) Str::uuid();
        $event = DB::transaction(function () use ($id, $token) {
            $event = RazorpayWebhookEvent::whereKey($id)->lockForUpdate()->first();
            if (! $event || $event->status !== 'pending' || $event->available_at->isFuture()
                || ($event->processing_until !== null && $event->processing_until->isFuture())) {
                return null;
            }
            $event->forceFill([
                'processing_token' => $token,
                'processing_until' => now()->addSeconds(self::CLAIM_SECONDS),
                'attempts' => $event->attempts + 1,
            ])->save();
            return $event;
        });
        if (! $event) {
            return;
        }

        try {
            $this->reconcile($event, $token);
        } catch (Throwable $e) {
            // Provider/DB failures must not lose acknowledged events or log
            // secrets/PII. The existing order verification lease is retained.
            Log::warning('Razorpay inbox reconciliation will retry', [
                'inbox_id' => $id, 'exception_type' => get_class($e),
            ]);
            $this->retry($event, $token, 'verification_unavailable');
        }
    }

    private function reconcile(RazorpayWebhookEvent $event, string $token): void
    {
        $account = PaymentAccount::find($event->payment_account_id);
        if (! $account || ! $account->isRazorpay()
            || $account->paymentEnvironment() !== $event->environment) {
            $this->finish($event, $token, 'failed', 'account_binding_mismatch');
            return;
        }

        $isQr = $account->provider === RazorpayUpiPgVerifier::PROVIDER;
        if (($isQr && ($event->event_type !== 'qr_code.credited' || ! RazorpayUpiPgVerifier::validQrId($event->provider_qr_id)))
            || (! $isQr && ($event->event_type === 'qr_code.credited' || $event->provider_qr_id !== null))) {
            $this->finish($event, $token, 'failed', 'account_binding_mismatch');
            return;
        }

        // An authorized or failed attempt does not establish the final
        // outcome of an order. A customer can retry after a failed attempt.
        if (! $isQr && ! in_array($event->event_type, ['payment.captured', 'order.paid'], true)) {
            $this->finish($event, $token, 'observed', null);
            return;
        }

        $reference = $isQr ? 'provider_qr_id' : 'provider_order_id';
        $referenceId = $isQr ? $event->provider_qr_id : $event->provider_order_id;
        $matches = Order::where('payment_account_id', $account->id)
            ->where('user_id', $account->user_id)
            ->where('environment', $event->environment)
            ->where('provider_checkout->'.$reference, $referenceId)
            ->limit(2)->get();
        if ($matches->isEmpty()) {
            // A shared Razorpay merchant can produce unrelated events. Retry
            // briefly for an order creation/commit race, then ignore.
            if ($event->attempts < 4) {
                $this->retry($event, $token, 'order_not_found');
            } else {
                $this->finish($event, $token, 'ignored', 'order_not_found');
            }
            return;
        }
        if ($matches->count() !== 1) {
            $this->finish($event, $token, 'failed', 'ambiguous_order');
            return;
        }

        $order = $matches->first();
        $order->setRelation('paymentAccount', $account);
        $verifier = $account->verifier();
        if (! $verifier->matchesCheckout($order)
            || ($order->provider_checkout[$reference] ?? null) !== $referenceId
            || $event->amount_minor !== (int) round((float) $order->amount * 100)
            || $event->currency !== 'INR') {
            $this->finish($event, $token, 'failed', 'order_evidence_mismatch');
            return;
        }
        if ($order->status === Order::PAID) {
            $this->finishPaid($event, $token, $order);
            return;
        }
        if (! $order->isPending() && ! $order->canRecoverLatePayment()) {
            $this->finish($event, $token, 'failed', 'order_not_recoverable');
            return;
        }

        // The signed event is only a trigger. Independently fetch the paid
        // Razorpay order and captured non-refunded payment using existing
        // verifier, environment checks, DB lease, expiry and paid outbox.
        // Do not set the order status directly based on webhook data.
        $updated = $this->orders->check($order, force: true);
        if ($updated->status === Order::PAID) {
            $this->finishPaid($event, $token, $updated);
        } elseif ($updated->isPending() || $updated->canRecoverLatePayment()) {
            $this->retry($event, $token, 'capture_not_confirmed');
        } else {
            $this->finish($event, $token, 'failed', 'order_not_recoverable');
        }
    }

    private function finishPaid(RazorpayWebhookEvent $event, string $token, Order $order): void
    {
        if ($order->verified_by === 'provider' && $order->provider_txn_id === $event->provider_payment_id) {
            $this->finish($event, $token, 'processed', null);
        } else {
            $this->finish($event, $token, 'ignored', 'already_paid_other_reference');
        }
    }

    private function retry(RazorpayWebhookEvent $event, string $token, string $reason): void
    {
        if ($event->attempts >= self::MAX_ATTEMPTS) {
            $this->finish($event, $token, 'failed', $reason);
            return;
        }
        $next = now()->addSeconds(min(1800, 15 * (2 ** min(7, max(0, $event->attempts - 1)))));
        $this->owned($event, $token)->update([
            'available_at' => $next, 'dispatch_after' => $next,
            'processing_token' => null, 'processing_until' => null,
            'last_error' => $reason, 'updated_at' => now(),
        ]);
    }

    private function finish(RazorpayWebhookEvent $event, string $token, string $status, ?string $reason): void
    {
        $this->owned($event, $token)->update([
            'status' => $status, 'last_error' => $reason, 'processed_at' => now(),
            'processing_token' => null, 'processing_until' => null, 'updated_at' => now(),
        ]);
    }

    private function owned(RazorpayWebhookEvent $event, string $token)
    {
        return RazorpayWebhookEvent::whereKey($event->id)
            ->where('status', 'pending')->where('processing_token', $token);
    }
}
