@php
    $pending = $profileOtp ?? null;
    $values = $pending['profile'] ?? $user->only(['name', 'business_name', 'phone']);
    $number = $pending ? $values['phone'] : old('phone', $values['phone']);
    $national = is_string($number) ? preg_replace('/^(?:[+]91|91|0)(?=[0-9]{10}$)/D', '', $number) : '';
    $issue = $errors->first('name') ?: ($errors->first('business_name') ?: ($errors->first('phone') ?: ($errors->first('profile_otp') ?: $errors->first('otp'))));
@endphp
<div class="card p-6 lg:col-span-2">
    <form id="profile-details" method="POST" action="{{ route('settings.profile', absolute: false) }}">
        @csrf
        <div class="grid sm:grid-cols-2 gap-x-4">
            <div class="mb-5">
                <label for="profile-name" class="label">Your name</label>
                <input id="profile-name" class="input" name="name" value="{{ $pending ? $values['name'] : old('name', $values['name']) }}" maxlength="100" required autocomplete="name" @readonly($pending !== null)>
            </div>
            <div class="mb-5">
                <label for="profile-business" class="label">Business name</label>
                <input id="profile-business" class="input" name="business_name" value="{{ $pending ? $values['business_name'] : old('business_name', $values['business_name']) }}" maxlength="100" required autocomplete="organization" @readonly($pending !== null)>
            </div>
            <div class="mb-5">
                <label for="profile-phone" class="label">Mobile number (required)</label>
                <div class="flex items-center gap-2" dir="ltr">
                    <span id="profile-prefix" class="input" style="width:auto;flex:none">+91</span>
                    <input id="profile-phone" type="tel" name="phone" value="{{ $national }}" required
                           class="input min-w-0 flex-1" autocomplete="tel-national" inputmode="numeric"
                           placeholder="10-digit mobile number" aria-describedby="profile-prefix phone-error" @readonly($pending !== null)>
                </div>
                <p id="phone-error" class="mt-1 text-sm text-red-600">@error('phone'){{ $message }}@enderror</p>
            </div>
            <div class="mb-5">
                <label class="label">Email</label>
                <input value="{{ $user->email }}" disabled class="input bg-slate-50 text-slate-500">
            </div>
        </div>
        <div class="flex justify-end"><button id="profile-save" type="submit" class="btn btn-primary">{{ $pending ? 'Resend OTP' : 'Save Profile' }}</button></div>
    </form>
    <div id="profile-otp-panel" class="mt-5 border-t border-slate-200 pt-5" @if (! $pending) hidden @endif>
        <h3 class="font-semibold text-slate-900">Verify your email</h3>
        <p class="text-sm text-slate-500 mt-1">Enter the six-digit code sent to your registered email. Your changes are not saved yet. The code expires in 5 minutes.</p>
        <form id="profile-otp-form" method="POST" action="{{ route('settings.profile.verify', absolute: false) }}" class="mt-4">
            @csrf
            <input type="hidden" name="challenge_id" value="{{ $pending['challenge_id'] ?? '' }}">
            <label for="profile-otp" class="label">Email OTP</label>
            <input id="profile-otp" class="input" type="text" name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required placeholder="6-digit code">
            <div class="flex justify-end mt-4"><button type="submit" class="btn btn-primary">Verify OTP &amp; Save</button></div>
        </form>
        <form id="profile-otp-cancel" method="POST" action="{{ route('settings.profile.cancel', absolute: false) }}" class="mt-2 flex justify-end">
            @csrf
            <input type="hidden" name="challenge_id" value="{{ $pending['challenge_id'] ?? '' }}">
            <button type="submit" class="btn btn-ghost btn-sm">Cancel pending change</button>
        </form>
    </div>
    <p id="profile-feedback" role="status" aria-live="polite" class="mt-2 text-sm text-right" style="display:block;min-height:1.5rem;color:{{ $issue ? '#dc2626' : '#15803d' }}">{{ $issue ?: (session('profile_otp_status') ?: session('profile_status')) }}</p>
</div>
