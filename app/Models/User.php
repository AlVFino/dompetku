<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'opening_balance',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'opening_balance' => 'decimal:2',
    ];

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function savingsMutations(): HasMany
    {
        return $this->hasMany(SavingsMutation::class);
    }

    public function tabungans(): HasMany
    {
        return $this->hasMany(Tabungan::class);
    }

    public function tabunganTransaksis(): HasMany
    {
        return $this->hasMany(TabunganTransaksi::class);
    }

    public function budgetAllocations(): HasMany
    {
        return $this->hasMany(BudgetAllocation::class);
    }

    public function currentBalance(): float
    {
        $totals = $this->transactions()
            ->leftJoin('categories', 'transactions.category_id', '=', 'categories.id')
            ->where(function ($query) {
                $query->whereNull('categories.is_savings')
                    ->orWhere('categories.is_savings', false);
            })
            ->selectRaw('transactions.type, SUM(transactions.amount) as total')
            ->groupBy('transactions.type')
            ->pluck('total', 'transactions.type');

        return (float) $this->opening_balance
            + (float) ($totals['income'] ?? 0)
            - (float) ($totals['expense'] ?? 0);
    }
}
