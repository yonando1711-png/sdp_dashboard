<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UcPureOdooContract extends Model
{
    protected $table = 'uc_pure_odoo_contracts';

    protected $guarded = ['id'];

    protected $casts = [
        'odoo_order_id' => 'integer',
        'odoo_lot_id' => 'integer',
        'vehicle_year' => 'integer',
        'duration_months' => 'float',
        'monthly_price' => 'float',
        'price_unit' => 'float',
        'is_switch_unit' => 'boolean',
        'is_vendor_rent' => 'boolean',
        'synced_at' => 'datetime',
    ];
}
