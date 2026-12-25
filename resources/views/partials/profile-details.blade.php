        <form id="profile-details" method="POST" action="{{ route('settings.profile', absolute: false) }}" class="card p-6 lg:col-span-2">
            @csrf
            <div class="grid sm:grid-cols-2 gap-x-4">
                <x-input name="name" label="Your name" :value="$user->name" required />
                <x-input name="business_name" label="Business name" :value="$user->business_name" required />
                <div class="mb-5">
                    <label for="profile-phone" class="label">Mobile number (required)</label>
                    <div class="flex items-center gap-2" dir="ltr">
                        <span id="profile-prefix" class="input" style="width:auto;flex:none">+91</span>
                        @php
                            $number = old('phone', $user->phone);
                            $national = is_string($number) ? preg_replace('/^(?:[+]91|91|0)(?=[0-9]{10}$)/D', '', $number) : '';
                        @endphp
                        <input id="profile-phone" type="tel" name="phone" value="{{ $national }}" required
                               class="input min-w-0 flex-1" autocomplete="tel-national" inputmode="numeric"
                               placeholder="10-digit mobile number" aria-describedby="profile-prefix phone-error">
                    </div>
                    <p id="phone-error" class="mt-1 text-sm text-red-600">@error('phone'){{ $message }}@enderror</p>
                </div>
                <div class="mb-5">
                    <label class="label">Email</label>
                    <input value="{{ $user->email }}" disabled class="input bg-slate-50 text-slate-500">
                </div>
            </div>
            <div class="flex justify-end"><button type="submit" class="btn btn-primary">Save Profile</button></div>
            @php
                $issue = $errors->first('name') ?: ($errors->first('business_name') ?: $errors->first('phone'));
            @endphp
            <p id="profile-feedback" role="status" aria-live="polite" class="mt-2 text-sm text-right" style="display:block;min-height:1.5rem;color:{{ $issue ? '#dc2626' : '#15803d' }}">{{ $issue ?: session('profile_status') }}</p>
        </form>
