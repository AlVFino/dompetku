<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dompetku') · Dompetku</title>
    <meta name="theme-color" content="#15966b">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" href="{{ asset('images/pwa-icon-192.png') }}" type="image/png">
    <link rel="apple-touch-icon" href="{{ asset('images/pwa-icon-192.png') }}">
    <link rel="stylesheet" href="{{ asset('css/dompetku.css') }}">
    <script src="{{ asset('js/dompetku.js') }}" defer></script>
    <script src="{{ asset('js/pwa-register.js') }}" defer></script>
    @pwaHead('pwa-source.png', '#6777ef')
</head>
<body>
    <div class="app-shell">
        <aside class="sidebar">
            <a class="brand" href="{{ route('dashboard') }}">
                <span class="brand-mark">D</span>
                <span>dompetku<span class="brand-dot">.</span></span>
            </a>
            <div class="nav-caption">MENU UTAMA</div>
            <nav class="main-nav" aria-label="Navigasi utama">
                <a class="{{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}">
                    <span class="nav-icon">⌂</span> Dashboard
                </a>
                <a class="{{ request()->routeIs('transactions.*') ? 'active' : '' }}" href="{{ route('transactions.index') }}">
                    <span class="nav-icon">↔</span> Transaksi
                </a>
                <a class="{{ request()->routeIs('categories.*') ? 'active' : '' }}" href="{{ route('categories.index') }}">
                    <span class="nav-icon">▦</span> Kategori
                </a>
                <a class="{{ request()->routeIs('savings.*') ? 'active' : '' }}" href="{{ route('savings.index') }}">
                    <span class="nav-icon">◈</span> Tabungan
                </a>
                <!-- <a class="{{ request()->routeIs('reports.*') ? 'active' : '' }}" href="{{ route('reports.index') }}">
                    <span class="nav-icon">▤</span> Laporan
                </a> -->
            </nav>
            <div class="sidebar-bottom">
                <div class="user-chip">
                    <span class="avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                    <span class="user-chip-copy"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->email }}</small></span>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="logout-button" type="submit"><span class="nav-icon">↪</span> Keluar</button>
                </form>
            </div>
        </aside>

        <main class="main-content">
            <header class="topbar">
                <div>
                    <p class="eyebrow">@yield('eyebrow', 'KEUANGAN PRIBADI')</p>
                    <h1>@yield('page-title', 'Dashboard')</h1>
                </div>
                <div class="topbar-date">{{ now()->translatedFormat('l, d F Y') }}</div>
            </header>

            @if (session('success'))
                <div class="alert alert-success" role="status">{{ session('success') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-error" role="alert">
                    <strong>Periksa kembali data yang dimasukkan.</strong>
                    <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
    @laravelPwa
    @pwaUpdateNotifier
    @pwaInstallButton
</body>
</html>
