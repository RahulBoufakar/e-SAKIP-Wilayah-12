<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Dashboard') — {{ $pengaturanAplikasi->nama_aplikasi }}</title>

    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Pasang tema sebelum render supaya tidak berkedip terang → gelap. Default mengikuti OS. --}}
    <script>
        (function () {
            var t = null;
            try { t = localStorage.getItem('tema'); } catch (e) {}
            if (t === 'gelap' || (t === null && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
    @vite([
        'resources/css/app.css',
        'resources/js/app.js',
    ])

    @if ($pengaturanAplikasi->favicon_url)
        <link rel="icon" href="{{ $pengaturanAplikasi->favicon_url }}">
    @endif

    <style>
        [x-cloak] { display: none !important; }
        body { -webkit-font-smoothing: antialiased; }
    </style>
    @stack('styles')

    @stack('head')
</head>
<body class="h-full bg-slate-100 font-sans text-ink-900 antialiased">

    {{-- x-cloak di sini: seluruh layout disembunyikan sampai Alpine selesai
         membaca status sidebar dari localStorage, jadi tidak ada frame di mana
         sidebar/navbar sempat tampil di ukuran default sebelum "melompat" ke
         ukuran tersimpan. --}}
    <div
        x-data="{
            desktopCollapsed: JSON.parse(localStorage.getItem('desktopCollapsed') ?? 'false'),
            init() {
                this.$watch('desktopCollapsed', (value) => {
                    localStorage.setItem('desktopCollapsed', JSON.stringify(value));
                });
            },
        }"
        x-cloak
        class="min-h-screen flex"
    >

        @include('admin.layout.sidebar')

        <div
            class="flex-1 flex flex-col min-w-0 transition-all duration-300 ease-in-out"
            :class="desktopCollapsed ? 'lg:pl-20' : 'lg:pl-72'"
        >
            @include('admin.layout.navbar')

            <main class="flex-1 px-4 py-6 sm:px-6 lg:px-8">
                <div class="mx-auto max-w-7xl">
                    @yield('content')
                </div>
            </main>
        </div>

    </div>

    <x-feedback-popup />

    @stack('scripts')
</body>
</html>