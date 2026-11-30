@extends('layouts.auth')

@section('title', 'Daftar')

@section('content')
    <p class="eyebrow">MULAI KELOLA UANG</p>
    <h1>Buat akun baru</h1>
    <p class="muted auth-intro">Catat setiap pemasukan dan pengeluaranmu.</p>

    @if ($errors->any())
        <div class="alert alert-error" role="alert">
            @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('register.store') }}" class="form-stack">
        @csrf
        <label for="name">Nama lengkap</label>
        <input id="name" name="name" type="text" value="{{ old('name') }}" placeholder="Nama kamu" autocomplete="name" required autofocus>
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" placeholder="nama@email.com" autocomplete="email" required>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" placeholder="Minimal 8 karakter" autocomplete="new-password" required>
        <label for="password_confirmation">Ulangi password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" placeholder="Masukkan ulang password" autocomplete="new-password" required>
        <button class="button button-primary button-full" type="submit">Buat akun <span>→</span></button>
    </form>
    <p class="auth-switch">Sudah punya akun? <a href="{{ route('login') }}">Masuk</a></p>
@endsection
