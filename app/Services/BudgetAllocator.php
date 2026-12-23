<?php

namespace App\Services;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetAllocator
{
    public function replacePeriodOpening(User $user, int $periodId, int $total, array $amounts): void
    {
        $period = DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->find($periodId);
        abort_unless($period, 404);

        $categories = $user->categories()
            ->where('type', 'expense')
            ->orderBy('id')
            ->get();
        $categoryIds = $categories->modelKeys();
        $inputIds = array_map('intval', array_keys($amounts));
        sort($categoryIds);
        sort($inputIds);
        if ($categoryIds !== $inputIds) {
            throw ValidationException::withMessages([
                'allocations' => 'Masukkan nominal untuk setiap kategori pengeluaran.',
            ]);
        }

        $allocationTotal = array_sum(array_map('intval', $amounts));
        if ($allocationTotal !== $total) {
            throw ValidationException::withMessages([
                'allocations' => 'Total pembagian kategori harus sama dengan saldo awal.',
            ]);
        }

        DB::transaction(function () use ($user, $period, $categories, $amounts) {
            if (! $period->is_manual) {
                $user->budgetAllocations()
                    ->where('budget_period_id', $period->id)
                    ->where('source_type', 'opening')
                    ->delete();

                foreach ($categories as $category) {
                    $user->budgetAllocations()->create([
                        'category_id' => $category->id,
                        'month' => substr($period->starts_at, 0, 7),
                        'budget_period_id' => $period->id,
                        'source_type' => 'opening',
                        'amount' => (int) $amounts[$category->id],
                    ]);
                }

                return;
            }

            foreach ($categories as $category) {
                $amount = (int) $amounts[$category->id];
                $allocation = $user->budgetAllocations()
                    ->where('budget_period_id', $period->id)
                    ->where('category_id', $category->id)
                    ->where('source_type', 'opening')
                    ->first();

                if ($allocation) {
                    $transactionExists = $allocation->source_id
                        ? $user->transactions()->whereKey($allocation->source_id)->exists()
                        : false;
                    if ($transactionExists) {
                        $user->transactions()
                            ->whereKey($allocation->source_id)
                            ->update(['amount' => $amount]);
                    } elseif ($amount > 0) {
                        $transaction = $user->transactions()->create([
                            'category_id' => $category->id,
                            'type' => 'income',
                            'amount' => $amount,
                            'description' => 'Pembagian saldo awal',
                            'transaction_date' => substr($period->starts_at, 0, 10),
                            'budget_period_id' => $period->id,
                        ]);
                        $allocation->source_id = $transaction->id;
                    }

                    $allocation->amount = $amount;
                    $allocation->save();
                    continue;
                }

                $transaction = $amount > 0
                    ? $user->transactions()->create([
                        'category_id' => $category->id,
                        'type' => 'income',
                        'amount' => $amount,
                        'description' => 'Pembagian saldo awal',
                        'transaction_date' => substr($period->starts_at, 0, 10),
                        'budget_period_id' => $period->id,
                    ])
                    : null;

                $user->budgetAllocations()->create([
                    'category_id' => $category->id,
                    'month' => substr($period->starts_at, 0, 7),
                    'budget_period_id' => $period->id,
                    'source_type' => 'opening',
                    'source_id' => $transaction?->id,
                    'amount' => $amount,
                ]);
            }
        });
    }

    public function periodBalance(User $user, Category $category, int $periodId, ?string $asOfDate = null): int
    {
        $period = DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->find($periodId);
        abort_unless($period, 404);

        if (! $period->is_manual) {
            $month = substr($period->starts_at, 0, 7);
            $legacyBalance = $this->categoryBalance($user, $category, $month);
            $laterExpenses = $user->transactions()
                ->where('budget_period_id', $periodId)
                ->where('category_id', $category->id)
                ->where('type', 'expense')
                ->whereRaw("substr(transaction_date, 1, 7) != ?", [$month])
                ->when($asOfDate, fn ($query) => $query->whereDate('transaction_date', '<=', $asOfDate))
                ->sum('amount');

            return $legacyBalance - (int) $laterExpenses;
        }

        $openingAllocated = $user->budgetAllocations()
            ->where('budget_period_id', $periodId)
            ->where('category_id', $category->id)
            ->where('source_type', 'opening')
            ->when($asOfDate, function ($query) use ($asOfDate) {
                $query->whereExists(function ($transactions) use ($asOfDate) {
                    $transactions->selectRaw('1')
                        ->from('transactions as budget_transactions')
                        ->whereColumn('budget_transactions.id', 'budget_allocations.source_id')
                        ->whereDate('budget_transactions.transaction_date', '<=', $asOfDate);
                });
            })
            ->sum('amount');
        $incomeAllocated = $user->budgetAllocations()
            ->where('budget_period_id', $periodId)
            ->where('category_id', $category->id)
            ->where('source_type', 'income')
            ->when($asOfDate, function ($query) use ($asOfDate) {
                $query->whereExists(function ($transactions) use ($asOfDate) {
                    $transactions->selectRaw('1')
                        ->from('transactions as budget_transactions')
                        ->whereColumn('budget_transactions.id', 'budget_allocations.source_id')
                        ->whereDate('budget_transactions.transaction_date', '<=', $asOfDate);
                });
            })
            ->sum('amount');
        $savingsTransfers = $user->budgetAllocations()
            ->where('budget_period_id', $periodId)
            ->where('category_id', $category->id)
            ->where('source_type', 'savings_transfer')
            ->when($asOfDate, fn ($query) => $query->whereDate('created_at', '<=', $asOfDate))
            ->sum('amount');
        $spent = $user->transactions()
            ->where('budget_period_id', $periodId)
            ->where('category_id', $category->id)
            ->where('type', 'expense')
            ->when($asOfDate, fn ($query) => $query->whereDate('transaction_date', '<=', $asOfDate))
            ->sum('amount');
        $sweptOutQuery = DB::table('budget_sweeps')
            ->where('budget_period_id', $periodId)
            ->where('source_category_id', $category->id)
            ->when($asOfDate, fn ($query) => $query->whereDate('created_at', '<=', $asOfDate));
        $sweptInQuery = DB::table('budget_sweeps')
            ->where('budget_period_id', $periodId)
            ->where('target_category_id', $category->id)
            ->when($asOfDate, fn ($query) => $query->whereDate('created_at', '<=', $asOfDate));
        $sweptOut = $sweptOutQuery->sum('amount');
        $sweptIn = $sweptInQuery->sum('amount');
        $carryover = $category->is_savings
            ? DB::table('budget_period_savings_carryovers')
                ->where('budget_period_id', $periodId)
                ->where('category_id', $category->id)
                ->value('amount')
            : 0;

        return (int) $openingAllocated + (int) $incomeAllocated + (int) $savingsTransfers - (int) $spent
            - (int) $sweptOut + (int) $sweptIn + (int) $carryover;
    }

    public function replaceOpening(User $user, string $month, int $total, array $amounts): void
    {
        $categories = $user->categories()
            ->where('type', 'expense')
            ->orderBy('id')
            ->get();
        $categoryIds = $categories->modelKeys();
        $inputIds = array_map('intval', array_keys($amounts));
        sort($categoryIds);
        sort($inputIds);
        if ($categoryIds !== $inputIds) {
            throw ValidationException::withMessages([
                'allocations' => 'Masukkan nominal untuk setiap kategori pengeluaran.',
            ]);
        }

        $allocationTotal = 0;
        foreach ($amounts as $amount) {
            $allocationTotal += (int) $amount;
        }
        if ($allocationTotal !== $total) {
            throw ValidationException::withMessages([
                'allocations' => 'Total pembagian kategori harus sama dengan saldo awal.',
            ]);
        }

        DB::transaction(function () use ($user, $month, $categories, $amounts) {
            $user->budgetAllocations()
                ->where('month', $month)
                ->where('source_type', 'opening')
                ->delete();

            foreach ($categories as $category) {
                $amount = (int) $amounts[$category->id];
                $user->budgetAllocations()->create([
                    'category_id' => $category->id,
                    'month' => $month,
                    'source_type' => 'opening',
                    'amount' => $amount,
                ]);
            }
        });
    }

    public function addIncomeToCategory(
        User $user,
        Category $category,
        string $month,
        int $amount,
        int $transactionId,
        ?int $periodId = null
    ): void {
        $user->budgetAllocations()->create([
            'category_id' => $category->id,
            'month' => $month,
            'budget_period_id' => $periodId,
            'source_type' => 'income',
            'source_id' => $transactionId,
            'amount' => $amount,
        ]);
    }

    public function categoryBalance(User $user, Category $category, string $month): int
    {
        $cumulative = $category->is_savings;
        $allocatedQuery = $user->budgetAllocations()
            ->where('category_id', $category->id)
            ->when(
                $cumulative,
                fn ($query) => $query->where('month', '<=', $month),
                fn ($query) => $query->where('month', $month)
            );
        $allocated = $allocatedQuery->sum('amount');

        $spentQuery = $user->transactions()
            ->where('category_id', $category->id)
            ->where('type', 'expense')
            ->when(
                $cumulative,
                fn ($query) => $query->whereRaw("substr(transaction_date, 1, 7) <= ?", [$month]),
                fn ($query) => $query->whereRaw("substr(transaction_date, 1, 7) = ?", [$month])
            );
        $spent = $spentQuery->sum('amount');

        $sweptOutQuery = DB::table('budget_sweeps')
            ->where('user_id', $user->id)
            ->where('source_category_id', $category->id)
            ->when(
                $cumulative,
                fn ($query) => $query->where('month', '<=', $month),
                fn ($query) => $query->where('month', $month)
            );
        $sweptOut = $sweptOutQuery->sum('amount');

        $sweptInQuery = DB::table('budget_sweeps')
            ->where('user_id', $user->id)
            ->where('target_category_id', $category->id)
            ->when(
                $cumulative,
                fn ($query) => $query->where('month', '<=', $month),
                fn ($query) => $query->where('month', $month)
            );
        $sweptIn = $sweptInQuery->sum('amount');

        $allocatedInt = (int) $allocated;
        $spentInt = (int) $spent;
        $sweptOutInt = (int) $sweptOut;
        $sweptInInt = (int) $sweptIn;
        $previousRemainders = $cumulative
            ? $this->previousMonthlyRemainders($user, $category, $month)
            : 0;

        return $allocatedInt - $spentInt - $sweptOutInt + $sweptInInt + $previousRemainders;
    }

    private function previousMonthlyRemainders(User $user, Category $category, string $month): int
    {
        $firstSavingsCategoryId = $user->categories()
            ->where('type', 'expense')
            ->where('is_savings', true)
            ->min('id');
        if ($category->id !== (int) $firstSavingsCategoryId) {
            return 0;
        }

        $months = $user->budgetAllocations()
            ->where('month', '<', $month)
            ->distinct()
            ->orderBy('month')
            ->pluck('month');
        $categories = $user->categories()
            ->where('type', 'expense')
            ->where('is_savings', false)
            ->get();
        $remainder = 0;

        foreach ($months as $previousMonth) {
            foreach ($categories as $category) {
                $remainder += max(0, $this->categoryBalance($user, $category, $previousMonth));
            }
        }

        return $remainder;
    }
}
