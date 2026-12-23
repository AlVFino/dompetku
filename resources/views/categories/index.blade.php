@extends('layouts.app')

@section('title', 'Kategori')
@section('page-title', 'Kategori')
@section('eyebrow', 'ATUR PENCATATANMU')

@section('content')
    <div class="content-grid category-grid">
        <section class="panel category-list-panel">
            <div class="panel-heading"><div><h2>Kategori transaksi</h2><p class="muted">Kategori membantu mengelompokkan uang masuk dan keluar.</p></div></div>
            <div class="category-list">
                @forelse ($categories as $category)
                    <div class="category-item">
                        <span class="category-type-icon {{ $category->type === 'income' ? 'income-bg' : 'expense-bg' }}">{{ $category->type === 'income' ? '↓' : '↑' }}</span>
                        <span class="category-item-copy">
                            <strong>{{ $category->name }}</strong>
                            <small>{{ $category->type === 'income' ? 'Pemasukan' : 'Pengeluaran' }} · {{ $category->transactions_count }} transaksi{{ $category->type === 'expense' && $hasOpeningAllocation ? ' · '.number_format($category->monthlyPercentage, 2, ',', '.').'%' : '' }}</small>
                            @if ($category->is_savings)
                                <a class="text-link" href="{{ route('savings.index') }}#category-{{ $category->id }}">Kelola di Tabungan →</a>
                            @elseif ($category->type === 'expense')
                                <form method="POST" action="{{ route('categories.update', $category) }}" class="category-edit-form">
                                    @csrf @method('PUT')
                                    <input name="name" value="{{ $category->name }}" maxlength="80" aria-label="Nama kategori" required>
                                    <button class="button button-light button-small" type="submit">Simpan</button>
                                </form>
                            @endif
                        </span>
                        <form method="POST" action="{{ route('categories.destroy', $category) }}" onsubmit="return confirm('Hapus kategori ini? Catatan transaksi tetap tersimpan.')">
                            @csrf @method('DELETE')
                            <button class="icon-button" type="submit" aria-label="Hapus {{ $category->name }}">×</button>
                        </form>
                    </div>
                @empty
                    <div class="empty-state">Belum ada kategori.</div>
                @endforelse
            </div>
        </section>
        <section class="panel form-panel category-form-panel">
            <div class="panel-heading"><div><h2>Tambah kategori</h2><p class="muted">Buat kategori yang sesuai kebutuhanmu.</p></div></div>
            <form method="POST" action="{{ route('categories.store') }}" class="form-stack">
                @csrf
                <label for="name">Nama kategori</label>
                <input id="name" name="name" value="{{ old('name') }}" maxlength="80" placeholder="Contoh: Kesehatan" required>
                <label for="type">Jenis kategori</label>
                <select id="type" name="type" required>
                    <option value="expense" {{ old('type', 'expense') === 'expense' ? 'selected' : '' }}>Pengeluaran</option>
                    <option value="income" {{ old('type') === 'income' ? 'selected' : '' }}>Pemasukan</option>
                </select>
                <button class="button button-primary" type="submit">＋ Tambah kategori</button>
            </form>
        </section>
    </div>

@endsection
