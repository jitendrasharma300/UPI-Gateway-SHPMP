@php
    $accountId = $account->id;
    $environment = $account->paymentEnvironment();
    $webhookUrl = route('razorpay.webhook', ['environment' => $environment, 'accountId' => $accountId]);
    $configured = filled($account->credential('razorpay_webhook_secret'));
    $bagName = 'razorpay_webhook_'.$accountId;
    $cardErrors = $errors->getBag($bagName);
    $onceEncrypted = session($bagName.'_generated_once');
    $once = $onceEncrypted ? Crypt::decryptString($onceEncrypted) : null;
    // Do not display a stale one-time value after another session rotated it.
    if ($once !== null && ! hash_equals((string) $account->credential('razorpay_webhook_secret'), $once)) {
        $once = null;
    }
@endphp
<div id="razorpay-webhook-{{ $accountId }}" class="mt-4 rounded-lg bg-slate-50 ring-1 ring-slate-200 p-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <span class="text-sm font-semibold">{{ $account->provider === 'razorpay_upi_pg' ? 'RazorPay QR' : 'Razorpay Standard Checkout' }} {{ $environment === 'sandbox' ? 'Sandbox' : 'Live' }} incoming webhook</span>
        <span data-webhook-status class="text-xs" style="color:{{ $configured ? '#15803d' : '#92400e' }}">{{ $configured ? 'Secret saved' : 'Not configured' }}</span>
    </div>
    <label class="label mt-3">Incoming webhook URL · {{ $environment === 'sandbox' ? 'Test' : 'Live' }} · ID {{ $accountId }}</label>
    <div class="flex items-start gap-2">
        <div class="text-xs font-mono break-all">{{ $webhookUrl }}</div>
        <x-copy :text="$webhookUrl" />
    </div>
    <div class="mt-2 text-xs text-slate-600">Received: {{ $account->razorpay_events_received }} · Pending: {{ $account->razorpay_events_pending }} · Needs review: {{ $account->razorpay_events_failed }}</div>
    <p class="mt-3 text-xs text-slate-500">Add the webhook in the matching Razorpay Dashboard mode. Paste this URL and the saved signing secret. @if ($account->provider === 'razorpay_upi_pg')
        Select <span class="font-mono">qr_code.credited</span>. Created/closed events do not confirm payment.
        @else
        Select <span class="font-mono">payment.captured</span> and <span class="font-mono">order.paid</span>.
        @endif</p>
    <a href="https://dashboard.razorpay.com/" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm mt-2">Open Razorpay Dashboard</a>

    <div class="mt-4 rounded-lg bg-emerald-50 p-3 ring-1 ring-emerald-300 space-y-2" data-webhook-reveal @if (!$once) hidden @endif>
        <label for="rzp-generated-{{ $accountId }}" class="label text-emerald-900">Generated signing secret · copy now</label>
        <div class="flex gap-2">
            <input id="rzp-generated-{{ $accountId }}" readonly type="text" value="{{ $once ?? '' }}"
                   class="input font-mono bg-white min-w-0" autocomplete="off">
            <x-copy :text="$once ?? ''" />
        </div>
        <p class="text-xs text-emerald-800">Paste this into Razorpay Dashboard. It will not be displayed again after refresh.</p>
    </div>
    <form class="mt-3" method="POST" action="{{ route('accounts.razorpay-webhook', $account, absolute: false) }}" data-razorpay-webhook="{{ $accountId }}">
        @csrf
        <label class="label" for="rzp-secret-{{ $accountId }}">Webhook signing secret</label>
        <input id="rzp-secret-{{ $accountId }}" class="input font-mono" type="password" name="razorpay_webhook_secret"
               autocomplete="new-password" minlength="16" maxlength="200" required
               placeholder="{{ $configured ? 'Enter a replacement secret only' : 'Enter a secret or generate one' }}"
               aria-describedby="rzp-feedback-{{ $accountId }}" @if ($cardErrors->has('razorpay_webhook_secret')) aria-invalid="true" @endif>
        <label class="flex items-start gap-2 text-xs text-slate-600 mt-2">
            <input type="checkbox" name="revoke_previous" value="1">
            <span>Revoke older secret immediately (use if compromised)</span>
        </label>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="submit" name="operation" value="save" data-save-secret class="btn btn-secondary btn-sm"
                    @if ($configured) data-confirm="Replace the saved Razorpay webhook secret? Update Razorpay Dashboard with the matching secret promptly." @endif>Save webhook secret</button>
            <button type="submit" name="operation" value="generate" formnovalidate data-generate-secret
                    class="btn btn-primary btn-sm"
                    @if ($configured) data-confirm="Replace the saved Razorpay webhook secret? Update Razorpay Dashboard with the matching secret promptly." @endif>
                {{ $configured ? 'Regenerate & save secret' : 'Generate & save secret' }}
            </button>
        </div>
        <p id="rzp-feedback-{{ $accountId }}" data-webhook-feedback role="status" aria-live="polite" class="mt-2 text-sm text-left"
           style="color:{{ $cardErrors->any() ? '#dc2626' : '#15803d' }}">{{ $cardErrors->first() ?: session($bagName.'_status', $configured ? 'Webhook signing secret is saved (encrypted).' : '') }}</p>
    </form>
    <p class="mt-2 text-xs text-slate-500">Normal rotation accepts the previous secret for 24 hours for Razorpay retries. Update the matching Razorpay Dashboard webhook after changing the secret. A saved secret does not mean a webhook has been registered or delivered.</p>
</div>
