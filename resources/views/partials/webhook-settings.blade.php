@php
    $mode = $sandbox ? 'sandbox' : 'live';
    $title = $sandbox ? 'Sandbox' : 'Live';
    $urlField = $sandbox ? 'sandbox_webhook_url' : 'webhook_url';
    $secretField = $sandbox ? 'sandbox_webhook_secret' : 'webhook_secret';
    $endpointRoute = $sandbox ? 'settings.sandbox.webhook' : 'settings.webhook';
    $secretRoute = $sandbox ? 'settings.sandbox.webhook-secret' : 'settings.webhook-secret';
    $generateRoute = $sandbox ? 'settings.sandbox.regenerate-webhook-secret' : 'settings.regenerate-webhook-secret';
    $onceEncrypted = session($mode.'_webhook_secret_once_encrypted');
    $once = $onceEncrypted ? Crypt::decryptString($onceEncrypted) : null;
    $secretConfigured = filled($user->$secretField);
@endphp
<div id="{{ $mode }}-webhook-settings" class="space-y-5">
    <form method="POST" action="{{ route($endpointRoute, absolute: false) }}"
          data-webhook-settings data-kind="endpoint" data-feedback="{{ $mode }}-endpoint-feedback"
          data-field="{{ $urlField }}" class="{{ $sandbox ? 'border-t border-slate-100 pt-5' : '' }}">
        @csrf
        <label class="label" for="{{ $mode }}-endpoint">{{ $title }} outgoing webhook endpoint</label>
        <input id="{{ $mode }}-endpoint" name="{{ $urlField }}" type="url" maxlength="500"
               value="{{ is_string(old($urlField, $user->$urlField)) ? old($urlField, $user->$urlField) : '' }}"
               class="input font-mono" placeholder="{{ $sandbox ? 'https://sandbox.yoursite.com/webhook' : 'https://yoursite.com/upi/webhook' }}"
               autocomplete="off" spellcheck="false" aria-describedby="{{ $mode }}-endpoint-help {{ $mode }}-endpoint-feedback"
               @error($urlField) aria-invalid="true" @enderror>
        <p id="{{ $mode }}-endpoint-help" class="help">Public destination that receives {{ $title }} events from UPI Gateway. Use a different URL for each mode. Do not enter a Razorpay incoming webhook URL here. Leave it blank and save to disable delivery.</p>
        <div class="mt-4 flex justify-end">
            <button type="submit" class="btn btn-primary">Save {{ $title }} outgoing webhook</button>
        </div>
        <p id="{{ $mode }}-endpoint-feedback" role="status" aria-live="polite" class="mt-2 text-sm text-left"
           style="color:{{ $errors->has($urlField) ? '#dc2626' : '#15803d' }}">{{ $errors->first($urlField) ?: session($urlField.'_status', $user->$urlField ? $title.' webhook endpoint is saved.' : '') }}</p>
    </form>

    <div class="border-t border-slate-100 pt-5 space-y-3">
        <label class="label" for="{{ $mode }}-new-webhook-secret">{{ $sandbox ? 'Sandbox Webhook Signing Secret' : 'Dedicated Webhook Signing Secret' }}</label>
        <div class="flex items-center gap-2">
            <input type="password" readonly disabled id="{{ $mode }}-saved-webhook-secret"
                   value="{{ $secretConfigured ? '••••••••••••••••••••••••••••••••' : '' }}"
                   placeholder="{{ $secretConfigured ? '' : 'Dedicated signing secret not configured' }}"
                   class="input font-mono bg-slate-50 text-slate-500 select-none"
                   aria-label="{{ $title }} saved webhook secret (masked)" autocomplete="off">
        </div>
        <p id="{{ $mode }}-secret-state" class="text-sm" style="color:{{ $secretConfigured ? '#15803d' : '#92400e' }}">
            {{ $secretConfigured ? 'Signing secret saved (encrypted).' : ('No dedicated signing secret. '.($sandbox ? 'Sandbox' : 'Live').' API secret is used as a legacy fallback if available.') }}
        </p>

        <div id="{{ $mode }}-secret-reveal" class="rounded-lg bg-emerald-50 p-4 ring-1 ring-emerald-300 space-y-2" @if (!$once) hidden @endif>
            <label class="label" for="{{ $mode }}-generated-secret">{{ $title }} webhook signing secret · shown once</label>
            <div class="flex gap-2">
                <input id="{{ $mode }}-generated-secret" readonly value="{{ $once ?? '' }}" class="input font-mono bg-white" autocomplete="off">
                <x-copy :text="$once ?? ''" />
            </div>
            <p class="text-xs text-slate-600">Copy this now to your receiving server. It will not be shown after refreshing the page.</p>
        </div>

        <form id="{{ $mode }}-regenerate-secret-form" method="POST" action="{{ route($generateRoute, absolute: false) }}"
              data-webhook-settings data-kind="secret" data-feedback="{{ $mode }}-secret-feedback"
              data-field="{{ $secretField }}" data-mode="{{ $mode }}">
            @csrf
        </form>
        <form method="POST" action="{{ route($secretRoute, absolute: false) }}" data-webhook-settings
              data-kind="secret" data-feedback="{{ $mode }}-secret-feedback" data-field="{{ $secretField }}" data-mode="{{ $mode }}">
            @csrf
            <input id="{{ $mode }}-new-webhook-secret" type="password" name="{{ $secretField }}"
                   required minlength="16" maxlength="200" autocomplete="new-password" spellcheck="false"
                   class="input font-mono" placeholder="{{ $secretConfigured ? 'Enter new secret only to replace saved secret' : 'Enter a dedicated signing secret' }}"
                   aria-describedby="{{ $mode }}-secret-help {{ $mode }}-secret-feedback" @error($secretField) aria-invalid="true" @enderror>
            <p id="{{ $mode }}-secret-help" class="help">Enter your own secret (16–200 printable characters, no spaces), or generate one. Replacing it changes signatures immediately; update the receiving application as well.</p>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button type="submit" class="btn btn-secondary btn-sm" form="{{ $mode }}-regenerate-secret-form"
                        data-confirm="Generate a new {{ $title }} webhook signing secret? The old signing secret stops working immediately.">
                    <x-icon name="refresh" class="w-4 h-4" /> {{ $sandbox ? 'Regenerate Sandbox Secret' : 'Regenerate Webhook Secret' }}
                </button>
                <button type="submit" class="btn btn-primary btn-sm" @if ($secretConfigured) data-confirm="Replace the saved {{ $title }} webhook signing secret? The old signing secret stops working immediately." @endif>Save {{ $title }} signing secret</button>
            </div>
            <p id="{{ $mode }}-secret-feedback" role="status" aria-live="polite" class="mt-2 text-sm text-left"
               style="color:{{ $errors->has($secretField) ? '#dc2626' : '#15803d' }}">{{ $errors->first($secretField) ?: session($secretField.'_status', $secretConfigured ? $title.' signing secret is saved.' : '') }}</p>
        </form>
    </div>
</div>
