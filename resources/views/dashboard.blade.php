@extends('layouts.app')

@section('title', 'Dashboard')
@section('page-title', 'Dashboard')

@section('content')
    <section class="welcome-row">
        <div>
            <h2>Halo, {{ auth()->user()->name }} <span class="wave">✦</span></h2>
            <p class="muted">Ini ringkasan kondisi keuanganmu hari ini.</p>
        </div>
        <a class="button button-primary" href="{{ route('transactions.create') }}"><span class="button-plus">＋</span> Catat transaksi</a>
    </section>

    <section class="summary-grid dashboard-summary">
        <article class="summary-card balance-card">
            <div class="summary-heading"><span>Saldo Utama</span><span class="summary-icon">◈</span></div>
            <div class="summary-amount">Rp {{ number_format($mainBalance, 0, ',', '.') }}</div>
            <div class="balance-caption">Saldo setelah pengeluaran, tidak termasuk tabungan</div>
            @if (! $hasMonthlyOpeningBalance && $selectedMonth === now()->format('Y-m'))
                <form id="opening-balance-form" class="balance-form" method="POST" action="{{ route('budget.reset') }}">
                    @csrf
                    <label for="opening_balance">Saldo awal anggaran bulan terpilih</label>
                    <div class="inline-input">
                        <input id="opening_balance" name="opening_balance" type="text" inputmode="numeric" data-money-input value="{{ old('opening_balance', 0) }}" required>
                        <button class="button button-light button-small" type="submit">Simpan saldo awal</button>
                    </div>
                </form>
            @endif
        </article>
        <article class="summary-card">
            <div class="summary-heading"><span>Total Saldo Tabungan</span><span class="summary-icon icon-green">◈</span></div>
            <div class="summary-amount">Rp {{ number_format($savingsBalance, 0, ',', '.') }}</div>
            <div class="summary-foot"><span class="status-dot green-dot"></span> Seluruh saldo pool, termasuk saldo di kategori target</div>
        </article>
        <article class="summary-card">
            <div class="summary-heading"><span>Pemasukan bruto bulan terpilih</span><span class="summary-icon icon-green">↙</span></div>
            <div class="summary-amount">Rp {{ number_format($monthIncome, 0, ',', '.') }}</div>
            <div class="summary-foot"><span class="status-dot green-dot"></span> Total uang masuk sebelum dikurangi pengeluaran</div>
        </article>
        <article class="summary-card">
            <div class="summary-heading"><span>Pengeluaran bulan terpilih</span><span class="summary-icon icon-orange">↗</span></div>
            <div class="summary-amount">Rp {{ number_format($monthExpense, 0, ',', '.') }}</div>
            <div class="summary-foot"><span class="status-dot orange-dot"></span> Total pengeluaran periode ini</div>
        </article>
    </section>

    <section class="panel budget-panel">
        <div class="panel-heading">
            <div>
                <h2>Anggaran kategori · {{ \Illuminate\Support\Carbon::createFromFormat('Y-m', $selectedMonth)->translatedFormat('F Y') }}</h2>
                <p class="muted">
                    @if ($budgetPeriod)
                        Periode dimulai {{ \Illuminate\Support\Carbon::parse($budgetPeriod->starts_at)->translatedFormat('d F Y') }}.
                    @endif
                    Anggaran tidak berganti otomatis setiap bulan. Reset manual membawa sisa kategori ke periode baru; riwayat dan tabungan tetap tersimpan.
                </p>
            </div>
        </div>
        <form class="budget-month-form" method="GET" action="{{ route('dashboard') }}">
            <label for="budget-month">Pilih bulan anggaran</label>
            <input id="budget-month" name="month" type="month" value="{{ $selectedMonth }}" required>
            <button class="button button-dark button-small" type="submit">Tampilkan</button>
        </form>
        @if ($selectedMonth === now()->format('Y-m') && $hasMonthlyOpeningBalance)
            <form class="balance-form" method="POST" action="{{ route('budget.reset') }}">
                @csrf
                <label for="opening_balance">Dana baru untuk saldo awal periode</label>
                <div class="inline-input">
                    <input id="opening_balance" name="opening_balance" type="text" inputmode="numeric" data-money-input value="{{ old('opening_balance', 0) }}" required>
                    <button class="button button-primary button-small" type="submit">Reset keuangan ulang</button>
                </div>
                <p class="muted">Sisa semua kategori non-tabungan ditambahkan ke nominal ini. Saldo lama di kategori tabungan diteruskan.</p>
            </form>
        @endif
        @if ($hasMonthlyOpeningBalance && ! $hasOpeningAllocation)
            <form id="opening-allocation-form" class="opening-allocation-form" method="POST" action="{{ route('balance.allocations.update') }}" data-opening-allocation-form data-opening-total="{{ $monthlyOpeningBalance }}">
                @csrf
                @method('PUT')
                @if ($budgetPeriod)
                    <input name="period_id" type="hidden" value="{{ $budgetPeriod->id }}">
                    <input name="month" type="hidden" value="{{ $selectedMonth }}">
                @else
                    <input name="month" type="hidden" value="{{ $budgetMonth }}">
                @endif
                <div class="opening-allocation-heading">
                    <div><h3>Bagikan saldo awal ke kategori</h3><p class="muted">Saldo awal Rp {{ number_format($monthlyOpeningBalance, 0, ',', '.') }}. Tentukan nominal tiap kategori hingga totalnya sama.</p></div>
                </div>
                <div class="opening-allocation-fields">
                    @foreach ($budgetCategories as $category)
                        <label for="allocation-{{ $category->id }}">
                            <span>{{ $category->name }}</span>
                            <div class="opening-allocation-input">
                                <span>Rp</span>
                                <input id="allocation-{{ $category->id }}" name="allocations[{{ $category->id }}]" type="text" inputmode="numeric" data-money-input data-allocation-input value="{{ old('allocations.'.$category->id, $monthlyOpeningAmounts[$category->id] ?? 0) }}" required>
                            </div>
                        </label>
                    @endforeach
                </div>
                <div class="opening-allocation-footer">
                    <span data-allocation-summary>Total pembagian: <strong data-allocation-sum>Rp 0</strong><small data-allocation-remaining></small></span>
                    <button class="button button-primary" type="submit">Simpan pembagian saldo</button>
                </div>
            </form>
        @endif
        <div class="budget-grid">
            @foreach ($budgetCategories as $category)
                <div class="budget-item">
                    <span><strong>{{ $category->name }}</strong>@if ($hasOpeningAllocation)<small>{{ number_format($category->monthlyPercentage, 2, ',', '.') }}%</small>@endif</span>
                    <b class="{{ $category->balance <= 0 ? 'budget-zero' : '' }}">Rp {{ number_format($category->balance, 0, ',', '.') }}</b>
                </div>
            @endforeach
        </div>
        @if ($budgetPeriod && $hasOpeningAllocation)
            <form class="sweep-form" method="POST" action="{{ route('budget.sweep') }}">
                @csrf
                <input type="hidden" name="period_id" value="{{ $budgetPeriod->id }}">
                <input type="hidden" name="month" value="{{ $selectedMonth }}">
                <select name="scope" aria-label="Jenis sweep">
                    <option value="month">Pindahkan semua sisa non-tabungan ke tabungan</option>
                    <option value="category">Pindahkan sisa kategori tertentu</option>
                </select>
                <select name="category_id" aria-label="Kategori sumber">
                    <option value="">Pilih kategori sumber</option>
                    @foreach ($budgetCategories as $category)
                        @if (! $category->is_savings)
                            <option value="{{ $category->id }}">{{ $category->name }} (Rp {{ number_format($category->balance, 0, ',', '.') }})</option>
                        @endif
                    @endforeach
                </select>
                <input name="amount" type="text" inputmode="numeric" data-money-input placeholder="Nominal sweep (kosongkan untuk semua sisa)">
                <button class="button button-primary" type="submit">Pindahkan ke tabungan</button>
            </form>
        @endif
    </section>

    <section class="content-grid dashboard-grid">
        <article class="panel chart-panel">
            <div class="panel-heading">
                <div><h2>Arus kas</h2><p class="muted">Aktivitas 7 hari terakhir</p></div>
                <div class="chart-legend"><span><i class="legend-income"></i>Masuk</span><span><i class="legend-expense"></i>Keluar</span></div>
            </div>
            <div class="chart-comparison" aria-label="Perbandingan total pemasukan dan pengeluaran 7 hari terakhir">
                <span class="chart-comparison-income">Masuk <strong>Rp {{ number_format($chartIncomeTotal, 0, ',', '.') }}</strong></span>
                <span class="chart-comparison-expense">Keluar <strong>Rp {{ number_format($chartExpenseTotal, 0, ',', '.') }}</strong></span>
                <span class="chart-comparison-net">Selisih <strong>{{ $chartNetTotal < 0 ? '−' : '+' }}Rp {{ number_format(abs($chartNetTotal), 0, ',', '.') }}</strong></span>
            </div>
            @if ($chartIncomeTotal === 0.0 && $chartExpenseTotal === 0.0)
                <p class="chart-empty">Belum ada transaksi dalam 7 hari terakhir.</p>
            @endif
            <svg class="cashflow-chart" viewBox="0 0 700 200" role="img" aria-label="Grafik batang pemasukan dan pengeluaran 7 hari terakhir">
                <title>Perbandingan pemasukan dan pengeluaran harian</title>
                <line class="cashflow-gridline" x1="20" x2="680" y1="40" y2="40" />
                <line class="cashflow-gridline" x1="20" x2="680" y1="71" y2="71" />
                <line class="cashflow-gridline" x1="20" x2="680" y1="102" y2="102" />
                <line class="cashflow-gridline" x1="20" x2="680" y1="133" y2="133" />
                <line class="cashflow-gridline" x1="20" x2="680" y1="164" y2="164" />
                @foreach ($chartData as $day)
                    @php($center = 50 + ($loop->index * 100))
                    @php($incomeHeight = $day['income_percent'] * 1.24)
                    @php($expenseHeight = $day['expense_percent'] * 1.24)
                    <text class="cashflow-income-label" x="{{ $center }}" y="16" text-anchor="middle" title="Masuk Rp {{ number_format($day['income'], 0, ',', '.') }}">+{{ $day['income_compact'] }}</text>
                    <text class="cashflow-expense-label" x="{{ $center }}" y="28" text-anchor="middle" title="Keluar Rp {{ number_format($day['expense'], 0, ',', '.') }}">−{{ $day['expense_compact'] }}</text>
                    <rect class="cashflow-bar-income" x="{{ $center - 17 }}" y="{{ 164 - $incomeHeight }}" width="14" height="{{ $incomeHeight }}" rx="3">
                        <title>Masuk Rp {{ number_format($day['income'], 0, ',', '.') }}</title>
                    </rect>
                    <rect class="cashflow-bar-expense" x="{{ $center + 3 }}" y="{{ 164 - $expenseHeight }}" width="14" height="{{ $expenseHeight }}" rx="3">
                        <title>Keluar Rp {{ number_format($day['expense'], 0, ',', '.') }}</title>
                    </rect>
                    <text class="cashflow-day-label" x="{{ $center }}" y="186" text-anchor="middle">{{ $day['label'] }}</text>
                @endforeach
            </svg>
        </article>
        <article class="panel donut-panel">
            <div class="panel-heading">
                <div><h2>Pengeluaran per kategori</h2><p class="muted">Bulan terpilih</p></div>
            </div>
            <div class="donut-content">
                <div class="donut-chart" role="img" aria-label="Grafik donat pengeluaran bulan terpilih" style="background: {{ $expenseDonutGradient }}">
                    <div class="donut-center">
                        <small>Total pengeluaran</small>
                        <strong>Rp {{ number_format($expenseDonutTotal, 0, ',', '.') }}</strong>
                    </div>
                </div>
                <div class="donut-legend">
                    @forelse ($expenseDonutSlices as $slice)
                        <div class="donut-legend-item">
                            <span class="donut-legend-name"><i style="background: {{ $slice['color'] }}"></i>{{ $slice['name'] }}</span>
                            <strong>Rp {{ number_format($slice['amount'], 0, ',', '.') }}</strong>
                        </div>
                    @empty
                        <p class="muted">Belum ada pengeluaran bulan ini.</p>
                    @endforelse
                </div>
            </div>
        </article>
    </section>

    <section class="panel table-panel">
        <div class="panel-heading">
            <div><h2>Transaksi terbaru</h2><p class="muted">Aktivitas keuangan terakhirmu</p></div>
            <a class="text-link" href="{{ route('transactions.index') }}">Lihat semua <span>→</span></a>
        </div>
        @include('transactions.partials.table', ['transactions' => $recentTransactions, 'showActions' => false])
    </section>
@endsection
