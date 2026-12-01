<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosDeliveryReturnItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['pos_delivery_return_id', 'order_item_id', 'quantity_returned', 'quantity_saleable'];
}
