<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Permanent Rentcar historical unit row (<= 2025-12-31) scoped to an import batch.
 */
class UcRentcarUnit extends Model
{
    protected $table = 'uc_rentcar_units';

    protected $fillable = [
        'import_id',
        'sheet_name',
        'source_row',
        'source_no',
        'keygroup',
        'chassis',
        'chassis_norm',
        'nopol_raw',
        'nopol_norm',
        'type_code',
        'vehicle_type',
        'vehicle_year',
        'customer',
        'start_sewa',
        'end_sewa',
        'periode_sewa',
        'harga_sewa',
        'harga_sewa_dpp',
        'service_cost',
        'stnk_cost',
        'kir_cost',
        'insurance_cost',
        'total_cost',
        'cut_off_date',
        'umur_mobil',
        'pct_cost_dpp_year',
        'paid_raw',
        'paid_date',
        'n_income_paid',
        'income_rentcar',
        'income_odoo_raw',
        'purchase_value',
        'purchase_plus_interest',
        'purchase_date',
        'book_value',
        'stnk_date',
        'asr_date',
        'color',
        'km',
        'location',
        'anomalies_json',
        'raw_row_json',
    ];

    protected $casts = [
        'source_row' => 'integer',
        'source_no' => 'integer',
        'vehicle_year' => 'integer',
        'start_sewa' => 'date',
        'end_sewa' => 'date',
        'cut_off_date' => 'date',
        'paid_date' => 'date',
        'purchase_date' => 'date',
        'stnk_date' => 'date',
        'asr_date' => 'date',
        'periode_sewa' => 'float',
        'harga_sewa' => 'float',
        'harga_sewa_dpp' => 'float',
        'service_cost' => 'float',
        'stnk_cost' => 'float',
        'kir_cost' => 'float',
        'insurance_cost' => 'float',
        'total_cost' => 'float',
        'umur_mobil' => 'float',
        'pct_cost_dpp_year' => 'float',
        'n_income_paid' => 'float',
        'income_rentcar' => 'float',
        'income_odoo_raw' => 'float',
        'purchase_value' => 'float',
        'purchase_plus_interest' => 'float',
        'book_value' => 'float',
        'km' => 'integer',
        'anomalies_json' => 'array',
        'raw_row_json' => 'array',
    ];

    public function import(): BelongsTo
    {
        return $this->belongsTo(UcRentcarImport::class, 'import_id');
    }
}

