@extends('layouts.guest')
@section('title', 'Create your account')
@section('subtitle', $trialPlan ? 'Your '.config('saas.trial_days').'-day '.$trialPlan->name.' trial starts after administrator approval.' : 'Once approved, choose a subscription in Billing.')

@section('content')
<form method="POST" action="{{ route('register', absolute: false) }}">
    @csrf
    <div class="grid sm:grid-cols-2 gap-x-3">
        <x-input name="name" label="Your name" required autofocus autocomplete="name" />
        <x-input name="business_name" label="Business name" required />
    </div>
    <x-input name="email" label="Work email" type="email" required autocomplete="email" placeholder="you@business.com" />
    <div class="mb-5">
        <label for="f-phone" class="label">Mobile number (required)</label>
        <div class="flex items-center gap-2" dir="ltr">
            <span id="phone-country" class="input" style="width:auto;flex:none;white-space:nowrap">+91</span>
            <input id="f-phone" type="tel" name="phone" value="{{ preg_replace('/^\\+91/', '', is_string(old('phone')) ? old('phone') : '') }}"
                class="input" style="min-width:0;flex:1" inputmode="numeric"
                autocomplete="tel-national" required placeholder="10-digit mobile number"
                aria-describedby="phone-country{{ $errors->has('phone') ? ' err-phone' : '' }}"
                @error('phone') aria-invalid="true" @enderror>
        </div>
        @error('phone')
            <p id="err-phone" class="mt-1.5 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>
    <div class="grid sm:grid-cols-2 gap-x-3">
        <x-input name="password" label="Password" type="password" required autocomplete="new-password" placeholder="Min 10 chars" />
        <x-input name="password_confirmation" label="Confirm" type="password" required autocomplete="new-password" />
    </div>
    <button class="btn btn-primary w-full py-2.5 mt-1">Create account <x-icon name="arrow-right" class="w-4 h-4" /></button>
    <p class="text-xs text-center text-slate-400 mt-4">Payments go directly to your UPI account. We never hold your funds.</p>
</form>
<p class="text-sm text-center text-slate-500 mt-8">Already have an account? <a href="{{ route('login', absolute: false) }}" class="font-semibold text-brand-600 hover:text-brand-700">Log in</a></p>
@endsection
