<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use App\Services\BudgetAllocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $month = $validated['month'] ?? Carbon::today()->format('Y-m');
        $monthStart = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $monthlyOpeningBalance = DB::table('opening_balances')
            ->where('user_id', $user->id)
            ->where('month', $month)
            ->value('amount');
        $openingAllocations = $user->budgetAllocations()
            ->where('month', $month)
            ->where('source_type', 'opening')
            ->pluck('amount', 'category_id');
        $budgetCategories = $user->categories()
            ->where('type', 'expense')
            ->orderBy('name')
            ->get();
        $hasOpeningAllocation = $monthlyOpeningBalance !== null
            && $budgetCategories->isNotEmpty()
            && $user->budgetAllocations()
                ->where('month', $month)
                ->where('source_type', 'opening')
                ->distinct()
                ->count('category_id') === $budgetCategories->count();
        $monthTransactions = $user->transactions()
            ->with('category')
            ->whereBetween('transaction_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->get(['category_id', 'type', 'amount', 'transaction_date']);

        $income = (float) $monthTransactions->where('type', 'income')->sum('amount')
            + (float) ($monthlyOpeningBalance ?? 0);
        $expense = (float) $monthTransactions->where('type', 'expense')->sum('amount');
        $expenseCategories = $monthTransactions
            ->where('type', 'expense')
            ->groupBy(fn ($transaction) => $transaction->category?->name ?? 'Kategori dihapus')
            ->map(fn ($transactions, $name) => [
                'name' => $name,
                'amount' => (float) $transactions->sum('amount'),
            ])
            ->sortByDesc('amount')
            ->values();
        $donutColors = ['#34b982', '#f0ad70', '#8374d9', '#e47782', '#5c9fe2', '#e6c45f', '#4fbdbe', '#a987cf'];
        $expenseDonutSlices = [];
        $donutOffset = 0;
        foreach ($expenseCategories as $index => $category) {
            $donutOffset += $expense > 0 ? ($category['amount'] / $expense) * 100 : 0;
            $expenseDonutSlices[] = [
                ...$category,
                'color' => $donutColors[$index % count($donutColors)],
                'start' => $index === 0 ? 0 : $expenseDonutSlices[$index - 1]['end'],
                'end' => $index === $expenseCategories->count() - 1 ? 100 : $donutOffset,
            ];
        }
        $expenseDonutGradient = $expenseDonutSlices
            ? 'conic-gradient('.implode(', ', array_map(
                fn (array $slice) => $slice['color'].' '.$slice['start'].'% '.$slice['end'].'%',
                $expenseDonutSlices
            )).')'
            : 'conic-gradient(#e9efeb 0% 100%)';

        $start = Carbon::today()->subDays(6);
        $chartTransactions = $user->transactions()
            ->whereBetween('transaction_date', [$start->toDateString(), Carbon::today()->toDateString()])
            ->get(['type', 'amount', 'transaction_date']);
        $chartIncomeTotal = (float) $chartTransactions->where('type', 'income')->sum('amount');
        $chartExpenseTotal = (float) $chartTransactions->where('type', 'expense')->sum('amount');
        $chartData = collect(range(0, 6))->map(function (int $offset) use ($start, $chartTransactions) {
            $date = $start->copy()->addDays($offset);
            $transactions = $chartTransactions->filter(
                fn ($transaction) => $transaction->transaction_date->toDateString() === $date->toDateString()
            );

            return [
                'label' => $date->translatedFormat('D'),
                'income' => (float) $transactions->where('type', 'income')->sum('amount'),
                'expense' => (float) $transactions->where('type', 'expense')->sum('amount'),
            ];
        });
        $maximum = max(1, (float) $chartData->max(fn (array $day) => max($day['income'], $day['expense'])));
        $chartData = $chartData->map(function (array $day) use ($maximum) {
            $day['income_percent'] = $day['income'] > 0 ? max(3, ($day['income'] / $maximum) * 100) : 0;
            $day['expense_percent'] = $day['expense'] > 0 ? max(3, ($day['expense'] / $maximum) * 100) : 0;
            $day['income_compact'] = $this->compactAmount($day['income']);
            $day['expense_compact'] = $this->compactAmount($day['expense']);

            return $day;
        });

        $allocator = app(BudgetAllocator::class);
        $budgetCategories = $budgetCategories
            ->map(function ($category) use ($allocator, $user, $month, $openingAllocations, $monthlyOpeningBalance) {
                $category->balance = $allocator->categoryBalance($user, $category, $month);
                $openingAmount = (int) ($openingAllocations[$category->id] ?? 0);
                $category->monthlyPercentage = (float) $monthlyOpeningBalance > 0
                    ? ($openingAmount / (float) $monthlyOpeningBalance) * 100
                    : 0;
                return $category;
            });
        $mainBalance = (int) $budgetCategories->where('is_savings', false)->sum('balance');
        $savingsBalance = (int) $budgetCategories->where('is_savings', true)->sum('balance');

        return view('dashboard', [
            'mainBalance' => $mainBalance,
            'savingsBalance' => $savingsBalance,
            'monthIncome' => $income,
            'monthExpense' => $expense,
            'expenseDonutSlices' => $expenseDonutSlices,
            'expenseDonutTotal' => $expense,
            'expenseDonutGradient' => $expenseDonutGradient,
            'recentTransactions' => $user->transactions()->with('category')->latest('transaction_date')->latest('id')->limit(6)->get(),
            'chartData' => $chartData,
            'chartIncomeTotal' => $chartIncomeTotal,
            'chartExpenseTotal' => $chartExpenseTotal,
            'chartNetTotal' => $chartIncomeTotal - $chartExpenseTotal,
            'budgetCategories' => $budgetCategories,
            'budgetMonth' => $month,
            'monthlyOpeningAmounts' => $openingAllocations,
            'monthlyOpeningBalance' => $monthlyOpeningBalance ?? 0,
            'hasMonthlyOpeningBalance' => $monthlyOpeningBalance !== null,
            'hasOpeningAllocation' => $hasOpeningAllocation,
        ]);
    }

    private function compactAmount(float $amount): string
    {
        if ($amount >= 1000000) {
            return number_format($amount / 1000000, 1, ',', '.').'jt';
        }

        if ($amount >= 1000) {
            return number_format($amount / 1000, 0, ',', '.').'rb';
        }

        return number_format($amount, 0, ',', '.');
    }

    public function updateBalance(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'opening_balance' => ['required', 'integer', 'min:0', 'max:9999999999999'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $user = $request->user();
        $month = $validated['month'];
        $amount = (int) $validated['opening_balance'];

        DB::transaction(function () use ($user, $month, $amount) {
            DB::table('opening_balances')->updateOrInsert(
                ['user_id' => $user->id, 'month' => $month],
                ['amount' => $amount, 'updated_at' => now(), 'created_at' => now()]
            );
            $user->budgetAllocations()
                ->where('month', $month)
                ->where('source_type', 'opening')
                ->delete();
        });

        return redirect()->route('dashboard', ['month' => $month])->with('success', 'Saldo awal disimpan. Lanjutkan pembagian nominal ke kategori.');
    }

    public function updateOpeningAllocations(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'allocations' => ['required', 'array'],
            'allocations.*' => ['required', 'integer', 'min:0', 'max:9999999999999'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $user = $request->user();
        $month = $validated['month'];
        $openingBalance = DB::table('opening_balances')
            ->where('user_id', $user->id)
            ->where('month', $month)
            ->value('amount');
        if ($openingBalance === null) {
            throw ValidationException::withMessages([
                'month' => 'Simpan saldo awal bulan sebelum membagi nominal ke kategori.',
            ]);
        }

        app(BudgetAllocator::class)->replaceOpening(
            $user,
            $month,
            (int) $openingBalance,
            $validated['allocations']
        );

        return redirect()->route('dashboard', ['month' => $month])->with('success', 'Pembagian saldo awal berhasil disimpan.');
    }

    public function sweep(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'scope' => ['required', 'in:category,month'],
            'month' => ['required', 'date_format:Y-m'],
            'category_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'integer', 'min:1', 'max:9999999999999'],
        ]);
        if ($validated['scope'] === 'category' && empty($validated['amount'])) {
            throw ValidationException::withMessages(['amount' => 'Nominal sweep kategori wajib diisi.']);
        }
        if ($validated['scope'] === 'month' && $validated['month'] >= now()->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Penutupan bulan hanya dapat dilakukan setelah bulan tersebut berakhir.']);
        }

        $user = $request->user();
        $month = $validated['month'];
        $allocator = app(BudgetAllocator::class);
        DB::transaction(function () use ($user, $month, $validated, $allocator) {
            $savings = $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->lockForUpdate()
                ->first();
            if (! $savings) {
                throw ValidationException::withMessages([
                    'category_id' => 'Tandai kategori Tabungan sebagai tabungan di pengaturan kategori sebelum melakukan sweep.',
                ]);
            }

            if ($validated['scope'] === 'category') {
                $source = $user->categories()
                    ->where('type', 'expense')
                    ->lockForUpdate()
                    ->find($validated['category_id'] ?? 0);
                abort_unless($source, 404);
                if ($source->id === $savings->id) {
                    throw ValidationException::withMessages(['category_id' => 'Kategori tabungan tidak dapat dipindahkan ke dirinya sendiri.']);
                }
                $available = $allocator->categoryBalance($user, $source, $month);
                $amount = (int) ($validated['amount'] ?? 0);
                if ($available <= 0) {
                    throw ValidationException::withMessages(['amount' => 'Sisa anggaran kategori sudah Rp0. Tidak ada dana yang dapat dipindahkan.']);
                }
                if ($amount > $available) {
                    throw ValidationException::withMessages(['amount' => 'Nominal sweep melebihi sisa kategori Rp'.number_format($available, 0, ',', '.').'.']);
                }
                $sweeps = [[$source->id, $amount]];
            } else {
                $sources = $user->categories()
                    ->where('type', 'expense')
                    ->where('is_savings', false)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $sweeps = [];
                foreach ($sources as $source) {
                    $available = $allocator->categoryBalance($user, $source, $month);
                    if ($available > 0) {
                        $sweeps[] = [$source->id, $available];
                    }
                }
            }

            foreach ($sweeps as [$sourceId, $amount]) {
                DB::table('budget_sweeps')->insert([
                    'user_id' => $user->id,
                    'source_category_id' => $sourceId,
                    'target_category_id' => $savings->id,
                    'month' => $month,
                    'amount' => $amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return redirect()->route('dashboard', ['month' => $month])->with('success', 'Sisa anggaran berhasil dipindahkan ke Tabungan & dana darurat.');
    }
}
