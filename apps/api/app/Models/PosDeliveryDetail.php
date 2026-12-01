<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Recipient, address and the delivery fee frozen at checkout for a POS delivery order. */
class PosDeliveryDetail extends Model
{
    protected $fillable = ['order_id', 'recipient_name', 'phone', 'address', 'notes', 'scheduled_for', 'delivery_fee', 'fee_mode'];

    protected function casts(): array
    {
        return ['scheduled_for' => 'datetime', 'delivery_fee' => 'decimal:2'];
    }
}
