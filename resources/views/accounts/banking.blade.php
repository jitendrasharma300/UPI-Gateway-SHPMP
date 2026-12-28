@extends('layouts.app')
@section('title', 'Direct banking integration')
@section('subtitle', $account->label.' · '.$account->credential('bank').' · '.$account->upi_id)
@section('back', route('accounts.index', absolute: false))
@section('content')
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
<form method="POST" action="{{ route('accounts.banking.save', $account, absolute: false) }}" class="card p-6 lg:col-span-2 space-y-5">
    @csrf
    <label for="bank-method" class="label">Verification method</label>
    <select name="method" id="bank-method" class="input" required>
        @foreach ($methods as $key=>$name)
            <option value="{{ $key }}" @selected(old('method',$draft['method'] ?? 'manual') === $key)>{{ $name }}</option>
        @endforeach
    </select>
    @error('method')<p class="text-red-600">{{ $message }}</p>@enderror
    <p data-bank="manual" class="text-sm text-slate-600">Saving manual review removes any saved bank draft. Existing orders stay unchanged.</p>
    <div data-bank="enquiry webhook reporting">
        <label for="bank-env" class="label">Requested bank environment</label>
        <select id="bank-env" name="environment" class="input mb-5">
            <option value="sandbox">Sandbox</option>
            <option value="production" @selected(old('environment',$draft['environment'] ?? '') === 'production')>Production</option>
        </select>
        <x-input name="merchant_id" label="Bank merchant ID" :value="$draft['merchant_id'] ?? ''" />
        <x-input name="key_reference" label="Key reference (optional)" :value="$draft['key_reference'] ?? ''" help="Only a reference name. Never enter a secret, token, password or private key." />
    </div>
    <p data-bank="enquiry" class="text-sm">Use the transaction enquiry endpoint assigned to your IndusInd merchant account.</p>
    <p data-bank="reporting" class="text-sm">Reporting requires a unique order reference, credited account, exact INR amount and unused bank reference. Ambiguous credits require review.</p>
    <div data-bank="enquiry reporting">
        <x-input name="endpoint" type="url" label="Bank API endpoint (HTTPS)" :value="$draft['endpoint'] ?? ''" />
        <x-input name="client_id" label="API client ID (optional)" :value="$draft['client_id'] ?? ''" />
        <x-input name="interval" type="number" min="10" max="86400" label="Requested polling interval in seconds" :value="$draft['interval'] ?? 60" />
    </div>
    <div data-bank="webhook" class="rounded-lg p-4 bg-slate-50 text-sm">
        <strong>Reserved incoming callback URL</strong>
        <p class="break-all mt-2">{{ rtrim(config('app.url'), '/') }}/api/webhooks/bank/{{ $account->id }}</p>
        <p class="mt-2">Do not register this URL yet. It returns HTTP 503 until the bank’s authentication and event format are implemented. A private domain requires bank-approved connectivity.</p>
    </div>
    <button class="btn btn-primary" type="submit">Save settings</button>
</form>
<aside class="card p-6 space-y-4">
    <h2 class="font-semibold">Active verification</h2>
    <p class="text-sm text-slate-700">Manual UTR review</p>
    <p class="rounded-lg p-4 bg-amber-50 text-amber-900 text-sm">Bank API disconnected. Saving a draft replaces the previous draft. It cannot start polling, confirm a payment or change the live QR account.</p>
    @if ($draft)
        <p class="text-sm">Saved draft · {{ $methods[$draft['method']] }}</p>
        <form method="POST" action="{{ route('accounts.banking.save', $account, absolute: false) }}">
            @csrf
            <input type="hidden" name="method" value="manual">
            <button type="submit" class="btn btn-secondary btn-sm" data-confirm="Reset the saved banking draft? The UPI account and payment history will remain.">Reset bank settings</button>
        </form>
    @endif
    <a class="btn btn-secondary" href="https://sandbox.indusind.com/" target="_blank" rel="noopener noreferrer">IndusInd developer portal</a>
    <div class="border-t border-slate-200 pt-4 space-y-3">
        <h2 class="font-semibold text-slate-900">Remove or recreate account</h2>
        <p class="text-sm text-slate-600">Use Delete &amp; recreate to remove this account and open a fresh UPI merchant setup. Existing payment history is retained if the account has been used.</p>
        @include('accounts._remove', ['account' => $account, 'bankPage' => true])
    </div>
</aside>
</div>
@push('scripts')
<script nonce="{{ $csp_nonce }}">
(() => {
    const choice = document.getElementById('bank-method');
    function refresh() {
        document.querySelectorAll('[data-bank]').forEach(panel => {
            panel.hidden = !panel.dataset.bank.split(' ').includes(choice.value);
            panel.querySelectorAll('input,select').forEach(field => field.disabled = panel.hidden);
        });
    }
    choice.addEventListener('change', refresh);
    refresh();
})();
</script>
@endpush
@endsection
