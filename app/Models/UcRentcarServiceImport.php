<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UcRentcarServiceImport extends Model
{
    protected $table = 'uc_rentcar_service_imports';

    protected $fillable = [
        'filename',
        'file_hash',
        'status',
        'total_rows',
        'total_amount',
        'year_counts_json',
        'warnings_json',
        'imported_by_id',
        'imported_by_name',
        'imported_at',
    ];

    protected $casts = [
        'total_rows' => 'integer',
        'total_amount' => 'decimal:2',
        'year_counts_json' => 'array',
        'warnings_json' => 'array',
        'imported_at' => 'datetime',
    ];

    public function services(): HasMany
    {
        return $this->hasMany(UcRentcarService::class, 'import_id');
    }
}
