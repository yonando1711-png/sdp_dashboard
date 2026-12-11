<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Execution audit and progress tracking log for Uncovered Cost Odoo sync runs.
 */
class UcSyncRun extends Model
{
    protected $table = 'uc_sync_runs';

    protected $fillable = [
        'sync_type',
        'status',
        'triggered_by_id',
        'triggered_by_name',
        'progress_pct',
        'current_step',
        'counts_json',
        'warnings_json',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'progress_pct' => 'integer',
        'counts_json' => 'array',
        'warnings_json' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}

