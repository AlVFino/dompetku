<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TabunganTransaksi extends Model
{
    protected $table = 'tabungan_transaksis';

    protected $fillable = [
        'user_id',
        'tabungan_id',
        'budget_period_id',
        'source_category_id',
        'category_name',
        'source_category_name',
        'kind',
        'amount',
        'affects_balance',
        'affects_pool',
        'transaction_date',
        'description',
        'source_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'affects_balance' => 'boolean',
        'affects_pool' => 'boolean',
        'transaction_date' => 'date',
    ];

    public function tabungan(): BelongsTo
    {
        return $this->belongsTo(Tabungan::class);
    }

    public function sourceCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'source_category_id');
    }
}
