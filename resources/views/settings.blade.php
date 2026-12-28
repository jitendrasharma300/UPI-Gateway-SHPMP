@extends('layouts.app')
@section('title', 'API & Webhooks')
@section('subtitle', 'Connect your website or app to accept payments automatically.')
@section('actions')
    <a href="#sandbox-webhook" class="btn btn-secondary">Sandbox outgoing</a>
    <a href="#live-webhook" class="btn btn-secondary">Live outgoing</a>
    <a href="#allowed-redirect-domains" class="btn btn-secondary">Allowed redirect domains</a>
    <a href="{{ route('docs', absolute: false) }}" class="btn btn-secondary"><x-icon name="book" class="w-4 h-4" /> Read API docs</a>
@endsection

@push('scripts')
    <script type="module" src="{{ request()->getBasePath() }}/gateway-credential-secrets.js?v=1"></script>
@endpush

@section('content')
<div class="space-y-10">
    <section class="card p-5 space-y-3">
        <h2 class="font-semibold text-slate-900">Razorpay incoming webhooks</h2>
        <p class="text-sm text-slate-600">Razorpay sends payment events to UPI Gateway. Manage the automatically generated incoming URL and its secret in UPI Accounts, not in the outgoing endpoint fields below.</p>
        <div class="flex flex-wrap gap-2">
            <a class="btn btn-secondary" href="{{ route('accounts.index', absolute: false) }}#razorpay-sandbox-webhooks">Set up Razorpay Sandbox webhook</a>
            <a class="btn btn-secondary" href="{{ route('accounts.index', absolute: false) }}#razorpay-live-webhooks">Set up Razorpay Live webhook</a>
        </div>
    </section>
    {{-- API keys --}}
    <section id="live-api-credentials" class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Live API credentials</h2>
            <p class="mt-1 text-sm text-slate-500">Send these as <span class="kbd">X-Api-Key</span> and <span class="kbd">X-Api-Secret</span> headers. Keep the secret on your server only.</p>
        </div>
        <div class="card p-6 lg:col-span-2 space-y-5">
            <div>
                <label class="label">API key</label>
                <div class="flex gap-2">
                    <input readonly value="{{ $user->api_key }}" class="input font-mono bg-slate-50">
                    <x-copy :text="$user->api_key" />
                </div>
            </div>
            @include('partials.api-secret-reveal', ['mode' => 'live', 'available' => filled($user->api_key)])
            <div class="flex items-center justify-between gap-4 rounded-lg bg-red-50/60 ring-1 ring-red-100 px-4 py-3">
                <div class="text-sm text-red-800"><b>Regenerate keys</b><div class="text-xs text-red-700/80">Old keys stop working immediately.</div></div>
                <form method="POST" action="{{ route('settings.regenerate', absolute: false) }}">@csrf
                    <button data-confirm="Old keys will stop working immediately. Continue?" class="btn btn-danger btn-sm"><x-icon name="refresh" class="w-4 h-4" /> Regenerate</button>
                </form>
            </div>
        </div>
    </section>

    {{-- Sandbox --}}
    <section id="sandbox-webhook" class="grid grid-cols-1 lg:grid-cols-3 gap-6 pt-10 border-t border-slate-200">
        <div>
            <div class="inline-flex rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold tracking-wide text-amber-800">SANDBOX · TEST ONLY</div>
            <h2 class="mt-3 text-base font-semibold text-slate-900">Sandbox credentials &amp; outgoing webhook</h2>
            <p class="mt-1 text-sm text-slate-500">Use test credentials for Sandbox orders. Configure where UPI Gateway sends payment event notifications.</p>
        </div>
        <div class="card p-6 lg:col-span-2 space-y-5 ring-amber-200">
            @if ($user->sandbox_api_key)
                <div>
                    <label class="label">Sandbox API key</label>
                    <div class="flex gap-2">
                        <input readonly value="{{ $user->sandbox_api_key }}" class="input font-mono bg-amber-50">
                        <x-copy :text="$user->sandbox_api_key" />
                    </div>
                </div>
                @include('partials.api-secret-reveal', ['mode' => 'sandbox', 'available' => true])
                <div class="flex flex-wrap justify-end gap-2">
                    <form method="POST" action="{{ route('settings.sandbox.revoke', absolute: false) }}">@csrf
                        <button data-confirm="Revoke Sandbox credentials? Existing TEST integrations will stop working." class="btn btn-danger btn-sm">Revoke</button>
                    </form>
                    <form method="POST" action="{{ route('settings.sandbox.regenerate', absolute: false) }}">@csrf
                        <button data-confirm="Regenerate Sandbox credentials? The old TEST credentials will stop working." class="btn btn-secondary btn-sm">Regenerate</button>
                    </form>
                </div>
            @else
                <p class="text-sm text-slate-600">No Sandbox credentials have been generated.</p>
                @include('partials.api-secret-reveal', ['mode' => 'sandbox', 'available' => false])
                <form method="POST" action="{{ route('settings.sandbox.regenerate', absolute: false) }}" class="flex justify-end">@csrf
                    <button class="btn btn-primary">Generate Sandbox credentials</button>
                </form>
            @endif

            @include('partials.webhook-settings', ['sandbox' => true])
        </div>
    </section>

    {{-- Webhook --}}
    <section id="live-webhook" class="grid grid-cols-1 lg:grid-cols-3 gap-6 pt-10 border-t border-slate-200">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Live outgoing webhook</h2>
            <p class="mt-1 text-sm text-slate-500">UPI Gateway sends <span class="kbd">order.paid</span> and <span class="kbd">order.expired</span> events to your receiving application. These are outgoing webhooks.</p>
        </div>
        <div class="card p-6 lg:col-span-2 space-y-5">
            @include('partials.webhook-settings', ['sandbox' => false])
        </div>
    </section>

    {{-- Redirect domains --}}
    <section id="allowed-redirect-domains" aria-labelledby="redirect-domains-title" class="grid grid-cols-1 lg:grid-cols-3 gap-6 pt-10 border-t border-slate-200">
        <div>
            <h2 class="text-base font-semibold text-slate-900" id="redirect-domains-title">Allowed redirect domains</h2>
            <p class="mt-1 text-sm text-slate-500">Choose allowed destinations and optional default return URLs for new payment links.</p>
        </div>
        <form method="POST" action="{{ route('settings.redirect-domains', absolute: false) }}"
              data-webhook-settings data-kind="redirect" data-field="redirect_domains" data-feedback="redirect-settings-feedback"
              class="card p-6 lg:col-span-2 space-y-4">
            @csrf
            <div>
                <label for="redirect_domains" class="label">Allowed hostnames</label>
                @php($domainList = old('redirect_domains', implode("\n", $user->allowedRedirectDomains())))
                <textarea id="redirect_domains" name="redirect_domains" rows="4" maxlength="2000"
                    class="input font-mono" placeholder="shop.example.com" spellcheck="false" autocapitalize="none"
                    aria-describedby="redirect_domains_help{{ $errors->has('redirect_domains') ? ' redirect_domains_error' : '' }}"
                    @error('redirect_domains') aria-invalid="true" @enderror>{{ is_string($domainList) ? $domainList : '' }}</textarea>
                <p id="redirect_domains_help" class="help">Enter one hostname per line. Each entry allows HTTPS returns to that hostname and its subdomains. The allowlist grants permission; a return URL must also be specified.</p>
                @error('redirect_domains')<p id="redirect_domains_error" class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <x-input name="default_redirect_url" label="Live default return URL" type="url" maxlength="500"
                     :value="$user->default_redirect_url" placeholder="https://shop.example.com/payment-success"
                     help="Optional. Used for new Live orders when no return URL is specified." />
            <x-input name="sandbox_default_redirect_url" label="Sandbox default return URL" type="url" maxlength="500"
                     :value="$user->sandbox_default_redirect_url" placeholder="https://sandbox.example.com/payment-success"
                     help="Optional. Used only for new Sandbox orders. Set independently of Live." />
            <div class="flex justify-end"><button type="submit" class="btn btn-primary">Save redirect settings</button></div>
            @php($redirectError = $errors->first('redirect_domains') ?: $errors->first('default_redirect_url') ?: $errors->first('sandbox_default_redirect_url'))
            <p id="redirect-settings-feedback" role="status" aria-live="polite" class="mt-2 text-sm text-left"
               style="color:{{ $redirectError ? '#dc2626' : '#15803d' }}">{{ $redirectError ?: session('redirect_domains_status') }}</p>
        </form>
    </section>

</div>
@endsection

@push('scripts')
<script type="module" nonce="{{ $csp_nonce ?? '' }}">
const webhookForms = [...document.querySelectorAll('form[data-webhook-settings]')];
const showWebhookFeedback = (notice, message, error = false) => {
    notice.textContent = message;
    notice.style.color = error ? '#dc2626' : '#15803d';
};
for (const form of webhookForms) {
    const field = form.dataset.field;
    const notice = document.getElementById(form.dataset.feedback);
    const state = form.dataset.mode ? document.getElementById(form.dataset.mode + '-secret-state') : null;
    const input = form.elements.namedItem(field);
    form.addEventListener('invalid', event => {
        if (event.target instanceof HTMLInputElement) {
            showWebhookFeedback(notice, event.target.validationMessage, true);
        }
    }, true);
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const group = webhookForms.filter(other => other.dataset.feedback === form.dataset.feedback);
        if (group.some(other => other.dataset.saving)) return;
        const formData = new FormData(form);
        const controls = [...new Set(group.flatMap(other => [...other.elements]))]
            .filter(control => control.type !== 'hidden' && !control.disabled);
        const button = event.submitter;
        const buttonLabel = button?.innerHTML;
        form.dataset.saving = '1';
        for (const control of controls) control.disabled = true;
        if (button) button.textContent = 'Saving…';
        notice.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: formData, credentials: 'same-origin',
                headers: { Accept: 'application/json' }, cache: 'no-store',
                signal: AbortSignal.timeout ? AbortSignal.timeout(30000) : undefined
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || response.redirected || result?.field !== field || typeof result?.message !== 'string') {
                const problem = result?.errors?.[field]?.[0] || Object.values(result?.errors || {}).flat()[0];
                if (input && problem) input.setAttribute('aria-invalid', 'true');
                showWebhookFeedback(notice, response.status === 419 || response.status === 401 || response.redirected
                    ? 'Session expired. Reload the page and sign in again.'
                    : problem || 'Could not confirm the save (HTTP ' + response.status + '). Reload to check saved settings.', true);
                return;
            }
            if (form.dataset.kind === 'endpoint') {
                if (!Object.hasOwn(result, 'endpoint')) throw new Error('Missing endpoint result');
                input.value = result.endpoint ?? '';
                input.removeAttribute('aria-invalid');
            } else if (form.dataset.kind === 'redirect') {
                if (!Array.isArray(result.domains) || !Object.hasOwn(result, 'default_redirect_url')
                    || !Object.hasOwn(result, 'sandbox_default_redirect_url')) throw new Error('Missing saved redirect settings');
                input.value = result.domains.join('\n');
                form.elements.namedItem('default_redirect_url').value = result.default_redirect_url ?? '';
                form.elements.namedItem('sandbox_default_redirect_url').value = result.sandbox_default_redirect_url ?? '';
                form.querySelectorAll('[aria-invalid]').forEach(control => control.removeAttribute('aria-invalid'));
            } else {
                if (result.configured !== true) throw new Error('Missing saved status');
                const mode = form.dataset.mode;
                const mask = document.getElementById(mode + '-saved-webhook-secret');
                const newInput = document.getElementById(mode + '-new-webhook-secret');
                const reveal = document.getElementById(mode + '-secret-reveal');
                const generated = document.getElementById(mode + '-generated-secret');
                mask.value = '••••••••••••••••••••••••••••••••';
                mask.placeholder = '';
                newInput.value = '';
                newInput.placeholder = 'Enter new secret only to replace saved secret';
                newInput.removeAttribute('aria-invalid');
                newInput.form.querySelector('button[type="submit"]:not([form])').dataset.confirm =
                    'Replace the saved signing secret? The old signing secret stops working immediately.';
                state.textContent = 'Signing secret saved (encrypted).';
                state.style.color = '#15803d';
                const secret = typeof result.generated_secret === 'string' ? result.generated_secret : '';
                generated.value = secret;
                reveal.querySelector('[data-copy]').dataset.copy = secret;
                reveal.hidden = !secret;
            }
            showWebhookFeedback(notice, result.message);
        } catch {
            showWebhookFeedback(notice, 'Could not confirm the save. Check your connection and reload to verify saved settings.', true);
        } finally {
            delete form.dataset.saving;
            for (const control of controls) control.disabled = false;
            if (button && buttonLabel !== undefined) button.innerHTML = buttonLabel;
        }
    });
}
</script>
@endpush
