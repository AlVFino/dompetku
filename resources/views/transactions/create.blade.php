@extends('layouts.app')

@section('title', 'Catat transaksi')
@section('page-title', 'Catat transaksi')
@section('eyebrow', 'PENCATATAN')

@section('content')
    <div class="form-page">
        <section class="panel form-panel">
            <div class="panel-heading"><div><h2>Transaksi baru</h2><p class="muted">Isi detail pemasukan atau pengeluaranmu.</p></div></div>
            <form method="POST" action="{{ route('transactions.store') }}" class="form-stack" data-transaction-form>
                @csrf
                <label for="type">Jenis transaksi</label>
                <div class="type-choice">
                    <label class="type-option"><input type="radio" name="type" value="expense" {{ old('type', request('type', 'expense')) !== 'income' || ! $canRecordIncome ? 'checked' : '' }} required><span>↗ Pengeluaran</span></label>
                    <label class="type-option"><input type="radio" name="type" value="income" {{ $canRecordIncome && old('type', request('type')) === 'income' ? 'checked' : '' }} {{ $canRecordIncome ? '' : 'disabled' }} required><span>↙ Pemasukan</span></label>
                </div>
                @unless ($canRecordIncome)
                    <p class="muted income-setup-notice">Pemasukan dapat dicatat setelah saldo awal bulan dibagi ke kategori melalui dashboard.</p>
                @endunless
                <label for="amount">Jumlah (Rp)</label>
                <input id="amount" name="amount" type="text" inputmode="numeric" data-money-input value="{{ old('amount') }}" placeholder="Contoh: 50000" required>
                <p class="budget-warning" data-budget-warning role="status" hidden></p>
                <label for="category_id" data-transaction-category-label>Kategori pengeluaran</label>
                <select id="category_id" name="category_id" required>
                    <option value="">Pilih kategori anggaran</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" data-month="{{ now()->format('Y-m') }}" data-balance="{{ $categoryBalances[$category->id] ?? 0 }}" {{ (string) old('category_id') === (string) $category->id ? 'selected' : '' }}>{{ $category->name }} · Sisa Rp {{ number_format($categoryBalances[$category->id] ?? 0, 0, ',', '.') }}</option>
                    @endforeach
                </select>
                <label for="description">Keterangan <span class="label-optional">(opsional)</span></label>
                <input id="description" name="description" type="text" value="{{ old('description') }}" maxlength="255" placeholder="Contoh: Makan siang">
                <label for="transaction_date">Tanggal</label>
                <input id="transaction_date" name="transaction_date" type="date" value="{{ old('transaction_date', now()->toDateString()) }}" required>
                <div class="form-actions"><a class="button button-outline" href="{{ route('transactions.index') }}">Batal</a><button class="button button-primary" type="submit">Simpan transaksi</button></div>
            </form>
        </section>
        <aside class="helper-card"><span class="helper-icon">✦</span><h3>Catat secara rutin</h3><p>Transaksi yang tercatat membantu kamu memahami kebiasaan dan menjaga saldo tetap akurat.</p><a class="text-link" href="{{ route('categories.index') }}">Kelola kategori →</a></aside>
    </div>
@endsection
