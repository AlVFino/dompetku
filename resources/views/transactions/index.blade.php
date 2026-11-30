@extends('layouts.app')

@section('title', 'Riwayat transaksi')
@section('page-title', 'Riwayat transaksi')
@section('eyebrow', 'SEMUA AKTIVITAS')

@section('content')
    <section class="panel table-panel">
        <div class="panel-heading">
            <div><h2>Semua transaksi</h2><p class="muted">Temukan dan kelola catatan keuanganmu.</p></div>
            <a class="button button-primary" href="{{ route('transactions.create') }}"><span class="button-plus">＋</span> Catat transaksi</a>
        </div>
        <form class="filter-form" method="GET" action="{{ route('transactions.index') }}">
            <select name="type" aria-label="Jenis transaksi">
                <option value="">Semua jenis</option>
                <option value="income" {{ ($filters['type'] ?? '') === 'income' ? 'selected' : '' }}>Pemasukan</option>
                <option value="expense" {{ ($filters['type'] ?? '') === 'expense' ? 'selected' : '' }}>Pengeluaran</option>
            </select>
            <label>Dari <input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
            <label>Sampai <input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
            <button class="button button-dark button-small" type="submit">Filter</button>
            @if (array_filter($filters))<a class="text-link" href="{{ route('transactions.index') }}">Reset</a>@endif
        </form>
        @include('transactions.partials.table', ['transactions' => $transactions, 'showActions' => true])
        @if ($transactions->hasPages())
            <div class="pagination-wrap">{{ $transactions->links() }}</div>
        @endif
    </section>
@endsection
