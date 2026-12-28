<header class="sticky top-0 z-30 bg-white/90 backdrop-blur-md border-b border-slate-200/70 transition-shadow" id="site-header">
    <div class="mx-auto max-w-6xl px-4 sm:px-6 h-16 flex items-center justify-between">
        <a href="{{ route('home', absolute: false) }}"><x-logo /></a>
        <nav class="hidden lg:flex items-center gap-8 text-sm font-medium text-slate-600">
            <a href="{{ route('home', absolute: false) }}#features" class="hover:text-slate-900 transition-colors">Features</a>
            <a href="{{ route('home', absolute: false) }}#how" class="hover:text-slate-900 transition-colors">How it works</a>
            <a href="{{ route('home', absolute: false) }}#pricing" class="hover:text-slate-900 transition-colors">Pricing</a>
            <a href="{{ route('docs', absolute: false) }}" class="hover:text-slate-900 transition-colors">Developers</a>
        </nav>
        <div class="flex items-center gap-2">
            @auth
                <a href="{{ route('dashboard', absolute: false) }}" class="btn btn-primary site-cta">Dashboard <x-icon name="arrow-right" class="w-4 h-4" /></a>
            @else
                <a href="{{ route('login', absolute: false) }}" class="btn btn-ghost site-login">Log in</a>
                @if (config('auth.allow_registration', false))
                    <a href="{{ route('register', absolute: false) }}" class="btn btn-primary site-cta">Get started <x-icon name="arrow-right" class="w-4 h-4" /></a>
                @endif
            @endauth
            <button type="button" class="site-menu-btn btn btn-ghost" aria-expanded="false" aria-controls="site-menu" aria-label="Toggle navigation"><x-icon name="menu" class="w-6 h-6" /></button>
        </div>
    </div>
    <nav id="site-menu" aria-label="Mobile navigation" hidden>
        @guest
            <a href="{{ route('login', absolute: false) }}">Log in</a>
            @if (config('auth.allow_registration', false))
                <a href="{{ route('register', absolute: false) }}">Get started</a>
            @endif
        @else
            <a href="{{ route('dashboard', absolute: false) }}">Dashboard</a>
        @endguest
        <a href="{{ route('home', absolute: false) }}#features">Features</a>
        <a href="{{ route('home', absolute: false) }}#how">How it works</a>
        <a href="{{ route('home', absolute: false) }}#pricing">Pricing</a>
        <a href="{{ route('docs', absolute: false) }}">Developers</a>
        <a href="{{ route('contact', absolute: false) }}">Contact</a>
    </nav>
</header>
<script nonce="{{ $csp_nonce }}">
    const hdr = document.getElementById('site-header');
    window.addEventListener('scroll', () => hdr.classList.toggle('shadow-sm', window.scrollY > 10), { passive: true });
</script>
