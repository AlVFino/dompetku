<?php

use App\Models\Category;
use App\Models\User;
use App\Services\BudgetAllocator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabungans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('target_amount', 15, 2)->default(0);
            $table->timestamps();

            $table->index(['user_id', 'name']);
        });

        Schema::create('tabungan_transaksis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tabungan_id')->nullable()->constrained('tabungans')->nullOnDelete();
            $table->foreignId('budget_period_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('source_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('category_name')->nullable();
            $table->string('source_category_name')->nullable();
            $table->string('kind', 32);
            $table->decimal('amount', 15, 2);
            $table->boolean('affects_balance')->default(true);
            $table->boolean('affects_pool')->default(true);
            $table->date('transaction_date');
            $table->string('description')->nullable();
            $table->string('source_key')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'source_key'], 'tabungan_transaksis_user_source_unique');
            $table->index(['user_id', 'transaction_date', 'id'], 'tabungan_transaksis_user_date_index');
            $table->index(['user_id', 'tabungan_id', 'kind'], 'tabungan_transaksis_category_kind_index');
        });

        $categoryMap = [];
        $legacyCategories = DB::table('categories')
            ->where('is_savings', true)
            ->orderBy('id')
            ->get();

        foreach ($legacyCategories as $category) {
            $categoryMap[$category->id] = DB::table('tabungans')->insertGetId([
                'user_id' => $category->user_id,
                'name' => $category->name,
                'target_amount' => $category->target_mode === 'with_target' && $category->target_amount !== null
                    ? $category->target_amount
                    : 0,
                'created_at' => $category->created_at,
                'updated_at' => $category->updated_at,
            ]);
        }

        $usersWithSnapshots = DB::table('savings_mutations')
            ->where('kind', 'legacy_import')
            ->where('affects_balance', true)
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        DB::table('savings_mutations')
            ->orderBy('id')
            ->chunkById(500, function ($mutations) use ($categoryMap, $usersWithSnapshots) {
                $rows = [];
                foreach ($mutations as $mutation) {
                    $hasSnapshot = in_array((int) $mutation->user_id, $usersWithSnapshots, true);
                    $kind = match ($mutation->kind) {
                        'legacy_import' => 'saldo_awal',
                        'transfer_masuk' => 'masuk',
                        'alokasi_update' => 'alokasi',
                        'pakai_tabungan', 'tarik_darurat' => 'keluar',
                        default => $mutation->kind,
                    };
                    $rows[] = [
                        'user_id' => $mutation->user_id,
                        'tabungan_id' => $categoryMap[$mutation->category_id] ?? null,
                        'budget_period_id' => $mutation->budget_period_id,
                        'source_category_id' => $mutation->source_category_id,
                        'category_name' => $mutation->category_name,
                        'source_category_name' => $mutation->source_category_name,
                        'kind' => $kind,
                        'amount' => $mutation->amount,
                        'affects_balance' => $hasSnapshot && $mutation->affects_balance,
                        'affects_pool' => $hasSnapshot
                            && $mutation->affects_balance
                            && in_array($mutation->kind, ['legacy_import', 'transfer_masuk', 'pakai_tabungan', 'tarik_darurat'], true),
                        'transaction_date' => $mutation->transaction_date,
                        'description' => $mutation->description,
                        'source_key' => $mutation->source_key
                            ? 'legacy-mutation:'.$mutation->source_key
                            : null,
                        'created_at' => $mutation->created_at,
                        'updated_at' => $mutation->updated_at,
                    ];
                }

                if ($rows !== []) {
                    DB::table('tabungan_transaksis')->insert($rows);
                }
            });

        $allocator = app(BudgetAllocator::class);
        foreach (DB::table('users')->orderBy('id')->pluck('id') as $userId) {
            if (in_array((int) $userId, $usersWithSnapshots, true)) {
                continue;
            }

            $user = User::query()->find($userId);
            if (! $user) {
                continue;
            }

            $period = DB::table('budget_periods')
                ->where('user_id', $user->id)
                ->orderByDesc('starts_at')
                ->orderByDesc('id')
                ->first();
            $month = $period ? substr($period->starts_at, 0, 7) : now()->format('Y-m');

            foreach ($user->categories()->where('type', 'expense')->where('is_savings', true)->get() as $category) {
                $amount = $period
                    ? $allocator->periodBalance($user, $category, (int) $period->id)
                    : $allocator->categoryBalance($user, $category, $month);
                $tabunganId = $categoryMap[$category->id] ?? null;

                DB::table('tabungan_transaksis')->insert([
                    'user_id' => $user->id,
                    'tabungan_id' => $tabunganId,
                    'category_name' => $category->name,
                    'kind' => 'saldo_awal',
                    'amount' => $amount,
                    'affects_balance' => true,
                    'affects_pool' => true,
                    'transaction_date' => now()->toDateString(),
                    'description' => 'Saldo Tabungan lama dipertahankan',
                    'source_key' => 'legacy-balance:'.$category->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('This migration is irreversible to preserve savings history and user data.');
    }
};
