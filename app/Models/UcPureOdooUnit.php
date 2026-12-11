<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UcPureOdooUnit extends Model
{
    protected $table = 'uc_pure_odoo_units';

    protected $guarded = ['id'];

    protected $casts = [
        'odoo_lot_id' => 'integer',
        'vehicle_year' => 'integer',
        'product_qty' => 'float',
        'km' => 'integer',
        'purchase_value' => 'float',
        'book_value' => 'float',
        'asset_count' => 'integer',
        'is_car' => 'boolean',
        'is_vendor_rent' => 'boolean',
        'is_temp_lot' => 'boolean',
        'synced_at' => 'datetime',
    ];
}
