@php
    $playUrl = 'https://play.google.com/store/apps/details?id=com.deendoon.mobile';
    $phoneDisplay = '+252 61 5178666';
    $phoneHref = 'tel:+252615178666';
    $whatsappDisplay = '+252 61 5514692';
    $whatsappHref = 'https://wa.me/252615514692';
    $email = 'deendoonapp@gmail.com';

    $title = 'Deendoon — Smart Debt Recovery Made Simple';
    $description = 'Deendoon helps businesses manage customer debts, track payments and send automated reminders — all from one mobile app. Download it on Google Play.';
    $shareImage = asset('images/landing/app-preview.jpg');

    // Heroicons (MIT) outline paths, inlined so the page needs no icon dependency.
    $features = [
        ['Debt Management', 'Record every debt with amounts, due dates and notes, and see exactly who owes you what.', 'M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z'],
        ['Payment Tracking', 'Log full or partial payments as they arrive and keep every balance up to date automatically.', 'M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z'],
        ['Smart Reminders', 'Never miss a follow-up. Schedule reminders so overdue accounts get attention at the right time.', 'M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0'],
        ['Customer Management', 'Keep customer details, history and risk level together in one organised, searchable place.', 'M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z'],
        ['Reports and Analytics', 'Understand outstanding balances, collections and business health at a glance.', 'M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z'],
        ['Receipts and Statements', 'Generate professional receipts and customer statements ready to share in seconds.', 'M10.125 2.25h-4.5c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125v-9M10.125 2.25h.375a9 9 0 0 1 9 9v.375M10.125 2.25A3.375 3.375 0 0 1 13.5 5.625v1.5c0 .621.504 1.125 1.125 1.125h1.5a3.375 3.375 0 0 1 3.375 3.375M9 15l2.25 2.25L15 12'],
    ];

    $steps = [
        ['Manage customers and debts', 'Add your customers and record what each one owes.'],
        ['Record and track payments', 'Log payments as they come in and watch balances update.'],
        ['Send reminders and follow up', 'Stay on top of due dates and chase overdue accounts on time.'],
        ['Monitor business performance', 'Use reports and analytics to see how your collections are doing.'],
    ];
@endphp
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <meta name="theme-color" content="#121417">
    <link rel="canonical" href="{{ url('/') }}">

    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" href="{{ asset('images/deendoon-logo.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/deendoon-logo.png') }}">

    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Deendoon">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ url('/') }}">
    <meta property="og:image" content="{{ $shareImage }}">
    <meta property="og:image:alt" content="Deendoon app analytics screen showing aging analysis and risk distribution">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
    <meta name="twitter:image" content="{{ $shareImage }}">

    <script type="application/ld+json">
        {!! json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'MobileApplication',
            'name' => 'Deendoon',
            'applicationCategory' => 'BusinessApplication',
            'operatingSystem' => 'Android',
            'description' => $description,
            'url' => url('/'),
            'downloadUrl' => $playUrl,
            'image' => $shareImage,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}
    </script>

    @vite(['resources/css/app.css'])
</head>
<body class="bg-white font-sans text-slate-700 antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-deendoon-teal focus:px-4 focus:py-2 focus:font-semibold focus:text-deendoon-navy">
        Skip to content
    </a>

    {{-- Header --}}
    <header class="sticky top-0 z-40 border-b border-white/10 bg-deendoon-navy/95 backdrop-blur">
        <div class="mx-auto flex h-16 max-w-6xl items-center justify-between px-5">
            <a href="{{ url('/') }}" class="flex items-center gap-2.5" aria-label="Deendoon home">
                <img src="{{ asset('images/deendoon-logo.png') }}" alt="" width="36" height="36" class="h-9 w-9" onerror="this.style.display='none'">
                <span class="text-lg font-bold tracking-wide text-deendoon-teal">DEENDOON</span>
            </a>

            <nav aria-label="Primary" class="hidden items-center gap-8 text-sm font-medium text-slate-300 md:flex">
                <a href="#features" class="transition hover:text-white">Features</a>
                <a href="#how-it-works" class="transition hover:text-white">How It Works</a>
                <a href="#download" class="transition hover:text-white">Download</a>
                <a href="#contact" class="transition hover:text-white">Contact</a>
            </nav>

            <div class="flex items-center gap-3">
                <a href="{{ $playUrl }}" target="_blank" rel="noopener noreferrer"
                   class="hidden rounded-lg bg-deendoon-teal px-4 py-2 text-sm font-semibold text-deendoon-navy transition hover:bg-deendoon-teal-dark hover:text-white sm:inline-block">
                    Get the App
                </a>
                <button type="button" id="menuToggle" aria-expanded="false" aria-controls="mobileMenu" aria-label="Open menu"
                        class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-200 hover:bg-white/10 md:hidden">
                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5M3.75 17.25h16.5"/>
                    </svg>
                </button>
            </div>
        </div>

        <nav id="mobileMenu" aria-label="Mobile" class="hidden border-t border-white/10 bg-deendoon-navy px-5 pb-4 md:hidden">
            <ul class="space-y-1 pt-3 text-base font-medium text-slate-200">
                <li><a href="#features" class="block rounded-lg px-3 py-2.5 hover:bg-white/10">Features</a></li>
                <li><a href="#how-it-works" class="block rounded-lg px-3 py-2.5 hover:bg-white/10">How It Works</a></li>
                <li><a href="#download" class="block rounded-lg px-3 py-2.5 hover:bg-white/10">Download</a></li>
                <li><a href="#contact" class="block rounded-lg px-3 py-2.5 hover:bg-white/10">Contact</a></li>
            </ul>
        </nav>
    </header>

    <main id="main">
        {{-- Hero --}}
        <section class="relative overflow-hidden bg-deendoon-navy text-white">
            <div class="pointer-events-none absolute -right-32 -top-32 h-96 w-96 rounded-full bg-deendoon-teal/20 blur-3xl" aria-hidden="true"></div>
            <div class="pointer-events-none absolute -bottom-40 -left-24 h-96 w-96 rounded-full bg-deendoon-teal/10 blur-3xl" aria-hidden="true"></div>

            <div class="relative mx-auto grid max-w-6xl items-center gap-12 px-5 py-16 md:py-24 lg:grid-cols-2">
                <div class="text-center lg:text-left">
                    <p class="mb-4 inline-flex items-center gap-2 rounded-full border border-deendoon-teal/30 bg-deendoon-teal/10 px-3.5 py-1 text-xs font-semibold uppercase tracking-widest text-deendoon-teal">
                        DEENDOON
                    </p>
                    <h1 class="text-4xl font-bold leading-tight tracking-tight sm:text-5xl lg:text-6xl">
                        Smart Debt Recovery <span class="text-deendoon-teal">Made Simple</span>
                    </h1>
                    <p class="mx-auto mt-6 max-w-xl text-lg leading-relaxed text-slate-300 lg:mx-0">
                        Manage customer debts, track every payment and send automated reminders — all from one
                        easy-to-use mobile app built for growing businesses.
                    </p>
                    <div class="mt-8 flex flex-col items-center gap-4 sm:flex-row sm:justify-center lg:justify-start">
                        @include('landing.partials.play-button', ['playUrl' => $playUrl])
                        <a href="#features" class="text-sm font-semibold text-slate-300 underline-offset-4 transition hover:text-white hover:underline">
                            Explore features &darr;
                        </a>
                    </div>
                </div>

                <div class="mx-auto w-full max-w-xs sm:max-w-sm">
                    <img src="{{ asset('images/landing/app-preview.jpg') }}"
                         alt="Deendoon app analytics screen showing aging analysis and risk distribution"
                         width="1080" height="1920"
                         class="h-auto w-full rounded-3xl border border-white/10 shadow-2xl shadow-deendoon-teal/10">
                </div>
            </div>
        </section>

        {{-- Features --}}
        <section id="features" class="scroll-mt-16 bg-deendoon-bg py-20">
            <div class="mx-auto max-w-6xl px-5">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-sm font-semibold uppercase tracking-widest text-deendoon-teal-dark">Features</p>
                    <h2 class="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">Everything you need to get paid</h2>
                    <p class="mt-4 text-lg text-slate-600">One app to organise your customers, debts and collections.</p>
                </div>

                <ul class="mt-12 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($features as [$name, $text, $icon])
                        <li class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
                            <span class="mb-4 inline-flex h-12 w-12 items-center justify-center rounded-xl bg-deendoon-navy text-deendoon-teal">
                                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}"/>
                                </svg>
                            </span>
                            <h3 class="text-lg font-semibold text-slate-900">{{ $name }}</h3>
                            <p class="mt-2 leading-relaxed text-slate-600">{{ $text }}</p>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>

        {{-- How it works --}}
        <section id="how-it-works" class="scroll-mt-16 bg-white py-20">
            <div class="mx-auto max-w-6xl px-5">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-sm font-semibold uppercase tracking-widest text-deendoon-teal-dark">How It Works</p>
                    <h2 class="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">Four simple steps</h2>
                </div>

                <ol class="mt-12 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($steps as $i => [$name, $text])
                        <li class="relative rounded-2xl border border-slate-200 bg-deendoon-bg p-6">
                            <span class="mb-4 inline-flex h-10 w-10 items-center justify-center rounded-full bg-deendoon-teal text-lg font-bold text-deendoon-navy" aria-hidden="true">{{ $i + 1 }}</span>
                            <h3 class="text-lg font-semibold text-slate-900">
                                <span class="sr-only">Step {{ $i + 1 }}: </span>{{ $name }}
                            </h3>
                            <p class="mt-2 leading-relaxed text-slate-600">{{ $text }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        {{-- Download --}}
        <section id="download" class="scroll-mt-16 bg-deendoon-navy py-20 text-white">
            <div class="mx-auto max-w-3xl px-5 text-center">
                <h2 class="text-3xl font-bold tracking-tight sm:text-4xl">Take control of your collections today</h2>
                <p class="mx-auto mt-4 max-w-xl text-lg text-slate-300">
                    Download Deendoon for Android and start managing debts, payments and reminders in minutes.
                </p>
                <div class="mt-8 flex justify-center">
                    @include('landing.partials.play-button', ['playUrl' => $playUrl])
                </div>
            </div>
        </section>

        {{-- Contact and support --}}
        <section id="contact" class="scroll-mt-16 bg-deendoon-bg py-20">
            <div class="mx-auto max-w-6xl px-5">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-sm font-semibold uppercase tracking-widest text-deendoon-teal-dark">Contact and Support</p>
                    <h2 class="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">We're here to help</h2>
                    <p class="mt-4 text-lg text-slate-600">Questions about Deendoon? Reach the team any of these ways.</p>
                </div>

                <div class="mt-12 grid gap-6 md:grid-cols-3">
                    <div class="rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm">
                        <h3 class="text-lg font-semibold text-slate-900">Phone</h3>
                        <p class="mt-1 text-sm text-slate-500">Call us directly</p>
                        <a href="{{ $phoneHref }}" class="mt-4 inline-block text-lg font-semibold text-deendoon-teal-dark hover:underline">{{ $phoneDisplay }}</a>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm">
                        <h3 class="text-lg font-semibold text-slate-900">WhatsApp</h3>
                        <p class="mt-1 text-sm text-slate-500">{{ $whatsappDisplay }}</p>
                        <a href="{{ $whatsappHref }}" target="_blank" rel="noopener noreferrer"
                           class="mt-4 inline-flex items-center gap-2 rounded-lg bg-[#25D366] px-5 py-2.5 text-sm font-semibold text-slate-900 transition hover:brightness-95">
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.07-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.22 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.26.49 1.69.63.71.23 1.36.2 1.87.12.57-.08 1.76-.72 2.01-1.41.25-.7.25-1.29.17-1.41-.07-.12-.27-.2-.57-.35ZM12.05 21.5a9.4 9.4 0 0 1-4.79-1.31l-.34-.2-3.56.93.95-3.47-.22-.36A9.43 9.43 0 1 1 12.05 21.5Zm0-20.6A11.1 11.1 0 0 0 2.4 17.6L.9 23.1l5.62-1.47A11.1 11.1 0 1 0 12.05.9Z"/></svg>
                            Chat on WhatsApp
                        </a>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm">
                        <h3 class="text-lg font-semibold text-slate-900">Email</h3>
                        <p class="mt-1 text-sm text-slate-500">We reply as soon as we can</p>
                        <a href="mailto:{{ $email }}" class="mt-4 inline-block break-all text-lg font-semibold text-deendoon-teal-dark hover:underline">{{ $email }}</a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    {{-- Footer --}}
    <footer class="bg-deendoon-navy text-slate-300">
        <div class="mx-auto grid max-w-6xl gap-10 px-5 py-14 md:grid-cols-3">
            <div>
                <a href="{{ url('/') }}" class="flex items-center gap-2.5" aria-label="Deendoon home">
                    <img src="{{ asset('images/deendoon-logo.png') }}" alt="" width="36" height="36" class="h-9 w-9" onerror="this.style.display='none'">
                    <span class="text-lg font-bold tracking-wide text-deendoon-teal">DEENDOON</span>
                </a>
                <p class="mt-4 max-w-xs text-sm leading-relaxed text-slate-400">Smart debt recovery made simple — debts, payments and reminders in one app.</p>
            </div>

            <div>
                <h2 class="text-sm font-semibold uppercase tracking-widest text-white">Contact</h2>
                <ul class="mt-4 space-y-2 text-sm">
                    <li><a href="{{ $phoneHref }}" class="hover:text-white hover:underline">Phone: {{ $phoneDisplay }}</a></li>
                    <li><a href="{{ $whatsappHref }}" target="_blank" rel="noopener noreferrer" class="hover:text-white hover:underline">WhatsApp: {{ $whatsappDisplay }}</a></li>
                    <li><a href="mailto:{{ $email }}" class="break-all hover:text-white hover:underline">{{ $email }}</a></li>
                </ul>
            </div>

            <div>
                <h2 class="text-sm font-semibold uppercase tracking-widest text-white">Get the app</h2>
                <ul class="mt-4 space-y-2 text-sm">
                    <li><a href="{{ $playUrl }}" target="_blank" rel="noopener noreferrer" class="hover:text-white hover:underline">Google Play</a></li>
                    <li><a href="{{ route('legal.privacy-policy') }}" class="hover:text-white hover:underline">Privacy Policy</a></li>
                    <li><a href="{{ route('legal.terms-conditions') }}" class="hover:text-white hover:underline">Terms &amp; Conditions</a></li>
                </ul>
            </div>
        </div>
        <div class="border-t border-white/10 py-5 text-center text-xs text-slate-400">
            &copy; {{ now()->year }} DEENDOON. All Rights Reserved.
        </div>
    </footer>

    <script>
        (function () {
            var toggle = document.getElementById('menuToggle');
            var menu = document.getElementById('mobileMenu');
            if (!toggle || !menu) { return; }
            function setOpen(open) {
                menu.classList.toggle('hidden', !open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
            }
            toggle.addEventListener('click', function () {
                setOpen(toggle.getAttribute('aria-expanded') !== 'true');
            });
            menu.addEventListener('click', function (e) {
                if (e.target.tagName === 'A') { setOpen(false); }
            });
        })();
    </script>
</body>
</html>
