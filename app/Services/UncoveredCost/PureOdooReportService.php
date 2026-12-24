<?php

namespace App\Services\UncoveredCost;

use App\Models\UcPureOdooContract;
use App\Models\UcPureOdooInvoice;
use App\Models\UcPureOdooRepair;
use App\Models\UcPureOdooUnit;
use App\Models\UcRentcarImport;
use App\Models\UcRentcarServiceImport;
use App\Models\UcRentcarUnit;
use App\Models\UcSyncRun;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Unified Hybrid Uncovered Cost Report Service.
 * Clean Calendar-Year Boundary:
 *  - Rentcar Baseline (<= 2025-12-31): Income Rentcar, STNK, KIR, Insurance (from active uc_rentcar_units)
 *    + Rentcar Service JOs (from active uc_rentcar_services)
 *  - Live Odoo (>= 2026-01-01): Paid Rental Invoices + Closed Repair JOs + Fixed Assets & Contracts
 * Zero 2025 overlap / zero per-car cutoff guesswork.
 */
class PureOdooReportService
{
    public const ODOO_CUTOFF_DATE = '2026-01-01';
    public const ODOO_REPAIR_TRANSITION_DATE = '2025-11-30';

    public const INTEREST_MANUAL = 'manual';
    public const INTEREST_NONE = 'none';
    public const INTEREST_OLD = 'old';
    public const INTEREST_NEW = 'new';

    /**
     * Old Interest (Rentcar Vehicle Analysis tiered flat rate on DPP by vehicle age tier):
     * 1Y: 5.5%, 2Y: 14.0% (2x7%), 3Y: 21.0% (3x7%), 4-6Y: +3.5%/yr capped at 6Y (31.5%).
     */
    private const OLD_INTEREST_RATES = [
        1 => 5.5,
        2 => 14.0,
        3 => 21.0,
        4 => 24.5,
        5 => 28.0,
        6 => 31.5,
    ];

    public static function normalizeInterestMode(?string $mode): string
    {
        $m = strtolower(trim((string) $mode));
        return in_array($m, [self::INTEREST_MANUAL, self::INTEREST_NONE, self::INTEREST_OLD, self::INTEREST_NEW], true)
            ? $m
            : self::INTEREST_MANUAL;
    }

    /**
     * Normalize 6 yearly manual interest rate inputs (keys 1..6) as ?float percentage (null = empty/0%).
     *
     * @return array<int, ?float>
     */
    public static function normalizeManualRates(mixed $raw): array
    {
        $out = [1 => null, 2 => null, 3 => null, 4 => null, 5 => null, 6 => null];
        if (!is_array($raw)) {
            return $out;
        }
        for ($yr = 1; $yr <= 6; $yr++) {
            $val = $raw[$yr] ?? ($raw[(string) $yr] ?? null);
            if ($val === null || $val === '') {
                continue;
            }
            $str = str_replace(',', '.', trim((string) $val));
            if ($str !== '' && is_numeric($str)) {
                $num = (float) $str;
                $out[$yr] = round(max(0.0, min(100.0, $num)), 4);
            }
        }
        return $out;
    }

    /**
     * Resolve raw vehicle age in months as of $refDate using Excel formula:
     * (refDate - purchaseDate) / 365 * 12, capped at 72.0 months (end of Year 6).
     */
    private function resolveAgeMonths(?string $purchaseDate, ?int $vehicleYear, string $refDate): float
    {
        try {
            $ref = Carbon::parse($refDate)->startOfDay();
        } catch (\Throwable $e) {
            $ref = Carbon::today()->startOfDay();
        }

        $pd = null;
        if ($purchaseDate && preg_match('/^\d{4}-\d{2}-\d{2}/', $purchaseDate)) {
            try {
                $pd = Carbon::parse(substr($purchaseDate, 0, 10))->startOfDay();
            } catch (\Throwable $e) {
                $pd = null;
            }
        }
        if ($pd === null && $vehicleYear && $vehicleYear > 1900) {
            $pd = Carbon::create($vehicleYear, 1, 1, 0, 0, 0)->startOfDay();
        }
        if ($pd === null || $ref->lte($pd)) {
            return 0.0;
        }

        $days = $pd->diffInDays($ref);
        $months = ($days / 365.0) * 12.0;
        return min(72.0, max(0.0, $months));
    }

    /**
     * Resolve vehicle age tier (1..6 years) as of $refDate.
     */
    private function resolveYearTier(?string $purchaseDate, ?int $vehicleYear, string $refDate): int
    {
        if ($purchaseDate && preg_match('/^\d{4}-\d{2}-\d{2}/', $purchaseDate)) {
            $pd = Carbon::parse(substr($purchaseDate, 0, 10))->startOfDay();
            $ref = Carbon::parse($refDate)->startOfDay();
            $days = $pd->lt($ref) ? $pd->diffInDays($ref) : 1;
            return min(6, max(1, (int) ceil($days / 365)));
        }

        if ($vehicleYear && $vehicleYear > 1900) {
            $refYr = (int) substr($refDate, 0, 4);
            return min(6, max(1, $refYr - $vehicleYear + 1));
        }

        return 1;
    }

    /**
     * Calculate purchase interest & total Purchase + Interest according to selected mode:
     *  - manual: User-entered Y1..Y6 rates, prorated by vehicle age in months (2-decimal rounded):
     *            Yr1..3 compounds on running total; Yr4..6 simple interest on original PV, capped at 72 months.
     *  - none:   0% (DPP only)
     *  - old:    Rentcar tiered flat rate on DPP (5.5%, 14%, 21%, +3.5%/yr yr4-6), rounded to Rp 1,000
     *  - new:    Purchase Interest.xlsx formula (5.5% -> +7% -> +7% + 3.5%/yr, capped at Yr6)
     *
     * @param  array<int, ?float>  $manualRates
     * @return array{rate_pct: float, year_tier: int, age_months: float, interest_amount: float, purchase_plus_interest: float}
     */
    public function calculateInterest(
        float $purchaseVal,
        ?string $purchaseDate,
        ?int $vehicleYear,
        string $refDate,
        string $interestMode,
        array $manualRates = []
    ): array {
        $pv = round($purchaseVal, 2);
        $ageMonths = $this->resolveAgeMonths($purchaseDate, $vehicleYear, $refDate);

        if ($pv <= 0 || $interestMode === self::INTEREST_NONE) {
            return [
                'rate_pct' => 0.0,
                'year_tier' => 0,
                'age_months' => round($ageMonths, 2),
                'interest_amount' => 0.0,
                'purchase_plus_interest' => $pv,
            ];
        }

        if ($interestMode === self::INTEREST_MANUAL) {
            if ($ageMonths <= 0.0) {
                return [
                    'rate_pct' => 0.0,
                    'year_tier' => 0,
                    'age_months' => 0.0,
                    'interest_amount' => 0.0,
                    'purchase_plus_interest' => $pv,
                ];
            }

            $rates = self::normalizeManualRates($manualRates);
            $runningTotal = $pv;

            for ($yr = 1; $yr <= 6; $yr++) {
                $monthsInYear = max(0.0, min(12.0, $ageMonths - (($yr - 1) * 12.0)));
                if ($monthsInYear <= 0.0) {
                    break;
                }
                $ratePctYr = (float) ($rates[$yr] ?? 0.0);
                if ($ratePctYr <= 0.0) {
                    continue;
                }
                // Yr 1..3 compounds on Purchase + prior interest; Yr 4..6 applies simple interest on original PV only
                $base = ($yr <= 3) ? $runningTotal : $pv;
                $yrInterest = $base * ($ratePctYr / 100.0) * ($monthsInYear / 12.0);
                $runningTotal += $yrInterest;
            }

            $purchasePlusInt = round($runningTotal, 2);
            $interestAmount = round($purchasePlusInt - $pv, 2);
            $effRatePct = round(($interestAmount / $pv) * 100, 2);
            $yearTier = min(6, max(1, (int) ceil($ageMonths / 12.0)));

            return [
                'rate_pct' => $effRatePct,
                'year_tier' => $yearTier,
                'age_months' => round($ageMonths, 2),
                'interest_amount' => $interestAmount,
                'purchase_plus_interest' => $purchasePlusInt,
            ];
        }

        $yearTier = $this->resolveYearTier($purchaseDate, $vehicleYear, $refDate);

        if ($interestMode === self::INTEREST_NEW) {
            $total = $pv * 1.055;
            if ($yearTier >= 2) {
                $total *= 1.07;
            }
            if ($yearTier >= 3) {
                $total *= 1.07;
            }
            if ($yearTier >= 4) {
                $total += ($pv * 0.035) * ($yearTier - 3);
            }

            $purchasePlusInt = round($total, 2);
            $interestAmount = round($purchasePlusInt - $pv, 2);
            $ratePct = round(($interestAmount / $pv) * 100, 2);

            return [
                'rate_pct' => $ratePct,
                'year_tier' => $yearTier,
                'age_months' => $ageMonths,
                'interest_amount' => $interestAmount,
                'purchase_plus_interest' => $purchasePlusInt,
            ];
        }

        $ratePct = self::OLD_INTEREST_RATES[$yearTier] ?? 31.5;
        $interestAmount = (float) round($pv * ($ratePct / 100.0), -3);

        return [
            'rate_pct' => $ratePct,
            'year_tier' => $yearTier,
            'age_months' => $ageMonths,
            'interest_amount' => $interestAmount,
            'purchase_plus_interest' => round($pv + $interestAmount, 2),
        ];
    }

    /**
     * Build complete hybrid summary dataset grouped by Tahun Kendaraan.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildSummaryDataset(array $filters = []): array
    {
        $cutoffDate = !empty($filters['cutoff_date']) ? trim((string) $filters['cutoff_date']) : null;
        $interestMode = self::normalizeInterestMode($filters['interest_mode'] ?? null);
        $manualRates = self::normalizeManualRates($filters['manual_rates'] ?? []);
        $interestRefDate = $cutoffDate ?: Carbon::today()->toDateString();
        $yearsFilter = $this->normalizeYearFilterList($filters);
        $keygroupsUpper = $this->normalizeUpperFilterList($filters['keygroups'] ?? ($filters['keygroup'] ?? []));
        $vehicleTypesUpper = $this->normalizeUpperFilterList($filters['vehicle_types'] ?? ($filters['vehicle_type'] ?? []));
        $search = trim((string) ($filters['search'] ?? ''));
        $includeExcluded = !empty($filters['include_excluded']);
        $onlyChassis = !empty($filters['only_chassis']) && is_array($filters['only_chassis']) ? array_values($filters['only_chassis']) : null;
        $onlyPlates = !empty($filters['only_plates']) && is_array($filters['only_plates']) ? array_values($filters['only_plates']) : null;
        $isSubsetMode = ($onlyChassis !== null || $onlyPlates !== null);

        // 1. Load Active Rentcar Master Baseline (Income <=25, STNK, KIR, Insurance)
        $activeMasterBatch = UcRentcarImport::where('status', 'active')->latest('id')->first();
        [$rcByChassis, $rcByNopol, $rcRowsAll] = $this->loadActiveRentcarMaster($activeMasterBatch, $onlyChassis, $onlyPlates);

        // 2. Load Active Rentcar Service JO Aggregates (<= 2025-12-30)
        $activeServiceBatch = UcRentcarServiceImport::where('status', 'active')->latest('id')->first();
        [$rcSvcByChassis, $rcSvcByNopol] = $this->loadActiveRentcarServiceAggregates($activeServiceBatch, $onlyChassis, $onlyPlates);

        // 3. Load Odoo Eligible Units (dimension filters are applied uniformly post-merge so hybrid fallback fields match cleanly)
        $unitQuery = UcPureOdooUnit::query();
        if (!$includeExcluded) {
            $unitQuery->where('is_vendor_rent', false)->where('is_temp_lot', false);
        }
        if ($isSubsetMode) {
            $unitQuery->where(function ($q) use ($onlyChassis, $onlyPlates) {
                if (!empty($onlyChassis)) {
                    $q->whereIn('chassis_norm', $onlyChassis);
                }
                if (!empty($onlyPlates)) {
                    !empty($onlyChassis) ? $q->orWhereIn('nopol_norm', $onlyPlates) : $q->whereIn('nopol_norm', $onlyPlates);
                }
            });
        }
        $odooUnits = $unitQuery
            ->orderByDesc('vehicle_year')
            ->orderBy('lot_name')
            ->get();

        $subsetLotIds = $isSubsetMode ? $odooUnits->pluck('odoo_lot_id')->map(fn ($v) => (int) $v)->all() : null;

        // 4. Aggregate Paid Invoices with payment_date >= 2026-01-01 per odoo_lot_id
        // Rentcar baseline (UC_Merged_RC_Odoo_101226+) counts cash received <= 2025-12-31, so
        // Odoo takes all cash paid >= 2026-01-01 (and <= cutoff_date if set) with zero overlap.
        $invQuery = DB::table('uc_pure_odoo_invoices')
            ->where('payment_date', '>=', self::ODOO_CUTOFF_DATE)
            ->selectRaw("
                odoo_lot_id,
                COUNT(*) AS paid_count_2026,
                SUM(rental_qty) AS paid_qty_2026,
                SUM(price_subtotal) AS paid_2026,
                MIN(COALESCE(start_rental_period, invoice_date)) AS first_paid_period,
                MAX(COALESCE(end_rental_period, invoice_date)) AS last_paid_period,
                MAX(COALESCE(payment_date, invoice_date)) AS last_invoice_date
            ")
            ->groupBy('odoo_lot_id');
        if ($cutoffDate !== null) {
            $invQuery->where('payment_date', '<=', $cutoffDate);
        }
        if ($subsetLotIds !== null) {
            $invQuery->whereIn('odoo_lot_id', !empty($subsetLotIds) ? $subsetLotIds : [-1]);
        }
        $invAgg = $invQuery->get()->keyBy('odoo_lot_id');

        // 5. Aggregate Closed & Done Service JOs >= 2026-01-01 per odoo_lot_id (DPP / excl. PPN via amount_untaxed)
        //    PLUS transition-month (2025-11-30 .. 2025-12-31) Odoo-only JOs that have NO matching Rentcar service row.
        $repQuery = DB::table('uc_pure_odoo_repairs')
            ->where('effective_date', '>=', self::ODOO_CUTOFF_DATE)
            ->selectRaw("
                odoo_lot_id,
                COUNT(*) AS jo_count_2026,
                SUM(amount_untaxed) AS service_2026,
                SUM(amount_tax) AS service_tax_2026,
                MAX(effective_date) AS last_jo_date
            ")
            ->groupBy('odoo_lot_id');
        if ($cutoffDate !== null) {
            $repQuery->where('effective_date', '<=', $cutoffDate);
        }
        if ($subsetLotIds !== null) {
            $repQuery->whereIn('odoo_lot_id', !empty($subsetLotIds) ? $subsetLotIds : [-1]);
        }
        $repAgg = $repQuery->get()->keyBy('odoo_lot_id');
        $this->mergeTransitionOdooOnlyRepairs($repAgg, $odooUnits, $activeServiceBatch, $cutoffDate, $subsetLotIds);

        // 6. Latest Contract per odoo_lot_id
        $contractsQ = UcPureOdooContract::query()
            ->orderByDesc('start_date')
            ->orderByDesc('odoo_order_id');
        if ($subsetLotIds !== null) {
            $contractsQ->whereIn('odoo_lot_id', !empty($subsetLotIds) ? $subsetLotIds : [-1]);
        }
        $contractsRaw = $contractsQ->get();

        $contractByLot = [];
        $contractCountByLot = [];
        foreach ($contractsRaw as $c) {
            $lid = (int) $c->odoo_lot_id;
            $contractCountByLot[$lid] = ($contractCountByLot[$lid] ?? 0) + 1;
            if (!isset($contractByLot[$lid])) {
                $contractByLot[$lid] = $c;
            }
        }

        // 7. Merge Odoo Units + Rentcar Master + Rentcar Service JOs
        $rows = [];
        $byYear = [];
        $kpis = $this->emptyKpis();
        $usedRcIds = [];
        $searchUpper = strtoupper($search);
        $yearsSet = [];
        $keygroupsSet = [];
        $vehicleTypesSet = [];
        $yearsMap = array_flip($yearsFilter);
        $keygroupsMap = array_flip($keygroupsUpper);
        $vehicleTypesMap = array_flip($vehicleTypesUpper);

        foreach ($odooUnits as $u) {
            $lid = (int) $u->odoo_lot_id;
            $inv = $invAgg->get($lid);
            $rep = $repAgg->get($lid);
            $con = $contractByLot[$lid] ?? null;
            $conCount = $contractCountByLot[$lid] ?? 0;

            $chNorm = $this->normalizeAlnum($u->chassis_norm ?: $u->chassis);
            $plateNorm = $this->normalizeAlnum($u->nopol_norm ?: $u->lot_name);

            $rc = null;
            if ($chNorm && isset($rcByChassis[$chNorm])) {
                $rc = $rcByChassis[$chNorm];
            } elseif ($plateNorm && isset($rcByNopol[$plateNorm])) {
                $rc = $rcByNopol[$plateNorm];
            }
            if ($rc !== null) {
                $usedRcIds[$rc->id] = true;
            }

            $rcSvc = null;
            if ($chNorm && isset($rcSvcByChassis[$chNorm])) {
                $rcSvc = $rcSvcByChassis[$chNorm];
            } elseif ($plateNorm && isset($rcSvcByNopol[$plateNorm])) {
                $rcSvc = $rcSvcByNopol[$plateNorm];
            }

            $paidCount2026 = $inv ? (int) $inv->paid_count_2026 : 0;
            $paidQty2026 = $inv ? round((float) $inv->paid_qty_2026, 2) : 0.0;
            $paid2026 = $inv ? round((float) $inv->paid_2026, 2) : 0.0;
            $lastPaidPeriod = $inv->last_paid_period ?? ($rc?->paid_date ? substr((string) $rc->paid_date, 0, 10) : null);

            $joCount2026 = $rep ? (int) $rep->jo_count_2026 : 0;
            $service2026 = $rep ? round((float) $rep->service_2026, 2) : 0.0;
            $serviceRentcarCount = $rcSvc ? (int) $rcSvc->jo_count : 0;
            $serviceRentcar = $rcSvc ? round((float) $rcSvc->service_rc, 2) : 0.0;
            $serviceTotal = round($serviceRentcar + $service2026, 2);

            $stnkCost = $rc ? round((float) ($rc->stnk_cost ?? 0), 2) : 0.0;
            $kirCost = $rc ? round((float) ($rc->kir_cost ?? 0), 2) : 0.0;
            $insCost = $rc ? round((float) ($rc->insurance_cost ?? 0), 2) : 0.0;
            $totalCost = round($serviceTotal + $stnkCost + $kirCost + $insCost, 2);

            $incomeRentcar = $rc ? round((float) ($rc->income_rentcar ?? 0), 2) : 0.0;
            $totalIncome = round($incomeRentcar + $paid2026, 2);
            $netIncome = round($totalIncome - $totalCost, 2);

            $purchaseVal = round((float) $u->purchase_value, 2);
            if ($purchaseVal <= 0 && $rc && (float) ($rc->purchase_value ?? 0) > 0) {
                $purchaseVal = round((float) $rc->purchase_value, 2);
            }
            $bookVal = round((float) $u->book_value, 2);
            $pDateStr = $u->purchase_date ?: ($rc?->purchase_date ? substr((string) $rc->purchase_date, 0, 10) : null);
            $vehYearInt = ($u->vehicle_year ?? $rc?->vehicle_year) ? (int) ($u->vehicle_year ?? $rc?->vehicle_year) : null;
            $intCalc = $this->calculateInterest($purchaseVal, $pDateStr, $vehYearInt, $interestRefDate, $interestMode, $manualRates);
            $purchasePlusInt = $intCalc['purchase_plus_interest'];
            $uncoveredCost = round($purchasePlusInt - $netIncome, 2);

            $row = [
                'unit_key' => (string) $lid,
                'source_type' => $rc ? 'hybrid' : 'odoo_only',
                'odoo_lot_id' => $lid,
                'lot_name' => $u->lot_name,
                'nopol_norm' => $plateNorm ?: $u->lot_name,
                'chassis' => $u->chassis ?: ($rc?->chassis ?? null),
                'keygroup' => $u->keygroup ?: ($rc?->keygroup ?? ''),
                'product_name' => $u->product_name ?: ($rc?->vehicle_type ?? ''),
                'vehicle_year' => $u->vehicle_year ?? $rc?->vehicle_year,
                'color' => $u->color ?: ($rc?->color ?? ''),
                'location_branch' => $u->location_branch ?: ($rc?->location ?? ''),
                'km' => $u->km ?? $rc?->km,
                'stnk_date' => $u->stnk_date ?: ($rc?->stnk_date ? substr((string) $rc->stnk_date, 0, 10) : null),
                'asr_date' => $u->asr_date ?: ($rc?->asr_date ? substr((string) $rc->asr_date, 0, 10) : null),
                'purchase_date' => $pDateStr,
                'purchase_value' => $purchaseVal,
                'interest_rate' => $intCalc['rate_pct'],
                'interest_tier' => $intCalc['year_tier'],
                'interest_age_months' => $intCalc['age_months'],
                'interest_amount' => $intCalc['interest_amount'],
                'purchase_plus_interest' => $purchasePlusInt,
                'book_value' => $bookVal,

                // Latest Contract
                'contract_count' => $conCount,
                'contract_no' => $con->odoo_order_name ?? null,
                'customer_name' => $con->customer_name ?? ($rc?->customer ?? null),
                'contract_start' => $con->start_date ?? ($rc?->start_sewa ? substr((string) $rc->start_sewa, 0, 10) : null),
                'contract_end' => $con->end_date ?? ($rc?->end_sewa ? substr((string) $rc->end_sewa, 0, 10) : null),
                'duration_months' => $con ? round((float) ($con->duration_months ?? 0), 1) : ($rc && $rc->periode_sewa ? round((float) $rc->periode_sewa, 1) : 0.0),
                'monthly_price' => $con ? round((float) $con->monthly_price, 2) : ($rc ? round((float) ($rc->harga_sewa ?? 0), 2) : 0.0),
                'price_per_dpp' => 0.0,

                // Income (Rentcar <=25 + Odoo 26+)
                'paid_count_2026' => $paidCount2026,
                'paid_qty_2026' => $paidQty2026,
                'last_paid_period' => $lastPaidPeriod,
                'income_rentcar' => $incomeRentcar,
                'paid_2026' => $paid2026,
                'total_income' => $totalIncome,

                // Service & Costs (Rentcar <=25 + Odoo 26+)
                'jo_count_rentcar' => $serviceRentcarCount,
                'jo_count_2026' => $joCount2026,
                'jo_count' => $serviceRentcarCount + $joCount2026,
                'service_rentcar' => $serviceRentcar,
                'service_2026' => $service2026,
                'service_total' => $serviceTotal,
                'stnk_cost' => $stnkCost,
                'kir_cost' => $kirCost,
                'insurance_cost' => $insCost,
                'total_cost' => $totalCost,

                // Net & Uncovered
                'net_income' => $netIncome,
                'uncovered_cost' => $uncoveredCost,
                'uc_per_dpp' => $purchaseVal > 0 ? round(($uncoveredCost / $purchaseVal) * 100, 2) : 0.0,
            ];
            $row['price_per_dpp'] = ($purchaseVal > 0 && $row['monthly_price'] > 0)
                ? round(($row['monthly_price'] / $purchaseVal) * 100, 2)
                : 0.0;

            if (!$isSubsetMode) {
                if ((int) ($row['vehicle_year'] ?? 0) > 0) {
                    $yearsSet[(int) $row['vehicle_year']] = true;
                }
                if (trim((string) $row['keygroup']) !== '') {
                    $keygroupsSet[trim((string) $row['keygroup'])] = true;
                }
                if (trim((string) $row['product_name']) !== '') {
                    $vehicleTypesSet[trim((string) $row['product_name'])] = true;
                }
            }

            if (!$this->matchesUnitFilters($row, $yearsMap, $keygroupsMap, $vehicleTypesMap, $searchUpper)) {
                continue;
            }

            $rows[] = $row;
            $this->accumulateBuckets($row, $kpis, $byYear);
        }

        // 8. Append any Rentcar-only vehicles not present in Odoo lots (only when matching filters)
        foreach ($rcRowsAll as $rc) {
            if (isset($usedRcIds[$rc->id])) {
                continue;
            }

            $chNorm = $this->normalizeAlnum($rc->chassis_norm ?: $rc->chassis);
            $plateNorm = $this->normalizeAlnum($rc->nopol_norm ?: $rc->nopol_raw);

            $rcSvc = null;
            if ($chNorm && isset($rcSvcByChassis[$chNorm])) {
                $rcSvc = $rcSvcByChassis[$chNorm];
            } elseif ($plateNorm && isset($rcSvcByNopol[$plateNorm])) {
                $rcSvc = $rcSvcByNopol[$plateNorm];
            }

            $serviceRentcar = $rcSvc ? round((float) $rcSvc->service_rc, 2) : 0.0;
            $serviceRentcarCount = $rcSvc ? (int) $rcSvc->jo_count : 0;
            $stnkCost = round((float) ($rc->stnk_cost ?? 0), 2);
            $kirCost = round((float) ($rc->kir_cost ?? 0), 2);
            $insCost = round((float) ($rc->insurance_cost ?? 0), 2);
            $totalCost = round($serviceRentcar + $stnkCost + $kirCost + $insCost, 2);

            $incomeRentcar = round((float) ($rc->income_rentcar ?? 0), 2);
            $netIncome = round($incomeRentcar - $totalCost, 2);
            $purchaseVal = round((float) ($rc->purchase_value ?? 0), 2);
            $pDateStr = $rc->purchase_date ? substr((string) $rc->purchase_date, 0, 10) : null;
            $vehYearInt = $rc->vehicle_year ? (int) $rc->vehicle_year : null;
            $intCalc = $this->calculateInterest($purchaseVal, $pDateStr, $vehYearInt, $interestRefDate, $interestMode, $manualRates);
            $purchasePlusInt = $intCalc['purchase_plus_interest'];
            $uncoveredCost = round($purchasePlusInt - $netIncome, 2);
            $mPrice = round((float) ($rc->harga_sewa ?? 0), 2);

            $row = [
                'unit_key' => 'rc_' . $rc->id,
                'source_type' => 'rentcar_only',
                'odoo_lot_id' => null,
                'lot_name' => $rc->nopol_raw ?: ($plateNorm ?: ('RC-' . $rc->id)),
                'nopol_norm' => $plateNorm ?: ($rc->nopol_raw ?: ('RC-' . $rc->id)),
                'chassis' => $rc->chassis,
                'keygroup' => $rc->keygroup ?? '',
                'product_name' => $rc->vehicle_type ?? '',
                'vehicle_year' => $rc->vehicle_year,
                'color' => $rc->color ?? '',
                'location_branch' => $rc->location ?? '',
                'km' => $rc->km,
                'stnk_date' => $rc->stnk_date ? substr((string) $rc->stnk_date, 0, 10) : null,
                'asr_date' => $rc->asr_date ? substr((string) $rc->asr_date, 0, 10) : null,
                'purchase_date' => $pDateStr,
                'purchase_value' => $purchaseVal,
                'interest_rate' => $intCalc['rate_pct'],
                'interest_tier' => $intCalc['year_tier'],
                'interest_age_months' => $intCalc['age_months'],
                'interest_amount' => $intCalc['interest_amount'],
                'purchase_plus_interest' => $purchasePlusInt,
                'book_value' => round((float) ($rc->book_value ?? 0), 2),

                'contract_count' => 0,
                'contract_no' => null,
                'customer_name' => $rc->customer,
                'contract_start' => $rc->start_sewa ? substr((string) $rc->start_sewa, 0, 10) : null,
                'contract_end' => $rc->end_sewa ? substr((string) $rc->end_sewa, 0, 10) : null,
                'duration_months' => $rc->periode_sewa ? round((float) $rc->periode_sewa, 1) : 0.0,
                'monthly_price' => $mPrice,
                'price_per_dpp' => ($purchaseVal > 0 && $mPrice > 0) ? round(($mPrice / $purchaseVal) * 100, 2) : 0.0,

                'paid_count_2026' => 0,
                'paid_qty_2026' => 0.0,
                'last_paid_period' => $rc->paid_date ? substr((string) $rc->paid_date, 0, 10) : null,
                'income_rentcar' => $incomeRentcar,
                'paid_2026' => 0.0,
                'total_income' => $incomeRentcar,

                'jo_count_rentcar' => $serviceRentcarCount,
                'jo_count_2026' => 0,
                'jo_count' => $serviceRentcarCount,
                'service_rentcar' => $serviceRentcar,
                'service_2026' => 0.0,
                'service_total' => $serviceRentcar,
                'stnk_cost' => $stnkCost,
                'kir_cost' => $kirCost,
                'insurance_cost' => $insCost,
                'total_cost' => $totalCost,

                'net_income' => $netIncome,
                'uncovered_cost' => $uncoveredCost,
                'uc_per_dpp' => $purchaseVal > 0 ? round(($uncoveredCost / $purchaseVal) * 100, 2) : 0.0,
            ];

            if (!$isSubsetMode) {
                if ((int) ($row['vehicle_year'] ?? 0) > 0) {
                    $yearsSet[(int) $row['vehicle_year']] = true;
                }
                if (trim((string) $row['keygroup']) !== '') {
                    $keygroupsSet[trim((string) $row['keygroup'])] = true;
                }
                if (trim((string) $row['product_name']) !== '') {
                    $vehicleTypesSet[trim((string) $row['product_name'])] = true;
                }
            }

            if (!$this->matchesUnitFilters($row, $yearsMap, $keygroupsMap, $vehicleTypesMap, $searchUpper)) {
                continue;
            }

            $rows[] = $row;
            $this->accumulateBuckets($row, $kpis, $byYear);
        }

        // Sort years ascending (1983..2026) with 0 last
        uksort($byYear, static function (int $a, int $b): int {
            if ($a === 0) return 1;
            if ($b === 0) return -1;
            return $a <=> $b;
        });

        foreach ($byYear as &$yrData) {
            $yrData['recovery_pct'] = ($yrData['purchase_value'] > 0)
                ? round(($yrData['total_income'] / $yrData['purchase_value']) * 100, 2)
                : 0.0;
            $yrData['uc_per_dpp'] = ($yrData['purchase_value'] > 0)
                ? round(($yrData['uncovered_cost'] / $yrData['purchase_value']) * 100, 2)
                : 0.0;
        }
        unset($yrData);

        $availableYears = array_keys($yearsSet);
        sort($availableYears);

        $availableKeygroups = array_keys($keygroupsSet);
        sort($availableKeygroups, SORT_NATURAL | SORT_FLAG_CASE);

        $availableVehicleTypes = array_keys($vehicleTypesSet);
        sort($availableVehicleTypes, SORT_NATURAL | SORT_FLAG_CASE);

        $latestRun = $isSubsetMode ? null : UcSyncRun::orderByDesc('id')->first();

        return [
            'rows' => $rows,
            'by_year' => array_values($byYear),
            'kpis' => $kpis,
            'available_years' => $availableYears,
            'available_keygroups' => $availableKeygroups,
            'available_vehicle_types' => $availableVehicleTypes,
            'filters' => [
                'cutoff_date' => $cutoffDate,
                'interest_mode' => $interestMode,
                'manual_rates' => $manualRates,
                'interest_ref_date' => $interestRefDate,
                'vehicle_year' => count($yearsFilter) === 1 ? (string) $yearsFilter[0] : 'all',
                'vehicle_years' => array_map('strval', $yearsFilter),
                'search' => $search,
                'keygroup' => count($keygroupsUpper) === 1 ? $keygroupsUpper[0] : '',
                'keygroups' => $filters['keygroups'] ?? [],
                'vehicle_types' => $filters['vehicle_types'] ?? [],
                'include_excluded' => $includeExcluded,
            ],
            'meta' => $isSubsetMode ? [
                'last_synced_at' => null,
                'latest_run' => null,
                'master_batch' => $activeMasterBatch,
                'service_batch' => $activeServiceBatch,
                'total_contracts' => 0,
                'total_invoices_2026' => 0,
                'total_repairs_2026' => 0,
                'total_repairs_rentcar' => $activeServiceBatch ? (int) $activeServiceBatch->total_rows : 0,
            ] : [
                'last_synced_at' => UcPureOdooUnit::max('synced_at'),
                'latest_run' => $latestRun,
                'master_batch' => $activeMasterBatch,
                'service_batch' => $activeServiceBatch,
                'total_contracts' => UcPureOdooContract::count(),
                'total_invoices_2026' => UcPureOdooInvoice::where('payment_date', '>=', self::ODOO_CUTOFF_DATE)->count(),
                'total_repairs_2026' => UcPureOdooRepair::where('effective_date', '>=', self::ODOO_CUTOFF_DATE)->count(),
                'total_repairs_rentcar' => $activeServiceBatch ? (int) $activeServiceBatch->total_rows : 0,
            ],
        ];
    }

    /**
     * Build complete 1-vehicle audit detail (Contracts + Odoo 26+ Invoices + Combined Rentcar <=25 & Odoo 26+ Service JOs).
     *
     * @return array<string, mixed>|null
     */
    public function buildSingleUnitDetail(
        string $unitKeyOrNopol,
        ?string $cutoffDate = null,
        string $interestMode = self::INTEREST_MANUAL,
        array $manualRates = []
    ): ?array {
        $unit = null;
        $rcRow = null;

        $activeMasterBatch = UcRentcarImport::where('status', 'active')->latest('id')->first();
        $activeServiceBatch = UcRentcarServiceImport::where('status', 'active')->latest('id')->first();

        if (str_starts_with($unitKeyOrNopol, 'rc_') && is_numeric(substr($unitKeyOrNopol, 3))) {
            $rcRow = UcRentcarUnit::find((int) substr($unitKeyOrNopol, 3));
            if ($rcRow === null) {
                return null;
            }
        } else {
            $norm = $this->normalizeAlnum($unitKeyOrNopol);
            $unit = is_numeric($unitKeyOrNopol)
                ? UcPureOdooUnit::where('odoo_lot_id', (int) $unitKeyOrNopol)->first()
                : UcPureOdooUnit::where('nopol_norm', $norm)
                    ->orWhere('lot_name', $unitKeyOrNopol)
                    ->first();
        }

        if ($unit === null && $rcRow === null) {
            return null;
        }

        $chNorm = $unit
            ? $this->normalizeAlnum($unit->chassis_norm ?: $unit->chassis)
            : $this->normalizeAlnum($rcRow->chassis_norm ?: $rcRow->chassis);
        $plateNorm = $unit
            ? $this->normalizeAlnum($unit->nopol_norm ?: $unit->lot_name)
            : $this->normalizeAlnum($rcRow->nopol_norm ?: $rcRow->nopol_raw);

        if ($rcRow === null && $activeMasterBatch) {
            $rcRow = UcRentcarUnit::where('import_id', $activeMasterBatch->id)
                ->where(function ($q) use ($chNorm, $plateNorm) {
                    if ($chNorm) {
                        $q->where('chassis_norm', $chNorm);
                    }
                    if ($plateNorm) {
                        $chNorm ? $q->orWhere('nopol_norm', $plateNorm) : $q->where('nopol_norm', $plateNorm);
                    }
                })
                ->first();
        }

        $contracts = collect();
        $invoices = collect();
        $odooRepairs = collect();

        $rentcarServices = collect();
        if ($activeServiceBatch && ($chNorm || $plateNorm)) {
            $rentcarServices = DB::table('uc_rentcar_services')
                ->where('import_id', $activeServiceBatch->id)
                ->where(function ($q) use ($chNorm, $plateNorm) {
                    if ($chNorm) {
                        $q->where('chassis_norm', $chNorm);
                    }
                    if ($plateNorm) {
                        $chNorm ? $q->orWhere('nopol_norm', $plateNorm) : $q->where('nopol_norm', $plateNorm);
                    }
                })
                ->orderByDesc('tanggal_job')
                ->orderByDesc('id')
                ->get();
        }

        if ($unit !== null) {
            $lid = (int) $unit->odoo_lot_id;
            $contracts = UcPureOdooContract::where('odoo_lot_id', $lid)
                ->select([
                    'id', 'odoo_order_id', 'odoo_order_name', 'customer_name',
                    'start_date', 'end_date', 'duration_months', 'monthly_price',
                ])
                ->orderByDesc('start_date')
                ->orderByDesc('odoo_order_id')
                ->get();

            $invQ = UcPureOdooInvoice::where('odoo_lot_id', $lid)
                ->select([
                    'id', 'invoice_name', 'invoice_date', 'payment_date', 'customer_name',
                    'start_rental_period', 'end_rental_period', 'rental_qty', 'price_subtotal',
                ])
                ->where('payment_date', '>=', self::ODOO_CUTOFF_DATE)
                ->orderByDesc('payment_date')
                ->orderByDesc('id');
            if ($cutoffDate) {
                $invQ->where('payment_date', '<=', $cutoffDate);
            }
            $invoices = $invQ->get();

            $repQ = UcPureOdooRepair::where('odoo_lot_id', $lid)
                ->where(function ($q) {
                    $q->where('effective_date', '>=', self::ODOO_REPAIR_TRANSITION_DATE)
                        ->orWhere('vendor_bill_names', 'like', '%BILLS/2025/12/%')
                        ->orWhere('vendor_bill_names', 'like', '%BILLS/2026/%');
                })
                ->orderByDesc('effective_date')
                ->orderByDesc('id');
            if ($cutoffDate) {
                $repQ->where('effective_date', '<=', $cutoffDate);
            }
            $rawOdooRepairs = $repQ->get();
            $odooRepairs = $this->filterTransitionRepairsAgainstRentcar($rawOdooRepairs, $rentcarServices);
        }

        $paid2026 = round((float) $invoices->sum('price_subtotal'), 2);
        $paidQty2026 = round((float) $invoices->sum('rental_qty'), 2);
        $incomeRentcar = round((float) ($rcRow->income_rentcar ?? 0), 2);
        $totalIncome = round($incomeRentcar + $paid2026, 2);

        $service2026 = round((float) $odooRepairs->sum('amount_untaxed'), 2);
        $serviceRentcar = round((float) $rentcarServices->sum('harga_total'), 2);
        $serviceTotal = round($serviceRentcar + $service2026, 2);

        $stnkCost = round((float) ($rcRow->stnk_cost ?? 0), 2);
        $kirCost = round((float) ($rcRow->kir_cost ?? 0), 2);
        $insCost = round((float) ($rcRow->insurance_cost ?? 0), 2);
        $totalCost = round($serviceTotal + $stnkCost + $kirCost + $insCost, 2);

        $purchaseValue = $unit && (float) $unit->purchase_value > 0
            ? round((float) $unit->purchase_value, 2)
            : round((float) ($rcRow->purchase_value ?? 0), 2);
        $pDateStr = $unit?->purchase_date ?: ($rcRow?->purchase_date ? substr((string) $rcRow->purchase_date, 0, 10) : null);
        $vehYearInt = ($unit?->vehicle_year ?? $rcRow?->vehicle_year) ? (int) ($unit?->vehicle_year ?? $rcRow?->vehicle_year) : null;
        $normMode = self::normalizeInterestMode($interestMode);
        $normRates = self::normalizeManualRates($manualRates);
        $refDate = ($cutoffDate && trim($cutoffDate) !== '') ? trim($cutoffDate) : Carbon::today()->toDateString();
        $intCalc = $this->calculateInterest($purchaseValue, $pDateStr, $vehYearInt, $refDate, $normMode, $normRates);
        $purchasePlusInterest = $intCalc['purchase_plus_interest'];

        $netIncome = round($totalIncome - $totalCost, 2);
        $uncoveredCost = round($purchasePlusInterest - $netIncome, 2);

        // Merge service timeline newest-first
        $combinedRepairs = [];
        foreach ($odooRepairs as $r) {
            $combinedRepairs[] = [
                'source' => 'ODOO_26',
                'jo_name' => $r->jo_name,
                'date' => $r->effective_date ?: $r->jo_date,
                'type' => ucfirst((string) $r->repair_type),
                'vendor_or_supplier' => $r->vendor_name ?: '-',
                'bill_or_invoice' => $r->vendor_bill_names ?: '-',
                'km' => $r->km_pickup,
                'amount' => round((float) $r->amount_untaxed, 2),
                'notes' => $r->notes ?: '-',
            ];
        }
        foreach ($rentcarServices as $s) {
            $combinedRepairs[] = [
                'source' => 'RENTCAR_25',
                'jo_name' => $s->nomor_job,
                'date' => $s->tanggal_job,
                'type' => $s->kode_servis ?: 'Rentcar',
                'vendor_or_supplier' => $s->nama_supplier ?: ($s->kode_sup ?: '-'),
                'bill_or_invoice' => $s->sup_invoice ?: ($s->nomor_invoice ?: '-'),
                'km' => $s->posisi_km,
                'amount' => round((float) $s->harga_total, 2),
                'notes' => $s->keterangan ?: '-',
            ];
        }
        usort($combinedRepairs, static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        $unitPayload = $unit ? [
            'lot_name' => $unit->lot_name,
            'nopol_norm' => $plateNorm ?: $unit->lot_name,
            'chassis' => $unit->chassis ?: ($rcRow?->chassis ?? null),
            'keygroup' => $unit->keygroup ?: ($rcRow?->keygroup ?? ''),
            'product_name' => $unit->product_name ?: ($rcRow?->vehicle_type ?? ''),
            'vehicle_year' => $unit->vehicle_year ?? $rcRow?->vehicle_year,
            'location_branch' => $unit->location_branch ?: ($rcRow?->location ?? ''),
            'purchase_value' => $purchaseValue,
            'book_value' => (float) ($unit->book_value ?? 0),
            'purchase_date' => $pDateStr,
            'stnk_date' => $unit->stnk_date ?: ($rcRow?->stnk_date ? substr((string) $rcRow->stnk_date, 0, 10) : null),
            'asr_date' => $unit->asr_date ?: ($rcRow?->asr_date ? substr((string) $rcRow->asr_date, 0, 10) : null),
        ] : [
            'lot_name' => $rcRow->nopol_raw ?: $plateNorm,
            'nopol_norm' => $plateNorm,
            'chassis' => $rcRow->chassis,
            'keygroup' => $rcRow->keygroup,
            'product_name' => $rcRow->vehicle_type,
            'vehicle_year' => $rcRow->vehicle_year,
            'location_branch' => $rcRow->location,
            'purchase_value' => $purchaseValue,
            'book_value' => (float) ($rcRow->book_value ?? 0),
            'purchase_date' => $rcRow->purchase_date ? substr((string) $rcRow->purchase_date, 0, 10) : null,
            'stnk_date' => $rcRow->stnk_date ? substr((string) $rcRow->stnk_date, 0, 10) : null,
            'asr_date' => $rcRow->asr_date ? substr((string) $rcRow->asr_date, 0, 10) : null,
        ];

        return [
            'unit' => $unitPayload,
            'cutoff_date' => $cutoffDate,
            'interest_mode' => $normMode,
            'summary' => [
                'income_rentcar' => $incomeRentcar,
                'paid_count_2026' => $invoices->count(),
                'paid_qty_2026' => $paidQty2026,
                'paid_2026' => $paid2026,
                'total_income' => $totalIncome,
                'service_rentcar' => $serviceRentcar,
                'jo_count_rentcar' => $rentcarServices->count(),
                'service_2026' => $service2026,
                'jo_count_2026' => $odooRepairs->count(),
                'service_total' => $serviceTotal,
                'stnk_cost' => $stnkCost,
                'kir_cost' => $kirCost,
                'insurance_cost' => $insCost,
                'total_cost' => $totalCost,
                'net_income' => $netIncome,
                'purchase_value' => $purchaseValue,
                'interest_rate' => $intCalc['rate_pct'],
                'interest_tier' => $intCalc['year_tier'],
                'interest_age_months' => $intCalc['age_months'],
                'interest_amount' => $intCalc['interest_amount'],
                'purchase_plus_interest' => $purchasePlusInterest,
                'uncovered_cost' => $uncoveredCost,
            ],
            'contracts' => $contracts,
            'invoices' => $invoices,
            'repairs' => $combinedRepairs,
        ];
    }

    /**
     * @return array{0: array<string, object>, 1: array<string, object>, 2: array<int, object>}
     */
    private function loadActiveRentcarMaster(?UcRentcarImport $batch, ?array $onlyChassis = null, ?array $onlyPlates = null): array
    {
        if ($batch === null) {
            return [[], [], []];
        }

        $q = DB::table('uc_rentcar_units')
            ->where('import_id', $batch->id);

        if ($onlyChassis !== null || $onlyPlates !== null) {
            if (empty($onlyChassis) && empty($onlyPlates)) {
                return [[], [], []];
            }
            $q->where(function ($w) use ($onlyChassis, $onlyPlates) {
                if (!empty($onlyChassis)) {
                    $w->orWhereIn('chassis_norm', $onlyChassis);
                }
                if (!empty($onlyPlates)) {
                    $w->orWhereIn('nopol_norm', $onlyPlates);
                }
            });
        }

        $rows = $q->select([
                'id', 'keygroup', 'chassis', 'chassis_norm', 'nopol_raw', 'nopol_norm',
                'vehicle_type', 'vehicle_year', 'customer', 'start_sewa', 'end_sewa',
                'periode_sewa', 'harga_sewa', 'stnk_cost', 'kir_cost', 'insurance_cost',
                'paid_date', 'income_rentcar', 'purchase_value', 'purchase_date', 'book_value',
                'stnk_date', 'asr_date', 'color', 'km', 'location',
            ])
            ->get()
            ->all();

        $byChassis = [];
        $byNopol = [];
        foreach ($rows as $r) {
            $ch = $this->normalizeAlnum($r->chassis_norm ?: $r->chassis);
            $pl = $this->normalizeAlnum($r->nopol_norm ?: $r->nopol_raw);
            if ($ch !== null && !isset($byChassis[$ch])) {
                $byChassis[$ch] = $r;
            }
            if ($pl !== null && !isset($byNopol[$pl])) {
                $byNopol[$pl] = $r;
            }
        }

        return [$byChassis, $byNopol, $rows];
    }

    /**
     * @return array{0: array<string, object>, 1: array<string, object>}
     */
    private function loadActiveRentcarServiceAggregates(?UcRentcarServiceImport $batch, ?array $onlyChassis = null, ?array $onlyPlates = null): array
    {
        if ($batch === null) {
            return [[], []];
        }

        if ($onlyChassis !== null && empty($onlyChassis)) {
            $byChRows = collect();
        } else {
            $chQ = DB::table('uc_rentcar_services')
                ->where('import_id', $batch->id)
                ->whereNotNull('chassis_norm')
                ->where('chassis_norm', '!=', '');
            if ($onlyChassis !== null) {
                $chQ->whereIn('chassis_norm', $onlyChassis);
            }
            $byChRows = $chQ->selectRaw('chassis_norm, COUNT(*) as jo_count, SUM(harga_total) as service_rc')
                ->groupBy('chassis_norm')
                ->get();
        }

        $byCh = [];
        foreach ($byChRows as $r) {
            $byCh[(string) $r->chassis_norm] = $r;
        }

        if ($onlyPlates !== null && empty($onlyPlates)) {
            $byPlRows = collect();
        } else {
            $plQ = DB::table('uc_rentcar_services')
                ->where('import_id', $batch->id)
                ->whereNotNull('nopol_norm')
                ->where('nopol_norm', '!=', '');
            if ($onlyPlates !== null) {
                $plQ->whereIn('nopol_norm', $onlyPlates);
            }
            $byPlRows = $plQ->selectRaw('nopol_norm, COUNT(*) as jo_count, SUM(harga_total) as service_rc')
                ->groupBy('nopol_norm')
                ->get();
        }

        $byPl = [];
        foreach ($byPlRows as $r) {
            $byPl[(string) $r->nopol_norm] = $r;
        }

        return [$byCh, $byPl];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, int>
     */
    private function normalizeYearFilterList(array $filters): array
    {
        $raw = $filters['vehicle_years'] ?? null;
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $v) {
                $s = trim((string) $v);
                if ($s !== '' && strtolower($s) !== 'all' && is_numeric($s)) {
                    $out[] = (int) $s;
                }
            }
        }
        if (empty($out) && isset($filters['vehicle_year'])) {
            $s = trim((string) $filters['vehicle_year']);
            if ($s !== '' && strtolower($s) !== 'all' && is_numeric($s)) {
                $out[] = (int) $s;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param  mixed  $raw
     * @return array<int, string>
     */
    private function normalizeUpperFilterList(mixed $raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $raw = [$trimmed];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $s = strtoupper(trim((string) $v));
            if ($s !== '') {
                $out[] = $s;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param  array<int|string, int>  $yearsMap
     * @param  array<string, int>  $keygroupsMap
     * @param  array<string, int>  $vehicleTypesMap
     */
    private function matchesUnitFilters(
        array $row,
        array $yearsMap,
        array $keygroupsMap,
        array $vehicleTypesMap,
        string $searchUpper
    ): bool {
        if (!empty($yearsMap)) {
            $yr = $row['vehicle_year'] ? (int) $row['vehicle_year'] : 0;
            if (!isset($yearsMap[$yr])) {
                return false;
            }
        }
        if (!empty($keygroupsMap)) {
            $kg = strtoupper(trim((string) ($row['keygroup'] ?? '')));
            if (!isset($keygroupsMap[$kg])) {
                return false;
            }
        }
        if (!empty($vehicleTypesMap)) {
            $vt = strtoupper(trim((string) ($row['product_name'] ?? '')));
            if (!isset($vehicleTypesMap[$vt])) {
                return false;
            }
        }
        return $this->matchesSearch($row, $searchUpper);
    }

    /**
     * Split multi-NOPOL / multi-keyword search input on commas, semicolons, pipes, tabs, or newlines.
     *
     * @return array<int, array{raw: string, alnum: string}>
     */
    public static function parseSearchTerms(string $searchUpper): array
    {
        if (trim($searchUpper) === '') {
            return [];
        }
        $parts = preg_split('/[,;|\r\n\t]+/', strtoupper($searchUpper)) ?: [];
        $terms = [];
        foreach ($parts as $p) {
            $raw = trim($p);
            if ($raw === '') {
                continue;
            }
            $alnum = preg_replace('/[^A-Z0-9]/', '', $raw) ?? '';
            $terms[] = ['raw' => $raw, 'alnum' => $alnum];
        }
        return $terms;
    }

    private function matchesSearch(array $row, string $searchUpper): bool
    {
        $terms = self::parseSearchTerms($searchUpper);
        if (empty($terms)) {
            return true;
        }

        $haystack = strtoupper(implode(' | ', [
            (string) ($row['lot_name'] ?? ''),
            (string) ($row['nopol_norm'] ?? ''),
            (string) ($row['chassis'] ?? ''),
            (string) ($row['keygroup'] ?? ''),
            (string) ($row['product_name'] ?? ''),
            (string) ($row['location_branch'] ?? ''),
            (string) ($row['customer_name'] ?? ''),
            (string) ($row['contract_no'] ?? ''),
        ]));
        $plateAlnum = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($row['nopol_norm'] ?? $row['lot_name'] ?? ''))) ?? '';
        $chassisAlnum = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($row['chassis'] ?? ''))) ?? '';

        foreach ($terms as $t) {
            if (str_contains($haystack, $t['raw'])) {
                return true;
            }
            if (strlen($t['alnum']) >= 3 && (
                ($plateAlnum !== '' && str_contains($plateAlnum, $t['alnum']))
                || ($chassisAlnum !== '' && str_contains($chassisAlnum, $t['alnum']))
            )) {
                return true;
            }
        }

        return false;
    }

    private function emptyKpis(): array
    {
        return [
            'unit_count' => 0,
            'purchase_value' => 0.0,
            'interest_amount' => 0.0,
            'purchase_plus_interest' => 0.0,
            'book_value' => 0.0,
            'income_rentcar' => 0.0,
            'paid_2026' => 0.0,
            'total_income' => 0.0,
            'service_rentcar' => 0.0,
            'service_2026' => 0.0,
            'service_total' => 0.0,
            'stnk_cost' => 0.0,
            'kir_cost' => 0.0,
            'insurance_cost' => 0.0,
            'total_cost' => 0.0,
            'net_income' => 0.0,
            'uncovered_cost' => 0.0,
        ];
    }

    private function accumulateBuckets(array $row, array &$kpis, array &$byYear): void
    {
        $yr = $row['vehicle_year'] ? (int) $row['vehicle_year'] : 0;

        $kpis['unit_count']++;
        $kpis['purchase_value'] += $row['purchase_value'];
        $kpis['interest_amount'] += $row['interest_amount'];
        $kpis['purchase_plus_interest'] += $row['purchase_plus_interest'];
        $kpis['book_value'] += $row['book_value'];
        $kpis['income_rentcar'] += $row['income_rentcar'];
        $kpis['paid_2026'] += $row['paid_2026'];
        $kpis['total_income'] += $row['total_income'];
        $kpis['service_rentcar'] += $row['service_rentcar'];
        $kpis['service_2026'] += $row['service_2026'];
        $kpis['service_total'] += $row['service_total'];
        $kpis['stnk_cost'] += $row['stnk_cost'];
        $kpis['kir_cost'] += $row['kir_cost'];
        $kpis['insurance_cost'] += $row['insurance_cost'];
        $kpis['total_cost'] += $row['total_cost'];
        $kpis['net_income'] += $row['net_income'];
        $kpis['uncovered_cost'] += $row['uncovered_cost'];

        if (!isset($byYear[$yr])) {
            $byYear[$yr] = [
                'vehicle_year' => $yr,
                'label' => $yr > 0 ? "Tahun {$yr}" : 'Tanpa Tahun',
                'unit_count' => 0,
                'purchase_value' => 0.0,
                'interest_amount' => 0.0,
                'purchase_plus_interest' => 0.0,
                'book_value' => 0.0,
                'income_rentcar' => 0.0,
                'paid_2026' => 0.0,
                'total_income' => 0.0,
                'service_rentcar' => 0.0,
                'service_2026' => 0.0,
                'service_total' => 0.0,
                'stnk_cost' => 0.0,
                'kir_cost' => 0.0,
                'insurance_cost' => 0.0,
                'total_cost' => 0.0,
                'net_income' => 0.0,
                'uncovered_cost' => 0.0,
            ];
        }

        $byYear[$yr]['unit_count']++;
        $byYear[$yr]['purchase_value'] += $row['purchase_value'];
        $byYear[$yr]['interest_amount'] += $row['interest_amount'];
        $byYear[$yr]['purchase_plus_interest'] += $row['purchase_plus_interest'];
        $byYear[$yr]['book_value'] += $row['book_value'];
        $byYear[$yr]['income_rentcar'] += $row['income_rentcar'];
        $byYear[$yr]['paid_2026'] += $row['paid_2026'];
        $byYear[$yr]['total_income'] += $row['total_income'];
        $byYear[$yr]['service_rentcar'] += $row['service_rentcar'];
        $byYear[$yr]['service_2026'] += $row['service_2026'];
        $byYear[$yr]['service_total'] += $row['service_total'];
        $byYear[$yr]['stnk_cost'] += $row['stnk_cost'];
        $byYear[$yr]['kir_cost'] += $row['kir_cost'];
        $byYear[$yr]['insurance_cost'] += $row['insurance_cost'];
        $byYear[$yr]['total_cost'] += $row['total_cost'];
        $byYear[$yr]['net_income'] += $row['net_income'];
        $byYear[$yr]['uncovered_cost'] += $row['uncovered_cost'];
    }

    /**
     * Include late-2025 transition Odoo-only repairs (2025-11-30 .. 2025-12-31) that do NOT have
     * a matching legacy Rentcar row in uc_rentcar_services (e.g. JO-BDG/2025/00363).
     * Guarantees zero double-counting while recovering branches that stopped using Rentcar in Dec 2025.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $repAgg
     * @param  \Illuminate\Support\Collection<int, UcPureOdooUnit>  $odooUnits
     * @param  array<int, int>|null  $subsetLotIds
     */
    private function mergeTransitionOdooOnlyRepairs(
        \Illuminate\Support\Collection $repAgg,
        \Illuminate\Support\Collection $odooUnits,
        ?UcRentcarServiceImport $activeServiceBatch,
        ?string $cutoffDate,
        ?array $subsetLotIds
    ): void {
        if ($cutoffDate !== null && $cutoffDate < self::ODOO_REPAIR_TRANSITION_DATE) {
            return;
        }

        $transQ = DB::table('uc_pure_odoo_repairs')
            ->where('effective_date', '<', self::ODOO_CUTOFF_DATE)
            ->where(function ($q) {
                $q->where('effective_date', '>=', self::ODOO_REPAIR_TRANSITION_DATE)
                    ->orWhere('vendor_bill_names', 'like', '%BILLS/2025/12/%')
                    ->orWhere('vendor_bill_names', 'like', '%BILLS/2026/%');
            })
            ->select(['odoo_lot_id', 'jo_date', 'effective_date', 'amount_untaxed', 'amount_tax']);
        if ($cutoffDate !== null) {
            $transQ->where('effective_date', '<=', $cutoffDate);
        }
        if ($subsetLotIds !== null) {
            $transQ->whereIn('odoo_lot_id', !empty($subsetLotIds) ? $subsetLotIds : [-1]);
        }
        $transRows = $transQ->get();
        if ($transRows->isEmpty()) {
            return;
        }

        // Map odoo_lot_id -> normalized chassis & nopol
        $unitKeysByLot = [];
        foreach ($odooUnits as $u) {
            $unitKeysByLot[(int) $u->odoo_lot_id] = [
                'ch' => $this->normalizeAlnum($u->chassis_norm ?: $u->chassis),
                'pl' => $this->normalizeAlnum($u->nopol_norm ?: $u->lot_name),
            ];
        }

        // Load 2025 Rentcar service rows (>= 2025-01-01) for overlap matching (covers backdated Dec-2025 bills too)
        $rcByCh = [];
        $rcByPl = [];
        if ($activeServiceBatch !== null) {
            $rcRows = DB::table('uc_rentcar_services')
                ->where('import_id', $activeServiceBatch->id)
                ->where('tanggal_job', '>=', '2025-01-01')
                ->select(['id', 'chassis_norm', 'nopol_norm', 'tanggal_job', 'harga_total'])
                ->get();
            foreach ($rcRows as $r) {
                $item = [
                    'id' => (int) $r->id,
                    'ts' => strtotime(substr((string) $r->tanggal_job, 0, 10)) ?: 0,
                    'amt' => (float) $r->harga_total,
                ];
                if (!empty($r->chassis_norm)) {
                    $rcByCh[(string) $r->chassis_norm][] = $item;
                }
                if (!empty($r->nopol_norm)) {
                    $rcByPl[(string) $r->nopol_norm][] = $item;
                }
            }
        }

        $usedRcIds = [];
        foreach ($transRows as $tr) {
            $lid = (int) $tr->odoo_lot_id;
            $keys = $unitKeysByLot[$lid] ?? null;
            $candidates = [];
            if ($keys) {
                if ($keys['ch'] && isset($rcByCh[$keys['ch']])) {
                    $candidates = $rcByCh[$keys['ch']];
                } elseif ($keys['pl'] && isset($rcByPl[$keys['pl']])) {
                    $candidates = $rcByPl[$keys['pl']];
                }
            }

            $oAmt = (float) $tr->amount_untaxed;
            $oJoTs = strtotime(substr((string) ($tr->jo_date ?: $tr->effective_date), 0, 10)) ?: 0;
            $oEffTs = strtotime(substr((string) ($tr->effective_date ?: $tr->jo_date), 0, 10)) ?: 0;
            $matched = false;
            foreach ($candidates as $cand) {
                if (isset($usedRcIds[$cand['id']])) {
                    continue;
                }
                $dJo = ($oJoTs > 0 && $cand['ts'] > 0) ? abs($oJoTs - $cand['ts']) / 86400 : 999;
                $dEff = ($oEffTs > 0 && $cand['ts'] > 0) ? abs($oEffTs - $cand['ts']) / 86400 : 999;
                $dayDiff = min($dJo, $dEff);
                if (abs($oAmt - $cand['amt']) <= 50.0 && $dayDiff <= 21.0) {
                    $usedRcIds[$cand['id']] = true;
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                continue;
            }

            $existing = $repAgg->get($lid);
            if ($existing) {
                $existing->jo_count_2026 = (int) $existing->jo_count_2026 + 1;
                $existing->service_2026 = (float) $existing->service_2026 + $oAmt;
                $existing->service_tax_2026 = (float) $existing->service_tax_2026 + (float) $tr->amount_tax;
                if ((string) $tr->effective_date > (string) $existing->last_jo_date) {
                    $existing->last_jo_date = $tr->effective_date;
                }
            } else {
                $repAgg->put($lid, (object) [
                    'odoo_lot_id' => $lid,
                    'jo_count_2026' => 1,
                    'service_2026' => $oAmt,
                    'service_tax_2026' => (float) $tr->amount_tax,
                    'last_jo_date' => $tr->effective_date,
                ]);
            }
        }
    }

    /**
     * Filter single-unit Odoo repairs (>= 2025-11-30) so transition-month (2025-11-30..2025-12-31)
     * rows already present in $rentcarServices are skipped, matching mergeTransitionOdooOnlyRepairs().
     *
     * @param  \Illuminate\Support\Collection<int, mixed>  $rawOdooRepairs
     * @param  \Illuminate\Support\Collection<int, object>  $rentcarServices
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function filterTransitionRepairsAgainstRentcar(
        \Illuminate\Support\Collection $rawOdooRepairs,
        \Illuminate\Support\Collection $rentcarServices
    ): \Illuminate\Support\Collection {
        $lateRc = [];
        foreach ($rentcarServices as $rc) {
            $dt = substr((string) ($rc->tanggal_job ?? ''), 0, 10);
            if ($dt >= '2025-01-01') {
                $lateRc[] = [
                    'id' => (int) ($rc->id ?? 0),
                    'ts' => strtotime($dt) ?: 0,
                    'amt' => (float) ($rc->harga_total ?? 0),
                ];
            }
        }

        $usedRcIds = [];
        return $rawOdooRepairs->filter(function ($rep) use ($lateRc, &$usedRcIds): bool {
            $eff = substr((string) ($rep->effective_date ?? ''), 0, 10);
            if ($eff >= self::ODOO_CUTOFF_DATE) {
                return true;
            }
            $oAmt = (float) ($rep->amount_untaxed ?? 0);
            $oJoTs = strtotime(substr((string) ($rep->jo_date ?: $eff), 0, 10)) ?: 0;
            $oEffTs = strtotime(substr((string) ($eff ?: $rep->jo_date), 0, 10)) ?: 0;
            foreach ($lateRc as $cand) {
                if (isset($usedRcIds[$cand['id']])) {
                    continue;
                }
                $dJo = ($oJoTs > 0 && $cand['ts'] > 0) ? abs($oJoTs - $cand['ts']) / 86400 : 999;
                $dEff = ($oEffTs > 0 && $cand['ts'] > 0) ? abs($oEffTs - $cand['ts']) / 86400 : 999;
                $dayDiff = min($dJo, $dEff);
                if (abs($oAmt - $cand['amt']) <= 50.0 && $dayDiff <= 21.0) {
                    $usedRcIds[$cand['id']] = true;
                    return false;
                }
            }
            return true;
        })->values();
    }

    private function normalizeAlnum(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $n = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        return $n !== '' ? $n : null;
    }
}
