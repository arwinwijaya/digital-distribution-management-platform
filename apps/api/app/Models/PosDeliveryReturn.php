<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Facts about goods that came back after a failed POS delivery. Never moves stock by itself. */
class PosDeliveryReturn extends Model
{
    protected $fillable = ['delivery_id', 'order_id', 'recorded_by', 'notes'];

    public function items(): HasMany
    {
        return $this->hasMany(PosDeliveryReturnItem::class);
    }
}
