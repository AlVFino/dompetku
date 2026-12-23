<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\BudgetAllocator;
use Tests\TestCase;

class DompetkuTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_an_account_and_starter_categories(): void
    {
        $response = $this->post('/register', [
            'name' => 'Ayu Putri',
            'email' => 'ayu@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticated();
        $this->assertDatabaseCount('categories', 7);
        $this->assertDatabaseCount('tabungans', 1);
        $tabungan = User::where('email', 'ayu@example.com')->firstOrFail()->tabungans()->firstOrFail();
        $this->put('/savings/categories/'.$tabungan->id, [
            'name' => 'Tabungan & dana darurat',
            'target_amount' => 0,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
    }

    public function test_authenticated_users_visiting_guest_pages_are_redirected_to_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/login')
            ->assertRedirect('/dashboard');
        $this->get('/register')->assertRedirect('/dashboard');
    }

    public function test_income_cannot_be_recorded_before_opening_balance_is_allocated(): void
    {
        $user = User::factory()->create();
        $category = $user->categories()->create([
            'name' => 'Kebutuhan',
            'type' => 'expense',
        ]);

        $response = $this->actingAs($user)->from('/transactions/create')->post('/transactions', [
            'type' => 'income',
            'category_id' => $category->id,
            'amount' => 250000,
            'description' => 'Gaji bulanan',
            'transaction_date' => now()->toDateString(),
        ]);

        $response->assertRedirect('/transactions/create');
        $response->assertSessionHasErrors('type');
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_dashboard_includes_categorized_income_and_renders_the_charts(): void
    {
        $user = User::factory()->create();
        $expense = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savings = $user->categories()->create([
            'name' => 'Tabungan',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $month = now()->format('Y-m');
        $date = now()->toDateString();

        $this->saveOpeningAndAllocations($user, 100000, [
            $expense->id => 75000,
            $savings->id => 25000,
        ], $month);
        $this->actingAs($user)->post('/transactions', [
            'type' => 'income',
            'category_id' => $expense->id,
            'amount' => 50000,
            'transaction_date' => $date,
        ])->assertRedirect('/transactions');
        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Pemasukan bruto bulan terpilih')
            ->assertSee('Rp 125.000')
            ->assertSee('<div class="summary-amount">Rp 125.000</div>', false)
            ->assertDontSee('Rp 150.000');
        $this->actingAs($user)->post('/transactions', [
            'type' => 'expense',
            'category_id' => $expense->id,
            'amount' => 10000,
            'transaction_date' => $date,
        ])->assertRedirect('/transactions');

        $this->assertSame(2, $user->transactions()
            ->where('transaction_date', '>=', now()->subDays(6)->toDateString())
            ->where('transaction_date', '<', now()->addDay()->toDateString())
            ->count());
        $this->assertSame(2, $user->transactions()
            ->whereDoesntHave('category', fn ($query) => $query->where('is_savings', true))
            ->where('transaction_date', '>=', now()->subDays(6)->toDateString())
            ->where('transaction_date', '<', now()->addDay()->toDateString())
            ->count());
        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertViewHas('chartIncomeTotal', 50000.0)
            ->assertViewHas('chartExpenseTotal', 10000.0)
            ->assertSee('Rp 115.000')
            ->assertSee('<div class="summary-amount">Rp 115.000</div>', false)
            ->assertSee('Rp 25.000')
            ->assertDontSee('Rp 150.000')
            ->assertSee('Pengeluaran per kategori')
            ->assertSee('Belanja')
            ->assertSee('75,00%')
            ->assertSee('conic-gradient(', false)
            ->assertSee('Masuk')
            ->assertSee('Rp 50.000')
            ->assertSee('Keluar')
            ->assertSee('Rp 10.000')
            ->assertSee('Selisih')
            ->assertSee('Rp 40.000')
            ->assertSee('+50rb')
            ->assertSee('−10rb')
            ->assertSee('height="124"', false)
            ->assertSee('height="24.8"', false)
            ->assertSee('height="0"', false);

        $this->actingAs($user)
            ->get('/reports?period=monthly&date='.$date)
            ->assertOk()
            ->assertSee('Rp 125.000')
            ->assertDontSee('Rp 150.000');

        $this->assertSame(115000, app(BudgetAllocator::class)->categoryBalance($user, $expense, $month));
        $this->assertSame(25000, app(BudgetAllocator::class)->categoryBalance($user, $savings, $month));
        $incomeTransaction = $user->transactions()->where('type', 'income')->firstOrFail();
        $this->actingAs($user)->delete('/transactions/'.$incomeTransaction->id)->assertRedirect('/transactions');
        $this->assertSame(65000, app(BudgetAllocator::class)->categoryBalance($user, $expense, $month));
        $this->assertDatabaseMissing('budget_allocations', [
            'source_type' => 'income',
            'source_id' => $incomeTransaction->id,
        ]);
    }

    public function test_transaction_cannot_use_another_users_category(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $category = $otherUser->categories()->create([
            'name' => 'Gaji',
            'type' => 'expense',
        ]);

        $response = $this->actingAs($user)->from('/transactions/create')->post('/transactions', [
            'type' => 'income',
            'category_id' => $category->id,
            'amount' => 250000,
            'transaction_date' => now()->toDateString(),
        ]);

        $response->assertRedirect('/transactions/create');
        $response->assertSessionHasErrors('category_id');
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_authenticated_finance_pages_render(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk();
        $this->get('/transactions/create')->assertOk()->assertDontSee('target_category_id');
        $this->get('/transactions')->assertOk();
        $this->get('/categories')->assertOk();
        $this->get('/reports?period=yearly')->assertOk();
    }

    public function test_opening_balance_is_split_exactly_across_budget_categories(): void
    {
        $user = User::factory()->create();
        foreach ([
            ['Makan sehari-hari', false],
            ['Bensin', false],
            ['Kebutuhan pribadi', false],
            ['Tabungan & dana darurat', true],
            ['Keluarga / sosial', false],
            ['Ngopi / hiburan', false],
            ['Sedekah', false],
            ['Dana cadangan', false],
        ] as [$name, $isSavings]) {
            $user->categories()->create([
                'name' => $name,
                'type' => 'expense',
                'is_savings' => $isSavings,
            ]);
        }
        $categoryIds = $user->categories()->where('type', 'expense')->pluck('id', 'name');

        $this->saveOpeningAndAllocations($user, 2279568, [
            $categoryIds['Makan sehari-hari'] => 500000,
            $categoryIds['Bensin'] => 600000,
            $categoryIds['Kebutuhan pribadi'] => 150000,
            $categoryIds['Tabungan & dana darurat'] => 575000,
            $categoryIds['Keluarga / sosial'] => 180000,
            $categoryIds['Ngopi / hiburan'] => 199568,
            $categoryIds['Sedekah'] => 25000,
            $categoryIds['Dana cadangan'] => 50000,
        ]);

        $this->assertSame(0.0, $user->fresh()->currentBalance());
        $allocator = app(BudgetAllocator::class);
        $month = now()->format('Y-m');
        $balances = [];
        foreach ($categoryIds as $name => $id) {
            $category = $user->categories()->findOrFail($id);
            $balances[$name] = $allocator->categoryBalance($user, $category, $month);
        }

        $this->assertSame(500000, $balances['Makan sehari-hari']);
        $this->assertSame(600000, $balances['Bensin']);
        $this->assertSame(575000, $balances['Tabungan & dana darurat']);
        $this->assertSame(199568, $balances['Ngopi / hiburan']);
        $this->assertSame(2279568, array_sum($balances));
    }

    public function test_expense_is_blocked_when_category_balance_is_not_enough(): void
    {
        $user = User::factory()->create();
        $category = $user->categories()->create([
            'name' => 'Makan',
            'type' => 'expense',
        ]);

        $this->saveOpeningAndAllocations($user, 100000, [$category->id => 100000]);

        $response = $this->from('/transactions/create')->post('/transactions', [
            'type' => 'expense',
            'category_id' => $category->id,
            'amount' => 100001,
            'transaction_date' => now()->toDateString(),
        ]);

        $response->assertRedirect('/transactions/create');
        $response->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_savings_sweep_and_transaction_expenses_update_the_savings_pool(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savingsCategory = $user->categories()->create([
            'name' => 'Tabungan & dana darurat',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $this->saveOpeningAndAllocations($user, 100000, [
            $mainCategory->id => 75000,
            $savingsCategory->id => 25000,
        ]);
        $user->savingsMutations()->create([
            'category_id' => $savingsCategory->id,
            'category_name' => $savingsCategory->name,
            'kind' => 'legacy_import',
            'amount' => 25000,
            'affects_balance' => true,
            'transaction_date' => now()->toDateString(),
            'source_key' => 'test-legacy-savings-snapshot',
        ]);
        $user->tabunganTransaksis()->create([
            'category_name' => $savingsCategory->name,
            'kind' => 'saldo_awal',
            'amount' => 25000,
            'affects_balance' => true,
            'affects_pool' => true,
            'transaction_date' => now()->toDateString(),
            'source_key' => 'legacy-mutation:test-legacy-savings-snapshot',
        ]);
        $periodId = (int) \Illuminate\Support\Facades\DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->value('id');
        $pool = app(\App\Services\SavingsPool::class);

        $this->actingAs($user)->post('/budget/sweep', [
            'scope' => 'category',
            'category_id' => $mainCategory->id,
            'amount' => 10000,
            'period_id' => $periodId,
            'month' => now()->format('Y-m'),
        ])->assertRedirect(route('dashboard', ['month' => now()->format('Y-m')]))
            ->assertSessionHasNoErrors();

        $this->assertSame(35000, $pool->poolBalance($user));
        $this->assertDatabaseHas('tabungan_transaksis', [
            'kind' => 'masuk',
            'category_name' => 'Tabungan & dana darurat',
            'amount' => 10000,
            'description' => 'Sweep dari Belanja',
        ]);
        $this->actingAs($user)->get('/transactions/create')
            ->assertOk()
            ->assertSee('Tabungan & dana darurat');

        $this->actingAs($user)->from('/transactions/create')->post('/transactions', [
            'type' => 'expense',
            'category_id' => $savingsCategory->id,
            'amount' => 35001,
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');

        $this->actingAs($user)->post('/transactions', [
            'type' => 'expense',
            'category_id' => $savingsCategory->id,
            'amount' => 15000,
            'description' => 'Beli kebutuhan darurat',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/transactions')->assertSessionHasNoErrors();

        $savingsCategory = $savingsCategory->fresh();
        $this->assertSame(20000, app(BudgetAllocator::class)->categoryBalance($user, $savingsCategory, now()->format('Y-m')));
        $this->assertSame(20000, $pool->poolBalance($user));
        $this->assertDatabaseHas('tabungan_transaksis', [
            'kind' => 'keluar',
            'category_name' => 'Tabungan & dana darurat',
            'amount' => 15000,
            'description' => 'Beli kebutuhan darurat',
        ]);
        $this->assertDatabaseCount('transactions', 1);
        $this->actingAs($user)->get('/transactions')
            ->assertOk()
            ->assertSee('Beli kebutuhan darurat');
        $this->actingAs($user)->get('/reports?period=monthly&date='.now()->toDateString())
            ->assertOk()
            ->assertDontSee('Beli kebutuhan darurat');
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Beli kebutuhan darurat')
            ->assertSee('Rp 20.000');
    }

    public function test_monthly_opening_balance_starts_a_separate_budget_and_month_close_sweeps_leftovers(): void
    {
        $user = User::factory()->create();
        $expense = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savings = $user->categories()->create([
            'name' => 'Tabungan',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $lastMonth = now()->subMonth()->format('Y-m');
        $this->saveOpeningAndAllocations($user, 100000, [
            $expense->id => 75000,
            $savings->id => 25000,
        ], $lastMonth);

        $allocator = app(BudgetAllocator::class);
        $this->assertSame(75000, $allocator->categoryBalance($user, $expense, $lastMonth));
        $this->assertSame(25000, $allocator->categoryBalance($user, $savings, $lastMonth));
        $this->assertSame(0, $allocator->categoryBalance($user, $expense, now()->format('Y-m')));

        $this->actingAs($user)->post('/budget/sweep', [
            'scope' => 'month',
            'month' => $lastMonth,
        ])->assertRedirect('/dashboard?month='.$lastMonth);

        $this->assertSame(0, $allocator->categoryBalance($user, $expense, $lastMonth));
        $this->assertSame(100000, $allocator->categoryBalance($user, $savings, $lastMonth));

        $this->actingAs($user)->from('/dashboard')->post('/budget/sweep', [
            'scope' => 'month',
            'month' => now()->format('Y-m'),
        ])->assertSessionHasErrors('month');

        $this->saveOpeningAndAllocations($user, 40000, [
            $expense->id => 30000,
            $savings->id => 10000,
        ]);
        $this->assertSame(30000, $allocator->categoryBalance($user, $expense, now()->format('Y-m')));
        $this->assertSame(110000, $allocator->categoryBalance($user, $savings, now()->format('Y-m')));
    }

    public function test_previous_month_remainder_is_added_to_savings_and_dashboard_shows_setup_in_two_stages(): void
    {
        $user = User::factory()->create();
        $expense = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savings = $user->categories()->create([
            'name' => 'Tabungan & dana darurat',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $emergencySavings = $user->categories()->create([
            'name' => 'Dana darurat',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $lastMonth = now()->subMonth()->format('Y-m');
        $this->saveOpeningAndAllocations($user, 100000, [
            $expense->id => 75000,
            $savings->id => 15000,
            $emergencySavings->id => 10000,
        ], $lastMonth);
        $user->transactions()->create([
            'category_id' => $expense->id,
            'type' => 'expense',
            'amount' => 10000,
            'transaction_date' => now()->subMonth()->endOfMonth()->toDateString(),
        ]);

        $currentMonth = now()->format('Y-m');
        $this->actingAs($user)
            ->get('/dashboard?month='.$currentMonth)
            ->assertOk()
            ->assertSee('Saldo Utama')
            ->assertSee('Saldo Tabungan')
            ->assertSee('Rp 90.000')
            ->assertSee('Saldo awal anggaran bulan terpilih')
            ->assertDontSee('Bagikan saldo awal ke kategori');

        $this->actingAs($user)->put('/balance', [
            'opening_balance' => 40000,
            'month' => $currentMonth,
        ])->assertRedirect(route('dashboard', ['month' => $currentMonth]));

        $this->actingAs($user)
            ->get('/dashboard?month='.$currentMonth)
            ->assertOk()
            ->assertSee('Bagikan saldo awal ke kategori')
            ->assertDontSee('Saldo awal anggaran bulan terpilih');

        $this->actingAs($user)->put('/balance/allocations', [
            'allocations' => [
                $expense->id => 30000,
                $savings->id => 6000,
                $emergencySavings->id => 4000,
            ],
            'month' => $currentMonth,
        ]);

        $this->actingAs($user)
            ->get('/dashboard?month='.$currentMonth)
            ->assertOk()
            ->assertSee('Rp 30.000')
            ->assertSee('Rp 100.000')
            ->assertSee('75,00%')
            ->assertDontSee('Bagikan saldo awal ke kategori');

        $allocator = app(BudgetAllocator::class);
        $this->assertSame(
            100000,
            $allocator->categoryBalance($user, $savings, $currentMonth)
                + $allocator->categoryBalance($user, $emergencySavings, $currentMonth)
        );
    }

    public function test_opening_balance_allocation_requires_category_amounts_to_match_the_total(): void
    {
        $user = User::factory()->create();
        $category = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $month = now()->format('Y-m');

        $this->actingAs($user)->put('/balance', [
            'opening_balance' => 100000,
            'month' => $month,
        ])->assertRedirect(route('dashboard', ['month' => $month]));

        $this->actingAs($user)->put('/balance/allocations', [
            'allocations' => [$category->id => 90000],
            'month' => $month,
        ])->assertSessionHasErrors('allocations');

        $this->assertDatabaseCount('budget_allocations', 0);
        $this->assertDatabaseHas('opening_balances', [
            'user_id' => $user->id,
            'month' => $month,
            'amount' => 100000,
        ]);
    }

    public function test_manual_reset_carries_forward_non_savings_and_accumulates_savings_without_deleting_history(): void
    {
        $user = User::factory()->create();
        $expense = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savings = $user->categories()->create([
            'name' => 'Tabungan',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $this->actingAs($user)->post('/budget/reset', ['opening_balance' => 100000])
            ->assertRedirect(route('dashboard'));
        $firstPeriodId = (int) \Illuminate\Support\Facades\DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->value('id');
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('Pemasukan bruto bulan terpilih')
            ->assertSee('<div class="summary-amount">Rp 100.000</div>', false);

        $this->actingAs($user)->put('/balance/allocations', [
            'period_id' => $firstPeriodId,
            'allocations' => [
                $expense->id => 70000,
                $savings->id => 30000,
            ],
        ])->assertRedirect(route('dashboard', ['month' => now()->format('Y-m')]));
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseHas('transactions', [
            'budget_period_id' => $firstPeriodId,
            'category_id' => $expense->id,
            'type' => 'income',
            'amount' => 70000,
            'description' => 'Pembagian saldo awal',
        ]);
        $this->actingAs($user)->get('/transactions')
            ->assertOk()
            ->assertSee('Pembagian saldo awal')
            ->assertSee('Belanja')
            ->assertSee('<span class="category-pill">Tabungan</span>', false);
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('<div class="summary-amount">Rp 70.000</div>', false);

        $this->actingAs($user)->from('/transactions')->post('/transactions', [
            'type' => 'expense',
            'category_id' => $expense->id,
            'amount' => 20000,
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/transactions')->assertSessionHasNoErrors();

        $this->actingAs($user)->post('/budget/reset', ['opening_balance' => 15000])
            ->assertRedirect(route('dashboard'));
        $secondPeriod = \Illuminate\Support\Facades\DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotSame($firstPeriodId, (int) $secondPeriod->id);
        $this->assertSame(65000, (int) $secondPeriod->opening_balance);
        $this->assertDatabaseCount('transactions', 3);
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'budget_period_id' => $firstPeriodId,
            'amount' => 20000,
        ]);
        $this->assertDatabaseCount('budget_allocations', 2);

        $this->actingAs($user)->put('/balance/allocations', [
            'period_id' => $secondPeriod->id,
            'allocations' => [
                $expense->id => 40000,
                $savings->id => 25000,
            ],
        ])->assertRedirect(route('dashboard', ['month' => now()->format('Y-m')]));

        $allocator = app(BudgetAllocator::class);
        $this->assertSame(40000, $allocator->periodBalance($user, $expense, (int) $secondPeriod->id));
        $this->assertSame(55000, $allocator->periodBalance($user, $savings, (int) $secondPeriod->id));
        $this->assertDatabaseCount('transactions', 5);
        $this->assertDatabaseHas('transactions', [
            'budget_period_id' => $secondPeriod->id,
            'category_id' => $savings->id,
            'type' => 'income',
            'amount' => 25000,
            'description' => 'Pembagian saldo awal',
        ]);

        $this->travelTo(now()->addMonth());
        $nextMonth = now()->format('Y-m');
        $this->actingAs($user)->get('/dashboard?month='.$nextMonth)
            ->assertOk()
            ->assertSee('Anggaran tidak berganti otomatis setiap bulan.')
            ->assertSee('Pilih bulan anggaran');
        $this->assertDatabaseCount('budget_periods', 2);
    }

    public function test_savings_pool_matches_legacy_savings_category_after_manual_reset(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savingsCategory = $user->categories()->create([
            'name' => 'Tabungan',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $this->actingAs($user)->post('/budget/reset', ['opening_balance' => 100000])
            ->assertRedirect(route('dashboard'));
        $firstPeriod = \Illuminate\Support\Facades\DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();
        $this->actingAs($user)->put('/balance/allocations', [
            'period_id' => $firstPeriod->id,
            'allocations' => [
                $mainCategory->id => 75000,
                $savingsCategory->id => 25000,
            ],
        ])->assertRedirect(route('dashboard', ['month' => now()->format('Y-m')]));
        $user->savingsMutations()->create([
            'category_id' => $savingsCategory->id,
            'category_name' => $savingsCategory->name,
            'kind' => 'legacy_import',
            'amount' => 25000,
            'affects_balance' => true,
            'transaction_date' => now()->toDateString(),
            'source_key' => 'test-manual-reset-snapshot',
        ]);
        $user->tabunganTransaksis()->create([
            'category_name' => $savingsCategory->name,
            'kind' => 'saldo_awal',
            'amount' => 25000,
            'affects_balance' => true,
            'affects_pool' => true,
            'transaction_date' => now()->toDateString(),
            'source_key' => 'legacy-mutation:test-manual-reset-snapshot',
        ]);

        $this->actingAs($user)->post('/budget/reset', ['opening_balance' => 25000])
            ->assertRedirect(route('dashboard'));
        $period = \Illuminate\Support\Facades\DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();
        $this->assertSame(100000, (int) $period->opening_balance);
        $this->actingAs($user)->from('/dashboard')->put('/balance/allocations', [
            'period_id' => $period->id,
            'allocations' => [
                $mainCategory->id => 70000,
                $savingsCategory->id => 30000,
            ],
        ])->assertRedirect(route('dashboard', ['month' => now()->format('Y-m')]))->assertSessionHasNoErrors();

        $pool = app(\App\Services\SavingsPool::class);
        $this->assertSame(55000, app(BudgetAllocator::class)->periodBalance($user, $savingsCategory, (int) $period->id));
        $this->assertSame(55000, $pool->legacyCategoryBalances($user)[$savingsCategory->id]);
        $this->assertSame(55000, $pool->poolBalance($user));
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('<div class="summary-amount">Rp 55.000</div>', false);
    }

    public function test_existing_manual_allocations_are_backfilled_as_income_transactions(): void
    {
        $user = User::factory()->create();
        $category = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $now = now();
        $periodId = \Illuminate\Support\Facades\DB::table('budget_periods')->insertGetId([
            'user_id' => $user->id,
            'starts_at' => $now,
            'opening_balance' => 50000,
            'is_manual' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $allocationId = \Illuminate\Support\Facades\DB::table('budget_allocations')->insertGetId([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'month' => $now->format('Y-m'),
            'budget_period_id' => $periodId,
            'source_type' => 'opening',
            'amount' => 50000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $backfill = require database_path('migrations/2026_12_22_000002_backfill_opening_allocation_transactions.php');
        $backfill->up();
        $transactionId = \Illuminate\Support\Facades\DB::table('budget_allocations')
            ->where('id', $allocationId)
            ->value('source_id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'user_id' => $user->id,
            'category_id' => $category->id,
            'budget_period_id' => $periodId,
            'type' => 'income',
            'amount' => 50000,
            'description' => 'Pembagian saldo awal',
        ]);
        $backfill->up();
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_savings_pool_transfers_allocates_to_target_categories_and_records_spending_separately(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $this->saveOpeningAndAllocations($user, 100000, [$mainCategory->id => 100000]);
        $pool = app(\App\Services\SavingsPool::class);

        $this->actingAs($user)->from('/savings')->post('/savings/top-up', [
            'source_category_id' => $mainCategory->id,
            'amount' => 100001,
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');
        $this->assertSame(100000, app(BudgetAllocator::class)->categoryBalance($user, $mainCategory, now()->format('Y-m')));
        $this->assertSame(0, $pool->poolBalance($user));

        $this->actingAs($user)->post('/savings/top-up', [
            'source_category_id' => $mainCategory->id,
            'amount' => 100000,
            'description' => 'Transfer tabungan',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();

        $this->actingAs($user)->post('/savings/categories', [
            'name' => 'Motor',
            'target_amount' => 80000,
            'initial_amount' => 50000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $motor = $user->tabungans()->where('name', 'Motor')->firstOrFail();
        $this->actingAs($user)->put('/savings/categories/'.$motor->id, [
            'name' => 'Motor',
            'target_amount' => 80000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/savings/categories', [
            'name' => 'Dana Darurat',
            'target_amount' => 30000,
            'initial_amount' => 20000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $emergency = $user->tabungans()->where('name', 'Dana Darurat')->firstOrFail();

        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('Total Saldo Tabungan')
            ->assertSee('Total Sudah Terkumpul')
            ->assertSee('Total Kekurangan')
            ->assertSee('Nama Kategori')
            ->assertSee('Target Nominal')
            ->assertSee('Sudah Dikumpulkan')
            ->assertSee('Belum Dikumpulkan / Kurangnya')
            ->assertSee('Progres')
            ->assertSee('Motor')
            ->assertSee('Dana Darurat')
            ->assertSee('62,5%')
            ->assertDontSee('Persentase alokasi')
            ->assertDontSee('per bulan');

        $this->actingAs($user)->from('/savings')->post('/savings/categories', [
            'name' => 'Laptop',
            'target_amount' => 1000000,
            'initial_amount' => 30001,
        ])->assertSessionHasErrors('amount');
        $this->assertDatabaseMissing('tabungans', ['user_id' => $user->id, 'name' => 'Laptop']);

        $this->actingAs($user)->post('/savings/categories', [
            'name' => 'Laptop',
            'target_amount' => 1000000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $laptop = $user->tabungans()->where('name', 'Laptop')->firstOrFail();
        $this->actingAs($user)->post('/savings/categories/'.$motor->id.'/allocate', [
            'amount' => 10000,
            'description' => 'Tambah saldo motor',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();

        $this->assertSame(100000, $pool->poolBalance($user));
        $this->assertSame(60000, $pool->categoryBalance($user, $motor));
        $this->assertSame(20000, $pool->categoryBalance($user, $emergency));
        $this->assertSame(0, $pool->categoryBalance($user, $laptop));
        $this->assertSame(20000, $pool->unallocatedBalance($user));
        $this->assertSame(0, app(BudgetAllocator::class)->categoryBalance($user, $mainCategory, now()->format('Y-m')));
        $this->assertDatabaseHas('budget_allocations', [
            'category_id' => $mainCategory->id,
            'source_type' => 'savings_transfer',
            'amount' => -100000,
        ]);
        $this->assertDatabaseHas('tabungan_transaksis', [
            'user_id' => $user->id,
            'kind' => 'masuk',
            'amount' => 100000,
        ]);
        $this->assertDatabaseCount('transactions', 0);

        $this->actingAs($user)->post('/savings/spend', [
            'tabungan_id' => $motor->id,
            'amount' => 5000,
            'description' => 'Servis motor',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/savings/spend', [
            'tabungan_id' => $emergency->id,
            'amount' => 1000,
            'description' => 'Kebutuhan darurat',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();

        $this->assertSame(94000, $pool->poolBalance($user));
        $this->assertSame(55000, $pool->categoryBalance($user, $motor));
        $this->assertSame(19000, $pool->categoryBalance($user, $emergency));
        $this->assertSame(20000, $pool->unallocatedBalance($user));
        $this->assertDatabaseHas('tabungan_transaksis', [
            'tabungan_id' => $motor->id,
            'kind' => 'keluar',
            'amount' => 5000,
        ]);
        $this->assertDatabaseHas('tabungan_transaksis', [
            'tabungan_id' => $emergency->id,
            'kind' => 'keluar',
            'amount' => 1000,
        ]);
        $this->assertDatabaseCount('transactions', 0);

        $this->actingAs($user)->from('/savings')->post('/savings/spend', [
            'tabungan_id' => $motor->id,
            'amount' => 55001,
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');
        $this->actingAs($user)->delete('/savings/categories/'.$motor->id)
            ->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('tabungans', ['id' => $motor->id]);
        $this->assertDatabaseHas('tabungan_transaksis', [
            'tabungan_id' => null,
            'category_name' => 'Motor',
            'kind' => 'keluar',
            'amount' => 5000,
        ]);
        $this->assertSame(94000, $pool->poolBalance($user));
        $this->assertSame(75000, $pool->unallocatedBalance($user));
        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('Kategori dihapus. Riwayat tetap tersimpan; saldo tersisa masuk kembali ke pool Tabungan.')
            ->assertSee('Motor')
            ->assertSee('Servis motor');
    }

    public function test_savings_transfers_and_category_allocations_stay_out_of_main_transactions(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $this->actingAs($user)->post('/budget/reset', ['opening_balance' => 100000])
            ->assertRedirect(route('dashboard'));
        $periodId = (int) \Illuminate\Support\Facades\DB::table('budget_periods')
            ->where('user_id', $user->id)
            ->value('id');
        $this->actingAs($user)->put('/balance/allocations', [
            'period_id' => $periodId,
            'allocations' => [$mainCategory->id => 100000],
        ])->assertRedirect(route('dashboard', ['month' => now()->format('Y-m')]));

        $this->actingAs($user)->post('/savings/top-up', [
            'source_category_id' => $mainCategory->id,
            'amount' => 50000,
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/savings/categories', [
            'name' => 'Motor',
            'target_amount' => 100000,
            'initial_amount' => 20000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $motor = $user->tabungans()->where('name', 'Motor')->firstOrFail();
        $this->actingAs($user)->post('/savings/spend', [
            'tabungan_id' => $motor->id,
            'amount' => 10000,
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();

        $this->assertSame(50000, app(BudgetAllocator::class)->periodBalance($user, $mainCategory, $periodId));
        $this->assertSame(40000, app(\App\Services\SavingsPool::class)->poolBalance($user));
        $this->assertSame(10000, app(\App\Services\SavingsPool::class)->categoryBalance($user, $motor));
        $this->assertDatabaseHas('budget_allocations', [
            'budget_period_id' => $periodId,
            'category_id' => $mainCategory->id,
            'source_type' => 'savings_transfer',
            'amount' => -50000,
        ]);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseMissing('transactions', [
            'type' => 'expense',
            'description' => 'Pemakaian tabungan Motor',
        ]);
    }

    public function test_saving_allocation_is_internal_and_spending_reduces_main_savings_category_and_pool(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savingsCategory = $user->categories()->create([
            'name' => 'Tabungan & dana darurat',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $this->saveOpeningAndAllocations($user, 100000, [
            $mainCategory->id => 20000,
            $savingsCategory->id => 80000,
        ]);
        $this->actingAs($user)->post('/savings/categories', [
            'name' => 'Laptop',
            'target_amount' => 50000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $laptop = $user->tabungans()->where('name', 'Laptop')->firstOrFail();

        $this->actingAs($user)->post('/savings/categories/'.$laptop->id.'/allocate', [
            'amount' => 20000,
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();

        $allocator = app(BudgetAllocator::class);
        $pool = app(\App\Services\SavingsPool::class);
        $this->assertSame(80000, $allocator->categoryBalance($user, $savingsCategory, now()->format('Y-m')));
        $this->assertSame(80000, $pool->totalPoolBalance($user));
        $this->assertSame(60000, $pool->unallocatedBalance($user));
        $this->assertSame(20000, $pool->categoryBalance($user, $laptop));
        $this->assertDatabaseMissing('transactions', [
            'category_id' => $savingsCategory->id,
            'type' => 'expense',
            'description' => 'Nabung ke Laptop',
        ]);
        $this->assertDatabaseHas('tabungan_transaksis', [
            'tabungan_id' => $laptop->id,
            'source_category_id' => null,
            'kind' => 'alokasi',
            'amount' => 20000,
        ]);
        $this->actingAs($user)->get('/transactions')
            ->assertOk()
            ->assertSee('Nabung ke Laptop');
        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('Nabung ke Laptop')
            ->assertSee('<div class="summary-amount">Rp 80.000</div>', false);
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('savingsBalance', 80000);
        $this->actingAs($user)->get('/reports?period=monthly&date='.now()->toDateString())
            ->assertOk()
            ->assertDontSee('Nabung ke Laptop');
        $this->actingAs($user)->post('/savings/spend', [
            'tabungan_id' => $laptop->id,
            'amount' => 5000,
            'description' => 'Beli aksesori',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->assertSame(75000, $allocator->categoryBalance($user, $savingsCategory, now()->format('Y-m')));
        $this->assertSame(75000, $pool->totalPoolBalance($user));
        $this->assertSame(15000, $pool->categoryBalance($user, $laptop));
        $this->assertSame(60000, $pool->unallocatedBalance($user));
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('savingsBalance', 75000)
            ->assertViewHas('budgetCategories', fn ($categories) => $categories->firstWhere('id', $savingsCategory->id)->balance === 75000);
        $this->actingAs($user)->get('/transactions')
            ->assertOk()
            ->assertSee('Beli aksesori')
            ->assertDontSee('Pemakaian tabungan Laptop');
        $this->actingAs($user)->delete('/savings/categories/'.$laptop->id)
            ->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->assertSame(75000, $pool->unallocatedBalance($user));
        $this->assertSame(75000, $pool->totalPoolBalance($user));
        $this->assertDatabaseMissing('tabungan_transaksis', [
            'tabungan_id' => null,
            'kind' => 'masuk',
            'description' => 'Sisa saldo kategori dikembalikan ke pool Tabungan',
        ]);
    }

    public function test_completed_savings_target_records_purchase_and_moves_to_completion_history(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savingsCategory = $user->categories()->create([
            'name' => 'Tabungan',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $this->saveOpeningAndAllocations($user, 30000, [
            $mainCategory->id => 30000,
            $savingsCategory->id => 0,
        ]);
        $this->actingAs($user)->post('/savings/top-up', [
            'source_category_id' => $mainCategory->id,
            'amount' => 30000,
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/savings/categories', [
            'name' => 'Laptop',
            'target_amount' => 20000,
            'initial_amount' => 10000,
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $laptop = $user->tabungans()->where('name', 'Laptop')->firstOrFail();

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('savingsBalance', 30000);
        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('<div class="summary-amount">Rp 30.000</div>', false);

        $this->from('/savings')->actingAs($user)->post('/savings/categories/'.$laptop->id.'/complete')
            ->assertRedirect('/savings')
            ->assertSessionHasErrors('target_amount');
        $this->assertDatabaseHas('tabungans', ['id' => $laptop->id, 'status' => 'active']);

        $this->from('/savings')->actingAs($user)->post('/savings/categories/'.$laptop->id.'/allocate', [
            'amount' => 10001,
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');
        $this->assertDatabaseMissing('tabungan_transaksis', [
            'tabungan_id' => $laptop->id,
            'kind' => 'alokasi',
            'amount' => 10001,
        ]);

        $this->actingAs($user)->post('/savings/categories/'.$laptop->id.'/allocate', [
            'amount' => 10000,
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect('/savings')->assertSessionHasNoErrors();
        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('<div class="summary-amount">Rp 30.000</div>', false);
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('savingsBalance', 30000);
        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('Tambah Kategori')
            ->assertSee('Nabung')
            ->assertSee('Beli / Selesai')
            ->assertSee('allocate-modal-'.$laptop->id)
            ->assertSee('Nabung · Laptop')
            ->assertSee('spend-modal-'.$laptop->id);
        $this->actingAs($user)->get('/savings')
            ->assertDontSee('data-modal-open="transfer-modal"')
            ->assertDontSee('id="transfer-modal"');

        $this->actingAs($user)->post('/savings/categories/'.$laptop->id.'/complete')
            ->assertRedirect('/savings')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('tabungans', [
            'id' => $laptop->id,
            'status' => 'completed',
        ]);
        $this->assertNotNull($laptop->fresh()->completed_at);
        $this->assertDatabaseHas('tabungan_transaksis', [
            'tabungan_id' => $laptop->id,
            'kind' => 'keluar',
            'amount' => 20000,
            'description' => 'Pembelian target Laptop',
        ]);
        $this->assertSame(10000, app(\App\Services\SavingsPool::class)->poolBalance($user));
        $this->assertSame([], app(\App\Services\SavingsPool::class)->categoryBalances($user));
        $this->assertSame(10000, app(\App\Services\SavingsPool::class)->totalPoolBalance($user));
        $this->assertDatabaseHas('transactions', [
            'category_id' => $savingsCategory->id,
            'type' => 'expense',
            'amount' => 20000,
            'description' => 'Pembelian target Laptop',
        ]);
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('savingsBalance', 10000)
            ->assertViewHas('budgetCategories', fn ($categories) => $categories->firstWhere('id', $savingsCategory->id)->balance === 10000);
        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('Riwayat Target Tercapai')
            ->assertSee('Laptop')
            ->assertSee(now()->translatedFormat('d M Y'));
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_legacy_pool_balance_is_not_shown_as_a_target_category_balance(): void
    {
        $user = User::factory()->create();
        $legacyPoolCategory = $user->tabungans()->create([
            'name' => 'Tabungan Utama Lama',
            'target_amount' => 0,
        ]);
        $user->tabunganTransaksis()->create([
            'tabungan_id' => $legacyPoolCategory->id,
            'category_name' => $legacyPoolCategory->name,
            'kind' => 'saldo_awal',
            'amount' => 75000,
            'affects_balance' => true,
            'affects_pool' => true,
            'transaction_date' => now()->toDateString(),
            'source_key' => 'legacy-balance:1',
            'description' => 'Saldo Tabungan lama dipertahankan',
        ]);

        $this->actingAs($user)->get('/savings')
            ->assertOk()
            ->assertSee('<div class="summary-amount">Rp 75.000</div>', false)
            ->assertSee('<div class="summary-amount">Rp 0</div>', false)
            ->assertDontSee('Tabungan Utama Lama');

        $this->assertSame(75000, app(\App\Services\SavingsPool::class)->poolBalance($user));
        $this->assertSame(75000, app(\App\Services\SavingsPool::class)->unallocatedBalance($user));
        $this->assertSame([], app(\App\Services\SavingsPool::class)->categoryBalances($user));
        $this->assertDatabaseHas('tabungan_transaksis', [
            'tabungan_id' => $legacyPoolCategory->id,
            'kind' => 'saldo_awal',
            'amount' => 75000,
        ]);
    }

    public function test_legacy_savings_transactions_are_excluded_from_main_reports_and_categories_with_balance_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $mainCategory = $user->categories()->create([
            'name' => 'Belanja',
            'type' => 'expense',
        ]);
        $savings = $user->categories()->create([
            'name' => 'Laptop',
            'type' => 'expense',
            'is_savings' => true,
        ]);
        $date = now()->toDateString();
        $this->saveOpeningAndAllocations($user, 100000, [
            $mainCategory->id => 75000,
            $savings->id => 25000,
        ]);
        $user->transactions()->create([
            'category_id' => $savings->id,
            'type' => 'income',
            'amount' => 8000,
            'description' => 'Pemasukan tabungan lama',
            'transaction_date' => $date,
        ]);
        $user->transactions()->create([
            'category_id' => $savings->id,
            'type' => 'expense',
            'amount' => 3000,
            'description' => 'Pemakaian tabungan lama',
            'transaction_date' => $date,
        ]);
        $user->transactions()->create([
            'category_id' => $mainCategory->id,
            'type' => 'income',
            'amount' => 5000,
            'description' => 'Pemasukan utama',
            'transaction_date' => $date,
        ]);
        $user->transactions()->create([
            'category_id' => $mainCategory->id,
            'type' => 'expense',
            'amount' => 1000,
            'description' => 'Pengeluaran utama',
            'transaction_date' => $date,
        ]);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('Rp 80.000')
            ->assertSee('Rp 1.000')
            ->assertDontSee('Pemasukan tabungan lama')
            ->assertDontSee('Pemakaian tabungan lama');
        $this->actingAs($user)->get('/reports?period=monthly&date='.$date)
            ->assertOk()
            ->assertSee('Rp 80.000')
            ->assertSee('Rp 1.000')
            ->assertDontSee('Pemasukan tabungan lama')
            ->assertDontSee('Pemakaian tabungan lama');
        $this->actingAs($user)->get('/transactions')
            ->assertOk()
            ->assertSee('Pemasukan tabungan lama')
            ->assertSee('Pemakaian tabungan lama');

        $this->actingAs($user)->delete('/categories/'.$savings->id)
            ->assertSessionHasErrors('category');
        $this->assertDatabaseHas('categories', ['id' => $savings->id, 'name' => 'Laptop']);
        $this->assertDatabaseCount('transactions', 4);
    }

    private function saveOpeningAndAllocations(User $user, int $amount, array $allocations, ?string $month = null): void
    {
        $month ??= now()->format('Y-m');
        $this->actingAs($user)->put('/balance', [
            'opening_balance' => $amount,
            'month' => $month,
        ])->assertRedirect(route('dashboard', ['month' => $month]));

        $this->actingAs($user)->put('/balance/allocations', [
            'allocations' => $allocations,
            'month' => $month,
        ])->assertRedirect(route('dashboard', ['month' => $month]));
    }
}
