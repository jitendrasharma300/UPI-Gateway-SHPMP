@php
    $modeLabel = $mode === 'sandbox' ? 'Sandbox' : 'Live';
@endphp
<div class="space-y-3" data-api-secret-reveal
     data-request-url="{{ route('settings.api-secret.request', ['mode' => $mode], absolute: false) }}"
     data-verify-url="{{ route('settings.api-secret.verify', ['mode' => $mode], absolute: false) }}">
    <div>
        <label class="label" for="{{ $mode }}-api-secret">{{ $modeLabel }} API secret</label>
        {{-- No secret is rendered here, even just after key generation. --}}
        <input id="{{ $mode }}-api-secret" type="password" readonly autocomplete="off" spellcheck="false"
               placeholder="Hidden for security" class="input font-mono bg-slate-50" data-secret-value>
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="button" class="btn btn-secondary btn-sm" data-secret-show @disabled(! $available)>Show Secret</button>
        <button type="button" class="btn btn-secondary btn-sm" data-secret-copy disabled><x-icon name="copy" class="w-4 h-4" /><span data-secret-copy-label>Copy Secret</span></button>
    </div>
    @if ($available)
        <p class="help">Verify with a code sent to your registered email to show and copy the secret. It hides after 60 seconds or when you leave the tab.</p>
    @else
        <p class="help">Generate {{ $modeLabel }} credentials first to use these controls.</p>
    @endif
    <form method="POST" action="{{ route('settings.api-secret.verify', ['mode' => $mode], absolute: false) }}"
          data-secret-otp-form hidden class="space-y-2">
        @csrf
        <label for="{{ $mode }}-secret-otp" class="label">Email verification code</label>
        <input id="{{ $mode }}-secret-otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code"
               pattern="[0-9]{6}" maxlength="6" required class="input font-mono" data-secret-otp>
        <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary btn-sm" data-secret-verify>Verify &amp; Show Secret</button>
            <button type="button" class="btn btn-secondary btn-sm" data-secret-cancel>Cancel</button>
        </div>
    </form>
    <p class="text-sm text-slate-600" role="status" aria-live="polite" data-secret-status></p>
</div>
