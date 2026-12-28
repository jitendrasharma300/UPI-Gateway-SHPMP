@extends('layouts.base')
@section('title', 'RazorPay QR')
@push('head')
<meta name="robots" content="noindex">
@endpush
@section('body')
<div class="min-h-full flex flex-col items-center justify-center p-6 bg-slate-100">
    @if ($order->environment === \App\Models\Order::SANDBOX)
        <div class="mb-4 rounded-lg bg-amber-100 px-4 py-2 text-sm font-bold text-amber-900">SANDBOX — API test only. Do not scan with a real UPI app.</div>
    @endif
    <div class="card w-full max-w-md p-6 text-center">
        <h1 class="text-xl font-semibold text-slate-900">RazorPay QR</h1>
        <p class="mt-2 text-sm text-slate-500">{{ $order->paymentAccount->payee_name }}</p>
        <div class="mt-4 text-4xl font-bold tabular-nums text-slate-900">₹{{ number_format($order->amount, 2) }}</div>
        <p class="mt-2 text-xs font-mono text-slate-500">{{ $order->order_no }}</p>
        @if ($order->environment === \App\Models\Order::LIVE)
            <p class="mt-4 text-sm text-slate-600">Scan this single-use QR with your UPI app and approve the payment.</p>
        @else
            <p class="mt-4 text-sm text-slate-600">This QR was created using test credentials. Use only Razorpay-supported test methods.</p>
        @endif
        <div id="qr-display">
            <img src="{{ $checkout['url'] }}" id="rzp-qr" class="mx-auto mt-4 w-64 max-w-full h-auto rounded-xl ring-1 ring-slate-200" alt="RazorPay QR for ₹{{ number_format($order->amount, 2) }}" referrerpolicy="no-referrer">
            <a href="{{ $checkout['url'] }}" class="btn btn-secondary w-full mt-3" target="_blank" rel="noopener noreferrer">Open QR image</a>
        </div>
        <p class="mt-3 text-sm text-slate-600">QR expires in <strong id="qr-timer" class="font-mono">--:--</strong></p>
        <p class="mt-4 text-sm text-slate-700" id="qr-status" role="status" aria-live="polite">Waiting for verified payment…</p>
        <p class="mt-2 text-xs text-slate-500">Keep this page open. If you have been debited, do not pay again.</p>
        <a class="btn btn-secondary mt-4 w-full" href="{{ route('pay.return', $order, absolute: false) }}">Refresh payment status</a>
        <noscript><p class="mt-2 text-sm text-slate-600">Refresh payment status manually after paying.</p></noscript>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $csp_nonce }}">
(() => {
    const deadline = {{ (int) $checkout['expires_at'] }} * 1000;
    const statusUrl = {{ Js::from(route('pay.status', $order, absolute: false)) }};
    const returnUrl = {{ Js::from(route('pay.show', $order, absolute: false)) }};
    const timer = document.getElementById('qr-timer');
    const display = document.getElementById('qr-display');
    const status = document.getElementById('qr-status');
    document.getElementById('rzp-qr').addEventListener('error', () => {
        status.textContent = 'QR image could not be embedded. Use Open QR image above.';
    });
    function tick() {
        const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        timer.textContent = Math.floor(remaining / 60) + ':' + String(remaining % 60).padStart(2, '0');
        if (!remaining) {
            display.hidden = true;
            status.textContent = 'QR expired. Checking final payment status…';
        }
    }
    tick();
    const clock = setInterval(tick, 1000);
    async function poll() {
        try {
            const response = await fetch(statusUrl, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.ok) {
                const data = await response.json();
                if (data.status === 'paid' || data.status === 'expired') {
                    clearInterval(clock);
                    display.hidden = true;
                    // The server revalidates allowed redirect domains.
                    window.location.replace(data.redirect || returnUrl);
                    return;
                }
            }
        } catch (_) {
            // Network failure is never evidence of payment.
        }
        setTimeout(poll, 5000);
    }
    poll();
})();
</script>
@endpush
