<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Services\BudgetAllocator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    public function index(Request $request): View
    {
        $query = $request->user()->transactions()->with('category')->latest('transaction_date')->latest('id');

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
            'filters' => $request->only(['type', 'from', 'to']),
        ]);
    }

    public function create(Request $request): View
    {
        $user = $request->user();
        $month = now()->format('Y-m');

        return view('transactions.create', [
            'categories' => $user->categories()->where('type', 'expense')->orderBy('name')->get(),
            'categoryBalances' => $this->categoryBalances($request),
            'canRecordIncome' => $this->hasCompletedOpeningAllocation($user, $month),
        ]);
    }

    private function categoryBalances(Request $request): array
    {
        $month = now()->format('Y-m');
        $allocator = app(BudgetAllocator::class);
        $balances = [];
        foreach ($request->user()->categories()->where('type', 'expense')->get() as $category) {
            $balances[$category->id] = $allocator->categoryBalance($request->user(), $category, $month);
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

        DB::transaction(function () use ($user, $validated, $amount, $month) {
            if ($validated['type'] === 'income' && ! $this->hasCompletedOpeningAllocation($user, $month)) {
                throw ValidationException::withMessages([
                    'type' => 'Simpan saldo awal dan pembagian kategori di dashboard sebelum mencatat pemasukan.',
                ]);
            }

            if ($validated['type'] === 'expense') {
                $category = $user->categories()
                    ->where('type', 'expense')
                    ->lockForUpdate()
                    ->findOrFail($validated['category_id']);
                $available = app(BudgetAllocator::class)->categoryBalance($user, $category, $month);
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
            ]);

            if ($validated['type'] === 'income') {
                $category = $user->categories()
                    ->where('type', 'expense')
                    ->lockForUpdate()
                    ->findOrFail($validated['category_id']);
                app(BudgetAllocator::class)->addIncomeToCategory($user, $category, $month, $amount, $transaction->id);
            }
        });

        return redirect()->route('transactions.index')->with('success', 'Transaksi berhasil dicatat.');
    }

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 404);
        DB::transaction(function () use ($request, $transaction) {
            $request->user()->budgetAllocations()
                ->where('source_type', 'income')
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
}
