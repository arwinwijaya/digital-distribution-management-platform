<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Immutable full refund of one POS order (D7/D8). Never updated or deleted by the application; the original
 * order, invoice and payment are left exactly as they were.
 */
class PosRefund extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'payment_id', 'amount', 'payment_method', 'reason', 'reference', 'refunded_by', 'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosRefundItem::class);
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
