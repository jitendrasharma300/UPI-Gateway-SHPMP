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
            <p class="mt-1 text-sm text-slate-500">Customers see your business name at checkout. Your sign-in email is read-only.</p>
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
details.addEventListener('submit', async event => {
    event.preventDefault();
    if (details.dataset.saving) return;
    const body = new FormData(details);
    const button = details.querySelector('button[type="submit"]');
    const inputs = details.querySelectorAll('input[name]:not([type="hidden"])');
    const timer = AbortSignal.timeout ? AbortSignal.timeout(30000) : undefined;
    details.dataset.saving = '1';
    button.disabled = true;
    inputs.forEach(input => input.readOnly = true);
    button.textContent = 'Saving…';
    notice.textContent = '';
    try {
        const response = await fetch(details.action, {
            method: 'POST', body, signal: timer, headers: { Accept: 'application/json' }
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.profile || response.redirected) {
            const first = Object.values(result?.errors || {}).flat()[0];
            const message = response.status === 419 || response.status === 401 || response.redirected
                ? 'Session expired. Reload the page and sign in again.'
                : first || 'Could not confirm the update (HTTP ' + response.status + '). Reload and check your details.';
            show(notice, message, true);
            return;
        }
        const saved = result.profile;
        show(notice, result.message);
        details.elements.namedItem('name').value = saved.name;
        details.elements.namedItem('business_name').value = saved.business_name;
        details.elements.namedItem('phone').value = saved.phone.replace(/^[+]91/, '');
        document.getElementById('profile-heading').textContent = saved.name;
        const sidebar = document.querySelector('.workspace-profile a .text-slate-900');
        if (sidebar) sidebar.textContent = result.display_name;
        const initials = result.display_name.trim().split(/\s+/).slice(0, 2).map(word => Array.from(word)[0]).join('').toUpperCase();
        document.querySelectorAll('[data-photo-initials] span').forEach(el => el.textContent = initials);
    } catch {
        show(notice, 'Could not confirm the update. Check your connection and reload the page.', true);
    } finally {
        delete details.dataset.saving;
        button.disabled = false;
        inputs.forEach(input => input.readOnly = false);
        button.textContent = 'Save Profile';
    }
});
</script>
@endpush
