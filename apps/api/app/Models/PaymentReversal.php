<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable record of one payment reversal (a financial correction, not a refund).
 * Append-only: there is no update path and the database allows one per payment.
 */
class PaymentReversal extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'payment_id', 'reversed_by', 'reason', 'amount', 'invoice_balance_before', 'invoice_balance_after', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'invoice_balance_before' => 'decimal:2', 'invoice_balance_after' => 'decimal:2'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
