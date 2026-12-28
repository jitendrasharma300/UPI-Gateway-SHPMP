@extends('layouts.app')
@section('title', 'My profile')
@section('subtitle', 'Manage your photo and account details.')
@section('content')
<div class="space-y-10">
    <section class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Profile photo</h2>
            <p class="mt-1 text-sm text-slate-500">Your photo appears beside your name in the sidebar.</p>
        </div>
        <div class="card p-6 lg:col-span-2">
            <div class="flex gap-4 items-center">
                <x-profile-avatar :user="$user" :large="true" />
                <div class="min-w-0">
                    <h3 id="profile-heading" class="text-lg font-semibold text-slate-900 truncate">{{ $user->name }}</h3>
                    <p class="text-sm text-slate-500 truncate">{{ $user->email }}</p>
                </div>
            </div>
            <form id="photo-form" data-image="{{ route('profile.photo', absolute: false) }}" class="mt-6 border-t border-slate-200 pt-5" method="POST" enctype="multipart/form-data" action="{{ route('profile.upload', absolute: false) }}">
                @csrf
                <label class="label" for="photo">Choose a new photo</label>
                <input class="input" type="file" id="photo" name="photo" required accept="image/jpeg,image/png,image/webp" aria-describedby="photo-help">
                <p id="photo-help" class="mt-1 text-sm text-slate-500">JPG, PNG or WebP · Up to 2 MB and 4096 × 4096 pixels</p>
                <div class="flex justify-end gap-3 mt-4">
                    <button type="submit" class="btn btn-secondary">Upload Photo</button>
                    <button type="submit" id="remove-photo" class="btn btn-secondary" style="order:-1;color:#dc2626;display:{{ \Illuminate\Support\Facades\Storage::disk('local')->exists($user->profilePhotoPath()) ? 'inline-flex' : 'none' }}" formnovalidate
                            formaction="{{ route('profile.remove', absolute: false) }}"
                            @if (! \Illuminate\Support\Facades\Storage::disk('local')->exists($user->profilePhotoPath())) hidden @endif>Remove Photo</button>
                </div>
                <p id="photo-feedback" class="mt-2 text-sm text-right" role="status" style="color:{{ $errors->has('photo') ? '#dc2626' : '#15803d' }}">{{ $errors->first('photo') ?: session('photo_status') }}</p>
            </form>
        </div>
    </section>
    <section class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Account details</h2>
            <p class="mt-1 text-sm text-slate-500">Customers see your business name at checkout. Your sign-in email is read-only. An email verification code is required to save changes.</p>
        </div>
        @include('partials.profile-details')
    </section>
</div>
@endsection

@push('scripts')
<script type="module" nonce="{{ $csp_nonce ?? '' }}">
const form = document.getElementById('photo-form');
const remove = document.getElementById('remove-photo');
const photo = document.getElementById('photo');
const feedback = document.getElementById('photo-feedback');
const details = document.getElementById('profile-details');
function show(target, message, error = false) {
    target.style.color = error ? '#dc2626' : '#15803d';
    target.textContent = message;
}
details.addEventListener('invalid', event => {
    show(document.getElementById('profile-feedback'), event.target.validationMessage, true);
}, true);
details.addEventListener('input', () => show(document.getElementById('profile-feedback'), ''));
photo.addEventListener('invalid', () => show(feedback, 'Choose a photo to upload.', true));
photo.addEventListener('change', () => show(feedback, ''));
form.addEventListener('submit', async event => {
    event.preventDefault();
    if (form.dataset.busy) return;
    const removing = event.submitter === remove;
    const data = new FormData(form);
    if (removing) data.delete('photo');
    form.dataset.busy = '1';
    const controls = form.querySelectorAll('button, input[type=file]');
    controls.forEach(control => control.disabled = true);
    feedback.style.color = 'inherit';
    feedback.textContent = removing ? 'Removing…' : 'Uploading…';
    try {
        const response = await fetch(removing ? remove.formAction : form.action, {
            method: 'POST', body: data, headers: { Accept: 'application/json' }
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.message) {
            const fallback = response.status === 413 ? 'Choose a photo under 2 MB.' :
                response.status === 419 ? 'Session expired. Reload and try again.' : 'Photo update failed. Please try again.';
            show(feedback, result?.errors?.photo?.[0] || fallback, true);
            return;
        }
        const url = form.dataset.image + '?v=' + Date.now();
        document.querySelectorAll('[data-profile-avatar]').forEach(avatar => {
            const image = avatar.querySelector('[data-photo-image]');
            const initials = avatar.querySelector('[data-photo-initials]');
            if (removing) image.removeAttribute('src');
            else image.src = url;
            image.style.display = removing ? 'none' : 'block';
            initials.style.display = removing ? 'inline-flex' : 'none';
        });
        remove.hidden = removing;
        remove.style.display = removing ? 'none' : 'inline-flex';
        form.reset();
        show(feedback, result.message);
    } catch {
        show(feedback, 'Unable to update the photo. Check your connection and try again.', true);
    } finally {
        delete form.dataset.busy;
        controls.forEach(control => control.disabled = false);
    }
});

const notice = document.getElementById('profile-feedback');
const otpPanel = document.getElementById('profile-otp-panel');
const otpForm = document.getElementById('profile-otp-form');
const cancelForm = document.getElementById('profile-otp-cancel');
const otpInput = document.getElementById('profile-otp');
const save = document.getElementById('profile-save');
const fields = ['name', 'business_name', 'phone'].map(name => details.elements.namedItem(name));
let busy = false;

function setPending(id) {
    const active = Boolean(id);
    otpPanel.hidden = !active;
    otpForm.elements.namedItem('challenge_id').value = id || '';
    cancelForm.elements.namedItem('challenge_id').value = id || '';
    otpInput.value = '';
    fields.forEach(input => input.readOnly = active);
    save.textContent = active ? 'Resend OTP' : 'Save Profile';
    if (active) otpInput.focus();
}

function applyProfile(result) {
    const saved = result.profile;
    fields[0].value = saved.name || '';
    fields[1].value = saved.business_name || '';
    fields[2].value = (saved.phone || '').replace(/^[+]91/, '');
    document.getElementById('profile-heading').textContent = saved.name;
    const sidebar = document.querySelector('.workspace-profile a .text-slate-900');
    if (sidebar) sidebar.textContent = result.display_name;
    const initials = result.display_name.trim().split(/\s+/).slice(0, 2).map(word => Array.from(word)[0]).join('').toUpperCase();
    document.querySelectorAll('[data-photo-initials] span').forEach(el => el.textContent = initials);
}

async function submitProfile(event, kind) {
    event.preventDefault();
    if (busy) return;
    const target = event.currentTarget;
    const body = new FormData(target);
    busy = true;
    const buttons = [...details.querySelectorAll('button'), ...otpPanel.querySelectorAll('button')];
    buttons.forEach(button => button.disabled = true);
    fields.forEach(input => input.readOnly = true);
    otpInput.readOnly = true;
    show(notice, kind === 'send' ? 'Sending verification code…' : kind === 'verify' ? 'Verifying code…' : 'Cancelling…');
    try {
        const response = await fetch(target.action, {
            method: 'POST', body, credentials: 'same-origin', cache: 'no-store',
            signal: typeof AbortSignal.timeout === 'function' ? AbortSignal.timeout(30000) : undefined,
            headers: { Accept: 'application/json' },
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.message || response.redirected) {
            const first = Object.values(result?.errors || {}).flat()[0];
            const message = response.status === 419 || response.status === 401 || response.redirected
                ? 'Session expired. Reload the page and sign in again.'
                : response.status === 429 ? 'Too many requests. Please wait before trying again.'
                : first || 'Unable to complete verification. Please try again.';
            show(notice, message, true);
            if (kind === 'verify') otpInput.value = '';
            return;
        }
        if (kind === 'send') {
            if (!result.challenge_id) throw new Error('No challenge returned.');
            setPending(result.challenge_id);
        } else {
            if (!result.profile || typeof result.display_name !== 'string') throw new Error('No profile returned.');
            applyProfile(result);
            setPending(null);
        }
        show(notice, result.message);
    } catch {
        show(notice, 'Could not confirm the request. Reload your profile to check its current state before retrying.', true);
    } finally {
        busy = false;
        buttons.forEach(button => button.disabled = false);
        fields.forEach(input => input.readOnly = !otpPanel.hidden);
        otpInput.readOnly = false;
    }
}
details.addEventListener('submit', event => submitProfile(event, 'send'));
otpForm.addEventListener('submit', event => submitProfile(event, 'verify'));
cancelForm.addEventListener('submit', event => submitProfile(event, 'cancel'));
otpInput.addEventListener('invalid', () => show(notice, 'Enter the six-digit verification code.', true));
</script>
@endpush
