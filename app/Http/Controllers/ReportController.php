<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'period' => ['nullable', 'in:daily,weekly,monthly,yearly'],
            'date' => ['nullable', 'date'],
        ]);
        $period = $validated['period'] ?? 'monthly';
        $selectedDate = Carbon::parse($validated['date'] ?? now()->toDateString());

        [$start, $end] = match ($period) {
            'daily' => [$selectedDate->copy()->startOfDay(), $selectedDate->copy()->endOfDay()],
            'weekly' => [$selectedDate->copy()->startOfWeek(), $selectedDate->copy()->endOfWeek()],
            'yearly' => [$selectedDate->copy()->startOfYear(), $selectedDate->copy()->endOfYear()],
            default => [$selectedDate->copy()->startOfMonth(), $selectedDate->copy()->endOfMonth()],
        };

        $transactions = $request->user()->transactions()
            ->whereDoesntHave('category', fn ($category) => $category->where('is_savings', true))
            ->with('category')
            ->whereBetween('transaction_date', [$start->toDateString(), $end->toDateString()])
            ->latest('transaction_date')
            ->latest('id')
            ->get();
        $openingBalances = DB::table('opening_balances')
            ->where('user_id', $request->user()->id)
            ->whereBetween('month', [$start->format('Y-m'), $end->format('Y-m')])
            ->get(['month', 'amount'])
            ->filter(function ($openingBalance) use ($start, $end) {
                $openingDate = Carbon::createFromFormat('Y-m', $openingBalance->month)->startOfMonth();
                return $openingDate->gte($start) && $openingDate->lte($end);
            });
        $savingsOpeningAmounts = DB::table('budget_allocations')
            ->join('categories', 'budget_allocations.category_id', '=', 'categories.id')
            ->leftJoin('budget_periods as savings_periods', 'budget_allocations.budget_period_id', '=', 'savings_periods.id')
            ->where('budget_allocations.user_id', $request->user()->id)
            ->where('budget_allocations.source_type', 'opening')
            ->where('categories.is_savings', true)
            ->where(function ($query) {
                $query->whereNull('budget_allocations.budget_period_id')
                    ->orWhere('savings_periods.is_manual', false);
            })
            ->whereBetween('budget_allocations.month', [$start->format('Y-m'), $end->format('Y-m')])
            ->selectRaw('budget_allocations.month, SUM(budget_allocations.amount) as amount')
            ->groupBy('budget_allocations.month')
            ->pluck('amount', 'month');
        $openingBalances->each(function ($openingBalance) use ($savingsOpeningAmounts) {
            $openingBalance->main_amount = max(
                0,
                (float) $openingBalance->amount - (float) ($savingsOpeningAmounts[$openingBalance->month] ?? 0)
            );
        });
        $income = (float) $transactions->where('type', 'income')->sum('amount')
            + (float) $openingBalances->sum('main_amount');
        $expense = (float) $transactions->where('type', 'expense')->sum('amount');

        $buckets = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $key = $period === 'yearly' ? $cursor->format('Y-m') : $cursor->toDateString();
            $buckets[$key] = [
                'label' => $period === 'yearly' ? $cursor->translatedFormat('M') : $cursor->translatedFormat('d M'),
                'income' => 0.0,
                'expense' => 0.0,
            ];
            $cursor->addDay();
            if ($period === 'yearly' && $cursor->day === 1) {
                $cursor->startOfMonth();
            }
        }

        foreach ($transactions as $transaction) {
            $key = $period === 'yearly'
                ? Carbon::parse($transaction->transaction_date)->format('Y-m')
                : Carbon::parse($transaction->transaction_date)->toDateString();
            if (isset($buckets[$key])) {
                $buckets[$key][$transaction->type] += (float) $transaction->amount;
            }
        }
        foreach ($openingBalances as $openingBalance) {
            $key = $period === 'yearly'
                ? $openingBalance->month
                : Carbon::createFromFormat('Y-m', $openingBalance->month)->startOfMonth()->toDateString();
            if (isset($buckets[$key])) {
                $buckets[$key]['income'] += (float) $openingBalance->main_amount;
            }
        }

        $maximum = max(1, (float) collect($buckets)->max(fn (array $bucket) => max($bucket['income'], $bucket['expense'])));
        $chartData = collect($buckets)->map(function (array $bucket) use ($maximum) {
            $bucket['income_percent'] = $bucket['income'] > 0 ? max(3, ($bucket['income'] / $maximum) * 100) : 0;
            $bucket['expense_percent'] = $bucket['expense'] > 0 ? max(3, ($bucket['expense'] / $maximum) * 100) : 0;

            return $bucket;
        });

        $categoryTotals = $transactions
            ->where('type', 'expense')
            ->groupBy(fn ($transaction) => $transaction->category?->name ?? 'Kategori dihapus')
            ->map(fn ($items, $name) => ['name' => $name, 'amount' => (float) $items->sum('amount')])
            ->sortByDesc('amount')
            ->take(5)
            ->values();

        return view('reports.index', [
            'period' => $period,
            'selectedDate' => $selectedDate,
            'start' => $start,
            'end' => $end,
            'income' => $income,
            'expense' => $expense,
            'transactions' => $transactions,
            'chartData' => $chartData,
            'categoryTotals' => $categoryTotals,
        ]);
    }
}
