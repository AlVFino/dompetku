<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'type',
        'is_savings',
        'is_emergency',
        'allocation_amount',
        'allocation_percentage',
        'target_mode',
        'target_amount',
        'target_duration_months',
    ];

    protected $casts = [
        'is_savings' => 'boolean',
        'is_emergency' => 'boolean',
        'allocation_amount' => 'integer',
        'allocation_percentage' => 'decimal:4',
        'target_amount' => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
