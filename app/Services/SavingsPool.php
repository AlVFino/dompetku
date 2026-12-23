<?php

namespace App\Services;

use App\Models\Category;
use App\Models\SavingsMutation;
use App\Models\Tabungan;
use App\Models\TabunganTransaksi;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SavingsPool
{
    public function poolBalance(User $user): int
    {
        $inflows = $user->tabunganTransaksis()
            ->where('affects_pool', true)
            ->whereIn('kind', ['saldo_awal', 'masuk'])
            ->sum('amount');
        $outflows = $user->tabunganTransaksis()
            ->where('affects_pool', true)
            ->where('kind', 'keluar')
            ->sum('amount');

        $poolLedgerBalance = (int) $inflows - (int) $outflows;

        return $poolLedgerBalance
            - $this->legacyLinkedPoolBalance($user)
            + $this->legacyFallbackBalance($user);
    }

    public function categoryBalances(User $user): array
    {
        $tabungans = $user->tabungans()
            ->where('status', 'active')
            ->whereNotIn('id', $this->poolOnlyCategoryIds($user))
            ->orderBy('id')
            ->get(['id']);
        $balances = array_fill_keys($tabungans->modelKeys(), 0);

        if ($balances === []) {
            return $balances;
        }

        $transactions = $user->tabunganTransaksis()
            ->whereIn('tabungan_id', array_keys($balances))
            ->where('affects_balance', true)
            ->get(['tabungan_id', 'kind', 'amount']);

        foreach ($transactions as $transaction) {
            $amount = (int) $transaction->amount;
            $balances[$transaction->tabungan_id] += match ($transaction->kind) {
                'keluar' => -$amount,
                'saldo_awal', 'masuk' => $amount,
                default => $amount,
            };
        }

        return $balances;
    }

    public function poolOnlyCategoryIds(User $user): array
    {
        return $user->tabungans()
            ->where('target_amount', '<=', 0)
            ->whereHas('transactions', fn ($query) => $query
                ->where('kind', 'saldo_awal')
                ->where('source_key', 'like', 'legacy-balance:%'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function categoryBalance(User $user, Tabungan $tabungan): int
    {
        return (int) ($this->categoryBalances($user)[$tabungan->id] ?? 0);
    }

    public function unallocatedBalance(User $user): int
    {
        return max(0, $this->totalPoolBalance($user) - array_sum($this->categoryBalances($user)));
    }

    public function totalPoolBalance(User $user): int
    {
        $legacyFundedAllocations = $user->tabunganTransaksis()
            ->whereNotNull('tabungan_id')
            ->where('kind', 'alokasi')
            ->whereIn('source_category_id', $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->select('id'))
            ->sum('amount');

        return max(0, $this->poolBalance($user) + (int) $legacyFundedAllocations);
    }

    public function mainCategoryBalances(User $user): array
    {
        $balances = $this->legacyCategoryBalances($user);
        if ($balances === []) {
            return $balances;
        }

        $firstCategoryId = array_key_first($balances);
        $balances[$firstCategoryId] += $this->totalPoolBalance($user) - array_sum($balances);

        return $balances;
    }

    public function recordTransfer(
        User $user,
        Category $sourceCategory,
        int $amount,
        string $date,
        ?string $description,
        ?int $periodId
    ): TabunganTransaksi {
        return $user->tabunganTransaksis()->create([
            'source_category_id' => $sourceCategory->id,
            'source_category_name' => $sourceCategory->name,
            'budget_period_id' => $periodId,
            'kind' => 'masuk',
            'amount' => $amount,
            'affects_balance' => true,
            'affects_pool' => true,
            'transaction_date' => $date,
            'description' => $description ?: 'Transfer dari Saldo Utama',
        ]);
    }

    public function ensureLegacyPoolBaseline(User $user, ?int $periodId, string $month): void
    {
        $hasMigratedBaseline = $user->tabunganTransaksis()
            ->where('kind', 'saldo_awal')
            ->whereNotNull('source_key')
            ->exists();
        if ($hasMigratedBaseline) {
            return;
        }

        $categories = $user->categories()
            ->where('type', 'expense')
            ->where('is_savings', true)
            ->get();
        if ($categories->isEmpty()) {
            return;
        }

        $allocator = app(BudgetAllocator::class);
        $amount = $categories->sum(fn (Category $category) => $periodId
            ? $allocator->periodBalance($user, $category, $periodId)
            : $allocator->categoryBalance($user, $category, $month));

        $user->tabunganTransaksis()->create([
            'kind' => 'saldo_awal',
            'amount' => (int) $amount,
            'affects_balance' => false,
            'affects_pool' => true,
            'transaction_date' => now()->toDateString(),
            'description' => 'Saldo awal kategori Tabungan sebelum sinkronisasi',
            'source_key' => 'legacy-budget-baseline',
        ]);
    }

    public function recordBudgetSweep(
        User $user,
        Category $sourceCategory,
        Category $savingsCategory,
        int $amount,
        string $date,
        ?int $periodId,
        int $sweepId
    ): TabunganTransaksi {
        $transaction = $user->tabunganTransaksis()->create([
            'source_category_id' => $sourceCategory->id,
            'source_category_name' => $sourceCategory->name,
            'budget_period_id' => $periodId,
            'category_name' => $savingsCategory->name,
            'kind' => 'masuk',
            'amount' => $amount,
            'affects_balance' => false,
            'affects_pool' => true,
            'transaction_date' => $date,
            'description' => 'Sweep dari '.$sourceCategory->name,
            'source_key' => 'budget-sweep:'.$sweepId,
        ]);

        if ($this->legacyHasSnapshot($user)) {
            $user->savingsMutations()->create([
                'category_id' => $savingsCategory->id,
                'category_name' => $savingsCategory->name,
                'source_category_id' => $sourceCategory->id,
                'source_category_name' => $sourceCategory->name,
                'budget_period_id' => $periodId,
                'kind' => 'alokasi_update',
                'amount' => $amount,
                'affects_balance' => true,
                'transaction_date' => $date,
                'description' => 'Sweep dari '.$sourceCategory->name,
                'source_key' => 'budget-sweep:'.$sweepId,
            ]);
        }

        return $transaction;
    }

    public function recordLegacyCategoryTransaction(
        User $user,
        Category $category,
        string $kind,
        int $amount,
        string $date,
        ?int $periodId,
        int $transactionId,
        ?string $userDescription = null
    ): TabunganTransaksi {
        $description = $kind === 'keluar'
            ? ($userDescription ?: 'Pengeluaran kategori '.$category->name)
            : ($userDescription ?: 'Pemasukan kategori '.$category->name);
        $transaction = $user->tabunganTransaksis()->create([
            'budget_period_id' => $periodId,
            'category_name' => $category->name,
            'kind' => $kind,
            'amount' => $amount,
            'affects_balance' => false,
            'affects_pool' => true,
            'transaction_date' => $date,
            'description' => $description,
            'source_key' => 'main-transaction:'.$transactionId,
        ]);

        if ($this->legacyHasSnapshot($user)) {
            $mutationKind = $kind === 'keluar'
                ? ($category->is_emergency ? 'tarik_darurat' : 'pakai_tabungan')
                : 'alokasi_update';
            $user->savingsMutations()->create([
                'category_id' => $category->id,
                'category_name' => $category->name,
                'budget_period_id' => $periodId,
                'kind' => $mutationKind,
                'amount' => $amount,
                'affects_balance' => true,
                'transaction_date' => $date,
                'description' => $description,
                'source_key' => 'main-transaction:'.$transactionId,
            ]);
        }

        return $transaction;
    }

    public function recordAllocation(
        User $user,
        Tabungan $tabungan,
        int $amount,
        string $date,
        ?string $description = null,
        ?Category $sourceCategory = null
    ): TabunganTransaksi {
        // The chosen date documents when the amount was allocated; it does not start a recurring schedule.
        $targetAmount = (int) $tabungan->target_amount;
        $categoryBalance = $this->categoryBalance($user, $tabungan);
        $remainingTarget = max(0, $targetAmount - $categoryBalance);

        if ($targetAmount <= 0 || $amount > $remainingTarget) {
            throw ValidationException::withMessages([
                'amount' => $targetAmount <= 0
                    ? 'Atur target nominal kategori sebelum menabung.'
                    : 'Nominal melebihi sisa target '.$tabungan->name.' sebesar Rp'.number_format($remainingTarget, 0, ',', '.').'.',
            ]);
        }

        $availableBalance = $this->unallocatedBalance($user);
        if ($amount > $availableBalance) {
            throw ValidationException::withMessages([
                'amount' => 'Alokasi melebihi saldo Tabungan Utama yang tersedia sebesar Rp'.number_format($availableBalance, 0, ',', '.').'.',
            ]);
        }

        return $user->tabunganTransaksis()->create([
            'tabungan_id' => $tabungan->id,
            'source_category_id' => $sourceCategory?->id,
            'source_category_name' => $sourceCategory?->name,
            'category_name' => $tabungan->name,
            'kind' => 'alokasi',
            'amount' => $amount,
            'affects_balance' => true,
            'affects_pool' => false,
            'transaction_date' => $date,
            'description' => $description ?: ($sourceCategory
                ? 'Nabung ke '.$tabungan->name
                : 'Alokasi saldo ke '.$tabungan->name),
        ]);
    }

    public function recordLegacySavingsCategoryDebit(
        User $user,
        Category $category,
        int $amount,
        string $date,
        ?int $periodId,
        int $transactionId
    ): void {
        if (! $this->legacyHasSnapshot($user)) {
            return;
        }

        $user->savingsMutations()->create([
            'category_id' => $category->id,
            'category_name' => $category->name,
            'budget_period_id' => $periodId,
            'kind' => $category->is_emergency ? 'tarik_darurat' : 'pakai_tabungan',
            'amount' => $amount,
            'affects_balance' => true,
            'transaction_date' => $date,
            'description' => 'Nabung ke kategori Tabungan',
            'source_key' => 'main-transaction:'.$transactionId,
        ]);
    }

    public function isLegacyFundedCategory(User $user, Tabungan $tabungan): bool
    {
        return $user->tabunganTransaksis()
            ->where('tabungan_id', $tabungan->id)
            ->where('kind', 'alokasi')
            ->whereIn('source_category_id', $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->select('id'))
            ->exists();
    }

    public function releaseDeletedCategoryBalance(User $user, Tabungan $tabungan, int $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        $user->tabunganTransaksis()->create([
            'tabungan_id' => $tabungan->id,
            'category_name' => $tabungan->name,
            'kind' => 'masuk',
            'amount' => $amount,
            'affects_balance' => false,
            'affects_pool' => true,
            'transaction_date' => now()->toDateString(),
            'description' => 'Sisa saldo kategori dikembalikan ke pool Tabungan',
            'source_key' => 'deleted-category-release:'.$tabungan->id,
        ]);
    }

    public function recordSpending(
        User $user,
        Tabungan $tabungan,
        int $amount,
        string $date,
        ?string $description,
        ?Category $sourceCategory = null,
        ?int $periodId = null
    ): TabunganTransaksi {
        $categoryBalance = $this->categoryBalance($user, $tabungan);
        if ($amount > $categoryBalance) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal melebihi saldo '.$tabungan->name.' sebesar Rp'.number_format(max(0, $categoryBalance), 0, ',', '.').'.',
            ]);
        }

        if ($amount > $this->poolBalance($user)) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal melebihi Total Saldo Tabungan sebesar Rp'.number_format(max(0, $this->poolBalance($user)), 0, ',', '.').'.',
            ]);
        }

        $mainTransaction = $sourceCategory
            ? $user->transactions()->create([
                'category_id' => $sourceCategory->id,
                'type' => 'expense',
                'amount' => $amount,
                'description' => $description ?: 'Pemakaian tabungan '.$tabungan->name,
                'transaction_date' => $date,
                'budget_period_id' => $periodId,
            ])
            : null;

        $transaction = $user->tabunganTransaksis()->create([
            'tabungan_id' => $tabungan->id,
            'budget_period_id' => $periodId,
            'source_category_id' => $sourceCategory?->id,
            'source_category_name' => $sourceCategory?->name,
            'category_name' => $tabungan->name,
            'kind' => 'keluar',
            'amount' => $amount,
            'affects_balance' => true,
            'affects_pool' => true,
            'transaction_date' => $date,
            'description' => $description ?: 'Pemakaian tabungan '.$tabungan->name,
            'source_key' => $mainTransaction ? 'main-transaction:'.$mainTransaction->id : null,
        ]);

        if ($mainTransaction && $sourceCategory) {
            $this->recordLegacySavingsCategoryDebit(
                $user,
                $sourceCategory,
                $amount,
                $date,
                $periodId,
                (int) $mainTransaction->id
            );
        }

        return $transaction;
    }

    public function recordCompletion(
        User $user,
        Tabungan $tabungan,
        ?Category $sourceCategory = null,
        ?int $periodId = null
    ): TabunganTransaksi
    {
        $targetAmount = (int) $tabungan->target_amount;
        $categoryBalance = $this->categoryBalance($user, $tabungan);

        if ($tabungan->status !== 'active' || $targetAmount <= 0 || $categoryBalance < $targetAmount) {
            throw ValidationException::withMessages([
                'target_amount' => 'Kategori hanya dapat diselesaikan setelah saldo terkumpul mencapai target nominal.',
            ]);
        }

        $completedAt = now();
        $mainTransaction = $sourceCategory
            ? $user->transactions()->create([
                'category_id' => $sourceCategory->id,
                'type' => 'expense',
                'amount' => $targetAmount,
                'description' => 'Pembelian target '.$tabungan->name,
                'transaction_date' => $completedAt->toDateString(),
                'budget_period_id' => $periodId,
            ])
            : null;
        $transaction = $user->tabunganTransaksis()->create([
            'tabungan_id' => $tabungan->id,
            'budget_period_id' => $periodId,
            'source_category_id' => $sourceCategory?->id,
            'source_category_name' => $sourceCategory?->name,
            'category_name' => $tabungan->name,
            'kind' => 'keluar',
            'amount' => $targetAmount,
            'affects_balance' => true,
            'affects_pool' => true,
            'transaction_date' => $completedAt->toDateString(),
            'description' => 'Pembelian target '.$tabungan->name,
            'source_key' => $mainTransaction ? 'main-transaction:'.$mainTransaction->id : null,
        ]);

        if ($mainTransaction && $sourceCategory) {
            $this->recordLegacySavingsCategoryDebit(
                $user,
                $sourceCategory,
                $targetAmount,
                $completedAt->toDateString(),
                $periodId,
                (int) $mainTransaction->id
            );
        }

        $tabungan->status = 'completed';
        $tabungan->completed_at = $completedAt;
        $tabungan->save();

        return $transaction;
    }

    public function legacyCategoryBalances(User $user): array
    {
        $categories = $user->categories()
            ->where('type', 'expense')
            ->where('is_savings', true)
            ->orderBy('id')
            ->get();

        $period = DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();

        if ($period && $period->is_manual) {
            $allocator = app(BudgetAllocator::class);
            $balances = [];

            foreach ($categories as $category) {
                $balances[$category->id] = $allocator->periodBalance($user, $category, (int) $period->id);
            }

            return $balances;
        }

        if ($this->legacyHasSnapshot($user)) {
            $balances = array_fill_keys($categories->modelKeys(), 0);
            $mutations = $user->savingsMutations()
                ->whereIn('category_id', array_keys($balances))
                ->where('affects_balance', true)
                ->whereIn('kind', ['legacy_import', 'alokasi_update', 'pakai_tabungan', 'tarik_darurat'])
                ->get(['category_id', 'kind', 'amount']);

            foreach ($mutations as $mutation) {
                $amount = (int) $mutation->amount;
                $balances[$mutation->category_id] += in_array($mutation->kind, ['pakai_tabungan', 'tarik_darurat'], true)
                    ? -$amount
                    : $amount;
            }

            return $balances;
        }

        $month = $period ? substr($period->starts_at, 0, 7) : now()->format('Y-m');
        $allocator = app(BudgetAllocator::class);
        $balances = [];

        foreach ($categories as $category) {
            $balances[$category->id] = $period
                ? $allocator->periodBalance($user, $category, (int) $period->id)
                : $allocator->categoryBalance($user, $category, $month);
        }

        return $balances;
    }

    public function assertCanDeleteCategory(User $user, Category $category): void
    {
        if ((int) ($this->legacyCategoryBalances($user)[$category->id] ?? 0) > 0) {
            throw ValidationException::withMessages([
                'category' => 'Kategori masih memiliki saldo aktif. Pindahkan atau gunakan saldonya sebelum menghapus kategori.',
            ]);
        }

        $hasSpendingHistory = $user->savingsMutations()
            ->where('category_id', $category->id)
            ->whereIn('kind', ['pakai_tabungan', 'tarik_darurat'])
            ->exists()
            || $user->transactions()->where('category_id', $category->id)->exists();
        if ($hasSpendingHistory) {
            throw ValidationException::withMessages([
                'category' => 'Kategori memiliki riwayat transaksi tabungan dan tidak dapat dihapus.',
            ]);
        }

        if ($category->is_emergency) {
            $otherEmergencyExists = $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->where('is_emergency', true)
                ->where('id', '<>', $category->id)
                ->exists();
            $otherSavingsExist = $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->where('id', '<>', $category->id)
                ->exists();

            if ($this->legacyPoolBalance($user) > 0 || ($otherSavingsExist && ! $otherEmergencyExists)) {
                throw ValidationException::withMessages([
                    'category' => 'Tetapkan kategori Dana Darurat pengganti dan pindahkan sisa pool sebelum menghapus kategori ini.',
                ]);
            }
        }
    }

    private function legacyHasSnapshot(User $user): bool
    {
        return $user->savingsMutations()
            ->where('kind', 'legacy_import')
            ->where('affects_balance', true)
            ->exists();
    }

    private function legacyFallbackBalance(User $user): int
    {
        return array_sum($this->legacyCategoryBalances($user));
    }

    private function legacyLinkedPoolBalance(User $user): int
    {
        $transactions = $user->tabunganTransaksis()
            ->where('affects_pool', true)
            ->where(function ($query) {
                $query->where('source_key', 'legacy-budget-baseline')
                    ->orWhere('source_key', 'like', 'legacy-mutation:%')
                    ->orWhere('source_key', 'like', 'budget-sweep:%')
                    ->orWhere('source_key', 'like', 'main-transaction:%');
            })
            ->get(['kind', 'amount']);
        $linkedBalance = (int) $transactions
            ->whereIn('kind', ['saldo_awal', 'masuk'])
            ->sum('amount')
            - (int) $transactions->where('kind', 'keluar')->sum('amount');

        $legacyCategoryIds = $user->categories()
            ->where('type', 'expense')
            ->where('is_savings', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($legacyCategoryIds === []) {
            return $linkedBalance;
        }

        $legacyCategoryBaselines = $user->tabunganTransaksis()
            ->where('affects_pool', true)
            ->where('kind', 'saldo_awal')
            ->where('source_key', 'like', 'legacy-balance:%')
            ->get(['amount', 'source_key']);
        foreach ($legacyCategoryBaselines as $baseline) {
            $legacyCategoryId = (int) substr($baseline->source_key, strlen('legacy-balance:'));
            if (in_array($legacyCategoryId, $legacyCategoryIds, true)) {
                $linkedBalance += (int) $baseline->amount;
            }
        }

        return $linkedBalance;
    }

    private function legacyPoolBalance(User $user): int
    {
        if (! $this->legacyHasSnapshot($user)) {
            return array_sum($this->legacyCategoryBalances($user));
        }

        $inflows = $user->savingsMutations()
            ->where('affects_balance', true)
            ->whereIn('kind', ['legacy_import', 'transfer_masuk'])
            ->sum('amount');
        $outflows = $user->savingsMutations()
            ->where('affects_balance', true)
            ->whereIn('kind', ['pakai_tabungan', 'tarik_darurat'])
            ->sum('amount');

        return (int) $inflows - (int) $outflows;
    }
}
