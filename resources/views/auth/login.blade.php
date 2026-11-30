@extends('layouts.auth')

@section('title', 'Masuk')

@section('content')
    <p class="eyebrow">SELAMAT DATANG KEMBALI</p>
    <h1>Masuk ke Dompetku</h1>
    <p class="muted auth-intro">Lanjutkan mengatur keuanganmu dengan lebih mudah.</p>

    @if ($errors->any())
        <div class="alert alert-error" role="alert">
            @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('login.store') }}" class="form-stack">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" placeholder="nama@email.com" autocomplete="email" required autofocus>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" placeholder="Masukkan password" autocomplete="current-password" required>
        <label class="checkbox-row"><input type="checkbox" name="remember" value="1"> Ingat saya</label>
        <button class="button button-primary button-full" type="submit">Masuk <span>→</span></button>
    </form>
    <p class="auth-switch">Belum punya akun? <a href="{{ route('register') }}">Daftar sekarang</a></p>
@endsection
