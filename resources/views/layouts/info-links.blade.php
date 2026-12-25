<nav aria-label="Policies and contact" class="{{ $linkLayout ?? 'flex flex-wrap items-center gap-3' }}">
    <a class="hover:underline" href="{{ route('privacy', absolute: false) }}">Privacy Policy</a>
    <a class="hover:underline" href="{{ route('terms', absolute: false) }}">Terms and Conditions</a>
    <a class="hover:underline" href="{{ route('contact', absolute: false) }}">Contact Us</a>
</nav>
