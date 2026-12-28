@extends('layouts.app')
@section('title', 'UPI Accounts')
@section('subtitle', 'Payments go directly to these accounts. We never hold your money.')
@section('actions')
    <a href="{{ route('accounts.create', absolute: false) }}" class="btn btn-primary"><x-icon name="plus" class="w-4 h-4" /> Add UPI account</a>
@endsection

@section('content')
<div data-account-sync-root>
    <div data-account-sync-message role="status" aria-live="polite" hidden></div>
@include('partials.razorpay-webhook-modes', ['accounts' => $accounts])
@if ($accounts->isEmpty())
    <div class="card">
        <x-empty icon="qr" title="No payment accounts yet" text="Connect Paytm for Business, PhonePe PG, Paytm PG or Razorpay for automatic verification, or add any UPI ID.">
            <a href="{{ route('accounts.create', absolute: false) }}" class="btn btn-primary"><x-icon name="plus" class="w-4 h-4" /> Add UPI account</a>
        </x-empty>
    </div>
@else
@php
    $activeCount = $accounts->where('is_active', true)->count();
    $totalLeft = $accounts->where('is_active', true)->sum(fn ($a) => $a->remainingToday() ?? INF);
@endphp
<form method="POST" action="{{ route('settings.rotation', absolute: false) }}" class="card p-5 mb-6 flex flex-col lg:flex-row lg:items-center gap-5">
    @csrf
    <div class="flex items-start gap-4 flex-1">
        <div class="grid place-items-center w-11 h-11 rounded-xl bg-brand-50 text-brand-600 shrink-0"><x-icon name="refresh" class="w-6 h-6" /></div>
        <div>
            <div class="font-semibold text-slate-900">Account rotation</div>
            <p class="text-sm text-slate-500 mt-0.5">How new orders pick a UPI account when the API doesn't send <span class="kbd">payment_account_id</span>. Accounts that reached their daily limit are skipped automatically.</p>
            <p data-account-sync-summary class="text-xs text-slate-500 mt-2">{{ $activeCount }} active {{ Str::plural('account', $activeCount) }} · capacity left today: <b class="text-slate-700">{{ is_infinite($totalLeft) ? 'Unlimited' : '₹'.number_format($totalLeft, 2) }}</b></p>
            <div class="mt-3 rounded-lg bg-slate-50 p-3 ring-1 ring-slate-200/80 text-xs text-slate-600 space-y-1">
                <span class="font-semibold text-slate-800">Rotation Acceptable-Use Advisory:</span>
                <p>
                    Account rotation is intended for legitimate operational load distribution and redundancy across your registered business payment accounts. It must not be used to bypass bank-imposed transaction limits, receiving-bank velocity limits, payment rejection, or operational account restrictions under individual bank terms of service. Each configured account must independently comply with its bank or provider conditions.
                </p>
            </div>
        </div>
    </div>
    <div class="flex gap-2 shrink-0">
        @foreach (\App\Models\User::ROTATION_MODES as $mode => $label)
            <label class="cursor-pointer">
                <input type="radio" name="rotation_mode" value="{{ $mode }}" class="peer sr-only" @checked($rotation === $mode) data-submit-on-change>
                <span class="btn btn-secondary peer-checked:bg-brand-600 peer-checked:text-white peer-checked:ring-brand-600">{{ $label }}</span>
            </label>
        @endforeach
    </div>
</form>

<div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
    @foreach ($accounts as $account)
        @php
            $auto = $account->provider !== 'manual';
            $icon = ['paytm_business' => 'bolt', 'phonepe_pg' => 'shield', 'paytm_pg' => 'shield', 'razorpay_pg' => 'shield'][$account->provider] ?? 'qr';
        @endphp
        <div data-account-sync-card="{{ $account->id }}" data-account-active="{{ $account->is_active ? '1' : '0' }}" class="card flex flex-col {{ $account->is_active ? '' : 'opacity-70' }}">
            <div class="p-5 flex-1">
                <div class="flex items-start justify-between gap-3">
                    <div class="grid place-items-center w-11 h-11 rounded-xl {{ $auto ? 'bg-sky-50 text-sky-600' : 'bg-slate-100 text-slate-600' }}">
                        <x-icon :name="$icon" class="w-6 h-6" />
                    </div>
                    <div data-account-sync-badges class="flex flex-wrap justify-end gap-1.5">
                        @if ($account->is_default)
                            <span class="inline-flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700 ring-1 ring-inset ring-brand-600/20"><x-icon name="star" class="w-3 h-3" /> Default</span>
                        @endif
                        <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $account->is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-slate-100 text-slate-600 ring-slate-500/20' }}">
                            <span class="w-1.5 h-1.5 rounded-full {{ $account->is_active ? 'bg-emerald-500' : 'bg-slate-400' }}"></span>{{ $account->is_active ? 'Active' : 'Disabled' }}
                        </span>
                    </div>
                </div>
                <div class="mt-4 flex items-center gap-2">
                    <span class="font-semibold text-slate-900">{{ $account->label }}</span>
                    <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-500" title="payment_account_id">ID {{ $account->id }}</span>
                </div>
                <details class="mt-2">
                    <summary class="cursor-pointer text-xs font-medium text-brand-600">Edit account label</summary>
                    <form method="POST" action="{{ route('accounts.label', $account, absolute: false) }}" class="mt-2 flex items-end gap-2">
                        @csrf
                        <div class="min-w-0 flex-1">
                            <label class="label" for="account-label-{{ $account->id }}">Account label</label>
                            <input id="account-label-{{ $account->id }}" name="label" value="{{ $account->label }}" class="input text-sm" maxlength="60" required>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Save label</button>
                    </form>
                </details>
                <div class="mt-1 flex items-center gap-2">
                    @if ($account->upi_id)
                        <span class="font-mono text-sm text-slate-700 truncate">{{ $account->upi_id }}</span>
                        <button type="button" data-copy="{{ $account->upi_id }}" class="text-slate-400 hover:text-slate-700" title="Copy UPI ID"><x-icon name="copy" class="w-4 h-4" /></button>
                    @else
                        <span class="text-sm text-slate-700">{{ $account->providerLabel() }}</span>
                        <span @class(['rounded-full px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide', 'bg-emerald-50 text-emerald-700' => $account->environment() === 'production', 'bg-amber-50 text-amber-700' => $account->environment() === 'sandbox'])>{{ $account->environment() === 'production' ? 'Live' : 'Sandbox' }}</span>
                    @endif
                </div>
                @if ($account->isMerchantUpi())
                    <div class="mt-4">
                        <a href="{{ route('accounts.banking', $account, absolute: false) }}" class="btn btn-secondary btn-sm">Direct banking integration</a>
                        @if ($account->credentials['bank_setup'] ?? null)
                            <p class="mt-2 text-xs text-amber-800">Draft · {{ \App\Http\Controllers\BankSetupController::METHODS[$account->credentials['bank_setup']['method']] }} · Disconnected</p>
                        @endif
                    </div>
                @endif
                <dl class="mt-4 grid grid-cols-2 gap-3 text-xs">
                    <div><dt class="text-slate-500">Payee name</dt><dd class="mt-0.5 font-medium text-slate-800 truncate">{{ $account->payee_name }}</dd></div>
                    <div><dt class="text-slate-500">Verification</dt><dd class="mt-0.5 font-medium {{ $auto ? 'text-sky-700' : 'text-slate-800' }}">{{ $account->isHosted() ? 'Official PG' : ($auto ? 'Automatic' : 'Manual (UTR)') }}</dd></div>
                    @if ($account->isMerchantUpi())
                        <div><dt class="text-slate-500">UPI merchant</dt><dd>{{ $account->credential('bank') }}</dd></div>
                        <div><dt class="text-slate-500">MCC</dt><dd>{{ $account->credential('mcc') }}</dd></div>
                    @elseif ($account->provider === 'phonepe_pg')
                        <div><dt class="text-slate-500">Client ID</dt><dd class="mt-0.5 font-mono text-slate-800 truncate">{{ Str::mask($account->credential('client_id') ?? '', '•', 4, -4) }}</dd></div>
                    @elseif ($account->isRazorpay())
                        <div><dt class="text-slate-500">API Key ID</dt><dd class="mt-0.5 font-mono text-slate-800 truncate">{{ Str::mask($account->credential('key_id') ?? '', '•', 9, -4) }}</dd></div>
                    @elseif ($account->credential('mid'))
                        <div><dt class="text-slate-500">Paytm MID</dt><dd class="mt-0.5 font-mono text-slate-800">{{ Str::mask($account->credential('mid') ?? '', '•', 4, -4) }}</dd></div>
                    @endif
                    <div><dt class="text-slate-500">Orders</dt><dd class="mt-0.5 font-medium text-slate-800">{{ number_format($account->orders_count) }}</dd></div>
                </dl>

                @if ($account->isRazorpay())
                    @if ($account->paymentEnvironment())
                        @include('partials.razorpay-incoming-webhook', ['account' => $account])
                    @else
                        <div class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">
                            <p class="font-semibold">Razorpay webhook setup unavailable for this account</p>
                            <p class="mt-1 text-xs">The saved mode and API credentials are incomplete or do not match. Add a replacement account using the correct credentials. Existing payment history remains associated with this account.</p>
                        </div>
                    @endif
                @endif

                @php
                    $used = $account->usedToday();
                    $limit = $account->daily_limit === null ? null : (float) $account->daily_limit;
                    $pct = $limit ? min(100, $used / $limit * 100) : 0;
                    $bar = $pct >= 100 ? 'bg-red-500' : ($pct >= 80 ? 'bg-amber-500' : 'bg-emerald-500');
                @endphp
                <div class="mt-5 rounded-lg bg-slate-50 ring-1 ring-slate-200/70 p-3">
                    <div class="flex items-baseline justify-between text-xs">
                        <span class="text-slate-500">Used today</span>
                        <span class="font-medium text-slate-800 tabular-nums">₹{{ number_format($used, 2) }} <span class="text-slate-400">/ {{ $limit === null ? 'No limit' : '₹'.number_format($limit) }}</span></span>
                    </div>
                    @if ($limit !== null)
                        <div class="mt-2 h-1.5 rounded-full bg-slate-200 overflow-hidden"><div class="h-full rounded-full {{ $bar }}" style="width: {{ $pct }}%"></div></div>
                        @if ($pct >= 100)<div class="mt-1.5 text-[11px] font-medium text-red-600">Limit reached — skipped until tomorrow</div>@endif
                    @endif
                    <form method="POST" action="{{ route('accounts.limit', $account, absolute: false) }}" class="mt-3 flex gap-2">
                        @csrf
                        <div class="relative flex-1">
                            <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-xs text-slate-400">₹</span>
                            <input type="number" name="daily_limit" min="1" step="1" value="{{ $limit === null ? '' : (int) $limit }}" placeholder="No limit" class="input py-1.5 pl-6 text-xs" aria-label="Daily limit">
                        </div>
                        <button class="btn btn-secondary btn-sm">Set limit</button>
                    </form>
                </div>
            </div>
            <div data-account-sync-actions class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-5 py-3 bg-slate-50/60 rounded-b-xl">
                @if ($account->is_default)
                    <form data-account-action method="POST" action="{{ route('accounts.default.remove', $account, absolute: false) }}">@csrf
                        <button type="submit" class="btn btn-ghost btn-sm" data-confirm="Remove this account as the default? If used for subscription billing, configure another valid default before collecting new invoices.">Remove default</button>
                    </form>
                @else
                    <form data-account-action method="POST" action="{{ route('accounts.default', $account, absolute: false) }}">@csrf<button class="btn btn-ghost btn-sm">Make default</button></form>
                @endif
                <form data-account-action method="POST" action="{{ route('accounts.toggle', $account, absolute: false) }}">@csrf
                    <input type="hidden" name="is_active" value="{{ $account->is_active ? '0' : '1' }}">
                    <button class="btn btn-ghost btn-sm"><x-icon name="power" class="w-4 h-4" /> {{ $account->is_active ? 'Disable' : 'Enable' }}</button>
                </form>
                @include('accounts._remove', ['account' => $account])

            </div>
            <div data-account-action-message role="status" aria-live="polite" hidden></div>
        </div>
    @endforeach
</div>
@endif
@include('accounts._archived', ['archivedAccounts' => $archivedAccounts])
</div>
@endsection


@push('scripts')
<script type="module" nonce="{{ $csp_nonce ?? '' }}">
for (const form of document.querySelectorAll('form[data-razorpay-webhook]')) {
    const card = document.getElementById('razorpay-webhook-' + form.dataset.razorpayWebhook);
    const notice = card.querySelector('[data-webhook-feedback]');
    const input = form.elements.namedItem('razorpay_webhook_secret');
    const state = card.querySelector('[data-webhook-status]');
    const reveal = card.querySelector('[data-webhook-reveal]');
    const generated = reveal.querySelector('input');
    const copyGenerated = reveal.querySelector('[data-copy]');
    const generateButton = form.querySelector('[data-generate-secret]');
    const saveButton = form.querySelector('[data-save-secret]');
    const show = (message, error = false) => {
        notice.textContent = message;
        notice.style.color = error ? '#dc2626' : '#15803d';
    };
    form.addEventListener('invalid', event => {
        if (event.target === input) show(input.validationMessage, true);
    }, true);
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (form.dataset.saving) return;
        const submitter = event.submitter || saveButton;
        const operation = submitter === generateButton ? 'generate' : 'save';
        const body = new FormData(form);
        body.set('operation', operation);
        if (operation === 'generate') body.delete('razorpay_webhook_secret');

        const controls = [...form.elements].filter(control => control.type !== 'hidden' && !control.disabled);
        const label = submitter.textContent;
        form.dataset.saving = '1';
        for (const control of controls) control.disabled = true;
        submitter.textContent = operation === 'generate' ? 'Generating…' : 'Saving…';
        notice.textContent = '';

        try {
            const response = await fetch(form.action, {
                method: 'POST', body, credentials: 'same-origin',
                headers: { Accept: 'application/json' }, cache: 'no-store',
                signal: AbortSignal.timeout ? AbortSignal.timeout(30000) : undefined,
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || response.redirected || String(result?.account_id) !== form.dataset.razorpayWebhook
                || result?.configured !== true || typeof result?.message !== 'string') {
                const validation = result?.errors?.razorpay_webhook_secret?.[0] || Object.values(result?.errors || {}).flat()[0];
                if (validation) input.setAttribute('aria-invalid', 'true');
                show(response.status === 401 || response.status === 419 || response.redirected
                    ? 'Session expired. Reload the page and sign in again.'
                    : validation || 'Could not confirm the save (HTTP ' + response.status + '). Reload to verify the account settings.', true);
                return;
            }
            if (operation === 'generate' && (typeof result.generated_secret !== 'string' || !result.generated_secret)) {
                throw new Error('Missing generated secret');
            }
            const secret = operation === 'generate' ? result.generated_secret : '';
            generated.value = secret;
            copyGenerated.dataset.copy = secret;
            reveal.hidden = !secret;
            state.textContent = 'Secret saved';
            state.style.color = '#15803d';
            input.value = '';
            input.placeholder = 'Enter a replacement secret only';
            input.removeAttribute('aria-invalid');
            form.elements.namedItem('revoke_previous').checked = false;
            const rotationWarning = 'Replace the saved Razorpay webhook secret? Update Razorpay Dashboard with the matching secret promptly.';
            generateButton.dataset.confirm = rotationWarning;
            saveButton.dataset.confirm = rotationWarning;
            generateButton.textContent = 'Regenerate & save secret';
            show(result.message);
        } catch {
            show('Could not confirm the save. Check your connection and reload to verify the saved secret status.', true);
        } finally {
            delete form.dataset.saving;
            for (const control of controls) control.disabled = false;
            // Keep the updated regenerate label after the first successful generation.
            submitter.textContent = submitter === generateButton && state.textContent.trim() === 'Secret saved'
                ? 'Regenerate & save secret' : label;
        }
    });
}
</script>
@endpush
