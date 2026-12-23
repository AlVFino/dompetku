<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $allocations = DB::table('budget_allocations')
            ->join('budget_periods', 'budget_periods.id', '=', 'budget_allocations.budget_period_id')
            ->where('budget_periods.is_manual', true)
            ->where('budget_allocations.source_type', 'opening')
            ->whereNull('budget_allocations.source_id')
            ->where('budget_allocations.amount', '>', 0)
            ->get([
                'budget_allocations.id',
                'budget_allocations.user_id',
                'budget_allocations.category_id',
                'budget_allocations.budget_period_id',
                'budget_allocations.amount',
                'budget_allocations.created_at',
                'budget_periods.starts_at',
            ]);

        foreach ($allocations as $allocation) {
            $createdAt = $allocation->created_at ?? $allocation->starts_at;
            $transactionId = DB::table('transactions')->insertGetId([
                'user_id' => $allocation->user_id,
                'category_id' => $allocation->category_id,
                'budget_period_id' => $allocation->budget_period_id,
                'type' => 'income',
                'amount' => $allocation->amount,
                'description' => 'Pembagian saldo awal',
                'transaction_date' => substr($createdAt, 0, 10),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            DB::table('budget_allocations')
                ->where('id', $allocation->id)
                ->update(['source_id' => $transactionId]);
        }
    }

    public function down(): void
    {
    }
};
