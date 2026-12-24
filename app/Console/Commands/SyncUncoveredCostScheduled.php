<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\UcSyncRun;
use App\Services\UncoveredCost\OdooPureDataSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncUncoveredCostScheduled extends Command
{
    protected $signature = 'uc:sync
                            {--force : Force sync even if odoo_schedule_enabled is disabled}
                            {--type=full : Sync scope (full, units, contracts, invoices, repairs)}';

    protected $description = 'Sync Uncovered Cost Odoo data (units, contracts, paid invoices, closed repair JOs) from Odoo API';

    public function handle(OdooPureDataSyncService $syncService): int
    {
        ini_set('memory_limit', '1536M');
        set_time_limit(900);
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->info('[' . now()->toDateTimeString() . '] Starting Uncovered Cost Odoo sync...');

        if (\App\Support\CutoverControl::isSyncFrozen()) {
            $this->warn('Cutover Sync Freeze is ACTIVE. Skipping uc:sync cleanly.');
            return 0;
        }

        if (!$this->option('force')) {
            $enabled = Setting::getValue('odoo_schedule_enabled', 'false');
            if ($enabled !== 'true') {
                $this->warn('Odoo auto-sync is disabled in settings. Use --force to override.');
                return 0;
            }
        }

        $activeRun = UcSyncRun::where('status', 'running')
            ->where('started_at', '>', now()->subMinutes(15))
            ->latest('id')
            ->first();

        if ($activeRun !== null) {
            $this->warn("Another sync run (#{$activeRun->id}) is currently active. Skipping this cycle.");
            return 0;
        }

        $scope = (string) $this->option('type');
        if (!in_array($scope, ['full', 'units', 'contracts', 'invoices', 'repairs'], true)) {
            $scope = 'full';
        }

        try {
            $run = $syncService->runSync(
                $scope,
                null,
                'Scheduler (Hourly Cron)'
            );

            if ($run->status === 'completed') {
                $this->info("✓ Uncovered Cost sync #{$run->id} completed cleanly ({$run->duration_seconds}s).");
                Log::info('Uncovered Cost scheduled sync completed', [
                    'run_id' => $run->id,
                    'scope' => $scope,
                    'duration_seconds' => $run->duration_seconds,
                    'counts' => $run->counts_json,
                ]);
                return 0;
            }

            $this->error("Uncovered Cost sync #{$run->id} finished with status: {$run->status}");
            Log::warning('Uncovered Cost scheduled sync non-complete status', [
                'run_id' => $run->id,
                'status' => $run->status,
                'error' => $run->error_message,
            ]);
            return 1;
        } catch (\Throwable $e) {
            $this->error('Uncovered Cost sync failed: ' . $e->getMessage());
            Log::error('Uncovered Cost scheduled sync exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return 1;
        }
    }
}
