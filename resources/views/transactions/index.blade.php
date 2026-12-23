@extends('layouts.app')

@section('title', 'Riwayat transaksi')
@section('page-title', 'Riwayat transaksi')
@section('eyebrow', 'SEMUA AKTIVITAS')

@section('content')
    <section class="panel table-panel">
        <div class="panel-heading">
            <div><h2>Transaksi Saldo Utama</h2><p class="muted">Catatan pemasukan dan pengeluaran Saldo Utama.</p></div>
            <a class="button button-primary" href="{{ route('transactions.create') }}"><span class="button-plus">＋</span> Catat transaksi</a>
        </div>
        <form class="filter-form" method="GET" action="{{ route('transactions.index') }}">
            <label>Kategori
            <select name="type" aria-label="Jenis transaksi">
                <option value="">Semua jenis</option>
                <option value="income" {{ ($filters['type'] ?? '') === 'income' ? 'selected' : '' }}>Pemasukan</option>
                <option value="expense" {{ ($filters['type'] ?? '') === 'expense' ? 'selected' : '' }}>Pengeluaran</option>
            </select>
            </label>
            <label>Dari <input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
            <label>Sampai <input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
            <div style="display: flex; gap: 10px; align-items: center;">
            <button class="button button-dark button-small" type="submit">Filter</button>
            @if (array_filter($filters))<a class="text-link" style="text-decoration: none; background-color: red; color: white; padding: 9px 13px; border-radius: 10px;" href="{{ route('transactions.index') }}">Reset</a>@endif
            <a class="button button-primary button-small" href="{{ route('transactions.export', array_filter($filters)) }}" title="Unduh transaksi sesuai filter">
                <span aria-hidden="true">↓</span> Ekspor Excel
            </a>
            </div>
        </form>
        @include('transactions.partials.table', ['transactions' => $transactions, 'showActions' => true])
        @if ($transactions->hasPages())
            <div class="pagination-wrap">{{ $transactions->links() }}</div>
        @endif
    </section>

    <section class="panel table-panel">
        <div class="panel-heading">
            <div><h2>Riwayat transaksi Tabungan</h2><p class="muted">Semua mutasi target dan pool Tabungan, terpisah dari laporan Saldo Utama.</p></div>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Transaksi</th><th>Kategori</th><th>Tanggal</th><th class="amount-cell">Jumlah</th></tr></thead>
                <tbody>
                    @forelse ($savingsTransactions as $mutation)
                        @php
                            $labels = [
                                'masuk' => 'Transfer masuk Tabungan',
                                'alokasi' => 'Nabung / alokasi target',
                                'keluar' => 'Pemakaian Tabungan',
                            ];
                            $isInflow = in_array($mutation->kind, ['masuk', 'saldo_awal', 'alokasi'], true);
                            $categoryLabel = $mutation->category_name
                                ?: ($mutation->tabungan?->name ?? $mutation->source_category_name ?? 'Pool Tabungan');
                        @endphp
                        <tr>
                            <td><span class="transaction-name"><span class="transaction-icon {{ $isInflow ? 'income-bg' : 'expense-bg' }}">{{ $isInflow ? '↓' : '↑' }}</span><span><strong>{{ $mutation->description ?: ($labels[$mutation->kind] ?? $mutation->kind) }}</strong><small>{{ $labels[$mutation->kind] ?? $mutation->kind }}</small></span></span></td>
                            <td>
                                <span class="category-pill">{{ $categoryLabel }}</span>
                                @if ($mutation->source_category_name)
                                    <small class="muted">Dari {{ $mutation->source_category_name }}</small>
                                @endif
                            </td>
                            <td class="muted">{{ $mutation->transaction_date->translatedFormat('d M Y') }}</td>
                            <td class="amount-cell {{ $isInflow ? 'amount-income' : 'amount-expense' }}">{{ $isInflow ? '+' : '−' }} Rp {{ number_format(abs((float) $mutation->amount), 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-state">Belum ada riwayat transaksi Tabungan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($savingsTransactions->hasPages())
            <div class="pagination-wrap">{{ $savingsTransactions->links() }}</div>
        @endif
    </section>
@endsection
