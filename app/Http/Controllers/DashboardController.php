<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use App\Services\BudgetAllocator;
use App\Services\SavingsPool;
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
        $activePeriod = DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->where('starts_at', '<=', $monthEnd->toDateTimeString())
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
        $budgetMonth = $activePeriod ? substr($activePeriod->starts_at, 0, 7) : $month;
        $legacyOpeningBalance = $activePeriod
            ? null
            : DB::table('opening_balances')
                ->where('user_id', $user->id)
                ->where('month', $budgetMonth)
                ->value('amount');
        $monthlyOpeningBalance = $activePeriod
            ? $activePeriod->opening_balance
            : ($legacyOpeningBalance ?? 0);
        $openingAllocations = $activePeriod
            ? $user->budgetAllocations()
                ->where('budget_period_id', $activePeriod->id)
                ->where('source_type', 'opening')
                ->pluck('amount', 'category_id')
            : ($legacyOpeningBalance !== null
                ? $user->budgetAllocations()
                    ->where('month', $budgetMonth)
                    ->where('source_type', 'opening')
                    ->pluck('amount', 'category_id')
                : collect());
        $budgetCategories = $user->categories()
            ->where('type', 'expense')
            ->orderBy('name')
            ->get();
        $hasOpeningAllocation = ($activePeriod !== null || $legacyOpeningBalance !== null)
            && $budgetCategories->isNotEmpty()
            && $openingAllocations->count() === $budgetCategories->count();
        $monthTransactions = $user->transactions()
            ->whereDoesntHave('category', fn ($category) => $category->where('is_savings', true))
            ->with('category')
            ->whereBetween('transaction_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->get(['category_id', 'type', 'amount', 'transaction_date']);

        $income = (float) $monthTransactions->where('type', 'income')->sum('amount');
        $savingsOpeningQuery = DB::table('budget_allocations')
            ->join('categories', 'budget_allocations.category_id', '=', 'categories.id')
            ->where('budget_allocations.user_id', $user->id)
            ->where('budget_allocations.source_type', 'opening')
            ->where('categories.is_savings', true);
        $savingsOpeningQuery = $activePeriod
            ? $savingsOpeningQuery->where('budget_allocations.budget_period_id', $activePeriod->id)
            : $savingsOpeningQuery->where('budget_allocations.month', $budgetMonth);
        $savingsOpeningAmount = (float) $savingsOpeningQuery->sum('budget_allocations.amount');
        if ($activePeriod) {
            if (substr($activePeriod->starts_at, 0, 7) === $month) {
                if ($activePeriod->is_manual) {
                    $allocatedOpeningBalance = DB::table('budget_allocations')
                        ->where('budget_period_id', $activePeriod->id)
                        ->where('source_type', 'opening')
                        ->sum('amount');
                    $income += max(0, (float) $monthlyOpeningBalance - (float) $allocatedOpeningBalance);
                } else {
                    $income += (float) $monthlyOpeningBalance;
                }
            }
        } elseif ($legacyOpeningBalance !== null) {
            $income += max(0, (float) $monthlyOpeningBalance - $savingsOpeningAmount);
        }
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
        $end = Carbon::today()->addDay();
        $chartTransactions = $user->transactions()
            ->whereDoesntHave('category', fn ($category) => $category->where('is_savings', true))
            ->where('transaction_date', '>=', $start->toDateString())
            ->where('transaction_date', '<', $end->toDateString())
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
        $savingsPool = app(SavingsPool::class);
        $savingsCategoryBalances = $savingsPool->mainCategoryBalances($user);
        $budgetCategories = $budgetCategories
            ->map(function ($category) use ($allocator, $savingsCategoryBalances, $user, $activePeriod, $budgetMonth, $monthEnd, $openingAllocations, $monthlyOpeningBalance) {
                $category->balance = $category->is_savings
                    ? (int) ($savingsCategoryBalances[$category->id] ?? 0)
                    : (! $activePeriod
                        ? $allocator->categoryBalance($user, $category, $budgetMonth)
                        : $allocator->periodBalance($user, $category, (int) $activePeriod->id, $monthEnd->toDateString()));
                $openingAmount = (int) ($openingAllocations[$category->id] ?? 0);
                $category->monthlyPercentage = (float) $monthlyOpeningBalance > 0
                    ? ($openingAmount / (float) $monthlyOpeningBalance) * 100
                    : 0;
                return $category;
            });
        $mainBalance = (int) $budgetCategories->where('is_savings', false)->sum('balance');
        $savingsBalance = $savingsPool->totalPoolBalance($user);

        return view('dashboard', [
            'mainBalance' => $mainBalance,
            'savingsBalance' => $savingsBalance,
            'monthIncome' => $income,
            'monthExpense' => $expense,
            'expenseDonutSlices' => $expenseDonutSlices,
            'expenseDonutTotal' => $expense,
            'expenseDonutGradient' => $expenseDonutGradient,
            'recentTransactions' => $user->transactions()
                ->whereDoesntHave('category', fn ($category) => $category->where('is_savings', true))
                ->with('category')
                ->latest('transaction_date')
                ->latest('id')
                ->limit(6)
                ->get(),
            'chartData' => $chartData,
            'chartIncomeTotal' => $chartIncomeTotal,
            'chartExpenseTotal' => $chartExpenseTotal,
            'chartNetTotal' => $chartIncomeTotal - $chartExpenseTotal,
            'budgetCategories' => $budgetCategories,
            'budgetMonth' => $budgetMonth,
            'selectedMonth' => $month,
            'budgetPeriod' => $activePeriod,
            'monthlyOpeningAmounts' => $openingAllocations,
            'monthlyOpeningBalance' => $monthlyOpeningBalance ?? 0,
            'hasMonthlyOpeningBalance' => $activePeriod !== null || $legacyOpeningBalance !== null,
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
        if ($request->filled('period_id')) {
            $validated = $request->validate([
                'allocations' => ['required', 'array'],
                'allocations.*' => ['required', 'integer', 'min:0', 'max:9999999999999'],
                'period_id' => ['required', 'integer'],
                'month' => ['nullable', 'date_format:Y-m'],
            ]);
            $period = DB::table('budget_periods')
                ->where('user_id', $request->user()->id)
                ->find($validated['period_id']);
            abort_unless($period, 404);

            app(BudgetAllocator::class)->replacePeriodOpening(
                $request->user(),
                (int) $period->id,
                (int) $period->opening_balance,
                $validated['allocations']
            );

            return redirect()->route('dashboard', [
                'month' => $validated['month'] ?? substr($period->starts_at, 0, 7),
            ])->with('success', 'Pembagian saldo awal berhasil disimpan.');
        }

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

    public function resetBudget(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'opening_balance' => ['required', 'integer', 'min:0', 'max:9999999999999'],
        ]);
        $user = $request->user();
        $allocator = app(BudgetAllocator::class);
        DB::transaction(function () use ($user, $validated, $allocator) {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $previousPeriod = DB::table('budget_periods')
                ->where('user_id', $user->id)
                ->orderByDesc('starts_at')
                ->orderByDesc('id')
                ->first();
            $categories = $user->categories()->where('type', 'expense')->get();
            $remainingBalance = 0;
            $savingsBalances = [];

            foreach ($categories as $category) {
                if ($previousPeriod) {
                    $balance = $allocator->periodBalance($user, $category, (int) $previousPeriod->id);
                } else {
                    $balance = 0;
                }

                if ($category->is_savings) {
                    $savingsBalances[$category->id] = $balance;
                } else {
                    $remainingBalance += $balance;
                }
            }

            if ($previousPeriod) {
                $allocatedOpeningBalance = DB::table('budget_allocations')
                    ->where('budget_period_id', $previousPeriod->id)
                    ->where('source_type', 'opening')
                    ->sum('amount');
                $remainingBalance += max(
                    0,
                    (int) $previousPeriod->opening_balance - (int) $allocatedOpeningBalance
                );
            }

            $openingBalance = (int) $validated['opening_balance'] + $remainingBalance;
            if ($openingBalance < 0) {
                throw ValidationException::withMessages([
                    'opening_balance' => 'Dana baru tidak cukup untuk menutup selisih saldo kategori.',
                ]);
            }
            if ($openingBalance > 9999999999999) {
                throw ValidationException::withMessages([
                    'opening_balance' => 'Saldo awal ditambah sisa anggaran melebihi batas maksimum.',
                ]);
            }

            $periodId = DB::table('budget_periods')->insertGetId([
                'user_id' => $user->id,
                'starts_at' => now(),
                'opening_balance' => $openingBalance,
                'is_manual' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($savingsBalances as $categoryId => $amount) {
                if ($amount !== 0) {
                    DB::table('budget_period_savings_carryovers')->insert([
                        'budget_period_id' => $periodId,
                        'category_id' => $categoryId,
                        'amount' => $amount,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return $periodId;
        });

        return redirect()->route('dashboard')->with(
            'success',
            'Keuangan berhasil direset. Sisa kategori non-tabungan ditambahkan ke saldo awal; saldo tabungan tetap tersimpan.'
        );
    }

    public function sweep(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'scope' => ['required', 'in:category,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'period_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'integer', 'min:1', 'max:9999999999999'],
        ]);
        if ($validated['scope'] === 'category' && empty($validated['amount'])) {
            throw ValidationException::withMessages(['amount' => 'Nominal sweep kategori wajib diisi.']);
        }
        if (empty($validated['period_id']) && empty($validated['month'])) {
            throw ValidationException::withMessages(['month' => 'Periode anggaran wajib dipilih.']);
        }
        if (empty($validated['period_id']) && $validated['scope'] === 'month' && $validated['month'] >= now()->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Penutupan bulan hanya dapat dilakukan setelah bulan tersebut berakhir.']);
        }

        $user = $request->user();
        $period = ! empty($validated['period_id'])
            ? DB::table('budget_periods')
                ->where('user_id', $user->id)
                ->find($validated['period_id'])
            : null;
        if (! empty($validated['period_id'])) {
            abort_unless($period, 404);
        }
        $month = $period ? substr($period->starts_at, 0, 7) : $validated['month'];
        $redirectMonth = $validated['month'] ?? $month;
        $allocator = app(BudgetAllocator::class);
        DB::transaction(function () use ($user, $month, $period, $validated, $allocator) {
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
                $available = $period
                    ? $allocator->periodBalance($user, $source, (int) $period->id)
                    : $allocator->categoryBalance($user, $source, $month);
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
                    $available = $period
                        ? $allocator->periodBalance($user, $source, (int) $period->id)
                        : $allocator->categoryBalance($user, $source, $month);
                    if ($available > 0) {
                        $sweeps[] = [$source->id, $available];
                    }
                }
            }

            if ($sweeps !== []) {
                app(SavingsPool::class)->ensureLegacyPoolBaseline(
                    $user,
                    $period ? (int) $period->id : null,
                    $month
                );

                foreach ($sweeps as [$sourceId, $amount]) {
                    $sweepId = DB::table('budget_sweeps')->insertGetId([
                        'user_id' => $user->id,
                        'source_category_id' => $sourceId,
                        'target_category_id' => $savings->id,
                        'month' => $month,
                        'budget_period_id' => $period?->id,
                        'amount' => $amount,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $source = $user->categories()->findOrFail($sourceId);
                    app(SavingsPool::class)->recordBudgetSweep(
                        $user,
                        $source,
                        $savings,
                        $amount,
                        now()->toDateString(),
                        $period ? (int) $period->id : null,
                        (int) $sweepId
                    );
                }
            }
        });

        return redirect()->route('dashboard', ['month' => $redirectMonth])->with('success', 'Sisa anggaran berhasil dipindahkan ke Tabungan & dana darurat.');
    }
}
