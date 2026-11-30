<?php

namespace App\Services;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetAllocator
{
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

    public function addIncomeToCategory(User $user, Category $category, string $month, int $amount, int $transactionId): void
    {
        $user->budgetAllocations()->create([
            'category_id' => $category->id,
            'month' => $month,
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
