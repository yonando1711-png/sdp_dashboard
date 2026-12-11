<?php

namespace App\Http\Controllers;

use App\Models\UcPureOdooContract;
use App\Models\UcPureOdooInvoice;
use App\Models\UcPureOdooRepair;
use App\Models\UcPureOdooUnit;
use App\Models\UcRentcarImport;
use App\Models\UcRentcarService;
use App\Models\UcRentcarServiceImport;
use App\Models\UcRentcarUnit;
use App\Models\UcSyncRun;
use App\Services\UncoveredCost\OdooPureDataSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class UcOdooSyncController extends Controller
{
    private const ODOO_CUTOFF_DATE = '2026-01-01';

    public function index(): View
    {
        $latestRun = UcSyncRun::orderByDesc('id')->first();
        $runs = UcSyncRun::orderByDesc('id')->limit(15)->get();

        $unitStats = [
            'total' => UcPureOdooUnit::count(),
            'reportable' => UcPureOdooUnit::where('is_vendor_rent', false)->where('is_temp_lot', false)->count(),
            'vendor_rent' => UcPureOdooUnit::where('is_vendor_rent', true)->count(),
            'temp_lot' => UcPureOdooUnit::where('is_temp_lot', true)->count(),
            'with_assets' => UcPureOdooUnit::where('purchase_value', '>', 0)->count(),
            'last_synced_at' => UcPureOdooUnit::max('synced_at'),
        ];

        $contractStats = [
            'total' => UcPureOdooContract::count(),
            'distinct_units' => UcPureOdooContract::distinct('odoo_lot_id')->count('odoo_lot_id'),
        ];

        $incomeStats = [
            'lines_2026' => UcPureOdooInvoice::where('payment_date', '>=', self::ODOO_CUTOFF_DATE)->count(),
            'amount_2026' => (float) UcPureOdooInvoice::where('payment_date', '>=', self::ODOO_CUTOFF_DATE)->sum('price_subtotal'),
            'lines_2025' => UcPureOdooInvoice::where(function ($q) {
                $q->whereNull('payment_date')->orWhere('payment_date', '<', self::ODOO_CUTOFF_DATE);
            })->count(),
            'amount_2025' => (float) UcPureOdooInvoice::where(function ($q) {
                $q->whereNull('payment_date')->orWhere('payment_date', '<', self::ODOO_CUTOFF_DATE);
            })->sum('price_subtotal'),
        ];

        $repairStats = [
            'jo_2026' => UcPureOdooRepair::where('effective_date', '>=', self::ODOO_CUTOFF_DATE)->count(),
            'amount_2026' => (float) UcPureOdooRepair::where('effective_date', '>=', self::ODOO_CUTOFF_DATE)->sum('amount_total'),
            'jo_2025' => UcPureOdooRepair::where('effective_date', '<', self::ODOO_CUTOFF_DATE)->count(),
            'amount_2025' => (float) UcPureOdooRepair::where('effective_date', '<', self::ODOO_CUTOFF_DATE)->sum('amount_total'),
        ];

        $activeMaster = UcRentcarImport::where('status', 'active')->latest('id')->first();
        $activeService = UcRentcarServiceImport::where('status', 'active')->latest('id')->first();

        $rentcarBaseline = [
            'master_batch' => $activeMaster,
            'master_income' => $activeMaster ? (float) UcRentcarUnit::where('import_id', $activeMaster->id)->sum('income_rentcar') : 0.0,
            'master_stnk' => $activeMaster ? (float) UcRentcarUnit::where('import_id', $activeMaster->id)->sum('stnk_cost') : 0.0,
            'master_kir' => $activeMaster ? (float) UcRentcarUnit::where('import_id', $activeMaster->id)->sum('kir_cost') : 0.0,
            'master_insurance' => $activeMaster ? (float) UcRentcarUnit::where('import_id', $activeMaster->id)->sum('insurance_cost') : 0.0,
            'service_batch' => $activeService,
            'service_amount' => $activeService
                ? (float) UcRentcarService::where('import_id', $activeService->id)->sum(DB::raw('harga_total + harga_pajak'))
                : 0.0,
        ];

        $benchmarks = $this->buildGoldenBenchmarks($activeMaster?->id, $activeService?->id);

        return view('uncovered_cost.sync', compact(
            'latestRun',
            'runs',
            'unitStats',
            'contractStats',
            'incomeStats',
            'repairStats',
            'rentcarBaseline',
            'benchmarks'
        ));
    }

    public function trigger(Request $request, OdooPureDataSyncService $syncService): JsonResponse
    {
        $validated = $request->validate([
            'sync_type' => 'nullable|in:full,units,contracts,invoices,repairs',
        ]);
        $scope = $validated['sync_type'] ?? 'full';

        $activeRun = UcSyncRun::where('status', 'running')
            ->where('started_at', '>', now()->subMinutes(20))
            ->latest('id')
            ->first();

        if ($activeRun !== null) {
            return response()->json([
                'success' => false,
                'status' => 'running',
                'message' => "Sync Run #{$activeRun->id} ({$activeRun->sync_type}) is already running.",
                'run' => $activeRun,
            ], 409);
        }

        ini_set('memory_limit', '1536M');
        set_time_limit(900);

        try {
            $run = $syncService->runSync(
                $scope,
                auth()->id(),
                auth()->user()?->name
            );

            return response()->json([
                'success' => true,
                'status' => $run->status,
                'message' => 'Odoo sync completed cleanly.',
                'run' => $run,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'failed',
                'message' => 'Odoo sync failed: ' . $e->getMessage(),
                'run' => UcSyncRun::orderByDesc('id')->first(),
            ], 500);
        }
    }

    public function progress(Request $request): JsonResponse
    {
        $runId = $request->input('run_id');
        $run = $runId
            ? UcSyncRun::find($runId)
            : UcSyncRun::orderByDesc('id')->first();

        if ($run === null) {
            return response()->json([
                'status' => 'idle',
                'progress_pct' => 0,
                'current_step' => 'No Odoo sync executed yet.',
                'counts_json' => [],
                'warnings_json' => [],
            ]);
        }

        return response()->json([
            'id' => $run->id,
            'sync_type' => $run->sync_type,
            'status' => $run->status,
            'progress_pct' => (int) $run->progress_pct,
            'current_step' => $run->current_step,
            'counts_json' => $run->counts_json ?? [],
            'warnings_json' => $run->warnings_json ?? [],
            'error_message' => $run->error_message,
            'started_at' => optional($run->started_at)->format('Y-m-d H:i:s'),
            'finished_at' => optional($run->finished_at)->format('Y-m-d H:i:s'),
        ]);
    }

    private function buildGoldenBenchmarks(?int $masterBatchId, ?int $serviceBatchId): array
    {
        $plates = ['B9420BXG', 'B9428BXG', 'B9614BXG', 'B9328BXD', 'B9214BXD', 'B9210BXD'];
        $rows = [];

        foreach ($plates as $plate) {
            $unit = UcPureOdooUnit::where('nopol_norm', $plate)->first();
            $chassisNorm = $unit?->chassis_norm;

            $rcRow = null;
            if ($masterBatchId) {
                $rcRow = UcRentcarUnit::where('import_id', $masterBatchId)
                    ->where(function ($q) use ($plate, $chassisNorm) {
                        $q->where('nopol_norm', $plate);
                        if ($chassisNorm) {
                            $q->orWhere('chassis_norm', $chassisNorm);
                        }
                    })
                    ->first();
            }

            $rcSvc = 0.0;
            if ($serviceBatchId) {
                $rcSvc = (float) UcRentcarService::where('import_id', $serviceBatchId)
                    ->where(function ($q) use ($plate, $chassisNorm) {
                        $q->where('nopol_norm', $plate);
                        if ($chassisNorm) {
                            $q->orWhere('chassis_norm', $chassisNorm);
                        }
                    })
                    ->sum(DB::raw('harga_total + harga_pajak'));
            }

            $odooInc26 = $unit
                ? (float) UcPureOdooInvoice::where('odoo_lot_id', $unit->odoo_lot_id)
                    ->where('payment_date', '>=', self::ODOO_CUTOFF_DATE)
                    ->sum('price_subtotal')
                : 0.0;

            $odooSvc26 = $unit
                ? (float) UcPureOdooRepair::where('odoo_lot_id', $unit->odoo_lot_id)
                    ->where('effective_date', '>=', self::ODOO_CUTOFF_DATE)
                    ->sum('amount_total')
                : 0.0;

            $contractCount = $unit
                ? UcPureOdooContract::where('odoo_lot_id', $unit->odoo_lot_id)->count()
                : 0;

            $rows[] = [
                'plate' => $plate,
                'rentcar_income' => $rcRow ? (float) ($rcRow->income_rentcar ?? 0) : 0.0,
                'odoo_income_26' => $odooInc26,
                'rc_service' => $rcSvc,
                'odoo_service_26' => $odooSvc26,
                'contracts_count' => $contractCount,
                'odoo_book' => $unit ? (float) $unit->book_value : 0.0,
            ];
        }

        return $rows;
    }
}
