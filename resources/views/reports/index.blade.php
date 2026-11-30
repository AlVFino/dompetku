@extends('layouts.app')

@section('title', 'Laporan')
@section('page-title', 'Laporan keuangan')
@section('eyebrow', 'KENALI POLA KEUANGANMU')

@section('content')
    <section class="panel report-filter-panel">
        <form class="report-filter" method="GET" action="{{ route('reports.index') }}">
            <label for="period">Periode laporan</label>
            <select id="period" name="period">
                <option value="daily" {{ $period === 'daily' ? 'selected' : '' }}>Harian</option>
                <option value="weekly" {{ $period === 'weekly' ? 'selected' : '' }}>Mingguan</option>
                <option value="monthly" {{ $period === 'monthly' ? 'selected' : '' }}>Bulanan</option>
                <option value="yearly" {{ $period === 'yearly' ? 'selected' : '' }}>Tahunan</option>
            </select>
            <label for="date">Pilih tanggal</label>
            <input id="date" name="date" type="date" value="{{ $selectedDate->toDateString() }}">
            <button class="button button-primary button-small" type="submit">Tampilkan</button>
        </form>
        <p class="report-date-label">{{ $start->translatedFormat('d F Y') }} — {{ $end->translatedFormat('d F Y') }}</p>
    </section>

    <section class="summary-grid report-summary">
        <article class="summary-card"><div class="summary-heading"><span>Total pemasukan</span><span class="summary-icon icon-green">↙</span></div><div class="summary-amount amount-income">Rp {{ number_format($income, 0, ',', '.') }}</div><div class="summary-foot">Pada periode terpilih</div></article>
        <article class="summary-card"><div class="summary-heading"><span>Total pengeluaran</span><span class="summary-icon icon-orange">↗</span></div><div class="summary-amount amount-expense">Rp {{ number_format($expense, 0, ',', '.') }}</div><div class="summary-foot">Pada periode terpilih</div></article>
        <article class="summary-card"><div class="summary-heading"><span>Selisih</span><span class="summary-icon icon-purple">＝</span></div><div class="summary-amount {{ $income - $expense >= 0 ? 'amount-income' : 'amount-expense' }}">Rp {{ number_format($income - $expense, 0, ',', '.') }}</div><div class="summary-foot">Pemasukan dikurangi pengeluaran</div></article>
    </section>

    <section class="content-grid report-grid">
        <article class="panel chart-panel">
            <div class="panel-heading"><div><h2>Perbandingan arus kas</h2><p class="muted">Pemasukan dan pengeluaran tiap {{ $period === 'yearly' ? 'bulan' : 'hari' }}</p></div><div class="chart-legend"><span><i class="legend-income"></i>Masuk</span><span><i class="legend-expense"></i>Keluar</span></div></div>
            <div class="bar-chart report-chart" aria-label="Grafik arus kas periode terpilih">
                @foreach ($chartData as $bucket)
                    <div class="bar-column">
                        <div class="bars">
                            <span class="bar bar-income" title="Masuk Rp {{ number_format($bucket['income'], 0, ',', '.') }}" style="height: {{ $bucket['income_percent'] }}%"></span>
                            <span class="bar bar-expense" title="Keluar Rp {{ number_format($bucket['expense'], 0, ',', '.') }}" style="height: {{ $bucket['expense_percent'] }}%"></span>
                        </div>
                        <span class="bar-label">{{ $bucket['label'] }}</span>
                    </div>
                @endforeach
            </div>
        </article>
        <article class="panel category-breakdown">
            <div class="panel-heading"><div><h2>Pengeluaran teratas</h2><p class="muted">Berdasarkan kategori</p></div></div>
            @forelse ($categoryTotals as $category)
                <div class="breakdown-row"><span>{{ $category['name'] }}</span><strong>Rp {{ number_format($category['amount'], 0, ',', '.') }}</strong></div>
            @empty
                <div class="empty-state compact-empty">Belum ada pengeluaran di periode ini.</div>
            @endforelse
        </article>
    </section>

    <section class="panel table-panel">
        <div class="panel-heading"><div><h2>Detail transaksi</h2><p class="muted">{{ $transactions->count() }} transaksi pada periode ini</p></div><a class="text-link" href="{{ route('transactions.index') }}">Buka riwayat →</a></div>
        @include('transactions.partials.table', ['transactions' => $transactions, 'showActions' => false])
    </section>
@endsection
