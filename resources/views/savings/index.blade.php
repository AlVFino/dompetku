@extends('layouts.app')

@section('title', 'Tabungan')
@section('page-title', 'Tabungan')
@section('eyebrow', 'TARGET DAN SALDO TABUNGAN')

@section('content')
    @if ($errors->any())
        <div class="alert alert-error" role="alert">
            <strong>Periksa kembali data yang dimasukkan.</strong>
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <section class="summary-grid savings-summary">
        <article class="summary-card balance-card">
            <div class="summary-heading"><span>Total Saldo Tabungan</span><span class="summary-icon icon-green">◈</span></div>
            <div class="summary-amount">Rp {{ number_format($totalPoolBalance, 0, ',', '.') }}</div>
            <div class="summary-foot">Belum dialokasikan: Rp {{ number_format($availableToAllocate, 0, ',', '.') }}</div>
        </article>
        <article class="summary-card">
            <div class="summary-heading"><span>Total Sudah Terkumpul</span><span class="summary-icon">▦</span></div>
            <div class="summary-amount">Rp {{ number_format($totalCollected, 0, ',', '.') }}</div>
            <div class="summary-foot">Jumlah saldo di seluruh kategori aktif</div>
        </article>
        <article class="summary-card">
            <div class="summary-heading"><span>Total Kekurangan</span><span class="summary-icon icon-orange">◌</span></div>
            <div class="summary-amount">Rp {{ number_format($totalShortfall, 0, ',', '.') }}</div>
            <div class="summary-foot">Akumulasi kekurangan terhadap semua target aktif</div>
        </article>
    </section>

    <section class="panel table-panel">
        <div class="panel-heading savings-table-heading">
            <div><h2>Target tabungan</h2><p class="muted">Kelola target dan progres kategori tabungan.</p></div>
            <div class="savings-header-actions">
                <button class="button button-primary button-small" type="button" data-modal-open="add-category-modal">＋ Tambah Kategori</button>
            </div>
        </div>
        <div class="table-wrap">
            <table class="data-table savings-target-table">
                <thead>
                    <tr>
                        <th>Nama Kategori</th>
                        <th class="amount-cell">Target Nominal</th>
                        <th class="amount-cell">Sudah Dikumpulkan</th>
                        <th class="amount-cell">Belum Dikumpulkan / Kurangnya</th>
                        <th>Progres</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($categories as $category)
                        @php
                            $canComplete = (int) $category->target_amount > 0
                                && $category->collected_amount >= (int) $category->target_amount;
                        @endphp
                        <tr>
                            <td><strong>{{ $category->name }}</strong></td>
                            <td class="amount-cell">
                                {{ (int) $category->target_amount > 0 ? 'Rp '.number_format((float) $category->target_amount, 0, ',', '.') : 'Belum diatur' }}
                            </td>
                            <td class="amount-cell">Rp {{ number_format($category->collected_amount, 0, ',', '.') }}</td>
                            <td class="amount-cell">Rp {{ number_format($category->shortfall_amount, 0, ',', '.') }}</td>
                            <td>
                                @if ($category->target_progress !== null)
                                    <div class="savings-progress" role="progressbar" aria-label="Progres target {{ $category->name }}" aria-valuenow="{{ min(100, (int) $category->target_progress) }}" aria-valuemin="0" aria-valuemax="100">
                                        <span style="width: {{ $category->target_progress }}%"></span>
                                    </div>
                                    <small class="muted">{{ number_format($category->target_progress, 1, ',', '.') }}%</small>
                                @else
                                    <small class="muted">Target belum diatur</small>
                                @endif
                            </td>
                            <td>
                                <div class="savings-action-list">
                                    <button class="button button-light button-small" type="button" data-modal-open="allocate-modal-{{ $category->id }}">Nabung</button>
                                    <form method="POST" action="{{ route('savings.categories.complete', $category) }}" onsubmit="return confirm('Beli atau selesaikan target {{ $category->name }} sebesar Rp {{ number_format((float) $category->target_amount, 0, ',', '.') }}? Saldo pool Tabungan dan saldo kategori ini akan berkurang sebesar target.')">
                                        @csrf
                                        <button class="button button-primary button-small" type="submit" {{ $canComplete ? '' : 'disabled' }}>Beli / Selesai</button>
                                    </form>
                                    <button class="button button-light button-small" type="button" data-modal-open="spend-modal-{{ $category->id }}">Catat Pemakaian</button>
                                    <details>
                                        <summary class="text-link">Kelola</summary>
                                        <div class="savings-row-actions">
                                            <form method="POST" action="{{ route('savings.categories.update', $category) }}" class="form-stack">
                                                @csrf @method('PUT')
                                                <label for="edit-name-{{ $category->id }}">Nama kategori</label>
                                                <input id="edit-name-{{ $category->id }}" name="name" value="{{ $category->name }}" maxlength="80" required>
                                                <label for="edit-target-{{ $category->id }}">Nominal target (Rp)</label>
                                                <input id="edit-target-{{ $category->id }}" name="target_amount" type="text" inputmode="numeric" data-money-input value="{{ (int) $category->target_amount }}" required>
                                                <button class="button button-light button-small" type="submit">Simpan perubahan</button>
                                            </form>
                                            <form method="POST" action="{{ route('savings.categories.destroy', $category) }}" onsubmit="return confirm('Hapus kategori ini? Saldo tersisa akan kembali ke pool belum dialokasikan, sedangkan riwayat mutasinya tetap disimpan.')">
                                                @csrf @method('DELETE')
                                                <button class="button button-danger button-small" type="submit">Hapus kategori</button>
                                            </form>
                                        </div>
                                    </details>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty-state">Belum ada kategori tabungan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel table-panel">
        <div class="panel-heading">
            <div><h2>Riwayat Target Tercapai</h2><p class="muted">Target yang sudah dibeli atau diselesaikan.</p></div>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Nama Kategori</th><th class="amount-cell">Target Nominal</th><th>Tanggal Tercapai / Dibeli</th></tr></thead>
                <tbody>
                    @forelse ($completedCategories as $category)
                        <tr>
                            <td><strong>{{ $category->name }}</strong></td>
                            <td class="amount-cell">Rp {{ number_format((float) $category->target_amount, 0, ',', '.') }}</td>
                            <td class="muted">{{ $category->completed_at?->translatedFormat('d M Y') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty-state">Belum ada target yang tercapai.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel table-panel">
        <div class="panel-heading">
            <div><h2>Riwayat transaksi Tabungan</h2><p class="muted">Mutasi tersimpan terpisah dari pemasukan dan pengeluaran Saldo Utama.</p></div>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Transaksi</th><th>Kategori</th><th>Tanggal</th><th class="amount-cell">Jumlah</th></tr></thead>
                <tbody>
                    @forelse ($mutations as $mutation)
                        @php
                            $labels = [
                                'masuk' => 'Transfer dari Saldo Utama',
                                'alokasi' => 'Alokasi saldo',
                                'keluar' => 'Pemakaian tabungan',
                                'saldo_awal' => 'Saldo awal',
                            ];
                            $isInflow = in_array($mutation->kind, ['masuk', 'saldo_awal'], true)
                                || ($mutation->kind === 'alokasi' && (float) $mutation->amount >= 0);
                            $categoryLabel = $mutation->category_name
                                ?: ($mutation->tabungan?->name ?? $mutation->source_category_name ?? 'Pool Tabungan');
                            $categoryDeleted = $mutation->tabungan_id === null && $mutation->category_name !== null;
                        @endphp
                        <tr>
                            <td><span class="transaction-name"><span class="transaction-icon {{ $isInflow ? 'income-bg' : 'expense-bg' }}">{{ $isInflow ? '↓' : '↑' }}</span><span><strong>{{ $mutation->description ?: ($labels[$mutation->kind] ?? $mutation->kind) }}</strong><small>{{ $labels[$mutation->kind] ?? $mutation->kind }}</small></span></span></td>
                            <td>
                                <span class="category-pill">{{ $categoryLabel }}</span>
                                @if ($categoryDeleted)
                                    <small class="muted">Kategori dihapus. Riwayat tetap tersimpan; saldo tersisa masuk kembali ke pool Tabungan.</small>
                                @endif
                            </td>
                            <td class="muted">{{ $mutation->transaction_date->translatedFormat('d M Y') }}</td>
                            <td class="amount-cell {{ $isInflow ? 'amount-income' : 'amount-expense' }}">{{ $isInflow ? '+' : '−' }} Rp {{ number_format(abs((float) $mutation->amount), 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-state">Belum ada transaksi Tabungan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <dialog id="add-category-modal" class="savings-modal" aria-labelledby="add-category-title">
        <div class="savings-modal-card">
            <div class="panel-heading">
                <div><h2 id="add-category-title">Tambah Kategori</h2><p class="muted">Masukkan nama dan target; saldo awal dari pool bersifat opsional.</p></div>
                <button class="button button-light button-small" type="button" data-modal-close>Tutup</button>
            </div>
            <form method="POST" action="{{ route('savings.categories.store') }}" class="form-stack">
                @csrf
                <input type="hidden" name="_modal" value="add-category-modal">
                <label for="new-category-name">Nama kategori</label>
                <input id="new-category-name" name="name" value="{{ old('_modal') === 'add-category-modal' ? old('name') : '' }}" maxlength="80" placeholder="Contoh: Laptop" required>
                <label for="new-target-amount">Nominal target (Rp)</label>
                <input id="new-target-amount" name="target_amount" type="text" inputmode="numeric" data-money-input value="{{ old('_modal') === 'add-category-modal' ? old('target_amount') : '' }}" placeholder="Contoh: 15000000" required>
                <label for="new-initial-amount">Ambil dari Saldo Tabungan Utama (Rp) <span class="label-optional">(opsional)</span></label>
                <input id="new-initial-amount" name="initial_amount" type="text" inputmode="numeric" data-money-input value="{{ old('_modal') === 'add-category-modal' ? old('initial_amount', 0) : 0 }}" placeholder="Maksimal Rp {{ number_format($availableToAllocate, 0, ',', '.') }}">
                <p class="muted">Nominal awal tidak boleh melebihi target kategori atau saldo pool tersedia (Rp {{ number_format($availableToAllocate, 0, ',', '.') }}).</p>
                <button class="button button-primary" type="submit">＋ Buat kategori</button>
            </form>
        </div>
    </dialog>

    @foreach ($categories as $category)
        <dialog id="allocate-modal-{{ $category->id }}" class="savings-modal" aria-labelledby="allocate-title-{{ $category->id }}">
            <div class="savings-modal-card">
                <div class="panel-heading">
                    <div><h2 id="allocate-title-{{ $category->id }}">Nabung · {{ $category->name }}</h2><p class="muted">Sisa target: Rp {{ number_format($category->shortfall_amount, 0, ',', '.') }} · Saldo pool tersedia: Rp {{ number_format($availableToAllocate, 0, ',', '.') }}.</p></div>
                    <button class="button button-light button-small" type="button" data-modal-close>Tutup</button>
                </div>
                <form method="POST" action="{{ route('savings.categories.allocate', ['category' => $category]) }}" class="form-stack">
                    @csrf
                    <input type="hidden" name="_modal" value="allocate-modal-{{ $category->id }}">
                    <label for="allocate-amount-{{ $category->id }}">Nominal yang ditabung (Rp)</label>
                    <input id="allocate-amount-{{ $category->id }}" name="amount" type="text" inputmode="numeric" data-money-input value="{{ old('_modal') === 'allocate-modal-'.$category->id ? old('amount') : '' }}" placeholder="Maksimal Rp {{ number_format(min($category->shortfall_amount, $availableToAllocate), 0, ',', '.') }}" required>
                    <label for="allocate-date-{{ $category->id }}">Tanggal</label>
                    <input id="allocate-date-{{ $category->id }}" name="transaction_date" type="date" value="{{ old('_modal') === 'allocate-modal-'.$category->id ? old('transaction_date', now()->toDateString()) : now()->toDateString() }}" required>
                    <label for="allocate-description-{{ $category->id }}">Keterangan <span class="label-optional">(opsional)</span></label>
                    <input id="allocate-description-{{ $category->id }}" name="description" maxlength="255" value="{{ old('_modal') === 'allocate-modal-'.$category->id ? old('description') : '' }}">
                    <button class="button button-primary" type="submit">Simpan tabungan</button>
                </form>
            </div>
        </dialog>

        <dialog id="spend-modal-{{ $category->id }}" class="savings-modal" aria-labelledby="spend-title-{{ $category->id }}">
            <div class="savings-modal-card">
                <div class="panel-heading">
                    <div><h2 id="spend-title-{{ $category->id }}">Catat Pemakaian · {{ $category->name }}</h2><p class="muted">Saldo kategori saat ini: Rp {{ number_format($category->collected_amount, 0, ',', '.') }}.</p></div>
                    <button class="button button-light button-small" type="button" data-modal-close>Tutup</button>
                </div>
                <form method="POST" action="{{ route('savings.spend') }}" class="form-stack">
                    @csrf
                    <input type="hidden" name="_modal" value="spend-modal-{{ $category->id }}">
                    <input type="hidden" name="tabungan_id" value="{{ $category->id }}">
                    <label for="spend-amount-{{ $category->id }}">Jumlah pemakaian (Rp)</label>
                    <input id="spend-amount-{{ $category->id }}" name="amount" type="text" inputmode="numeric" data-money-input value="{{ old('_modal') === 'spend-modal-'.$category->id ? old('amount') : '' }}" required>
                    <label for="spend-description-{{ $category->id }}">Keterangan <span class="label-optional">(opsional)</span></label>
                    <input id="spend-description-{{ $category->id }}" name="description" maxlength="255" value="{{ old('_modal') === 'spend-modal-'.$category->id ? old('description') : '' }}" placeholder="Contoh: Membeli laptop">
                    <label for="spend-date-{{ $category->id }}">Tanggal</label>
                    <input id="spend-date-{{ $category->id }}" name="transaction_date" type="date" value="{{ old('_modal') === 'spend-modal-'.$category->id ? old('transaction_date', now()->toDateString()) : now()->toDateString() }}" required>
                    <button class="button button-primary" type="submit">Catat pemakaian</button>
                </form>
            </div>
        </dialog>
    @endforeach

    <script>
        document.querySelectorAll('[data-modal-open]').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById(button.dataset.modalOpen)?.showModal();
            });
        });

        document.querySelectorAll('[data-modal-close]').forEach((button) => {
            button.addEventListener('click', () => button.closest('dialog')?.close());
        });

        document.querySelectorAll('.savings-modal').forEach((dialog) => {
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog) dialog.close();
            });
        });

        const modalToReopen = @json(old('_modal'));
        if (modalToReopen) document.getElementById(modalToReopen)?.showModal();
    </script>
@endsection
