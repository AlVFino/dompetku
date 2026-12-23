<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->decimal('opening_balance', 15, 2);
            $table->boolean('is_manual')->default(false);
            $table->timestamps();
            $table->index(['user_id', 'starts_at']);
        });

        Schema::create('budget_period_savings_carryovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_period_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->unique(['budget_period_id', 'category_id'], 'period_savings_carryover_unique');
        });

        Schema::table('budget_allocations', function (Blueprint $table) {
            $table->foreignId('budget_period_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['budget_period_id', 'category_id']);
        });

        Schema::table('budget_sweeps', function (Blueprint $table) {
            $table->foreignId('budget_period_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('budget_period_id')->nullable()->constrained()->nullOnDelete();
        });

        $openingBalances = DB::table('opening_balances')->orderBy('month')->get();
        foreach ($openingBalances as $openingBalance) {
            $periodId = DB::table('budget_periods')->insertGetId([
                'user_id' => $openingBalance->user_id,
                'starts_at' => $openingBalance->month.'-01 00:00:00',
                'opening_balance' => $openingBalance->amount,
                'is_manual' => false,
                'created_at' => $openingBalance->created_at,
                'updated_at' => $openingBalance->updated_at,
            ]);

            DB::table('budget_allocations')
                ->where('user_id', $openingBalance->user_id)
                ->where('month', $openingBalance->month)
                ->update(['budget_period_id' => $periodId]);
            DB::table('budget_sweeps')
                ->where('user_id', $openingBalance->user_id)
                ->where('month', $openingBalance->month)
                ->update(['budget_period_id' => $periodId]);
            DB::table('transactions')
                ->where('user_id', $openingBalance->user_id)
                ->whereRaw('substr(transaction_date, 1, 7) = ?', [$openingBalance->month])
                ->update(['budget_period_id' => $periodId]);
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_period_id');
        });
        Schema::table('budget_sweeps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_period_id');
        });
        Schema::table('budget_allocations', function (Blueprint $table) {
            $table->dropIndex(['budget_period_id', 'category_id']);
            $table->dropConstrainedForeignId('budget_period_id');
        });
        Schema::dropIfExists('budget_period_savings_carryovers');
        Schema::dropIfExists('budget_periods');
    }
};
