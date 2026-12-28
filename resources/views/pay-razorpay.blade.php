@extends('layouts.base')
@section('title', 'Razorpay Checkout')
@push('head')
<meta name="robots" content="noindex">
@endpush
@section('body')
<div class="min-h-full flex flex-col items-center justify-center p-6 bg-slate-100">
    @if ($order->environment === \App\Models\Order::SANDBOX)
        <div class="mb-4 rounded-lg bg-amber-100 px-4 py-2 text-sm font-bold text-amber-900">SANDBOX TEST — no live payment</div>
    @endif
    <div class="card w-full max-w-md p-8 text-center">
        <div class="mx-auto grid place-items-center w-16 h-16 rounded-2xl bg-brand-600 text-white">
            <x-icon name="lock" class="w-8 h-8" />
        </div>
        <h1 class="mt-5 text-xl font-semibold text-slate-900">Pay with Razorpay</h1>
        <p class="mt-2 text-sm text-slate-500">{{ $order->paymentAccount->payee_name }}</p>
        <div class="mt-4 text-4xl font-bold tabular-nums text-slate-900">₹{{ number_format($order->amount, 2) }}</div>
        <p class="mt-2 text-xs font-mono text-slate-500">{{ $order->order_no }}</p>
        <button id="rzp-open" type="button" class="btn btn-primary w-full mt-6" disabled>Open secure checkout</button>
        <p class="mt-4 text-sm text-slate-600" id="rzp-message" role="status" aria-live="polite">Loading Razorpay Checkout…</p>
        <a class="btn btn-secondary mt-4 w-full" href="{{ route('pay.show', $order, absolute: false) }}">Return to payment status</a>
        <noscript><p class="mt-4 text-sm text-red-600">JavaScript is required to open Razorpay Checkout.</p></noscript>
        <form id="rzp-verify" method="POST" action="{{ route('pay.razorpay.verify', $order, absolute: false) }}" hidden>
            @csrf
            <input type="hidden" name="razorpay_payment_id">
            <input type="hidden" name="razorpay_order_id">
            <input type="hidden" name="razorpay_signature">
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $csp_nonce }}" src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script nonce="{{ $csp_nonce }}">
(() => {
    const button = document.getElementById('rzp-open');
    const message = document.getElementById('rzp-message');
    const form = document.getElementById('rzp-verify');
    const deadline = {{ (int) $checkout['expires_at'] }} * 1000;
    const statusUrl = {{ Js::from(route('pay.status', $order, absolute: false)) }};
    const returnUrl = {{ Js::from(route('pay.show', $order, absolute: false)) }};
    const options = {{ Js::from([
        'key' => $keyId,
        'amount' => (int) round((float) $order->amount * 100),
        'currency' => 'INR',
        'order_id' => $checkout['provider_order_id'],
        'name' => $order->paymentAccount->payee_name,
        'description' => 'Payment for '.$order->order_no,
        'theme' => ['color' => '#2563eb'],
    ]) }};
    let submitted = false;
    let opened = false;

    function openCheckout() {
        if (opened || submitted) return;
        if (Date.now() >= deadline) {
            window.location.replace(returnUrl);
            return;
        }
        if (typeof window.Razorpay !== 'function') {
            message.textContent = 'Unable to load Razorpay. Return to payment status and try again.';
            return;
        }
        button.disabled = true;
        opened = true;
        message.textContent = 'Complete payment in the secure Razorpay window.';
        try {
            const instance = new Razorpay({
                ...options,
                timeout: Math.max(1, Math.floor((deadline - Date.now()) / 1000)),
                handler: (response) => {
                    submitted = true;
                    message.textContent = 'Verifying the payment securely. Please wait…';
                    for (const field of ['razorpay_payment_id', 'razorpay_order_id', 'razorpay_signature']) {
                        form.elements.namedItem(field).value = response[field] || '';
                    }
                    form.submit();
                },
                modal: {
                    confirm_close: true,
                    ondismiss: () => {
                        if (submitted) return;
                        opened = false;
                        button.disabled = false;
                        message.textContent = 'Checkout closed. If money was debited, return to payment status before trying again.';
                    },
                },
            });
            instance.on('payment.failed', () => {
                message.textContent = 'Payment was not confirmed. Check your payment status if money was debited.';
            });
            instance.open();
        } catch (error) {
            opened = false;
            button.disabled = false;
            message.textContent = 'Unable to open Razorpay. Please return to payment status before retrying.';
        }
    }

    button.addEventListener('click', openCheckout);
    button.disabled = false;
    if (typeof window.Razorpay === 'function') {
        message.textContent = 'Continue to Razorpay to complete your payment.';
        openCheckout();
    } else {
        message.textContent = 'Razorpay could not be loaded. Please return to payment status.';
    }

    // Recover a paid order when the browser handler was missed. The server
    // always checks Razorpay's API, not any client-provided status.
    async function poll() {
        if (submitted) return;
        // Let Checkout's handler submit its signature first while the modal is open.
        if (opened) {
            setTimeout(poll, 5000);
            return;
        }
        try {
            const response = await fetch(statusUrl, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.ok) {
                const result = await response.json();
                if (result.status !== 'pending') {
                    window.location.replace(returnUrl);
                    return;
                }
            }
        } catch (error) {
            // The existing scheduler will also reconcile this order.
        }
        if (!submitted) setTimeout(poll, 5000);
    }
    setTimeout(poll, 5000);
})();
</script>
@endpush
