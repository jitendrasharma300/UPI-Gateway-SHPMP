@extends('layouts.guest')
@section('title', 'Reset your password')
@section('subtitle', 'Enter your login email and we will send a reset link if an account exists.')

@section('content')
<form id="forgot-form" method="POST" action="{{ route('password.email', absolute: false) }}">
    @csrf
    <x-input name="email" label="Email" type="email" required autocomplete="email" />
    <button class="btn btn-primary w-full py-2.5" type="submit">Send reset link</button>
    <p id="reset-feedback" role="status" aria-live="polite" aria-atomic="true" class="mt-3 text-sm"></p>
</form>
<p class="text-sm text-center text-slate-500 mt-8"><a href="{{ route('login', absolute: false) }}" class="font-semibold text-brand-600 hover:text-brand-700">Back to login</a></p>
@endsection

@push('scripts')
<script type="module" nonce="{{ $csp_nonce ?? '' }}">
const form = document.getElementById('forgot-form');
const button = form.querySelector('button[type="submit"]');
const notice = document.getElementById('reset-feedback');
const email = form.elements.namedItem('email');
function displayMessage(message, color) {
    notice.style.color = color;
    notice.textContent = message;
}
email.addEventListener('input', () => displayMessage('', 'inherit'));
form.addEventListener('submit', async event => {
    event.preventDefault();
    if (button.disabled) return;
    const body = new FormData(form);
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 45000);
    button.disabled = true;
    email.readOnly = true;
    button.textContent = 'Sending…';
    displayMessage('Processing your request…', '#475569');
    try {
        const response = await fetch(form.action, {
            method: 'POST', body, credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal
        });
        const result = await response.json().catch(() => null);
        if (response.ok && result?.received === true && result.message) {
            displayMessage(result.message, '#15803d');
            return;
        }
        const errors = {
            419: 'Your session expired. Reload the page and try again.',
            422: result?.errors?.email?.[0] || 'Enter a valid email address.',
            429: 'Too many requests. Wait a minute and try again.'
        };
        displayMessage(errors[response.status] || 'Unable to confirm your request. Please try again later.', '#b91c1c');
    } catch {
        displayMessage('Unable to confirm your request. Check your inbox before retrying.', '#b91c1c');
    } finally {
        clearTimeout(timer);
        button.disabled = false;
        email.readOnly = false;
        button.textContent = 'Send reset link';
    }
});
</script>
@endpush
