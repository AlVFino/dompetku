<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;

class CategoryController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $categories = $user->categories()->withCount('transactions')->orderBy('type')->orderBy('name')->get();
        $latestOpeningMonth = DB::table('opening_balances')
            ->where('user_id', $user->id)
            ->max('month');
        $latestOpeningBalance = $latestOpeningMonth
            ? DB::table('opening_balances')->where('user_id', $user->id)->where('month', $latestOpeningMonth)->value('amount')
            : 0;
        $latestOpeningAmounts = $latestOpeningMonth
            ? $user->budgetAllocations()->where('month', $latestOpeningMonth)->where('source_type', 'opening')->pluck('amount', 'category_id')
            : collect();
        $expenseCategoryCount = $user->categories()->where('type', 'expense')->count();
        $hasOpeningAllocation = $latestOpeningMonth !== null
            && $expenseCategoryCount > 0
            && $user->budgetAllocations()
                ->where('month', $latestOpeningMonth)
                ->where('source_type', 'opening')
                ->distinct()
                ->count('category_id') === $expenseCategoryCount;
        $categories->each(function (Category $category) use ($latestOpeningAmounts, $latestOpeningBalance) {
            $amount = $category->type === 'expense'
                ? (int) ($latestOpeningAmounts[$category->id] ?? 0)
                : 0;
            $category->monthlyPercentage = (float) $latestOpeningBalance > 0
                ? ($amount / (float) $latestOpeningBalance) * 100
                : 0;
        });

        return view('categories.index', [
            'categories' => $categories,
            'hasOpeningAllocation' => $hasOpeningAllocation,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in(['income', 'expense'])],
            'is_savings' => ['nullable', 'boolean'],
        ]);

        $validated['is_savings'] = $request->boolean('is_savings');

        $request->user()->categories()->create($validated);

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil ditambahkan.');
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        abort_unless($category->user_id === $request->user()->id, 404);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'is_savings' => ['nullable', 'boolean'],
        ]);

        $category->update([
            'name' => $validated['name'],
            'is_savings' => $category->type === 'expense' ? $request->boolean('is_savings') : false,
        ]);

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil diperbarui.');
    }

    public function destroy(Request $request, Category $category): RedirectResponse
    {
        abort_unless($category->user_id === $request->user()->id, 404);
        $category->delete();

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil dihapus. Transaksi yang terkait tetap tersimpan.');
    }
}
