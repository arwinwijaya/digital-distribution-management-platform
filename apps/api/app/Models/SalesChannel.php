<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesChannel extends Model
{
    public const TYPES = ['pos_pusat', 'offline_store', 'marketplace', 'direct_sales', 'whatsapp', 'distributor', 'other'];

    protected $fillable = ['code', 'name', 'type', 'description', 'address', 'contact', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
