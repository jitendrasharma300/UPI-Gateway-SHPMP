@props(['user', 'large' => false])
@php
    $hasPhoto = \Illuminate\Support\Facades\Storage::disk('local')->exists($user->profilePhotoPath());
@endphp
<span data-profile-avatar class="shrink-0" style="display:inline-flex">
    <img data-photo-image @if ($hasPhoto) src="{{ route('profile.photo', ['v' => (string) \Illuminate\Support\Str::uuid()], false) }}" @endif
         alt="" class="rounded-full shrink-0" style="display:{{ $hasPhoto ? 'block' : 'none' }};width:{{ $large ? 96 : 36 }}px;height:{{ $large ? 96 : 36 }}px;object-fit:cover">
    <span data-photo-initials style="display:{{ $hasPhoto ? 'none' : 'inline-flex' }}">
    <x-avatar :name="$user->displayName()" :style="$large ? 'width:96px;height:96px;font-size:28px' : ''" />
    </span>
</span>
