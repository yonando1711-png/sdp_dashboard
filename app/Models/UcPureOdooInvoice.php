<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UcPureOdooInvoice extends Model
{
    protected $table = 'uc_pure_odoo_invoices';

    protected $guarded = ['id'];

    protected $casts = [
        'odoo_move_line_id' => 'integer',
        'odoo_move_id' => 'integer',
        'odoo_lot_id' => 'integer',
        'vehicle_year' => 'integer',
        'rental_qty' => 'float',
        'duration_price' => 'float',
        'price_unit' => 'float',
        'price_subtotal' => 'float',
        'serial_count' => 'integer',
        'synced_at' => 'datetime',
    ];
}
