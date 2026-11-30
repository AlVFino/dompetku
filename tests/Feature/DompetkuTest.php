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
        $this->assertDatabaseCount('categories', 8);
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
            ->assertSee('Rp 150.000');
        $this->actingAs($user)->post('/transactions', [
            'type' => 'expense',
            'category_id' => $expense->id,
            'amount' => 10000,
            'transaction_date' => $date,
        ])->assertRedirect('/transactions');

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Rp 115.000')
            ->assertSee('<div class="summary-amount">Rp 115.000</div>', false)
            ->assertSee('Rp 25.000')
            ->assertSee('Rp 150.000')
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
            ->assertSee('height: 100%', false)
            ->assertSee('height: 20%', false)
            ->assertSee('height: 0%', false);

        $this->actingAs($user)
            ->get('/reports?period=monthly&date='.$date)
            ->assertOk()
            ->assertSee('Rp 150.000');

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
