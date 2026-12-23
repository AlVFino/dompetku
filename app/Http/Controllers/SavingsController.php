<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Tabungan;
use App\Models\User;
use App\Services\BudgetAllocator;
use App\Services\SavingsPool;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SavingsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $pool = app(SavingsPool::class);
        $poolOnlyCategoryIds = $pool->poolOnlyCategoryIds($user);
        $balances = $pool->categoryBalances($user);
        $categories = $user->tabungans()
            ->where('status', 'active')
            ->whereNotIn('id', $poolOnlyCategoryIds)
            ->orderBy('name')
            ->get()
            ->each(function (Tabungan $tabungan) use ($balances) {
                $tabungan->collected_amount = (int) ($balances[$tabungan->id] ?? 0);
                $tabungan->shortfall_amount = max(0, (int) $tabungan->target_amount - $tabungan->collected_amount);
                $tabungan->target_progress = (int) $tabungan->target_amount > 0
                    ? min(100, ($tabungan->collected_amount / (int) $tabungan->target_amount) * 100)
                    : null;
            });
        $completedCategories = $user->tabungans()
            ->where('status', 'completed')
            ->orderByDesc('completed_at')
            ->orderBy('name')
            ->get();

        $period = $this->activePeriod($user);
        $month = $period ? substr($period->starts_at, 0, 7) : now()->format('Y-m');
        $allocator = app(BudgetAllocator::class);
        $mainCategories = $user->categories()
            ->where('type', 'expense')
            ->where('is_savings', false)
            ->orderBy('name')
            ->get()
            ->each(function (Category $category) use ($allocator, $user, $period, $month) {
                $category->balance = $period
                    ? $allocator->periodBalance($user, $category, (int) $period->id)
                    : $allocator->categoryBalance($user, $category, $month);
            });

        return view('savings.index', [
            'categories' => $categories,
            'completedCategories' => $completedCategories,
            'totalCollected' => array_sum($balances),
            'totalShortfall' => $categories->sum('shortfall_amount'),
            'totalPoolBalance' => $pool->totalPoolBalance($user),
            'availableToAllocate' => $pool->unallocatedBalance($user),
            'mainCategories' => $mainCategories,
            'totalMainBalance' => (int) $mainCategories->sum('balance'),
            'mutations' => $user->tabunganTransaksis()
                ->with(['tabungan', 'sourceCategory'])
                ->where('kind', '!=', 'saldo_awal')
                ->latest('transaction_date')
                ->latest('id')
                ->limit(50)
                ->get(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'target_amount' => ['required', 'integer', 'gt:0', 'max:9999999999999'],
            'initial_amount' => ['nullable', 'integer', 'min:0', 'max:9999999999999'],
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $validated) {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $tabungan = $user->tabungans()->create([
                'name' => $validated['name'],
                'target_amount' => (int) $validated['target_amount'],
            ]);
            $initialAmount = (int) ($validated['initial_amount'] ?? 0);

            if ($initialAmount > 0) {
                app(SavingsPool::class)->recordAllocation(
                    $user,
                    $tabungan,
                    $initialAmount,
                    now()->toDateString(),
                    'Alokasi awal kategori '.$tabungan->name
                );
            }
        });

        return redirect()->route('savings.index')->with('success', 'Kategori tabungan berhasil dibuat.');
    }

    public function updateCategory(Request $request, Tabungan $category): RedirectResponse
    {
        abort_unless($category->user_id === $request->user()->id && $category->status === 'active', 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'target_amount' => ['required', 'integer', 'min:0', 'max:9999999999999'],
        ]);

        $category->update($validated);

        return redirect()->route('savings.index')->with('success', 'Kategori tabungan berhasil diperbarui.');
    }

    public function destroyCategory(Request $request, Tabungan $category): RedirectResponse
    {
        abort_unless($category->user_id === $request->user()->id, 404);
        $releasedBalance = 0;
        DB::transaction(function () use ($request, $category, &$releasedBalance) {
            $user = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
            $category = $user->tabungans()->lockForUpdate()->findOrFail($category->id);
            $pool = app(SavingsPool::class);
            $releasedBalance = $pool->categoryBalance($user, $category);
            if ($pool->isLegacyFundedCategory($user, $category)) {
                $pool->releaseDeletedCategoryBalance($user, $category, $releasedBalance);
            }
            $category->delete();
        });

        $message = 'Kategori dihapus; riwayat mutasi tetap tersimpan.';
        if ($releasedBalance > 0) {
            $message .= ' Sisa saldo Rp'.number_format($releasedBalance, 0, ',', '.').' kembali ke saldo pool belum dialokasikan.';
        }

        return redirect()->route('savings.index')->with('success', $message);
    }

    public function completeCategory(Request $request, Tabungan $category): RedirectResponse
    {
        abort_unless($category->user_id === $request->user()->id, 404);
        DB::transaction(function () use ($request, $category) {
            $user = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
            $category = $user->tabungans()->lockForUpdate()->findOrFail($category->id);
            $period = $this->activePeriod($user);
            $sourceCategory = $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->lockForUpdate()
                ->orderBy('id')
                ->first();
            if ($sourceCategory) {
                $month = $period
                    ? substr($period->starts_at, 0, 7)
                    : now()->format('Y-m');
                app(SavingsPool::class)->ensureLegacyPoolBaseline(
                    $user,
                    $period ? (int) $period->id : null,
                    $month
                );
            }

            app(SavingsPool::class)->recordCompletion(
                $user,
                $category,
                $sourceCategory,
                $period ? (int) $period->id : null
            );
        });

        return redirect()->route('savings.index')->with('success', 'Target selesai dan pembelian dicatat di riwayat Tabungan.');
    }

    public function topUp(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'source_category_id' => [
                'required',
                'integer',
                Rule::exists('categories', 'id')
                    ->where('user_id', $request->user()->id)
                    ->where('type', 'expense')
                    ->where('is_savings', '0'),
            ],
            'amount' => ['required', 'integer', 'gt:0', 'max:9999999999999'],
            'description' => ['nullable', 'string', 'max:255'],
            'transaction_date' => ['required', 'date'],
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $validated) {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $sourceCategory = $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', false)
                ->lockForUpdate()
                ->findOrFail($validated['source_category_id']);
            $period = $this->activePeriod($user);
            $month = $period
                ? substr($period->starts_at, 0, 7)
                : substr($validated['transaction_date'], 0, 7);
            $amount = (int) $validated['amount'];
            $allocator = app(BudgetAllocator::class);
            $available = $period
                ? $allocator->periodBalance($user, $sourceCategory, (int) $period->id)
                : $allocator->categoryBalance($user, $sourceCategory, $month);

            if ($amount > $available) {
                throw ValidationException::withMessages([
                    'amount' => 'Transfer melebihi saldo kategori '.$sourceCategory->name.' sebesar Rp'.number_format(max(0, $available), 0, ',', '.').'.',
                ]);
            }

            // Debit the selected main-balance category and write the savings inflow atomically.
            $mutation = app(SavingsPool::class)->recordTransfer(
                $user,
                $sourceCategory,
                $amount,
                $validated['transaction_date'],
                $validated['description'] ?? null,
                $period ? (int) $period->id : null
            );
            $user->budgetAllocations()->create([
                'category_id' => $sourceCategory->id,
                'month' => $month,
                'budget_period_id' => $period?->id,
                'source_type' => 'savings_transfer',
                'source_id' => $mutation->id,
                'amount' => -$amount,
            ]);
        });

        return redirect()->route('savings.index')->with('success', 'Transfer ke pool tabungan berhasil dicatat.');
    }

    public function allocate(Request $request, Tabungan $category): RedirectResponse
    {
        abort_unless($category->user_id === $request->user()->id && $category->status === 'active', 404);

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'gt:0', 'max:9999999999999'],
            'description' => ['nullable', 'string', 'max:255'],
            'transaction_date' => ['required', 'date'],
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $category, $validated) {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $category = $user->tabungans()->lockForUpdate()->findOrFail($category->id);
            $period = $this->activePeriod($user);
            $month = $period
                ? substr($period->starts_at, 0, 7)
                : substr($validated['transaction_date'], 0, 7);
            $amount = (int) $validated['amount'];

            $pool = app(SavingsPool::class);
            $pool->recordAllocation(
                $user,
                $category,
                $amount,
                $validated['transaction_date'],
                $validated['description'] ?? 'Nabung ke '.$category->name
            );
        });

        return redirect()->route('savings.index')->with('success', 'Saldo berhasil dialokasikan ke kategori tabungan.');
    }

    public function spend(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tabungan_id' => [
                'required',
                'integer',
                Rule::exists('tabungans', 'id')->where('user_id', $request->user()->id),
            ],
            'amount' => ['required', 'integer', 'gt:0', 'max:9999999999999'],
            'description' => ['nullable', 'string', 'max:255'],
            'transaction_date' => ['required', 'date'],
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $validated) {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $tabungan = $user->tabungans()->lockForUpdate()->findOrFail($validated['tabungan_id']);
            $period = $this->activePeriod($user);
            $sourceCategory = $user->categories()
                ->where('type', 'expense')
                ->where('is_savings', true)
                ->lockForUpdate()
                ->orderBy('id')
                ->first();
            if ($sourceCategory) {
                $month = $period
                    ? substr($period->starts_at, 0, 7)
                    : substr($validated['transaction_date'], 0, 7);
                app(SavingsPool::class)->ensureLegacyPoolBaseline(
                    $user,
                    $period ? (int) $period->id : null,
                    $month
                );
            }

            app(SavingsPool::class)->recordSpending(
                $user,
                $tabungan,
                (int) $validated['amount'],
                $validated['transaction_date'],
                $validated['description'] ?? null,
                $sourceCategory,
                $period ? (int) $period->id : null
            );
        });

        return redirect()->route('savings.index')->with('success', 'Pemakaian tabungan berhasil dicatat.');
    }

    private function activePeriod(User $user): ?object
    {
        return DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }
}
