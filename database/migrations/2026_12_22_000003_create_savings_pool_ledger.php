<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('is_emergency')->default(false)->after('is_savings');
            $table->string('target_mode', 20)->default('without_target')->after('is_emergency');
            $table->decimal('target_amount', 15, 2)->nullable()->after('target_mode');
            $table->unsignedInteger('target_duration_months')->nullable()->after('target_amount');
        });

        Schema::create('savings_mutations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('source_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('budget_period_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category_name')->nullable();
            $table->string('kind', 30);
            $table->decimal('amount', 15, 2);
            $table->boolean('affects_balance')->default(true);
            $table->date('transaction_date');
            $table->string('description')->nullable();
            $table->string('source_category_name')->nullable();
            $table->string('source_key')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'source_key'], 'savings_mutations_user_source_unique');
            $table->index(['user_id', 'transaction_date', 'id'], 'savings_mutations_user_date_index');
            $table->index(['user_id', 'category_id', 'kind'], 'savings_mutations_category_kind_index');
        });

        $emergencyCategories = DB::table('categories')
            ->where('is_savings', true)
            ->whereRaw('LOWER(name) = ?', ['dana darurat'])
            ->orderBy('id')
            ->get(['id', 'user_id'])
            ->groupBy('user_id');

        foreach ($emergencyCategories as $categories) {
            DB::table('categories')
                ->where('id', $categories->first()->id)
                ->update(['is_emergency' => true]);
        }

        DB::table('transactions')
            ->join('categories', 'transactions.category_id', '=', 'categories.id')
            ->where('categories.is_savings', true)
            ->select([
                'transactions.id',
                'transactions.user_id',
                'transactions.category_id',
                'transactions.budget_period_id',
                'transactions.type',
                'transactions.amount',
                'transactions.description',
                'transactions.transaction_date',
                'transactions.created_at',
                'transactions.updated_at',
                'categories.name as category_name',
                'categories.is_emergency',
            ])
            ->orderBy('transactions.id')
            ->chunk(500, function ($transactions) {
                $mutations = [];
                foreach ($transactions as $transaction) {
                    $kind = $transaction->type === 'income'
                        ? 'transfer_masuk'
                        : ($transaction->is_emergency ? 'tarik_darurat' : 'pakai_tabungan');
                    $mutations[] = [
                        'user_id' => $transaction->user_id,
                        'category_id' => $transaction->category_id,
                        'category_name' => $transaction->category_name,
                        'budget_period_id' => $transaction->budget_period_id,
                        'kind' => $kind,
                        'amount' => $transaction->amount,
                        'affects_balance' => false,
                        'transaction_date' => $transaction->transaction_date,
                        'description' => $transaction->description,
                        'source_key' => 'legacy-transaction:'.$transaction->id,
                        'created_at' => $transaction->created_at,
                        'updated_at' => $transaction->updated_at,
                    ];
                }

                if ($mutations !== []) {
                    DB::table('savings_mutations')->insert($mutations);
                }
            });
    }

    public function down(): void
    {
        throw new LogicException('This migration is irreversible to preserve savings history and user data.');
    }
};
