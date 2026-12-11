<?php

namespace App\Services\UncoveredCost;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Generates the Master Uncovered Cost Workbook (.xlsx)
 * Exactly matching uncover_cost_2018_2025_formatted.xlsx:
 *  1. Sheet 'Ringkasan Total' — Per-Year totals with live SUM formulas & pre-calculated cache
 *  2. Sheets 'Tahun YYYY' (Tahun 2026, Tahun 2025, ..., Tahun 2018) —
 *     Exact 39-column layout (A to AM) matching the master template:
 *     - Filled from Odoo: Asset, Contract, Service Cost (Col O), Income Odoo (Col Z)
 *     - Empty columns ready for Manager/Rentcar: STNK (Col P), KIR (Col Q), Insurance (Col R), Income Rentcar (Col Y)
 *     - Live formulas: Total Cost, Net Income, Total Income, Uncovered Cost, UC/DPP
 */
class ReversedManagerTemplateExporter
{
    /**
     * @param  array<string, mixed>  $dataset  Output of PureOdooReportService::buildSummaryDataset()
     */
    public function generateToTempFile(array $dataset): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $refDateStr = !empty($dataset['filters']['cutoff_date'])
            ? (string) $dataset['filters']['cutoff_date']
            : (string) ($dataset['filters']['interest_ref_date'] ?? Carbon::today()->toDateString());
        $cutoffCarbon = Carbon::parse($refDateStr)->startOfDay();
        $cutoffStr = $cutoffCarbon->format('Y-m-d');
        $cutoffExcel = ExcelDate::PHPToExcel($cutoffCarbon);

        $interestMode = PureOdooReportService::normalizeInterestMode($dataset['filters']['interest_mode'] ?? null);
        $manualRates = PureOdooReportService::normalizeManualRates($dataset['filters']['manual_rates'] ?? []);

        $rows = $dataset['rows'];

        // Group vehicles by vehicle_year ascending (lowest year to highest: 1983..2026)
        $byYearRows = [];
        foreach ($rows as $r) {
            $y = $r['vehicle_year'] ? (int) $r['vehicle_year'] : 0;
            $byYearRows[$y][] = $r;
        }
        uksort($byYearRows, static function (int $a, int $b): int {
            if ($a === 0) return 1;
            if ($b === 0) return -1;
            return $a <=> $b;
        });

        // Precompute year sheet titles & total row numbers so Ringkasan Total can link dynamically
        $yearSheetRefs = [];
        foreach ($byYearRows as $yr => $yrUnits) {
            $sheetTitle = $yr > 0 ? "Tahun {$yr}" : 'Tanpa Tahun';
            $sheetTitle = mb_substr($sheetTitle, 0, 31);
            $yearSheetRefs[$yr] = [
                'title' => $sheetTitle,
                'total_row' => count($yrUnits) + 3,
            ];
        }

        // Sheet 1: Ringkasan Total
        $ringkasanSheet = $spreadsheet->getActiveSheet();
        $ringkasanSheet->setTitle('Ringkasan Total');
        $this->populateRingkasanSheet(
            $ringkasanSheet,
            $dataset['by_year'],
            $yearSheetRefs,
            $interestMode,
            $manualRates,
            $cutoffExcel
        );

        // Sheets 2..N: One sheet per Tahun Kendaraan (Tahun 2026, Tahun 2025, ...)
        $sheetRowMap = []; // unit_key => ['sheet' => string, 'row' => int, 'unit' => array]
        foreach ($byYearRows as $yr => $yrUnits) {
            $sheetTitle = $yearSheetRefs[$yr]['title'];
            $yearSheet = new Worksheet($spreadsheet, $sheetTitle);
            $spreadsheet->addSheet($yearSheet);

            $this->populateYearSheet($yearSheet, $yr, $yrUnits, $cutoffStr, $cutoffExcel, $interestMode);

            foreach ($yrUnits as $idx => $u) {
                $sheetRowMap[(string) ($u['unit_key'] ?? ($yr . '_' . $idx))] = [
                    'sheet' => $sheetTitle,
                    'row' => $idx + 3,
                    'unit' => $u,
                ];
            }
        }

        // Optional clean step-by-step Interest Breakdown sheet (Manual mode only):
        //  - <= 10 units exported: include ALL units
        //  - > 10 units exported: pick up to 2 representative sample units per age tier (Yr 1..6 + Yr 7+)
        if ($interestMode === PureOdooReportService::INTEREST_MANUAL && !empty($sheetRowMap)) {
            $simSheet = new Worksheet($spreadsheet, 'Simulasi Bunga');
            $spreadsheet->addSheet($simSheet);
            $this->populateInterestSimulationSheet($simSheet, array_values($sheetRowMap), $manualRates, $cutoffStr);
        }

        $spreadsheet->setActiveSheetIndex(0);

        $tmpFile = tempnam(sys_get_temp_dir(), 'uc_master_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas(false);
        $writer->save($tmpFile);

        return $tmpFile;
    }

    /**
     * Sheet 1: Ringkasan Total (Matching Ringkasan Total of uncover_cost_2018_2025_formatted.xlsx)
     * Includes an editable Manual Interest Rate parameter box (O4:Q12) linked live to every Tahun YYYY sheet.
     *
     * @param  array<int, array{title: string, total_row: int}>  $yearSheetRefs
     * @param  array<int, ?float>  $manualRates
     */
    private function populateRingkasanSheet(
        Worksheet $sh,
        array $byYear,
        array $yearSheetRefs,
        string $interestMode,
        array $manualRates,
        float $cutoffExcel
    ): void {
        $headers = [
            'Tahun Unit',
            'Jumlah Unit',
            'Total Purchase Value (Rp)',
            'Total Purchase + Bunga (Rp)',
            'Service Cost (Rp)',
            'STNK Cost (Rp)',
            'KIR Cost (Rp)',
            'Insurance Cost (Rp)',
            'Total Operational Cost (Rp)',
            'Total Rental Income (Rp)',
            'Net Income (Rp)',
            'Total Uncovered Cost (Rp)',
            '% Recovery',
        ];

        $out = [
            ['RINGKASAN TOTAL UNCOVERED COST KENDARAAN (RENTCAR <= 2025 + ODOO 2026+)'],
            ['Data gabungan: Rentcar (<= 2025-12-31) untuk Income Rentcar, Service JO Rentcar, STNK, KIR, Asuransi + Odoo (>= 2026-01-01) untuk Income 26+, Service JO 26+, dan Asset.'],
            [''],
            $headers,
        ];

        // Sort ascending: lowest year to 2026, with Tanpa Tahun at the end
        $yearsData = $byYear;
        usort($yearsData, static function (array $a, array $b): int {
            $yrA = (int) ($a['vehicle_year'] ?? 0);
            $yrB = (int) ($b['vehicle_year'] ?? 0);
            if ($yrA === 0) return 1;
            if ($yrB === 0) return -1;
            return $yrA <=> $yrB;
        });

        $startRow = 5;
        $r = $startRow;

        $totUnit = 0;
        $totPurchase = 0;
        $totPurchaseInt = 0;
        $totService = 0;
        $totStnk = 0;
        $totKir = 0;
        $totIns = 0;
        $totCost = 0;
        $totIncome = 0;
        $totNet = 0;
        $totUC = 0;

        foreach ($yearsData as $yr => $d) {
            $unitCount = (int) $d['unit_count'];
            $purch = round((float) $d['purchase_value'], 2);
            $purchInt = round((float) ($d['purchase_plus_interest'] ?? $purch), 2);
            $serv = round((float) $d['service_total'], 2);
            $stnk = round((float) ($d['stnk_cost'] ?? 0), 2);
            $kir = round((float) ($d['kir_cost'] ?? 0), 2);
            $ins = round((float) ($d['insurance_cost'] ?? 0), 2);
            $cost = round($serv + $stnk + $kir + $ins, 2);
            $inc = round((float) ($d['total_income'] ?? ($d['paid_2026'] ?? 0)), 2);
            $net = round($inc - $cost, 2);
            $uc = round($purchInt - $net, 2);

            $totUnit += $unitCount;
            $totPurchase += $purch;
            $totPurchaseInt += $purchInt;
            $totService += $serv;
            $totStnk += $stnk;
            $totKir += $kir;
            $totIns += $ins;
            $totCost += $cost;
            $totIncome += $inc;
            $totNet += $net;
            $totUC += $uc;

            $yrKey = (int) ($d['vehicle_year'] ?? 0);
            $sheetRef = $yearSheetRefs[$yrKey] ?? null;
            if ($interestMode === PureOdooReportService::INTEREST_MANUAL && $sheetRef !== null) {
                $escapedTitle = str_replace("'", "''", $sheetRef['title']);
                $purchIntFormula = "='{$escapedTitle}'!AD{$sheetRef['total_row']}";
            } else {
                $purchIntFormula = $purchInt > $purch ? $purchInt : "=C{$r}";
            }

            $out[] = [
                $d['vehicle_year'] > 0 ? (string)$d['vehicle_year'] : 'Tanpa Tahun',
                $unitCount,
                $purch,
                $purchIntFormula, // Purchase + Bunga (linked live to Tahun YYYY sheet in Manual mode)
                $serv,
                $stnk,
                $kir,
                $ins,
                "=E{$r}+F{$r}+G{$r}+H{$r}", // Total Operational Cost
                $inc,
                "=J{$r}-I{$r}", // Net Income = Total Rental Income - Total Operational Cost
                "=D{$r}-K{$r}", // Uncovered Cost = (Purchase + Bunga) - Net Income
                "=IF(C{$r}>0,J{$r}/C{$r},0)", // % Recovery = Income / Purchase Value
            ];
            $r++;
        }

        $endRow = $r - 1;
        $grandRow = $r;

        // Grand Total Row
        $out[] = [
            'TOTAL KESELURUHAN',
            "=SUM(B{$startRow}:B{$endRow})",
            "=SUM(C{$startRow}:C{$endRow})",
            "=SUM(D{$startRow}:D{$endRow})",
            "=SUM(E{$startRow}:E{$endRow})",
            "=SUM(F{$startRow}:F{$endRow})",
            "=SUM(G{$startRow}:G{$endRow})",
            "=SUM(H{$startRow}:H{$endRow})",
            "=SUM(I{$startRow}:I{$endRow})",
            "=SUM(J{$startRow}:J{$endRow})",
            "=SUM(K{$startRow}:K{$endRow})",
            "=SUM(L{$startRow}:L{$endRow})",
            "=IF(C{$grandRow}>0,J{$grandRow}/C{$grandRow},0)",
        ];

        $sh->fromArray($out, null, 'A1', true);

        // Pre-fill calculated cache for viewer compatibility
        $rCheck = $startRow;
        foreach ($yearsData as $d) {
            $purch = round((float) $d['purchase_value'], 2);
            $purchInt = round((float) ($d['purchase_plus_interest'] ?? $purch), 2);
            $serv = round((float) $d['service_total'], 2);
            $stnk = round((float) ($d['stnk_cost'] ?? 0), 2);
            $kir = round((float) ($d['kir_cost'] ?? 0), 2);
            $ins = round((float) ($d['insurance_cost'] ?? 0), 2);
            $cost = round($serv + $stnk + $kir + $ins, 2);
            $inc = round((float) ($d['total_income'] ?? ($d['paid_2026'] ?? 0)), 2);
            $net = round($inc - $cost, 2);
            $uc = round($purchInt - $net, 2);
            $rec = $purch > 0 ? round($inc / $purch, 4) : 0;

            if ($interestMode === PureOdooReportService::INTEREST_MANUAL || $purchInt <= $purch) {
                $sh->getCell("D{$rCheck}")->setCalculatedValue($purchInt);
            }
            $sh->getCell("I{$rCheck}")->setCalculatedValue($cost);
            $sh->getCell("K{$rCheck}")->setCalculatedValue($net);
            $sh->getCell("L{$rCheck}")->setCalculatedValue($uc);
            $sh->getCell("M{$rCheck}")->setCalculatedValue($rec);
            $rCheck++;
        }
        $sh->getCell("B{$grandRow}")->setCalculatedValue($totUnit);
        $sh->getCell("C{$grandRow}")->setCalculatedValue($totPurchase);
        $sh->getCell("D{$grandRow}")->setCalculatedValue($totPurchaseInt);
        $sh->getCell("E{$grandRow}")->setCalculatedValue($totService);
        $sh->getCell("F{$grandRow}")->setCalculatedValue($totStnk);
        $sh->getCell("G{$grandRow}")->setCalculatedValue($totKir);
        $sh->getCell("H{$grandRow}")->setCalculatedValue($totIns);
        $sh->getCell("I{$grandRow}")->setCalculatedValue($totCost);
        $sh->getCell("J{$grandRow}")->setCalculatedValue($totIncome);
        $sh->getCell("K{$grandRow}")->setCalculatedValue($totNet);
        $sh->getCell("L{$grandRow}")->setCalculatedValue($totUC);
        $sh->getCell("M{$grandRow}")->setCalculatedValue($totPurchase > 0 ? round($totIncome / $totPurchase, 4) : 0);

        // Styling
        $sh->mergeCells('A1:M1');
        $sh->mergeCells('A2:M2');
        $sh->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '0F172A']]]);
        $sh->getStyle('A2')->applyFromArray(['font' => ['size' => 10, 'color' => ['rgb' => '64748B']]]);

        // Header style
        $sh->getStyle('A4:M4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sh->getRowDimension(4)->setRowHeight(28);

        // Body border
        $sh->getStyle("A{$startRow}:M{$grandRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
        ]);

        // Format numbers
        $sh->getStyle("B{$startRow}:L{$grandRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
        $sh->getStyle("M{$startRow}:M{$grandRow}")->getNumberFormat()->setFormatCode('0.00%');

        // Grand row style
        $sh->getStyle("A{$grandRow}:M{$grandRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => '0F172A']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0F172A']],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '0F172A']],
            ],
        ]);

        // Auto widths for main summary table
        foreach (range('A', 'M') as $col) {
            $sh->getColumnDimension($col)->setAutoSize(true);
        }

        // Editable Interest Rate & Cut-Off Parameter Box (O4:Q12) linked live to Tahun YYYY formulas
        $modeLabel = match ($interestMode) {
            PureOdooReportService::INTEREST_MANUAL => 'Manual Interest (Y1-Y6 Pro-rata)',
            PureOdooReportService::INTEREST_NONE => 'Tanpa Bunga (0%)',
            PureOdooReportService::INTEREST_OLD => 'Old Interest (Rentcar Tiered)',
            PureOdooReportService::INTEREST_NEW => 'New Interest (5.5% / 7% / 7% + 3.5%)',
            default => strtoupper($interestMode),
        };
        $paramRows = [
            ['PARAMETER BUNGA', 'NILAI', 'METODE'],
            ['Tahun ke-1', ((float) ($manualRates[1] ?? 0.0)) / 100.0, 'Compound (Yr 1-3)'],
            ['Tahun ke-2', ((float) ($manualRates[2] ?? 0.0)) / 100.0, 'Compound (Yr 1-3)'],
            ['Tahun ke-3', ((float) ($manualRates[3] ?? 0.0)) / 100.0, 'Compound (Yr 1-3)'],
            ['Tahun ke-4', ((float) ($manualRates[4] ?? 0.0)) / 100.0, 'Simple PV (Yr 4-6)'],
            ['Tahun ke-5', ((float) ($manualRates[5] ?? 0.0)) / 100.0, 'Simple PV (Yr 4-6)'],
            ['Tahun ke-6', ((float) ($manualRates[6] ?? 0.0)) / 100.0, 'Simple PV (Yr 4-6)'],
            ['Cut-Off Date', $cutoffExcel, 'Acuan Umur Mobil'],
            ['Mode Bunga', $modeLabel, 'Yr 7+ stop (0%)'],
        ];
        $sh->fromArray($paramRows, null, 'O4', true);
        $sh->getStyle('O4:Q4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '312E81']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sh->getStyle('O5:Q12')->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
        ]);
        $sh->getStyle('O5:O12')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => '1E293B']]]);
        $sh->getStyle('P5:P11')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '312E81']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
        ]);
        $sh->getStyle('P5:P10')->getNumberFormat()->setFormatCode('0.00%');
        $sh->getStyle('P11')->getNumberFormat()->setFormatCode('YYYY-MM-DD');
        $sh->getColumnDimension('N')->setWidth(3);
        $sh->getColumnDimension('O')->setWidth(18);
        $sh->getColumnDimension('P')->setWidth(30);
        $sh->getColumnDimension('Q')->setWidth(22);
    }

    /**
     * Sheets 2..N: Exact 39 Columns matching Sheet 'Tahun 2018'..'Tahun 2025' of uncover_cost_2018_2025_formatted.xlsx
     */
    private function populateYearSheet(
        Worksheet $sh,
        int $yr,
        array $units,
        string $cutoffStr,
        float $cutoffExcel,
        string $interestMode
    ): void {
        $unitCount = count($units);
        $titleText = $yr > 0 ? "MOBIL TAHUN {$yr} - {$unitCount} UNIT" : "MOBIL TANPA TAHUN - {$unitCount} UNIT";

        $headers = [
            'NO.',                  // A
            'KEYGROUP',             // B
            'CHASSIS',              // C
            'NOPOL',                // D
            'NOPOL',                // E
            'TYPE CODE',            // F
            'VECHICLE-TYPE',        // G
            'TAHUN',                // H
            'CUSTOMER',             // I
            'START SEWA',           // J
            'END SEWA',             // K
            'PERIODE SEWA',         // L
            'HARGA SEWA (EXC. PPN)',// M
            'HARGA SEWA/ DPP',      // N
            'SERVICE COST',         // O
            'STNK COST',            // P (Empty - Rentcar slot)
            'KIR COST',             // Q (Empty - Rentcar slot)
            'INSURANCE COST',       // R (Empty - Rentcar slot)
            'TOTAL COST',           // S (=O+P+Q+R)
            'CUT OFF',              // T
            'UMUR MOBIL',           // U
            '%COST/DPP (SETAHUN)',  // V
            'PAID',                 // W
            "N'INCOME SUDAH DIBAYAR",// X
            'INCOME (RENTCAR)',     // Y (Empty - Rentcar slot)
            'INCOME (ODOO 26+)',    // Z (Murni Odoo >= 01/01/2026)
            'TOTAL INCOME',         // AA (=Y+Z)
            'NET INCOME',           // AB (=AA-S)
            'PURCHASE VALUE',       // AC
            'PURCHASE + INTEREST',  // AD
            'PURCHASE DATE',        // AE
            'UNCOVERED COST',       // AF (=AD-AB)
            'UC/DPP',               // AG (=AF/AC)
            'BOOK VALUE',           // AH
            'STNK DATE',            // AI
            'ASR DATE',             // AJ
            'COLOR',                // AK
            'LOKASI',               // AL
            'KM',                   // AM
        ];

        $out = [
            [$titleText],
            $headers,
        ];

        $startRow = 3;
        $r = $startRow;
        $calcCache = [];

        foreach ($units as $idx => $u) {
            $num = $idx + 1;
            $purch = round((float) $u['purchase_value'], 2);
            $purchInt = round((float) ($u['purchase_plus_interest'] ?? $purch), 2);
            $serv = round((float) $u['service_total'], 2);
            $stnk = round((float) ($u['stnk_cost'] ?? 0), 2);
            $kir = round((float) ($u['kir_cost'] ?? 0), 2);
            $ins = round((float) ($u['insurance_cost'] ?? 0), 2);
            $totCostRow = round($serv + $stnk + $kir + $ins, 2);
            $incRc = round((float) ($u['income_rentcar'] ?? 0), 2);
            $paid2026 = round((float) ($u['paid_2026'] ?? 0), 2);
            $totIncRow = round($incRc + $paid2026, 2);
            $paidQty = ($u['paid_qty_2026'] ?? 0) > 0 ? (float) $u['paid_qty_2026'] : (($u['paid_count_2026'] ?? 0) > 0 ? (float) $u['paid_count_2026'] : 0);
            $bookVal = round((float) $u['book_value'], 2);
            $mPrice = round((float) $u['monthly_price'], 2);

            // Purchase date to Excel serial (startOfDay so T - AE is exact integer days)
            $pDateVal = null;
            if (!empty($u['purchase_date'])) {
                try {
                    $pDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['purchase_date'])->startOfDay());
                } catch (\Throwable $e) {
                    $pDateVal = null;
                }
            }

            // Start & End Sewa to Excel serial
            $sDateVal = null;
            if (!empty($u['contract_start'])) {
                try {
                    $sDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['contract_start']));
                } catch (\Throwable $e) {}
            }
            $eDateVal = null;
            if (!empty($u['contract_end'])) {
                try {
                    $eDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['contract_end']));
                } catch (\Throwable $e) {}
            }

            // Paid Date to Excel serial
            $paidDateVal = null;
            if (!empty($u['last_paid_period'])) {
                try {
                    $paidDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['last_paid_period']));
                } catch (\Throwable $e) {}
            }

            // STNK & ASR dates
            $stnkDateVal = null;
            if (!empty($u['stnk_date'])) {
                try {
                    $stnkDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['stnk_date']));
                } catch (\Throwable $e) {}
            }
            $asrDateVal = null;
            if (!empty($u['asr_date'])) {
                try {
                    $asrDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['asr_date']));
                } catch (\Throwable $e) {}
            }

            // Pre-calculate cached values
            $netInc = round($totIncRow - $totCostRow, 2);
            $ucVal = round($purchInt - $netInc, 2);
            $ucDpp = $purch > 0 ? round($ucVal / $purch, 4) : 0.0;
            $priceDpp = $purch > 0 ? round($mPrice / $purch, 4) : 0.0;

            $cutoffCellVal = ($interestMode === PureOdooReportService::INTEREST_MANUAL)
                ? "='Ringkasan Total'!\$P\$11"
                : $cutoffExcel;

            $umurFormula = "=IF(AE{$r}>0,MAX(0,(T{$r}-AE{$r})/365*12),IF(H{$r}>1900,MAX(0,(T{$r}-DATE(H{$r},1,1))/365*12),0))";

            if ($interestMode === PureOdooReportService::INTEREST_MANUAL) {
                $adCellVal = "=AC{$r}"
                    . "*(1+'Ringkasan Total'!\$P\$5*MIN(12,MAX(0,U{$r}))/12)"
                    . "*(1+'Ringkasan Total'!\$P\$6*MIN(12,MAX(0,U{$r}-12))/12)"
                    . "*(1+'Ringkasan Total'!\$P\$7*MIN(12,MAX(0,U{$r}-24))/12)"
                    . "+AC{$r}*("
                    . "'Ringkasan Total'!\$P\$8*MIN(12,MAX(0,U{$r}-36))/12"
                    . "+'Ringkasan Total'!\$P\$9*MIN(12,MAX(0,U{$r}-48))/12"
                    . "+'Ringkasan Total'!\$P\$10*MIN(12,MAX(0,U{$r}-60))/12"
                    . ")";
            } elseif ($interestMode === PureOdooReportService::INTEREST_NONE) {
                $adCellVal = "=AC{$r}";
            } else {
                $adCellVal = $purchInt > $purch ? $purchInt : "=AC{$r}";
            }

            $out[] = [
                $num,                                           // A: NO.
                $u['keygroup'] ?? '',                           // B: KEYGROUP
                $u['chassis'] ?? '',                            // C: CHASSIS
                $u['lot_name'] ?? '',                           // D: NOPOL
                $u['nopol_norm'] ?? $u['lot_name'] ?? '',       // E: NOPOL
                $u['keygroup'] ?? '',                           // F: TYPE CODE
                $u['product_name'] ?? '',                       // G: VEHICLE-TYPE
                $u['vehicle_year'] ?? $yr,                      // H: TAHUN
                $u['customer_name'] ?? '',                      // I: CUSTOMER
                $sDateVal,                                      // J: START SEWA
                $eDateVal,                                      // K: END SEWA
                $u['duration_months'] > 0 ? $u['duration_months'] : null, // L: PERIODE SEWA
                $mPrice > 0 ? $mPrice : 0,                      // M: HARGA SEWA (EXC. PPN)
                "=IF(AC{$r}>0,M{$r}/AC{$r},0)",                 // N: HARGA SEWA/ DPP
                $serv,                                          // O: SERVICE COST (Rentcar <=25 + Odoo 26+, incl. PPN)
                $stnk,                                          // P: STNK COST (Rentcar)
                $kir,                                           // Q: KIR COST (Rentcar)
                $ins,                                           // R: INSURANCE COST (Rentcar)
                "=O{$r}+IF(ISNUMBER(P{$r}),P{$r},0)+IF(ISNUMBER(Q{$r}),Q{$r},0)+IF(ISNUMBER(R{$r}),R{$r},0)", // S: TOTAL COST
                $cutoffCellVal,                                 // T: CUT OFF
                $umurFormula,                                   // U: UMUR MOBIL
                "=IF(AND(AC{$r}>0,U{$r}>0),S{$r}/AC{$r}/U{$r}*12,0)", // V: %COST/DPP (SETAHUN)
                $paidDateVal,                                   // W: PAID
                $paidQty > 0 ? $paidQty : 0,                    // X: N'INCOME SUDAH DIBAYAR (Odoo 2026+)
                $incRc > 0 ? $incRc : 0,                        // Y: INCOME (RENTCAR <=25)
                $paid2026,                                      // Z: INCOME (ODOO 26+)
                "=IF(ISNUMBER(Y{$r}),Y{$r},0)+IF(ISNUMBER(Z{$r}),Z{$r},0)", // AA: TOTAL INCOME
                "=AA{$r}-S{$r}",                                // AB: NET INCOME
                $purch,                                         // AC: PURCHASE VALUE
                $adCellVal,                                     // AD: PURCHASE + INTEREST (Live Formula!)
                $pDateVal,                                      // AE: PURCHASE DATE
                "=AD{$r}-AB{$r}",                               // AF: UNCOVERED COST
                "=IF(AC{$r}>0,AF{$r}/AC{$r},0)",                // AG: UC/DPP
                $bookVal,                                       // AH: BOOK VALUE
                $stnkDateVal,                                   // AI: STNK DATE
                $asrDateVal,                                    // AJ: ASR DATE
                $u['color'] ?? '',                              // AK: COLOR
                $u['location_branch'] ?? '',                    // AL: LOKASI
                $u['km'] ?? null,                               // AM: KM
            ];

            // Cache calculated values
            $calcCache["N{$r}"] = $priceDpp;
            $calcCache["S{$r}"] = $totCostRow;
            if ($interestMode === PureOdooReportService::INTEREST_MANUAL) {
                $calcCache["T{$r}"] = $cutoffExcel;
            }
            $calcCache["U{$r}"] = (float) ($u['interest_age_months'] ?? 0.0);
            $calcCache["AA{$r}"] = $totIncRow;
            $calcCache["AB{$r}"] = $netInc;
            if (is_string($adCellVal) && str_starts_with($adCellVal, '=')) {
                $calcCache["AD{$r}"] = $purchInt;
            }
            $calcCache["AF{$r}"] = $ucVal;
            $calcCache["AG{$r}"] = $ucDpp;

            $r++;
        }

        $endRow = $r - 1;
        $totalRow = $r;

        // Year Sheet Total Row
        if ($unitCount > 0) {
            $out[] = [
                'TOTAL',
                null, null, null, null, null, null, null, null, null, null, null,
                "=SUM(M{$startRow}:M{$endRow})",               // M: HARGA SEWA
                null,
                "=SUM(O{$startRow}:O{$endRow})",               // O: SERVICE COST
                "=SUM(P{$startRow}:P{$endRow})",               // P: STNK COST
                "=SUM(Q{$startRow}:Q{$endRow})",               // Q: KIR COST
                "=SUM(R{$startRow}:R{$endRow})",               // R: INSURANCE COST
                "=SUM(S{$startRow}:S{$endRow})",               // S: TOTAL COST
                null, null, null, null, null,
                "=SUM(Y{$startRow}:Y{$endRow})",               // Y: INCOME (RENTCAR)
                "=SUM(Z{$startRow}:Z{$endRow})",               // Z: INCOME (ODOO)
                "=SUM(AA{$startRow}:AA{$endRow})",             // AA: TOTAL INCOME
                "=SUM(AB{$startRow}:AB{$endRow})",             // AB: NET INCOME
                "=SUM(AC{$startRow}:AC{$endRow})",             // AC: PURCHASE VALUE
                "=SUM(AD{$startRow}:AD{$endRow})",             // AD: PURCHASE + INT
                null,
                "=SUM(AF{$startRow}:AF{$endRow})",             // AF: UNCOVERED COST
                "=IF(AC{$totalRow}>0,AF{$totalRow}/AC{$totalRow},0)", // AG: UC/DPP
                "=SUM(AH{$startRow}:AH{$endRow})",             // AH: BOOK VALUE
                null, null, null, null, null,
            ];
        }

        $sh->fromArray($out, null, 'A1', true);

        // Pre-fill calculated cache
        foreach ($calcCache as $coord => $val) {
            $sh->getCell($coord)->setCalculatedValue($val);
        }

        // Title row styling
        $sh->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '0F172A']],
        ]);

        // Header row styling
        $sh->getStyle('A2:AM2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sh->getRowDimension(2)->setRowHeight(28);

        // Highlight EMPTY RENTCAR / MANUAL SLOTS in Soft Yellow (Columns P, Q, R, Y)
        if ($unitCount > 0) {
            $yellowFill = [
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF9C3']], // soft yellow
            ];
            $sh->getStyle("P{$startRow}:R{$endRow}")->applyFromArray($yellowFill);
            $sh->getStyle("Y{$startRow}:Y{$endRow}")->applyFromArray($yellowFill);

            // Highlight ODOO FILLED DATA in Soft Green / Blue
            $sh->getStyle("O{$startRow}:O{$endRow}")->applyFromArray(['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFF7ED']]]); // light orange
            $sh->getStyle("Z{$startRow}:Z{$endRow}")->applyFromArray(['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0FDF4']]]); // light green
            $sh->getStyle("AF{$startRow}:AG{$endRow}")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => '991B1B']]]);

            // Grid borders
            $sh->getStyle("A{$startRow}:AM{$totalRow}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
            ]);

            // Total row styling
            $sh->getStyle("A{$totalRow}:AM{$totalRow}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
                'borders' => [
                    'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0F172A']],
                    'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '0F172A']],
                ],
            ]);

            // Number formatting
            $sh->getStyle("M{$startRow}:S{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
            $sh->getStyle("Y{$startRow}:AD{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
            $sh->getStyle("AF{$startRow}:AH{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
            $sh->getStyle("N{$startRow}:N{$totalRow}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("V{$startRow}:V{$totalRow}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("AG{$startRow}:AG{$totalRow}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("L{$startRow}:L{$endRow}")->getNumberFormat()->setFormatCode('0.0');
            $sh->getStyle("U{$startRow}:U{$endRow}")->getNumberFormat()->setFormatCode('0.00');

            // Date formats
            $sh->getStyle("J{$startRow}:K{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("T{$startRow}:T{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("W{$startRow}:W{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("AE{$startRow}:AE{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("AI{$startRow}:AJ{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
        }

        // Set column widths
        $widths = [
            'A' => 6,   'B' => 16,  'C' => 19,  'D' => 14,  'E' => 13,
            'F' => 16,  'G' => 28,  'H' => 8,   'I' => 24,  'J' => 12,
            'K' => 12,  'L' => 12,  'M' => 16,  'N' => 13,  'O' => 15,
            'P' => 14,  'Q' => 12,  'R' => 16,  'S' => 16,  'T' => 12,
            'U' => 12,  'V' => 15,  'W' => 12,  'X' => 14,  'Y' => 18,
            'Z' => 18,  'AA' => 18, 'AB' => 18, 'AC' => 18, 'AD' => 18,
            'AE' => 13, 'AF' => 18, 'AG' => 12, 'AH' => 16, 'AI' => 12,
            'AJ' => 12, 'AK' => 14, 'AL' => 16, 'AM' => 10,
        ];
        foreach ($widths as $col => $w) {
            $sh->getColumnDimension($col)->setWidth($w);
        }
    }

    /**
     * Dedicated 'Simulasi Bunga' sheet: simple, human-readable year-by-year interest breakdown
     * using clean Excel formulas (=Dasar * Rate * (Bulan/12)) with no complex nested MIN/MAX.
     *  - If total exported vehicles <= 10: shows ALL exported vehicles.
     *  - If total exported vehicles > 10: picks up to 2 sample vehicles per age tier (Yr 1..Yr 6 + Yr 7+).
     *
     * @param  array<int, array{sheet: string, row: int, unit: array<string, mixed>}>  $entries
     * @param  array<int, ?float>  $manualRates
     */
    private function populateInterestSimulationSheet(
        Worksheet $sh,
        array $entries,
        array $manualRates,
        string $cutoffStr
    ): void {
        $totalCount = count($entries);
        $isSampleMode = $totalCount > 10;

        if (!$isSampleMode) {
            $selected = $entries;
        } else {
            // Group by raw age tier (1..6, plus 7 for >72m) preferring units with purchase_value > 0
            $buckets = [1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []];
            foreach ($entries as $e) {
                $u = $e['unit'];
                $pv = (float) ($u['purchase_value'] ?? 0);
                if ($pv <= 0) {
                    continue;
                }
                $rawMonths = $this->computeRawAgeMonths(
                    $u['purchase_date'] ?? null,
                    isset($u['vehicle_year']) ? (int) $u['vehicle_year'] : null,
                    $cutoffStr
                );
                if ($rawMonths <= 0) {
                    continue;
                }
                $tier = $rawMonths > 72.0 ? 7 : min(6, max(1, (int) ceil($rawMonths / 12.0)));
                if (count($buckets[$tier]) < 2) {
                    $buckets[$tier][] = $e;
                }
            }
            $selected = [];
            foreach ($buckets as $list) {
                foreach ($list as $e) {
                    $selected[] = $e;
                }
            }
            if (empty($selected)) {
                $selected = array_slice($entries, 0, min(5, $totalCount));
            }
        }

        $sh->setCellValue('A1', 'RINCIAN PERHITUNGAN MANUAL INTEREST (TAHUN KE-1 s/d TAHUN KE-6)');
        $sh->setCellValue(
            'A2',
            $isSampleMode
                ? "Menampilkan " . count($selected) . " sampel unit mewakili setiap kelompok umur mobil (dari total {$totalCount} unit). Cut-Off: {$cutoffStr}. Tahun 1-3: Compound | Tahun 4-6: Simple dari Purchase Value | Tahun 7+: Stop bunga (0%)."
                : "Menampilkan rincian perhitungan sederhana untuk seluruh " . count($selected) . " unit yang diexport. Cut-Off: {$cutoffStr}. Tahun 1-3: Compound | Tahun 4-6: Simple dari Purchase Value | Tahun 7+: Stop bunga (0%)."
        );
        $sh->mergeCells('A1:G1');
        $sh->mergeCells('A2:G2');
        $sh->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '0F172A']]]);
        $sh->getStyle('A2')->applyFromArray(['font' => ['size' => 9.5, 'color' => ['rgb' => '475569']]]);

        $curRow = 4;
        foreach ($selected as $idx => $e) {
            $u = $e['unit'];
            $sheetRef = "'" . str_replace("'", "''", $e['sheet']) . "'";
            $srcRow = (int) $e['row'];
            $nopol = (string) ($u['nopol_norm'] ?? $u['lot_name'] ?? '-');
            $vehYr = (int) ($u['vehicle_year'] ?? 0);
            $pv = round((float) ($u['purchase_value'] ?? 0), 2);
            $pDate = (string) ($u['purchase_date'] ?? ($vehYr > 1900 ? "{$vehYr}-01-01" : '-'));

            $rawMonths = $this->computeRawAgeMonths(
                $u['purchase_date'] ?? null,
                $vehYr > 0 ? $vehYr : null,
                $cutoffStr
            );
            $cappedMonths = min(72.0, max(0.0, $rawMonths));
            $activeYears = $cappedMonths > 0 ? min(6, max(1, (int) ceil($cappedMonths / 12.0))) : 0;
            $tierLabel = $rawMonths > 72.0
                ? 'Umur > 6 Tahun (Stop Bunga di Thn 6)'
                : ($activeYears > 0 ? "Masuk Tahun ke-{$activeYears}" : 'Umur 0 Bulan');

            // Vehicle header banner
            $sh->setCellValue("A{$curRow}", ($idx + 1) . ". {$nopol} (Tahun {$vehYr}) — {$tierLabel}");
            $sh->setCellValue("D{$curRow}", "Tgl Beli: {$pDate}");
            $sh->setCellValue("E{$curRow}", "Umur (Bln):");
            $sh->setCellValue("F{$curRow}", "={$sheetRef}!U{$srcRow}");
            $sh->getCell("F{$curRow}")->setCalculatedValue($rawMonths);
            $sh->setCellValue("G{$curRow}", "PV: " . number_format($pv, 0, ',', '.'));
            $sh->mergeCells("A{$curRow}:C{$curRow}");
            $sh->getStyle("A{$curRow}:G{$curRow}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            ]);
            $sh->getStyle("F{$curRow}")->getNumberFormat()->setFormatCode('0.00');
            $curRow++;

            // Table sub-header
            $sh->fromArray(
                [['TAHAP', 'METODE', 'BULAN (DARI 12)', 'RATE (%)', 'DASAR HITUNG (RP)', 'BUNGA (RP)', 'SALDO PURCHASE + BUNGA']],
                null,
                "A{$curRow}",
                true
            );
            $sh->getStyle("A{$curRow}:G{$curRow}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '1E293B']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
            ]);
            $curRow++;

            $blockStart = $curRow;
            $runningSaldo = $pv;
            $prevSaldoRow = null;

            if ($activeYears === 0 || $pv <= 0) {
                $sh->setCellValue("A{$curRow}", 'Tahun ke-1');
                $sh->setCellValue("B{$curRow}", 'Belum berumur / PV = 0');
                $sh->setCellValue("C{$curRow}", 0);
                $sh->setCellValue("D{$curRow}", "='Ringkasan Total'!\$P\$5");
                $sh->setCellValue("E{$curRow}", "={$sheetRef}!AC{$srcRow}");
                $sh->setCellValue("F{$curRow}", 0);
                $sh->setCellValue("G{$curRow}", "={$sheetRef}!AC{$srcRow}");
                $sh->getCell("G{$curRow}")->setCalculatedValue($pv);
                $curRow++;
            } else {
                for ($yr = 1; $yr <= $activeYears; $yr++) {
                    $rateRow = 4 + $yr; // Ringkasan Total!P5..P10
                    $rateDec = ((float) ($manualRates[$yr] ?? 0.0)) / 100.0;
                    $offsetMonths = ($yr - 1) * 12;
                    $isFullYear = ($cappedMonths >= ($yr * 12.0));
                    $monthsVal = $isFullYear ? 12.0 : max(0.0, $cappedMonths - $offsetMonths);

                    // Clean human-readable month formula (NO MIN/MAX!)
                    if ($isFullYear) {
                        $bulanCell = 12;
                    } elseif ($offsetMonths === 0) {
                        $bulanCell = "={$sheetRef}!U{$srcRow}";
                    } else {
                        $bulanCell = "={$sheetRef}!U{$srcRow}-{$offsetMonths}";
                    }

                    // Clean human-readable base cell: Yr 1 = PV, Yr 2-3 = previous Saldo (compound), Yr 4-6 = original PV (simple)
                    if ($yr === 1 || $yr >= 4) {
                        $dasarFormula = "={$sheetRef}!AC{$srcRow}";
                        $dasarVal = $pv;
                    } else {
                        $dasarFormula = "=G{$prevSaldoRow}";
                        $dasarVal = $runningSaldo;
                    }

                    // Clean human-readable interest & saldo formulas
                    $bungaFormula = "=E{$curRow}*D{$curRow}*(C{$curRow}/12)";
                    $bungaVal = $dasarVal * $rateDec * ($monthsVal / 12.0);

                    $saldoFormula = ($yr === 1) ? "=E{$curRow}+F{$curRow}" : "=G{$prevSaldoRow}+F{$curRow}";
                    $runningSaldo += $bungaVal;

                    $sh->setCellValue("A{$curRow}", "Tahun ke-{$yr}");
                    $sh->setCellValue("B{$curRow}", $yr <= 3 ? 'Compound (Saldo sblmnya)' : 'Simple (% Purchase Value)');
                    $sh->setCellValue("C{$curRow}", $bulanCell);
                    if (is_string($bulanCell)) {
                        $sh->getCell("C{$curRow}")->setCalculatedValue($monthsVal);
                    }
                    $sh->setCellValue("D{$curRow}", "='Ringkasan Total'!\$P\${$rateRow}");
                    $sh->getCell("D{$curRow}")->setCalculatedValue($rateDec);
                    $sh->setCellValue("E{$curRow}", $dasarFormula);
                    $sh->getCell("E{$curRow}")->setCalculatedValue($dasarVal);
                    $sh->setCellValue("F{$curRow}", $bungaFormula);
                    $sh->getCell("F{$curRow}")->setCalculatedValue($bungaVal);
                    $sh->setCellValue("G{$curRow}", $saldoFormula);
                    $sh->getCell("G{$curRow}")->setCalculatedValue($runningSaldo);

                    $prevSaldoRow = $curRow;
                    $curRow++;
                }

                if ($rawMonths > 72.0) {
                    $sh->setCellValue("A{$curRow}", 'Tahun ke-7+');
                    $sh->setCellValue("B{$curRow}", 'Stop bunga (> 6 tahun = 0%)');
                    $sh->setCellValue("C{$curRow}", 0);
                    $sh->setCellValue("D{$curRow}", 0);
                    $sh->setCellValue("E{$curRow}", 0);
                    $sh->setCellValue("F{$curRow}", 0);
                    $sh->setCellValue("G{$curRow}", "=G{$prevSaldoRow}");
                    $sh->getCell("G{$curRow}")->setCalculatedValue($runningSaldo);
                    $prevSaldoRow = $curRow;
                    $curRow++;
                }
            }

            $blockEnd = $curRow - 1;
            $sh->getStyle("A{$blockStart}:G{$blockEnd}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
            ]);
            $sh->getStyle("C{$blockStart}:C{$blockEnd}")->getNumberFormat()->setFormatCode('0.00');
            $sh->getStyle("D{$blockStart}:D{$blockEnd}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("E{$blockStart}:G{$blockEnd}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00);"-"');
            $sh->getStyle("A{$blockEnd}:G{$blockEnd}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
            ]);

            $curRow++; // blank separator row between vehicles
        }

        $simWidths = ['A' => 16, 'B' => 27, 'C' => 17, 'D' => 12, 'E' => 20, 'F' => 18, 'G' => 24];
        foreach ($simWidths as $col => $w) {
            $sh->getColumnDimension($col)->setWidth($w);
        }
    }

    private function computeRawAgeMonths(?string $purchaseDate, ?int $vehicleYear, string $cutoffStr): float
    {
        try {
            $ref = Carbon::parse($cutoffStr)->startOfDay();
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

        return ($pd->diffInDays($ref) / 365.0) * 12.0;
    }
}
