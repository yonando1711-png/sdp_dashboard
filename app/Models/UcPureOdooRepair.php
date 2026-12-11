<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UcPureOdooRepair extends Model
{
    protected $table = 'uc_pure_odoo_repairs';

    protected $guarded = ['id'];

    protected $casts = [
        'odoo_repair_id' => 'integer',
        'odoo_lot_id' => 'integer',
        'vehicle_year' => 'integer',
        'bill_count' => 'integer',
        'amount_untaxed' => 'float',
        'amount_tax' => 'float',
        'amount_total' => 'float',
        'km_pickup' => 'integer',
        'synced_at' => 'datetime',
    ];
}
