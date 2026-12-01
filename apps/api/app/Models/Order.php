<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    public const SOURCE_B2B = 'b2b';

    public const SOURCE_POS = 'pos';

    // Preserve the existing serialized contract; source is internal unless
    // an endpoint explicitly exposes it as part of its own response.
    protected $hidden = ['source'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'order_id',
        'outlet_id',
        'sales_user_id',
        'status',
        'due_date',
        'total_amount',
        'paid_amount',
        'commission_percentage',
        'idempotency_key',
        'idempotency_payload_hash',
        'promotion_id',
        'discount_amount',
        'sales_channel_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'commission_percentage' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'due_date' => 'date',
        ];
    }

    /**
     * Get the outlet that owns the order.
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * Get the items for the order.
     */
    public function posDelivery(): HasOne
    {
        return $this->hasOne(PosDeliveryDetail::class);
    }

    public function posRefund(): HasOne
    {
        return $this->hasOne(PosRefund::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Get the status history for the order.
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('created_at');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /**
     * The promotion snapshot applied at order creation time.
     */
    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    /**
     * The sales user who collected this order.
     */
    public function salesUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_user_id');
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class);
    }

    /**
     * Generate a unique server-generated order ID.
     * Format: ORD-YYYYMMDD-XXXXX (5-digit random suffix)
     */
    public static function generateUniqueOrderId(): string
    {
        do {
            $datePart = now()->format('Ymd');
            $randomPart = strtoupper(substr(uniqid(), -5));
            $orderId = "ORD-{$datePart}-{$randomPart}";
        } while (static::where('order_id', $orderId)->exists());

        return $orderId;
    }

    /**
     * Record a status change in the history.
     */
    public function recordStatus(string $status, ?string $notes = null): OrderStatusHistory
    {
        $this->update(['status' => $status]);

        return $this->statusHistory()->create([
            'status' => $status,
            'notes' => $notes,
        ]);
    }
}
