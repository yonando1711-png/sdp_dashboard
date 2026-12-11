<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UcPureOdooOtherCost extends Model
{
    protected $table = 'uc_pure_odoo_other_costs';

    protected $guarded = ['id'];

    protected $casts = [
        'odoo_move_line_id' => 'integer',
        'odoo_move_id' => 'integer',
        'odoo_lot_id' => 'integer',
        'vehicle_year' => 'integer',
        'debit' => 'float',
        'credit' => 'float',
        'amount' => 'float',
        'is_matched' => 'boolean',
        'synced_at' => 'datetime',
    ];
}
