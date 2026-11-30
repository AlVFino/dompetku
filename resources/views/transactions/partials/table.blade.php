<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>Transaksi</th><th>Kategori</th><th>Tanggal</th><th class="amount-cell">Jumlah</th>@if ($showActions ?? false)<th></th>@endif</tr></thead>
        <tbody>
        @forelse ($transactions as $transaction)
            <tr>
                <td><span class="transaction-name"><span class="transaction-icon {{ $transaction->type === 'income' ? 'income-bg' : 'expense-bg' }}">{{ $transaction->type === 'income' ? '↓' : '↑' }}</span><span><strong>{{ $transaction->description ?: ($transaction->category?->name ?? 'Transaksi') }}</strong><small>{{ $transaction->type === 'income' ? 'Pemasukan' : 'Pengeluaran' }}</small></span></span></td>
                <td><span class="category-pill">{{ $transaction->category?->name ?? 'Kategori dihapus' }}</span></td>
                <td class="muted">{{ $transaction->transaction_date->translatedFormat('d M Y') }}</td>
                <td class="amount-cell {{ $transaction->type === 'income' ? 'amount-income' : 'amount-expense' }}">{{ $transaction->type === 'income' ? '+' : '−' }} Rp {{ number_format((float) $transaction->amount, 0, ',', '.') }}</td>
                @if ($showActions ?? false)
                    <td class="row-action"><form method="POST" action="{{ route('transactions.destroy', $transaction) }}" onsubmit="return confirm('Hapus transaksi ini?')">@csrf @method('DELETE')<button class="icon-button" type="submit" aria-label="Hapus transaksi">×</button></form></td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ ($showActions ?? false) ? 5 : 4 }}" class="empty-state">Belum ada transaksi pada periode ini.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
