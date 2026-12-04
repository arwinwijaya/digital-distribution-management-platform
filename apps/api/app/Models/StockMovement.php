<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only stock ledger row; `balance_after` is the product balance after this movement. */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'product_id', 'type', 'quantity_change', 'balance_after', 'reference_type',
        'reference_id', 'reverses_movement_id', 'reason', 'user_id', 'idempotency_key',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
