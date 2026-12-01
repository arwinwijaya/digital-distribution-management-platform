<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    /** Awaiting an independent reviewer; has NO financial effect yet. */
    public const STATUS_PENDING = 'pending_verification';

    /**
     * Financially effective (verified, trusted-cash, or legacy-applied). The stored value stays
     * `completed` because every consumer (balances, analytics, credit) already filters on it.
     */
    public const STATUS_VERIFIED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REVERSED = 'reversed';

    public const SOURCE_TRUSTED_CASH = 'trusted_cash';

    public const SOURCE_REVIEWER = 'reviewer';

    protected $fillable = [
        'order_id',
        'outlet_id',
        'amount',
        'payment_method',
        'status',
        'idempotency_key',
        'receipt_reference',
        'recorded_by',
        'verification_source',
        'verified_by',
        'verified_at',
        'verification_reference',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function scopeCompletedPositive(Builder $query): Builder
    {
        return $query->where('status', 'completed')->where('amount', '>', 0);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function reversal(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PaymentReversal::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }
}
