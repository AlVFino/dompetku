<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') · Dompetku</title>
    <meta name="theme-color" content="#15966b">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" href="{{ asset('images/pwa-icon-192.png') }}" type="image/png">
    <link rel="apple-touch-icon" href="{{ asset('images/pwa-icon-192.png') }}">
    <link rel="stylesheet" href="{{ asset('css/dompetku.css') }}">
    <script src="{{ asset('js/pwa-register.js') }}" defer></script>
</head>
<body class="auth-page">
    <main class="auth-wrap">
        <a class="brand auth-brand" href="{{ route('login') }}"><span class="brand-mark">D</span><span>dompetku<span class="brand-dot">.</span></span></a>
        <section class="auth-card">
            @yield('content')
        </section>
        <p class="auth-footnote">Atur uangmu, tenangkan pikiranmu.</p>
    </main>
</body>
</html>
