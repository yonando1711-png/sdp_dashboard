<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tracks each IT-admin Rentcar Excel baseline import batch (insert-only history).
 */
class UcRentcarImport extends Model
{
    protected $table = 'uc_rentcar_imports';

    protected $fillable = [
        'filename',
        'file_hash',
        'status',
        'total_rows',
        'sheet_counts_json',
        'warnings_json',
        'imported_by_id',
        'imported_by_name',
        'imported_at',
    ];

    protected $casts = [
        'total_rows' => 'integer',
        'sheet_counts_json' => 'array',
        'warnings_json' => 'array',
        'imported_at' => 'datetime',
    ];

    public function units(): HasMany
    {
        return $this->hasMany(UcRentcarUnit::class, 'import_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }
}

