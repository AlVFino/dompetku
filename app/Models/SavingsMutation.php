<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavingsMutation extends Model
{
    protected $fillable = [
        'user_id',
        'category_id',
        'category_name',
        'source_category_id',
        'budget_period_id',
        'kind',
        'amount',
        'affects_balance',
        'transaction_date',
        'description',
        'source_category_name',
        'source_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'affects_balance' => 'boolean',
        'transaction_date' => 'date',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function sourceCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'source_category_id');
    }
}
