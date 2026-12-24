<?php

namespace App\Services\UncoveredCost;

use App\Models\UcPureOdooContract;
use App\Models\UcPureOdooInvoice;
use App\Models\UcPureOdooOtherCost;
use App\Models\UcPureOdooRepair;
use App\Models\UcPureOdooUnit;
use App\Models\UcSyncRun;
use App\Services\OdooService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 100% Pure Odoo Data Synchronization Service (Zero Rentcar Mixed In).
 * Pulls ALL vehicle years (2013..2026+) and ALL Odoo transactions (2025..today)
 * using live-verified Odoo fields into isolated uc_pure_odoo_* tables.
 */
class OdooPureDataSyncService
{
    private const RPC_PAGE_SIZE = 1000;
    private const DB_UPSERT_CHUNK = 250;

    public function __construct(
        private readonly OdooService $odoo
    ) {}

    public function runSync(
        string $scope = 'full',
        ?int $userId = null,
        ?string $userName = null
    ): UcSyncRun {
        $syncType = 'pure_odoo_' . $scope;
        $runStartedAt = now();

        $run = UcSyncRun::create([
            'sync_type' => $syncType,
            'status' => 'running',
            'triggered_by_id' => $userId,
            'triggered_by_name' => $userName,
            'progress_pct' => 2,
            'current_step' => 'Initializing Pure Odoo connection...',
            'counts_json' => [],
            'warnings_json' => [],
            'started_at' => $runStartedAt,
        ]);

        $counts = [];
        $warnings = [];

        try {
            DB::disableQueryLog();

            $doUnits = in_array($scope, ['full', 'units'], true);
            $doContracts = in_array($scope, ['full', 'contracts'], true);
            $doInvoices = in_array($scope, ['full', 'invoices', 'income'], true);
            $doRepairs = in_array($scope, ['full', 'repairs'], true);

            if ($doUnits) {
                $this->updateProgress($run, 8, 'Step 1/4: Fetching ALL stock.lot & account.asset (all vehicle years)...');
                $res = $this->syncUnitsAndAssets($run, $runStartedAt);
                $counts = array_merge($counts, $res['counts']);
                $warnings = array_merge($warnings, $res['warnings']);
            }

            $lookups = $this->buildPureLookupMaps();

            if ($doContracts) {
                $this->updateProgress($run, 30, 'Step 2/4: Fetching rental contracts (sale.order R/% + duration_price)...');
                $res = $this->syncContracts($run, $runStartedAt, $lookups);
                $counts = array_merge($counts, $res['counts']);
                $warnings = array_merge($warnings, $res['warnings']);
            }

            if ($doInvoices) {
                $this->updateProgress($run, 52, 'Step 3/4: Fetching ALL paid rental invoices (account.move.line out_invoice)...');
                $res = $this->syncPaidInvoices($run, $runStartedAt, $lookups);
                $counts = array_merge($counts, $res['counts']);
                $warnings = array_merge($warnings, $res['warnings']);
            }

            if ($doRepairs) {
                $this->updateProgress($run, 78, 'Step 4/4: Fetching ALL closed Service JOs (repair.order external & internal)...');
                $res = $this->syncRepairs($run, $runStartedAt, $lookups);
                $counts = array_merge($counts, $res['counts']);
                $warnings = array_merge($warnings, $res['warnings']);
            }

            $run->update([
                'status' => 'completed',
                'progress_pct' => 100,
                'current_step' => 'Odoo Uncovered Cost sync completed cleanly.',
                'counts_json' => $counts,
                'warnings_json' => $warnings,
                'finished_at' => now(),
            ]);

            return $run->fresh();
        } catch (\Throwable $e) {
            $run->update([
                'status' => 'failed',
                'current_step' => 'Failed: ' . Str::limit($e->getMessage(), 220),
                'counts_json' => $counts,
                'warnings_json' => $warnings,
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ]);

            throw $e;
        }
    }

    /**
     * Step 1: Sync ALL stock.lot + account.asset (all vehicle years: 2013..2026+).
     * Live-verified mappings:
     *  - location_branch = stock.lot.vehicle_condition
     *  - purchase_date   = account.asset.acquisition_date (fallback stock.lot.purchase_date)
     */
    private function syncUnitsAndAssets(UcSyncRun $run, Carbon $runStartedAt): array
    {
        $lots = $this->fetchAllPaginated(
            'stock.lot',
            [[]],
            [
                'id', 'name', 'ref', 'product_id', 'vehicle_year', 'purchase_date',
                'is_car', 'is_vendor_rent', 'vehicle_condition', 'lokasi_pemakaian',
                'product_qty', 'last_km', 'stnk_expired_date', 'last_insurance_date',
                'insurance_number', 'color_id', 'vehicle_status_id',
            ],
            'id asc',
            fn (int $fetched, int $total) => $this->updateProgress(
                $run,
                6 + (int) round(10 * min(1, $fetched / max(1, $total))),
                "Step 1/5: Fetching stock.lot ({$fetched}/{$total})..."
            )
        );

        $this->updateProgress($run, 17, 'Step 1/5: Fetching fixed assets (account.asset)...');
        $assets = $this->fetchAllPaginated(
            'account.asset',
            [[['state', 'in', ['open', 'close']]]],
            ['id', 'name', 'state', 'original_value', 'book_value', 'acquisition_date', 'account_asset_id'],
            'id asc'
        );

        $knownLotPlates = [];
        foreach ($lots as $l) {
            $norm = $this->normalizePlate($l['name'] ?? null);
            if ($norm !== null && $this->isValidPlate($norm)) {
                $knownLotPlates[$norm] = true;
            }
        }

        $assetsByPlate = [];
        $matchedAssetCount = 0;
        foreach ($assets as $asset) {
            $acctLabel = $this->m2oName($asset['account_asset_id'] ?? null) ?? '';
            $isVehicleAcct = str_contains($acctLabel, '141604') || str_contains($acctLabel, '141607') || stripos($acctLabel, 'Kendaraan') !== false;
            $candidates = $this->extractPlateCandidates((string) ($asset['name'] ?? ''));

            $matchedPlate = null;
            foreach ($candidates as $cand) {
                if (isset($knownLotPlates[$cand])) {
                    $matchedPlate = $cand;
                    break;
                }
            }
            if ($matchedPlate === null && $isVehicleAcct && !empty($candidates)) {
                $matchedPlate = $candidates[0];
            }

            if ($matchedPlate !== null) {
                $matchedAssetCount++;
                if (!isset($assetsByPlate[$matchedPlate])) {
                    $assetsByPlate[$matchedPlate] = [
                        'original_value' => 0.0,
                        'book_value' => 0.0,
                        'acquisition_date' => null,
                        'state' => null,
                        'count' => 0,
                    ];
                }
                $assetsByPlate[$matchedPlate]['original_value'] += (float) ($asset['original_value'] ?? 0);
                $assetsByPlate[$matchedPlate]['book_value'] += (float) ($asset['book_value'] ?? 0);
                $assetsByPlate[$matchedPlate]['count']++;
                $st = $this->cleanStr($asset['state'] ?? null);
                if ($assetsByPlate[$matchedPlate]['state'] !== 'open' && $st !== null) {
                    $assetsByPlate[$matchedPlate]['state'] = $st;
                }
                $acq = $this->cleanDate($asset['acquisition_date'] ?? null);
                if ($acq !== null && ($assetsByPlate[$matchedPlate]['acquisition_date'] === null || $acq < $assetsByPlate[$matchedPlate]['acquisition_date'])) {
                    $assetsByPlate[$matchedPlate]['acquisition_date'] = $acq;
                }
            }
        }

        $now = $runStartedAt->toDateTimeString();
        $rows = [];
        $vendorCount = 0;
        $tempCount = 0;
        $withAssetsCount = 0;

        foreach ($lots as $lot) {
            $lotName = trim((string) ($lot['name'] ?? ''));
            $nopolNorm = $this->normalizePlate($lotName);
            $chassis = $this->cleanStr($lot['ref'] ?? null);
            $chassisNorm = $this->normalizeChassis($chassis);
            $isVendor = !empty($lot['is_vendor_rent']);
            $isTemp = $nopolNorm === null || !$this->isValidPlate($nopolNorm);

            if ($isVendor) {
                $vendorCount++;
            }
            if ($isTemp) {
                $tempCount++;
            }

            $assetAgg = ($nopolNorm !== null && isset($assetsByPlate[$nopolNorm])) ? $assetsByPlate[$nopolNorm] : null;
            if ($assetAgg !== null) {
                $withAssetsCount++;
            }

            $prodName = $this->m2oName($lot['product_id'] ?? null);
            $yearRaw = $lot['vehicle_year'] ?? null;
            $year = ($yearRaw && preg_match('/^\d{4}$/', (string) $yearRaw)) ? (int) $yearRaw : null;

            $lotPurchaseDate = $this->cleanDate($lot['purchase_date'] ?? null);
            // Live-verified 4/4: Accounting uses account.asset.acquisition_date first!
            $effectivePurchaseDate = ($assetAgg['acquisition_date'] ?? null) ?? $lotPurchaseDate;

            $rows[] = [
                'odoo_lot_id' => (int) $lot['id'],
                'lot_name' => Str::limit($lotName !== '' ? $lotName : ('LOT-' . $lot['id']), 64, ''),
                'nopol_norm' => $nopolNorm ? Str::limit($nopolNorm, 32, '') : null,
                'chassis' => $chassis ? Str::limit($chassis, 64, '') : null,
                'chassis_norm' => $chassisNorm ? Str::limit($chassisNorm, 64, '') : null,
                'keygroup' => $this->extractBracketCode($prodName),
                'product_id' => $this->m2oId($lot['product_id'] ?? null),
                'product_name' => $prodName ? Str::limit($prodName, 255, '') : null,
                'vehicle_year' => $year,
                'color' => Str::limit((string) ($this->m2oName($lot['color_id'] ?? null) ?? ''), 64, '') ?: null,
                'vehicle_status' => Str::limit((string) ($this->m2oName($lot['vehicle_status_id'] ?? null) ?? ''), 64, '') ?: null,
                'location_branch' => Str::limit((string) ($this->cleanStr($lot['vehicle_condition'] ?? null) ?? ''), 128, '') ?: null,
                'location_usage' => Str::limit((string) ($this->cleanStr($lot['lokasi_pemakaian'] ?? null) ?? ''), 128, '') ?: null,
                'product_qty' => number_format((float) ($lot['product_qty'] ?? 0), 2, '.', ''),
                'km' => is_numeric($lot['last_km'] ?? null) ? (int) $lot['last_km'] : null,
                'stnk_date' => $this->cleanDate($lot['stnk_expired_date'] ?? null),
                'asr_date' => $this->cleanDate($lot['last_insurance_date'] ?? null),
                'insurance_number' => Str::limit((string) ($this->cleanStr($lot['insurance_number'] ?? null) ?? ''), 128, '') ?: null,
                'lot_purchase_date' => $lotPurchaseDate,
                'purchase_date' => $effectivePurchaseDate,
                'purchase_value' => number_format($assetAgg ? $assetAgg['original_value'] : 0.0, 2, '.', ''),
                'book_value' => number_format($assetAgg ? $assetAgg['book_value'] : 0.0, 2, '.', ''),
                'asset_state' => $assetAgg['state'] ?? null,
                'asset_count' => $assetAgg ? (int) $assetAgg['count'] : 0,
                'is_car' => !empty($lot['is_car']) ? 1 : 0,
                'is_vendor_rent' => $isVendor ? 1 : 0,
                'is_temp_lot' => $isTemp ? 1 : 0,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->updateProgress($run, 22, 'Step 1/5: Saving ' . count($rows) . ' vehicle master rows to MySQL...');
        $this->chunkedUpsert(
            UcPureOdooUnit::class,
            $rows,
            ['odoo_lot_id'],
            [
                'lot_name', 'nopol_norm', 'chassis', 'chassis_norm', 'keygroup', 'product_id',
                'product_name', 'vehicle_year', 'color', 'vehicle_status', 'location_branch',
                'location_usage', 'product_qty', 'km', 'stnk_date', 'asr_date', 'insurance_number',
                'lot_purchase_date', 'purchase_date', 'purchase_value', 'book_value', 'asset_state',
                'asset_count', 'is_car', 'is_vendor_rent', 'is_temp_lot', 'synced_at', 'updated_at',
            ]
        );
        UcPureOdooUnit::where('synced_at', '<', $now)->delete();

        return [
            'counts' => [
                'units_total' => count($rows),
                'units_reportable' => count($rows) - $vendorCount - $tempCount,
                'units_vendor_rent' => $vendorCount,
                'units_temp_lot' => $tempCount,
                'units_with_assets' => $withAssetsCount,
                'assets_matched' => $matchedAssetCount,
            ],
            'warnings' => [],
        ];
    }

    /**
     * Step 2: Sync Rental Contracts (sale.order R/% in sale/done + sale.order.line + product.movement).
     * Live-verified fix: uses sale.order.line.duration_price (monthly rate) + actual_start/end_rental + client_order_ref (No. RS Lama).
     */
    private function syncContracts(UcSyncRun $run, Carbon $runStartedAt, array $lookups): array
    {
        // 1. Fetch all confirmed rental orders (R/%)
        $orders = $this->fetchAllPaginated(
            'sale.order',
            [[
                ['state', 'in', ['sale', 'done']],
                ['name', '=like', 'R/%'],
            ]],
            [
                'id', 'name', 'partner_id', 'state', 'rental_status', 'client_order_ref',
                'rental_start_date', 'rental_return_date', 'actual_start_rental', 'actual_end_rental',
            ],
            'id asc',
            fn (int $fetched, int $total) => $this->updateProgress(
                $run,
                26 + (int) round(6 * min(1, $fetched / max(1, $total))),
                "Step 2/5: Fetching rental orders ({$fetched}/{$total})..."
            )
        );

        $ordersById = [];
        $partnerIds = [];
        foreach ($orders as $so) {
            $ordersById[(int) $so['id']] = $so;
            $pid = $this->m2oId($so['partner_id'] ?? null);
            if ($pid !== null) {
                $partnerIds[$pid] = true;
            }
        }
        $allOrderIds = array_keys($ordersById);

        // 2. Fetch partners for customer_code (ref) & customer_name
        $partnersById = [];
        foreach (array_chunk(array_keys($partnerIds), 500) as $pChunk) {
            $recs = $this->odoo->execute('res.partner', 'read', [$pChunk, ['id', 'name', 'ref']]);
            foreach ($recs as $pt) {
                $partnersById[(int) $pt['id']] = $pt;
            }
        }

        // 3. Fetch sale.order.line for those orders to get reserved_lot_ids, pickedup_lot_ids, duration_price, price_unit
        $this->updateProgress($run, 34, 'Step 2/5: Reading sale.order.line prices & reserved lots...');
        $pairs = []; // "orderId:lotId" => [...]
        $orderDefaultPrice = []; // orderId => ['duration_price' => ..., 'price_unit' => ...]

        foreach (array_chunk($allOrderIds, 500) as $oChunk) {
            $sols = $this->odoo->execute('sale.order.line', 'search_read', [
                [['order_id', 'in', $oChunk], ['display_type', '=', false]]
            ], [
                'fields' => ['id', 'order_id', 'duration_price', 'price_unit', 'reserved_lot_ids', 'pickedup_lot_ids'],
                'order' => 'id asc',
            ]);

            foreach ($sols as $sol) {
                $oid = $this->m2oId($sol['order_id'] ?? null);
                if ($oid === null) {
                    continue;
                }
                $durPrice = (float) ($sol['duration_price'] ?? 0);
                $unitPrice = (float) ($sol['price_unit'] ?? 0);
                $monthly = $durPrice > 0 ? $durPrice : $unitPrice;

                if (!isset($orderDefaultPrice[$oid]) && ($monthly > 0 || $unitPrice > 0)) {
                    $orderDefaultPrice[$oid] = ['monthly' => $monthly, 'price_unit' => $unitPrice];
                }

                $lotIds = array_values(array_unique(array_merge(
                    is_array($sol['reserved_lot_ids'] ?? null) ? $sol['reserved_lot_ids'] : [],
                    is_array($sol['pickedup_lot_ids'] ?? null) ? $sol['pickedup_lot_ids'] : []
                )));

                foreach ($lotIds as $lid) {
                    $lid = (int) $lid;
                    $key = "{$oid}:{$lid}";
                    if (!isset($pairs[$key])) {
                        $pairs[$key] = [
                            'order_id' => $oid,
                            'lot_id' => $lid,
                            'monthly_price' => $monthly,
                            'price_unit' => $unitPrice,
                            'is_switch_unit' => false,
                            'is_vendor_rent' => false,
                        ];
                    } elseif ($pairs[$key]['monthly_price'] <= 0 && $monthly > 0) {
                        $pairs[$key]['monthly_price'] = $monthly;
                        $pairs[$key]['price_unit'] = $unitPrice;
                    }
                }
            }
        }

        // 4. Also merge product.movement (captures historical switched-out lots cleanly)
        $this->updateProgress($run, 39, 'Step 2/5: Merging product.movement unit-switch history...');
        $movements = $this->fetchAllPaginated(
            'product.movement',
            [[['reserved_lot_id', '!=', false]]],
            ['id', 'order_id', 'reserved_lot_id', 'is_switch_unit', 'is_vendor_rent'],
            'id asc'
        );
        foreach ($movements as $mv) {
            $oid = $this->m2oId($mv['order_id'] ?? null);
            $lid = $this->m2oId($mv['reserved_lot_id'] ?? null);
            if ($oid === null || $lid === null || !isset($ordersById[$oid])) {
                continue;
            }
            $key = "{$oid}:{$lid}";
            if (!isset($pairs[$key])) {
                $def = $orderDefaultPrice[$oid] ?? ['monthly' => 0.0, 'price_unit' => 0.0];
                $pairs[$key] = [
                    'order_id' => $oid,
                    'lot_id' => $lid,
                    'monthly_price' => $def['monthly'],
                    'price_unit' => $def['price_unit'],
                    'is_switch_unit' => !empty($mv['is_switch_unit']),
                    'is_vendor_rent' => !empty($mv['is_vendor_rent']),
                ];
            } else {
                $pairs[$key]['is_switch_unit'] = $pairs[$key]['is_switch_unit'] || !empty($mv['is_switch_unit']);
                $pairs[$key]['is_vendor_rent'] = $pairs[$key]['is_vendor_rent'] || !empty($mv['is_vendor_rent']);
            }
        }

        $now = $runStartedAt->toDateTimeString();
        $rows = [];
        foreach ($pairs as $p) {
            $so = $ordersById[$p['order_id']] ?? null;
            if ($so === null) {
                continue;
            }
            $unit = $lookups['by_lot_id'][$p['lot_id']] ?? null;
            $pid = $this->m2oId($so['partner_id'] ?? null);
            $partner = $pid !== null ? ($partnersById[$pid] ?? null) : null;

            $rStart = $this->cleanDate($so['rental_start_date'] ?? null);
            $rEnd = $this->cleanDate($so['rental_return_date'] ?? null);
            $aStart = $this->cleanDate($so['actual_start_rental'] ?? null);
            $aEnd = $this->cleanDate($so['actual_end_rental'] ?? null);
            $effStart = $aStart ?? $rStart;
            $effEnd = $aEnd ?? $rEnd;

            $rows[] = [
                'odoo_order_id' => $p['order_id'],
                'odoo_order_name' => Str::limit((string) ($this->cleanStr($so['name'] ?? null) ?? ''), 64, '') ?: null,
                'odoo_lot_id' => $p['lot_id'],
                'nopol_norm' => $unit['nopol_norm'] ?? null,
                'vehicle_year' => $unit['vehicle_year'] ?? null,
                'client_order_ref' => Str::limit((string) ($this->cleanStr($so['client_order_ref'] ?? null) ?? ''), 128, '') ?: null,
                'customer_code' => Str::limit((string) ($this->cleanStr($partner['ref'] ?? null) ?? ''), 64, '') ?: null,
                'customer_name' => Str::limit((string) ($this->cleanStr($partner['name'] ?? null) ?? $this->m2oName($so['partner_id'] ?? null) ?? ''), 255, '') ?: null,
                'order_state' => $this->cleanStr($so['state'] ?? null),
                'rental_status' => $this->cleanStr($so['rental_status'] ?? null),
                'start_date' => $effStart,
                'end_date' => $effEnd,
                'rental_start_date' => $rStart,
                'rental_return_date' => $rEnd,
                'duration_months' => $this->computeDurationMonths($effStart, $effEnd),
                'monthly_price' => number_format((float) $p['monthly_price'], 2, '.', ''),
                'price_unit' => number_format((float) $p['price_unit'], 2, '.', ''),
                'is_switch_unit' => $p['is_switch_unit'] ? 1 : 0,
                'is_vendor_rent' => $p['is_vendor_rent'] ? 1 : 0,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->updateProgress($run, 43, 'Step 2/5: Saving ' . count($rows) . ' rental contracts to MySQL...');
        $this->chunkedUpsert(
            UcPureOdooContract::class,
            $rows,
            ['odoo_order_id', 'odoo_lot_id'],
            [
                'odoo_order_name', 'nopol_norm', 'vehicle_year', 'client_order_ref', 'customer_code',
                'customer_name', 'order_state', 'rental_status', 'start_date', 'end_date',
                'rental_start_date', 'rental_return_date', 'duration_months', 'monthly_price',
                'price_unit', 'is_switch_unit', 'is_vendor_rent', 'synced_at', 'updated_at',
            ]
        );
        UcPureOdooContract::where('synced_at', '<', $now)->delete();

        return [
            'counts' => [
                'contracts_synced' => count($rows),
                'rental_orders_fetched' => count($orders),
            ],
            'warnings' => [],
        ];
    }

    /**
     * Step 3: Sync ALL Paid Rental Invoice Lines from account.move.line (2025 & 2026+ up to today!).
     * Live-verified domain:
     *  - parent_state = 'posted'
     *  - move_id.move_type = 'out_invoice' (strictly excludes reversed originals AND out_refund credit notes!)
     *  - move_id.payment_state IN ('paid', 'in_payment')
     *  - serial_ids != False
     *  - display_type = False
     */
    private function syncPaidInvoices(UcSyncRun $run, Carbon $runStartedAt, array $lookups): array
    {
        $domain = [[
            ['parent_state', '=', 'posted'],
            ['move_id.move_type', '=', 'out_invoice'],
            ['move_id.payment_state', 'in', ['paid', 'in_payment']],
            ['serial_ids', '!=', false],
            ['display_type', '=', 'product'],
        ]];

        $amls = $this->fetchAllPaginated(
            'account.move.line',
            $domain,
            [
                'id', 'move_id', 'serial_ids', 'start_rental_period', 'end_rental_period',
                'rental_qty', 'quantity', 'duration_price', 'price_unit', 'price_subtotal',
                'product_id', 'name',
            ],
            'id asc',
            fn (int $fetched, int $total) => $this->updateProgress(
                $run,
                46 + (int) round(13 * min(1, $fetched / max(1, $total))),
                "Step 3/5: Fetching paid invoice lines ({$fetched}/{$total})..."
            )
        );

        $moveIds = [];
        foreach ($amls as $aml) {
            $mid = $this->m2oId($aml['move_id'] ?? null);
            if ($mid !== null) {
                $moveIds[$mid] = true;
            }
        }

        $this->updateProgress($run, 60, 'Step 3/5: Reading ' . count($moveIds) . ' paid invoice headers & payment dates...');
        $movesById = [];
        $partnerIds = [];
        foreach (array_chunk(array_keys($moveIds), 500) as $mChunk) {
            $recs = $this->odoo->execute('account.move', 'read', [
                $mChunk,
                ['id', 'name', 'invoice_date', 'date', 'payment_state', 'partner_id', 'invoice_origin', 'invoice_payments_widget'],
            ]);
            foreach ($recs as $mv) {
                $movesById[(int) $mv['id']] = $mv;
                $pid = $this->m2oId($mv['partner_id'] ?? null);
                if ($pid !== null) {
                    $partnerIds[$pid] = true;
                }
            }
        }

        $partnersById = [];
        foreach (array_chunk(array_keys($partnerIds), 500) as $pChunk) {
            $recs = $this->odoo->execute('res.partner', 'read', [$pChunk, ['id', 'name', 'ref']]);
            foreach ($recs as $pt) {
                $partnersById[(int) $pt['id']] = $pt;
            }
        }

        $now = $runStartedAt->toDateTimeString();
        $rows = [];
        $multiSerialLines = 0;

        foreach ($amls as $aml) {
            $mid = $this->m2oId($aml['move_id'] ?? null);
            $mv = $mid !== null ? ($movesById[$mid] ?? null) : null;
            if ($mv === null) {
                continue;
            }

            $serialIds = is_array($aml['serial_ids'] ?? null) ? array_values(array_unique(array_map('intval', $aml['serial_ids']))) : [];
            if (empty($serialIds)) {
                continue;
            }

            $serialCount = count($serialIds);
            if ($serialCount > 1) {
                $multiSerialLines++;
            }

            $pid = $this->m2oId($mv['partner_id'] ?? null);
            $partner = $pid !== null ? ($partnersById[$pid] ?? null) : null;
            $custCode = Str::limit((string) ($this->cleanStr($partner['ref'] ?? null) ?? ''), 64, '') ?: null;
            $custName = Str::limit((string) ($this->cleanStr($partner['name'] ?? null) ?? $this->m2oName($mv['partner_id'] ?? null) ?? ''), 255, '') ?: null;

            $invName = Str::limit((string) ($this->cleanStr($mv['name'] ?? null) ?? ''), 64, '') ?: null;
            $invDate = $this->cleanDate($mv['invoice_date'] ?? null);
            $glDate = $this->cleanDate($mv['date'] ?? null);
            $payDate = $this->extractLatestPaymentDate($mv['invoice_payments_widget'] ?? null);
            $payState = $this->cleanStr($mv['payment_state'] ?? null);
            $origin = Str::limit((string) ($this->cleanStr($mv['invoice_origin'] ?? null) ?? ''), 64, '') ?: null;

            $pStart = $this->cleanDate($aml['start_rental_period'] ?? null);
            $pEnd = $this->cleanDate($aml['end_rental_period'] ?? null);
            $rawQty = is_numeric($aml['rental_qty'] ?? null) && (float) $aml['rental_qty'] > 0
                ? (float) $aml['rental_qty']
                : (is_numeric($aml['quantity'] ?? null) ? (float) $aml['quantity'] : 1.0);
            $durPrice = (float) ($aml['duration_price'] ?? 0);
            $unitPrice = (float) ($aml['price_unit'] ?? 0);
            $subtotalTotal = (float) ($aml['price_subtotal'] ?? 0);
            $perLotSubtotal = $serialCount > 1 ? round($subtotalTotal / $serialCount, 2) : $subtotalTotal;
            $perLotQty = $serialCount > 1 ? round($rawQty / $serialCount, 4) : $rawQty;

            $prodName = Str::limit((string) ($this->m2oName($aml['product_id'] ?? null) ?? ''), 255, '') ?: null;
            $lineLabel = $this->cleanStr($aml['name'] ?? null);

            foreach ($serialIds as $idx => $lid) {
                // Ensure rounding remainder stays exact on multi-serial lines
                $lotSubtotal = ($serialCount > 1 && $idx === $serialCount - 1)
                    ? round($subtotalTotal - ($perLotSubtotal * ($serialCount - 1)), 2)
                    : $perLotSubtotal;

                $unit = $lookups['by_lot_id'][$lid] ?? null;
                $rows[] = [
                    'odoo_move_line_id' => (int) $aml['id'],
                    'odoo_move_id' => $mid,
                    'odoo_lot_id' => $lid,
                    'nopol_norm' => $unit['nopol_norm'] ?? null,
                    'vehicle_year' => $unit['vehicle_year'] ?? null,
                    'invoice_name' => $invName,
                    'invoice_date' => $invDate,
                    'gl_date' => $glDate,
                    'payment_date' => $payDate,
                    'payment_state' => $payState,
                    'customer_code' => $custCode,
                    'customer_name' => $custName,
                    'start_rental_period' => $pStart,
                    'end_rental_period' => $pEnd,
                    'rental_qty' => number_format($perLotQty, 4, '.', ''),
                    'duration_price' => number_format($durPrice, 2, '.', ''),
                    'price_unit' => number_format($unitPrice, 2, '.', ''),
                    'price_subtotal' => number_format($lotSubtotal, 2, '.', ''),
                    'serial_count' => $serialCount,
                    'product_name' => $prodName,
                    'line_label' => $lineLabel,
                    'odoo_order_name' => $origin,
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $this->updateProgress($run, 66, 'Step 3/5: Saving ' . count($rows) . ' paid invoice rows to MySQL...');
        $this->chunkedUpsert(
            UcPureOdooInvoice::class,
            $rows,
            ['odoo_move_line_id', 'odoo_lot_id'],
            [
                'odoo_move_id', 'nopol_norm', 'vehicle_year', 'invoice_name', 'invoice_date',
                'gl_date', 'payment_date', 'payment_state', 'customer_code', 'customer_name',
                'start_rental_period', 'end_rental_period', 'rental_qty', 'duration_price',
                'price_unit', 'price_subtotal', 'serial_count', 'product_name', 'line_label',
                'odoo_order_name', 'synced_at', 'updated_at',
            ]
        );
        UcPureOdooInvoice::where('synced_at', '<', $now)->delete();

        return [
            'counts' => [
                'invoices_synced' => count($rows),
                'invoice_moves_fetched' => count($movesById),
                'multi_serial_invoice_lines' => $multiSerialLines,
            ],
            'warnings' => [],
        ];
    }

    /**
     * Step 4: Sync Closed & Done Service JOs (repair.order state IN ('close', 'done'), lot_id != False) using DPP (excl. PPN).
     *  - External JOs with posted vendor bills: sum posted in_invoice/in_refund bills -> amount_untaxed, amount_tax, amount_total, invoice_date.
     *  - Internal JOs OR external 'done' JOs without posted vendor bills: fallback to repair.order.line -> (price_subtotal > 0 ? price_subtotal : quantity * price_unit).
     */
    private function syncRepairs(UcSyncRun $run, Carbon $runStartedAt, array $lookups): array
    {
        $repairs = $this->fetchAllPaginated(
            'repair.order',
            [[
                ['state', 'in', ['close', 'done']],
                ['lot_id', '!=', false],
            ]],
            [
                'id', 'name', 'state', 'lot_id', 'is_internal_repair', 'service_type',
                'schedule_date', 'create_date', 'vendor_id', 'vendor_bill_ids',
                'order_line_ids', 'km_pickup', 'internal_notes', 'compute_job_card_repair_notes',
            ],
            'id asc',
            fn (int $fetched, int $total) => $this->updateProgress(
                $run,
                71 + (int) round(6 * min(1, $fetched / max(1, $total))),
                "Step 4/5: Fetching repair orders ({$fetched}/{$total})..."
            )
        );

        $allBillIds = [];
        foreach ($repairs as $rep) {
            $bIds = is_array($rep['vendor_bill_ids'] ?? null) ? $rep['vendor_bill_ids'] : [];
            foreach ($bIds as $bid) {
                $allBillIds[(int) $bid] = true;
            }
        }

        $this->updateProgress($run, 78, 'Step 4/5: Reading ' . count($allBillIds) . ' external vendor bills...');
        $billsById = [];
        foreach (array_chunk(array_keys($allBillIds), 500) as $bChunk) {
            $recs = $this->odoo->execute('account.move', 'read', [
                $bChunk,
                ['id', 'name', 'ref', 'state', 'move_type', 'invoice_date', 'date', 'partner_id', 'amount_untaxed', 'amount_tax', 'amount_total'],
            ]);
            foreach ($recs as $b) {
                $billsById[(int) $b['id']] = $b;
            }
        }

        // Fetch Vendor Bill lines booked to Account 118005 (By Yang Ditagihkan Kembali)
        // so customer-reimbursable accident/repair costs are excluded per-line (and fully
        // reimbursable JOs are skipped completely).
        $reimbByMoveId = [];
        if (!empty($allBillIds)) {
            $reimbAccs = $this->odoo->execute('account.account', 'search_read', [
                [['code', '=', '118005']],
            ], ['fields' => ['id']]);
            $reimbAccIds = array_values(array_filter(array_map(
                static fn (array $a): int => (int) ($a['id'] ?? 0),
                is_array($reimbAccs) ? $reimbAccs : []
            )));
            if (!empty($reimbAccIds)) {
                foreach (array_chunk(array_keys($allBillIds), 500) as $bChunk) {
                    $rLines = $this->odoo->execute('account.move.line', 'search_read', [
                        [
                            ['move_id', 'in', $bChunk],
                            ['account_id', 'in', $reimbAccIds],
                        ],
                    ], ['fields' => ['id', 'move_id', 'display_type', 'price_subtotal', 'price_total']]);
                    foreach (is_array($rLines) ? $rLines : [] as $rl) {
                        $dt = (string) ($rl['display_type'] ?? '');
                        if (in_array($dt, ['line_section', 'line_note', 'payment_term', 'tax'], true)) {
                            continue;
                        }
                        $mId = $this->m2oId($rl['move_id'] ?? null);
                        if ($mId === null) {
                            continue;
                        }
                        $sub = (float) ($rl['price_subtotal'] ?? 0);
                        $tot = (float) ($rl['price_total'] ?? $sub);
                        if (!isset($reimbByMoveId[$mId])) {
                            $reimbByMoveId[$mId] = ['untaxed' => 0.0, 'tax' => 0.0, 'total' => 0.0, 'line_count' => 0];
                        }
                        $reimbByMoveId[$mId]['untaxed'] += $sub;
                        $reimbByMoveId[$mId]['tax'] += ($tot - $sub);
                        $reimbByMoveId[$mId]['total'] += $tot;
                        $reimbByMoveId[$mId]['line_count']++;
                    }
                }
            }
        }

        // Collect order_line_ids for repairs that have neither a posted vendor bill
        // nor a populated draft vendor bill (internal repairs and unbilled 'done' external JOs).
        $allFallbackLineIds = [];
        foreach ($repairs as $rep) {
            if ($this->isRepairSoftCancelled($rep)) {
                continue;
            }
            $bIds = is_array($rep['vendor_bill_ids'] ?? null) ? $rep['vendor_bill_ids'] : [];
            $hasActiveBill = false;
            foreach ($bIds as $bid) {
                $b = $billsById[(int) $bid] ?? null;
                if ($b === null || !in_array((string) ($b['move_type'] ?? ''), ['in_invoice', 'in_refund'], true)) {
                    continue;
                }
                $bState = (string) ($b['state'] ?? '');
                if ($bState === 'posted') {
                    $hasActiveBill = true;
                    break;
                }
                if (
                    in_array($bState, ['draft', 'cancel'], true)
                    && (abs((float) ($b['amount_untaxed'] ?? 0)) > 0.0 || abs((float) ($b['amount_total'] ?? 0)) > 0.0)
                ) {
                    $hasActiveBill = true;
                    break;
                }
            }
            if (!$hasActiveBill) {
                $lIds = is_array($rep['order_line_ids'] ?? null) ? $rep['order_line_ids'] : [];
                foreach ($lIds as $lid) {
                    $allFallbackLineIds[(int) $lid] = true;
                }
            }
        }

        $this->updateProgress($run, 82, 'Step 4/5: Reading ' . count($allFallbackLineIds) . ' repair order lines (internal / unbilled)...');
        $linesById = [];
        foreach (array_chunk(array_keys($allFallbackLineIds), 500) as $lChunk) {
            $recs = $this->odoo->execute('repair.order.line', 'read', [
                $lChunk,
                ['id', 'quantity', 'price_unit', 'price_subtotal'],
            ]);
            foreach ($recs as $rl) {
                $linesById[(int) $rl['id']] = $rl;
            }
        }

        $now = $runStartedAt->toDateTimeString();
        $rows = [];
        $extCount = 0;
        $intCount = 0;

        foreach ($repairs as $rep) {
            // Align with SDP Maintenance cancel rule: exclude vendor O-10404 ([OTHERS] OTHERS)
            // and JOs whose repair notes contain cancellation keywords (batal, cancel, void, etc.).
            if ($this->isRepairSoftCancelled($rep)) {
                continue;
            }
            $lotId = $this->m2oId($rep['lot_id'] ?? null);
            if ($lotId === null) {
                continue;
            }
            $unit = $lookups['by_lot_id'][$lotId] ?? null;
            $nopolNorm = $unit['nopol_norm'] ?? $this->normalizePlate($this->m2oName($rep['lot_id'] ?? null));
            $vehicleYear = $unit['vehicle_year'] ?? null;

            $joDate = $this->cleanDate($rep['schedule_date'] ?? null) ?? $this->cleanDate($rep['create_date'] ?? null);
            $bIds = is_array($rep['vendor_bill_ids'] ?? null) ? $rep['vendor_bill_ids'] : [];

            $billNames = [];
            $billDate = null;
            $billVendor = null;
            $amtUntaxed = 0.0;
            $amtTax = 0.0;
            $amtTotal = 0.0;
            $usedBillCount = 0;
            $hadReimbursableLines = false;

            if (!empty($bIds)) {
                // Priority: posted vendor bills first; then populated draft bills; then populated
                // linked bill (matches Maintenance $vendorBillsByRo DPP excl. PPN when RO is still closed)
                // before falling back to repair.order.line.
                $postedBills = [];
                $draftBills = [];
                $cancelBills = [];
                foreach ($bIds as $bid) {
                    $b = $billsById[(int) $bid] ?? null;
                    if ($b === null) {
                        continue;
                    }
                    $mType = (string) ($b['move_type'] ?? '');
                    if (!in_array($mType, ['in_invoice', 'in_refund'], true)) {
                        continue;
                    }
                    $bState = (string) ($b['state'] ?? '');
                    $hasPopulatedAmt = abs((float) ($b['amount_untaxed'] ?? 0)) > 0.0 || abs((float) ($b['amount_total'] ?? 0)) > 0.0;
                    if ($bState === 'posted') {
                        $postedBills[] = $b;
                    } elseif ($bState === 'draft' && $hasPopulatedAmt) {
                        $draftBills[] = $b;
                    } elseif ($bState === 'cancel' && $hasPopulatedAmt) {
                        $cancelBills[] = $b;
                    }
                }

                $selectedBills = !empty($postedBills) ? $postedBills : (!empty($draftBills) ? $draftBills : $cancelBills);
                // When multiple bills share the same repair_id (e.g. a manual stock purchase bill
                // created by duplicating an existing JO vendor bill in Odoo), keep ONLY the bill(s)
                // whose Bill Reference (`ref`) contains this JO number if at least one matches.
                $joNameForRef = trim((string) ($rep['name'] ?? ''));
                if (count($selectedBills) > 1 && $joNameForRef !== '') {
                    $refMatched = array_values(array_filter(
                        $selectedBills,
                        static fn (array $b): bool => stripos((string) ($b['ref'] ?? ''), $joNameForRef) !== false
                    ));
                    if (!empty($refMatched)) {
                        $selectedBills = $refMatched;
                    }
                }
                foreach ($selectedBills as $b) {
                    $mType = (string) ($b['move_type'] ?? '');
                    $sign = $mType === 'in_refund' ? -1.0 : 1.0;
                    $usedBillCount++;
                    $bId = (int) ($b['id'] ?? 0);
                    $reimb = $reimbByMoveId[$bId] ?? null;
                    $reimbUntaxed = $reimb ? (float) $reimb['untaxed'] : 0.0;
                    $reimbTax = $reimb ? (float) $reimb['tax'] : 0.0;
                    $reimbTotal = $reimb ? (float) $reimb['total'] : 0.0;
                    if ($reimb !== null && ($reimb['line_count'] ?? 0) > 0) {
                        $hadReimbursableLines = true;
                    }
                    $amtUntaxed += $sign * ((float) ($b['amount_untaxed'] ?? 0) - $reimbUntaxed);
                    $amtTax += $sign * ((float) ($b['amount_tax'] ?? 0) - $reimbTax);
                    $amtTotal += $sign * ((float) ($b['amount_total'] ?? 0) - $reimbTotal);
                    $bName = $this->cleanStr($b['name'] ?? null);
                    if ($bName !== null && $bName !== '/') {
                        $billNames[] = $bName;
                    }
                    $bDate = $this->cleanDate($b['invoice_date'] ?? null) ?? $this->cleanDate($b['date'] ?? null);
                    if ($bDate !== null && ($billDate === null || $bDate < $billDate)) {
                        $billDate = $bDate;
                    }
                    if ($billVendor === null) {
                        $billVendor = $this->m2oName($b['partner_id'] ?? null);
                    }
                }
            }

            // Exclude JOs whose vendor bill(s) are 100% Account 118005 (By Yang Ditagihkan Kembali)
            if ($hadReimbursableLines && abs($amtUntaxed) < 0.01 && abs($amtTotal) < 0.01) {
                continue;
            }

            $isExternal = !empty($bIds) || empty($rep['is_internal_repair']);
            if ($usedBillCount === 0) {
                // Fallback to repair.order.line for internal repairs (or JOs without any vendor bill)
                $lIds = is_array($rep['order_line_ids'] ?? null) ? $rep['order_line_ids'] : [];
                foreach ($lIds as $rlId) {
                    $rl = $linesById[(int) $rlId] ?? null;
                    if ($rl === null) {
                        continue;
                    }
                    $sub = (float) ($rl['price_subtotal'] ?? 0);
                    if ($sub <= 0) {
                        $sub = (float) ($rl['quantity'] ?? 0) * (float) ($rl['price_unit'] ?? 0);
                    }
                    $amtUntaxed += $sub;
                }
                $amtTotal = $amtUntaxed;
            }

            $repairType = (!empty($rep['is_internal_repair']) && $usedBillCount === 0) ? 'internal' : ($isExternal ? 'external' : 'internal');
            if ($repairType === 'external') {
                $extCount++;
            } else {
                $intCount++;
            }

            $vendorName = $this->m2oName($rep['vendor_id'] ?? null) ?? $billVendor ?? ($repairType === 'internal' ? 'INTERNAL WORKSHOP' : null);
            $effectiveDate = $billDate ?? $joDate;
            $cleanNotes = $this->stripHtml($rep['internal_notes'] ?? null);

            $rows[] = [
                'odoo_repair_id' => (int) $rep['id'],
                'jo_name' => Str::limit((string) ($this->cleanStr($rep['name'] ?? null) ?? ''), 64, '') ?: null,
                'odoo_lot_id' => $lotId,
                'nopol_norm' => $nopolNorm,
                'vehicle_year' => $vehicleYear,
                'repair_type' => $repairType,
                'service_type' => Str::limit((string) ($this->cleanStr($rep['service_type'] ?? null) ?? ''), 64, '') ?: null,
                'state' => $this->cleanStr($rep['state'] ?? null),
                'jo_date' => $joDate,
                'bill_date' => $billDate,
                'effective_date' => $effectiveDate,
                'vendor_name' => Str::limit((string) ($vendorName ?? ''), 255, '') ?: null,
                'vendor_bill_names' => !empty($billNames) ? Str::limit(implode(', ', $billNames), 255, '') : null,
                'bill_count' => $usedBillCount,
                'amount_untaxed' => number_format(round($amtUntaxed, 2), 2, '.', ''),
                'amount_tax' => number_format(round($amtTax, 2), 2, '.', ''),
                'amount_total' => number_format(round($amtTotal, 2), 2, '.', ''),
                'km_pickup' => is_numeric($rep['km_pickup'] ?? null) ? (int) $rep['km_pickup'] : null,
                'notes' => $cleanNotes ? Str::limit($cleanNotes, 1000, '') : null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->updateProgress($run, 85, 'Step 4/5: Saving ' . count($rows) . ' closed service JOs to MySQL...');
        $this->chunkedUpsert(
            UcPureOdooRepair::class,
            $rows,
            ['odoo_repair_id'],
            [
                'jo_name', 'odoo_lot_id', 'nopol_norm', 'vehicle_year', 'repair_type', 'service_type',
                'state', 'jo_date', 'bill_date', 'effective_date', 'vendor_name', 'vendor_bill_names',
                'bill_count', 'amount_untaxed', 'amount_tax', 'amount_total', 'km_pickup', 'notes',
                'synced_at', 'updated_at',
            ]
        );
        UcPureOdooRepair::where('synced_at', '<', $now)->delete();

        return [
            'counts' => [
                'repairs_synced' => count($rows),
                'repairs_external' => $extCount,
                'repairs_internal' => $intCount,
            ],
            'warnings' => [],
        ];
    }

    /**
     * Match SDP Maintenance's soft-cancel rule:
     * 1. Vendor is [OTHERS] OTHERS (partner id 10404 / O-10404), OR
     * 2. compute_job_card_repair_notes contains cancellation keywords.
     */
    private function isRepairSoftCancelled(array $rep): bool
    {
        if ($this->m2oId($rep['vendor_id'] ?? null) === 10404) {
            return true;
        }

        $repairNotes = $this->stripHtml($rep['compute_job_card_repair_notes'] ?? null) ?? '';
        if ($repairNotes !== '' && preg_match('/\b(batal|cancel|dibatalkan|cancelled|void|pembatalan)\b/i', $repairNotes) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Step 5: Sync STNK / KIR / Insurance GL items from Odoo (522403, 522405, 118001, 214002) from 2025-01-01 onward.
     */
    private function syncOtherCosts(UcSyncRun $run, Carbon $runStartedAt, array $lookups): array
    {
        $accounts = $this->odoo->execute('account.account', 'search_read', [
            [['code', 'in', ['522403', '522405', '118001', '214002']]]
        ], ['fields' => ['id', 'code', 'name']]);

        $accountCodeById = [];
        foreach ($accounts as $acc) {
            $accountCodeById[(int) $acc['id']] = [
                'code' => trim((string) $acc['code']),
                'name' => trim((string) $acc['name']),
            ];
        }
        $accountIds = array_keys($accountCodeById);
        if (empty($accountIds)) {
            return ['counts' => ['other_costs_synced' => 0], 'warnings' => ['missing_other_cost_accounts' => true]];
        }

        $amls = $this->fetchAllPaginated(
            'account.move.line',
            [[
                ['parent_state', '=', 'posted'],
                ['date', '>=', '2025-01-01'],
                ['account_id', 'in', $accountIds],
            ]],
            ['id', 'move_id', 'move_name', 'date', 'account_id', 'partner_id', 'name', 'ref', 'debit', 'credit', 'balance', 'serial_ids', 'product_id'],
            'id asc',
            fn (int $fetched, int $total) => $this->updateProgress(
                $run,
                89 + (int) round(6 * min(1, $fetched / max(1, $total))),
                "Step 5/5: Fetching Odoo STNK/KIR/Insurance journals ({$fetched}/{$total})..."
            )
        );

        $now = $runStartedAt->toDateTimeString();
        $rows = [];
        $matched = 0;
        $unmatched = 0;

        foreach ($amls as $aml) {
            $accId = $this->m2oId($aml['account_id'] ?? null);
            $accMeta = $accId !== null ? ($accountCodeById[$accId] ?? null) : null;
            $accCode = $accMeta['code'] ?? '';
            $accName = $accMeta['name'] ?? $this->m2oName($aml['account_id'] ?? null);

            $lineName = trim((string) ($aml['name'] ?? ''));
            $lineRef = trim((string) ($aml['ref'] ?? ''));
            $prodName = $this->m2oName($aml['product_id'] ?? null) ?? '';

            if (str_starts_with($accCode, '522403')) {
                $category = preg_match('/\b(KEUR|KIR)\b/', strtoupper($prodName . ' ' . $lineName)) === 1 ? 'kir' : 'stnk';
            } else {
                $category = 'insurance';
            }

            $match = $this->matchOtherCostLine($aml, $category, $lookups);
            if ($match['is_matched']) {
                $matched++;
            } else {
                $unmatched++;
            }

            $rows[] = [
                'odoo_move_line_id' => (int) $aml['id'],
                'odoo_move_id' => $this->m2oId($aml['move_id'] ?? null),
                'move_name' => Str::limit((string) ($this->cleanStr($aml['move_name'] ?? null) ?? ''), 64, '') ?: null,
                'move_date' => $this->cleanDate($aml['date'] ?? null),
                'cost_category' => $category,
                'account_code' => $accCode,
                'account_name' => Str::limit((string) ($accName ?? ''), 128, '') ?: null,
                'odoo_lot_id' => $match['lot_id'],
                'nopol_norm' => $match['nopol_norm'],
                'vehicle_year' => $match['vehicle_year'],
                'partner_name' => Str::limit((string) ($this->m2oName($aml['partner_id'] ?? null) ?? ''), 255, '') ?: null,
                'line_name' => $lineName !== '' ? $lineName : ($lineRef !== '' ? $lineRef : null),
                'debit' => number_format((float) ($aml['debit'] ?? 0), 2, '.', ''),
                'credit' => number_format((float) ($aml['credit'] ?? 0), 2, '.', ''),
                'amount' => number_format((float) ($aml['balance'] ?? 0), 2, '.', ''),
                'match_method' => $match['method'],
                'is_matched' => $match['is_matched'] ? 1 : 0,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->updateProgress($run, 96, 'Step 5/5: Saving ' . count($rows) . ' Odoo GL cost rows to MySQL...');
        $this->chunkedUpsert(
            UcPureOdooOtherCost::class,
            $rows,
            ['odoo_move_line_id'],
            [
                'odoo_move_id', 'move_name', 'move_date', 'cost_category', 'account_code', 'account_name',
                'odoo_lot_id', 'nopol_norm', 'vehicle_year', 'partner_name', 'line_name',
                'debit', 'credit', 'amount', 'match_method', 'is_matched', 'synced_at', 'updated_at',
            ]
        );
        UcPureOdooOtherCost::where('synced_at', '<', $now)->delete();

        return [
            'counts' => [
                'other_costs_synced' => count($rows),
                'other_costs_matched' => $matched,
                'other_costs_unmatched' => $unmatched,
            ],
            'warnings' => [],
        ];
    }

    private function matchOtherCostLine(array $aml, string $category, array $lookups): array
    {
        $serialIds = is_array($aml['serial_ids'] ?? null) ? $aml['serial_ids'] : [];
        if (count($serialIds) === 1) {
            $lid = (int) $serialIds[0];
            $u = $lookups['by_lot_id'][$lid] ?? null;
            return [
                'lot_id' => $lid,
                'nopol_norm' => $u['nopol_norm'] ?? null,
                'vehicle_year' => $u['vehicle_year'] ?? null,
                'method' => 'serial_ids',
                'is_matched' => true,
            ];
        }

        $haystack = trim((string) ($aml['name'] ?? '') . ' ' . (string) ($aml['ref'] ?? ''));

        $candidates = $this->extractPlateCandidates($haystack);
        $matchedPlates = [];
        foreach ($candidates as $cand) {
            if (isset($lookups['known_plates'][$cand])) {
                $matchedPlates[$cand] = $lookups['known_plates'][$cand];
            }
        }
        if (count($matchedPlates) === 1) {
            $plate = array_key_first($matchedPlates);
            $info = $matchedPlates[$plate];
            return [
                'lot_id' => $info['lot_id'],
                'nopol_norm' => $plate,
                'vehicle_year' => $info['vehicle_year'],
                'method' => 'plate_text',
                'is_matched' => true,
            ];
        }

        if (preg_match_all('/\b([A-HJ-NPR-Z0-9]{12,18})\b/i', strtoupper($haystack), $cm)) {
            $matchedChassis = [];
            foreach ($cm[1] as $tok) {
                if (isset($lookups['known_chassis'][$tok])) {
                    $matchedChassis[$tok] = $lookups['known_chassis'][$tok];
                }
            }
            if (count($matchedChassis) === 1) {
                $ch = array_key_first($matchedChassis);
                $info = $matchedChassis[$ch];
                return [
                    'lot_id' => $info['lot_id'],
                    'nopol_norm' => $info['nopol_norm'],
                    'vehicle_year' => $info['vehicle_year'],
                    'method' => 'chassis_text',
                    'is_matched' => true,
                ];
            }
        }

        if ($category === 'insurance' && preg_match_all('/\b(\d{10,20})\b/', $haystack, $pm)) {
            foreach ($pm[1] as $polNo) {
                if (isset($lookups['unique_policies'][$polNo])) {
                    $info = $lookups['unique_policies'][$polNo];
                    return [
                        'lot_id' => $info['lot_id'],
                        'nopol_norm' => $info['nopol_norm'],
                        'vehicle_year' => $info['vehicle_year'],
                        'method' => 'policy_number',
                        'is_matched' => true,
                    ];
                }
            }
        }

        return [
            'lot_id' => null,
            'nopol_norm' => null,
            'vehicle_year' => null,
            'method' => 'unmatched',
            'is_matched' => false,
        ];
    }

    private function buildPureLookupMaps(): array
    {
        $byLotId = [];
        $knownPlates = [];
        $knownChassis = [];
        $policyHits = [];

        UcPureOdooUnit::select(['id', 'odoo_lot_id', 'nopol_norm', 'chassis_norm', 'vehicle_year', 'insurance_number'])
            ->orderBy('id')
            ->chunk(1000, function ($chunk) use (&$byLotId, &$knownPlates, &$knownChassis, &$policyHits) {
                foreach ($chunk as $u) {
                    $meta = [
                        'lot_id' => (int) $u->odoo_lot_id,
                        'nopol_norm' => $u->nopol_norm,
                        'chassis_norm' => $u->chassis_norm,
                        'vehicle_year' => $u->vehicle_year ? (int) $u->vehicle_year : null,
                    ];
                    $byLotId[(int) $u->odoo_lot_id] = $meta;
                    if ($u->nopol_norm) {
                        $knownPlates[$u->nopol_norm] = $meta;
                    }
                    if ($u->chassis_norm) {
                        $knownChassis[$u->chassis_norm] = $meta;
                    }
                    $pol = trim((string) ($u->insurance_number ?? ''));
                    if (strlen($pol) >= 8) {
                        $policyHits[$pol][] = $meta;
                    }
                }
            });

        $uniquePolicies = [];
        foreach ($policyHits as $polNo => $hits) {
            if (count($hits) === 1) {
                $uniquePolicies[$polNo] = $hits[0];
            }
        }

        return [
            'by_lot_id' => $byLotId,
            'known_plates' => $knownPlates,
            'known_chassis' => $knownChassis,
            'unique_policies' => $uniquePolicies,
        ];
    }

    private function fetchAllPaginated(
        string $model,
        array $domain,
        array $fields,
        string $order = 'id asc',
        ?callable $onBatch = null
    ): array {
        $total = (int) $this->odoo->execute($model, 'search_count', $domain);
        if ($total === 0) {
            return [];
        }

        $all = [];
        for ($offset = 0; $offset < $total; $offset += self::RPC_PAGE_SIZE) {
            $batch = $this->odoo->execute($model, 'search_read', $domain, [
                'fields' => $fields,
                'limit' => self::RPC_PAGE_SIZE,
                'offset' => $offset,
                'order' => $order,
            ]);
            if (empty($batch)) {
                break;
            }
            array_push($all, ...$batch);
            if ($onBatch !== null) {
                $onBatch(count($all), $total);
            }
        }

        return $all;
    }

    private function chunkedUpsert(string $modelClass, array $rows, array $uniqueBy, array $updateCols): void
    {
        if (empty($rows)) {
            return;
        }
        foreach (array_chunk($rows, self::DB_UPSERT_CHUNK) as $chunk) {
            DB::transaction(static function () use ($modelClass, $chunk, $uniqueBy, $updateCols): void {
                $modelClass::upsert($chunk, $uniqueBy, $updateCols);
            });
        }
    }

    private function updateProgress(UcSyncRun $run, int $pct, string $step): void
    {
        $run->update([
            'progress_pct' => max(0, min(99, $pct)),
            'current_step' => Str::limit($step, 240),
        ]);
    }

    private function normalizePlate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $norm = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        return $norm !== '' ? $norm : null;
    }

    private function normalizeChassis(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $norm = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        return $norm !== '' ? $norm : null;
    }

    private function isValidPlate(string $norm): bool
    {
        return preg_match('/^[A-Z]{1,2}\d{1,4}[A-Z]{0,3}$/', $norm) === 1;
    }

    private function extractPlateCandidates(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $candidates = [];
        if (preg_match_all('/\b([A-Z]{1,2})[\s\-]*(\d{1,4})[\s\-]*([A-Z]{1,3})\b/i', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $candidates[] = strtoupper($m[1] . $m[2] . $m[3]);
            }
        }
        return array_values(array_unique($candidates));
    }

    private function m2oId(mixed $val): ?int
    {
        return (is_array($val) && isset($val[0]) && is_numeric($val[0])) ? (int) $val[0] : null;
    }

    private function m2oName(mixed $val): ?string
    {
        return (is_array($val) && isset($val[1]) && is_string($val[1]) && trim($val[1]) !== '') ? trim($val[1]) : null;
    }

    private function cleanStr(mixed $val): ?string
    {
        if ($val === false || $val === null || $val === '') {
            return null;
        }
        $str = trim((string) $val);
        return $str !== '' ? $str : null;
    }

    private function stripHtml(mixed $val): ?string
    {
        $str = $this->cleanStr($val);
        if ($str === null) {
            return null;
        }
        $plain = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ' ', $str)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return $plain !== '' ? $plain : null;
    }

    private function cleanDate(mixed $val): ?string
    {
        $str = $this->cleanStr($val);
        if ($str === null) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $str)) {
            try {
                return Carbon::createFromFormat('Y-m-d H:i:s', substr(str_replace('T', ' ', $str), 0, 19), 'UTC')
                    ->setTimezone('Asia/Jakarta')
                    ->format('Y-m-d');
            } catch (\Throwable) {
                return substr($str, 0, 10);
            }
        }
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $str) ? substr($str, 0, 10) : null;
    }

    private function extractBracketCode(?string $text): ?string
    {
        if ($text !== null && preg_match('/^\[([^\]]+)\]/', trim($text), $m)) {
            return Str::limit(trim($m[1]), 64, '');
        }
        return null;
    }

    private function computeDurationMonths(?string $start, ?string $end): ?float
    {
        if ($start === null || $end === null) {
            return null;
        }
        $s = Carbon::parse($start);
        $e = Carbon::parse($end);
        if ($e->lt($s)) {
            return 0.0;
        }
        return round($s->diffInDays($e) / 30.4375, 2);
    }

    private function extractLatestPaymentDate(mixed $widget): ?string
    {
        if (is_string($widget) && $widget !== '') {
            $decoded = json_decode($widget, true);
            $widget = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($widget) || empty($widget['content'])) {
            return null;
        }
        $dates = [];
        foreach ($widget['content'] as $entry) {
            $d = $this->cleanDate($entry['date'] ?? null);
            if ($d !== null) {
                $dates[] = $d;
            }
        }
        if (empty($dates)) {
            return null;
        }
        rsort($dates);
        return $dates[0];
    }
}
