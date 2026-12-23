<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Services\BudgetAllocator;
use App\Services\SavingsPool;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Exports\TransactionExport;
use Maatwebsite\Excel\Facades\Excel;

class TransactionController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $pairedTransactionIds = $user->tabunganTransaksis()
            ->where('source_key', 'like', 'main-transaction:%')
            ->pluck('source_key')
            ->map(fn (string $sourceKey) => (int) substr($sourceKey, strlen('main-transaction:')))
            ->all();
        $query = $user->transactions()
            ->whereNotIn('id', $pairedTransactionIds)
            ->with('category')
            ->latest('transaction_date')
            ->latest('id');

        if ($request->filled('type') && in_array($request->input('type'), ['income', 'expense'], true)) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('from')) {
            $query->whereDate('transaction_date', '>=', $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('transaction_date', '<=', $request->input('to'));
        }

        return view('transactions.index', [
            'transactions' => $query->paginate(15)->withQueryString(),
            'savingsTransactions' => $user->tabunganTransaksis()
                ->with(['tabungan', 'sourceCategory'])
                ->where('kind', '!=', 'saldo_awal')
                ->latest('transaction_date')
                ->latest('id')
                ->paginate(15, ['*'], 'savings_page')
                ->withQueryString(),
            'filters' => $request->only(['type', 'from', 'to']),
        ]);
    }

    public function create(Request $request): View
    {
        $user = $request->user();
        $month = now()->format('Y-m');
        $period = $this->activePeriod($user);
        $budgetMonth = $period ? substr($period->starts_at, 0, 7) : $month;

        return view('transactions.create', [
            'categories' => $user->categories()->where('type', 'expense')->orderBy('name')->get(),
            'categoryBalances' => $this->categoryBalances($request, $period, $budgetMonth),
            'canRecordIncome' => $period
                ? $this->hasCompletedPeriodAllocation($user, (int) $period->id)
                : $this->hasCompletedOpeningAllocation($user, $budgetMonth),
        ]);
    }

    private function categoryBalances(Request $request, ?object $period, string $month): array
    {
        $allocator = app(BudgetAllocator::class);
        $balances = [];
        foreach ($request->user()->categories()->where('type', 'expense')->get() as $category) {
            $balances[$category->id] = $period
                ? $allocator->periodBalance($request->user(), $category, (int) $period->id)
                : $allocator->categoryBalance($request->user(), $category, $month);
        }
        return $balances;
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['income', 'expense'])],
            'category_id' => [
                'required',
                'integer',
                Rule::exists('categories', 'id')
                    ->where('user_id', $request->user()->id)
                    ->where('type', 'expense'),
            ],
            'amount' => ['required', 'integer', 'gt:0', 'max:9999999999999'],
            'description' => ['nullable', 'string', 'max:255'],
            'transaction_date' => ['required', 'date'],
        ]);

        $user = $request->user();
        $amount = (int) $validated['amount'];
        $transactionDate = $validated['transaction_date'];
        $month = substr($transactionDate, 0, 7);
        $period = $this->activePeriod($user);
        $budgetMonth = $period ? substr($period->starts_at, 0, 7) : $month;

        DB::transaction(function () use ($user, $validated, $amount, $transactionDate, $budgetMonth, $period) {
            $hasBudget = $period
                ? $this->hasCompletedPeriodAllocation($user, (int) $period->id)
                : $this->hasCompletedOpeningAllocation($user, $budgetMonth);
            if ($validated['type'] === 'income' && ! $hasBudget) {
                throw ValidationException::withMessages([
                    'type' => 'Simpan saldo awal dan pembagian kategori di dashboard sebelum mencatat pemasukan.',
                ]);
            }

            $category = $user->categories()
                ->where('type', 'expense')
                ->lockForUpdate()
                ->findOrFail($validated['category_id']);

            if ($category->is_savings) {
                app(SavingsPool::class)->ensureLegacyPoolBaseline(
                    $user,
                    $period ? (int) $period->id : null,
                    $budgetMonth
                );
            }

            if ($validated['type'] === 'expense') {
                $available = $period
                    ? app(BudgetAllocator::class)->periodBalance($user, $category, (int) $period->id)
                    : app(BudgetAllocator::class)->categoryBalance($user, $category, $budgetMonth);
                if ($available <= 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'Sisa saldo kategori '.$category->name.' sudah Rp0. Pengeluaran tidak dapat dicatat.',
                    ]);
                }
                if ($amount > $available) {
                    throw ValidationException::withMessages([
                        'amount' => 'Nominal melebihi sisa saldo kategori '.$category->name.' sebesar Rp'.number_format($available, 0, ',', '.').'.',
                    ]);
                }
            }

            $transaction = $user->transactions()->create([
                ...$validated,
                'amount' => $amount,
                'budget_period_id' => $period?->id,
            ]);

            if ($validated['type'] === 'income') {
                app(BudgetAllocator::class)->addIncomeToCategory(
                    $user,
                    $category,
                    $budgetMonth,
                    $amount,
                    $transaction->id,
                    $period ? (int) $period->id : null
                );
            }

            if ($category->is_savings) {
                app(SavingsPool::class)->recordLegacyCategoryTransaction(
                    $user,
                    $category,
                    $validated['type'] === 'expense' ? 'keluar' : 'masuk',
                    $amount,
                    $transactionDate,
                    $period ? (int) $period->id : null,
                    (int) $transaction->id,
                    $validated['description'] ?? null
                );
            }
        });

        return redirect()->route('transactions.index')->with('success', 'Transaksi berhasil dicatat.');
    }

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 404);
        if ($transaction->category?->is_savings) {
            return redirect()->route('savings.index')
                ->withErrors(['transaction' => 'Riwayat transaksi tabungan lama dipertahankan dan tidak dihapus dari menu transaksi utama.']);
        }

        DB::transaction(function () use ($request, $transaction) {
            $request->user()->budgetAllocations()
                ->whereIn('source_type', ['income', 'opening'])
                ->where('source_id', $transaction->id)
                ->delete();
            $transaction->delete();
        });

        return redirect()->route('transactions.index')->with('success', 'Transaksi berhasil dihapus.');
    }

    private function hasCompletedOpeningAllocation($user, string $month): bool
    {
        $categoryCount = $user->categories()->where('type', 'expense')->count();
        if ($categoryCount === 0 || ! DB::table('opening_balances')
            ->where('user_id', $user->id)
            ->where('month', $month)
            ->exists()) {
            return false;
        }

        return $user->budgetAllocations()
            ->where('month', $month)
            ->where('source_type', 'opening')
            ->distinct()
            ->count('category_id') === $categoryCount;
    }

    private function activePeriod($user): ?object
    {
        return DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    private function hasCompletedPeriodAllocation($user, int $periodId): bool
    {
        $categoryCount = $user->categories()->where('type', 'expense')->count();

        return $categoryCount > 0
            && $user->budgetAllocations()
            ->where('budget_period_id', $periodId)
            ->where('source_type', 'opening')
            ->distinct()
            ->count('category_id') === $categoryCount;
    }

    public function export()
    {
        return Excel::download(new TransactionExport, 'transactions.xlsx');
    }
}
