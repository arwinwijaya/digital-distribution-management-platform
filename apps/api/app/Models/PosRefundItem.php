<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosRefundItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['pos_refund_id', 'order_item_id', 'product_id', 'quantity_sold', 'quantity_restocked'];
}
