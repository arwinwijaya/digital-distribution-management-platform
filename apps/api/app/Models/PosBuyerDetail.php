<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Optional walk-in buyer name/phone for a POS order (D3). Personal data: expose it only through the authorized
 * POS receipt, never through listings, analytics, audit payloads or logs.
 */
class PosBuyerDetail extends Model
{
    protected $fillable = ['order_id', 'walk_in_name', 'walk_in_phone'];
}
