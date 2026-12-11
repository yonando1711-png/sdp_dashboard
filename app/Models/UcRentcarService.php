<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UcRentcarService extends Model
{
    protected $table = 'uc_rentcar_services';

    protected $fillable = [
        'import_id',
        'source_row',
        'nomor_job',
        'tanggal_job',
        'service_year',
        'nomor_chassis',
        'chassis_norm',
        'nopol_raw',
        'nopol_norm',
        'tahun_unit',
        'model',
        'nomor_invoice',
        'sup_invoice',
        'tanggal_invoice',
        'kode_sup',
        'nama_supplier',
        'customer',
        'kode_servis',
        'posisi_km',
        'harga_part',
        'harga_oli',
        'harga_lbr',
        'harga_oth',
        'harga_total',
        'harga_pajak',
        'keterangan',
    ];

    protected $casts = [
        'tanggal_job' => 'date',
        'tanggal_invoice' => 'date',
        'service_year' => 'integer',
        'tahun_unit' => 'integer',
        'posisi_km' => 'integer',
        'harga_part' => 'decimal:2',
        'harga_oli' => 'decimal:2',
        'harga_lbr' => 'decimal:2',
        'harga_oth' => 'decimal:2',
        'harga_total' => 'decimal:2',
        'harga_pajak' => 'decimal:2',
    ];

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(UcRentcarServiceImport::class, 'import_id');
    }
}
