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

        $cutoffStr = !empty($dataset['filters']['cutoff_date'])
            ? Carbon::parse($dataset['filters']['cutoff_date'])->format('Y-m-d')
            : '2026-12-31';
        $cutoffCarbon = Carbon::parse($cutoffStr);
        $cutoffExcel = ExcelDate::PHPToExcel($cutoffCarbon);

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

        // Sheet 1: Ringkasan Total
        $ringkasanSheet = $spreadsheet->getActiveSheet();
        $ringkasanSheet->setTitle('Ringkasan Total');
        $this->populateRingkasanSheet($ringkasanSheet, $dataset['by_year']);

        // Sheets 2..N: One sheet per Tahun Kendaraan (Tahun 2026, Tahun 2025, ...)
        foreach ($byYearRows as $yr => $yrUnits) {
            $sheetTitle = $yr > 0 ? "Tahun {$yr}" : 'Tanpa Tahun';
            $sheetTitle = mb_substr($sheetTitle, 0, 31);
            $yearSheet = new Worksheet($spreadsheet, $sheetTitle);
            $spreadsheet->addSheet($yearSheet);

            $this->populateYearSheet($yearSheet, $yr, $yrUnits, $cutoffStr, $cutoffExcel);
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
     */
    private function populateRingkasanSheet(Worksheet $sh, array $byYear): void
    {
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

            $out[] = [
                $d['vehicle_year'] > 0 ? (string)$d['vehicle_year'] : 'Tanpa Tahun',
                $unitCount,
                $purch,
                $purchInt > $purch ? $purchInt : "=C{$r}", // Purchase + Bunga (or = Purchase Value if 0%)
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

            if ($purchInt <= $purch) {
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

        // Auto widths
        foreach (range('A', 'M') as $col) {
            $sh->getColumnDimension($col)->setAutoSize(true);
        }
    }

    /**
     * Sheets 2..N: Exact 39 Columns matching Sheet 'Tahun 2018'..'Tahun 2025' of uncover_cost_2018_2025_formatted.xlsx
     */
    private function populateYearSheet(Worksheet $sh, int $yr, array $units, string $cutoffStr, float $cutoffExcel): void
    {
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

            // Purchase date to Excel serial
            $pDateVal = null;
            if (!empty($u['purchase_date'])) {
                try {
                    $pDateVal = ExcelDate::PHPToExcel(Carbon::parse($u['purchase_date']));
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
                $serv,                                          // O: SERVICE COST (Rentcar <=25 + Odoo 26+)
                $stnk,                                          // P: STNK COST (Rentcar)
                $kir,                                           // Q: KIR COST (Rentcar)
                $ins,                                           // R: INSURANCE COST (Rentcar)
                "=O{$r}+IF(ISNUMBER(P{$r}),P{$r},0)+IF(ISNUMBER(Q{$r}),Q{$r},0)+IF(ISNUMBER(R{$r}),R{$r},0)", // S: TOTAL COST
                $cutoffExcel,                                   // T: CUT OFF
                "=IF(AE{$r}>0,MAX(0,(T{$r}-AE{$r})/365*12),0)", // U: UMUR MOBIL
                "=IF(AND(AC{$r}>0,U{$r}>0),S{$r}/AC{$r}/U{$r}*12,0)", // V: %COST/DPP (SETAHUN)
                $paidDateVal,                                   // W: PAID
                $paidQty > 0 ? $paidQty : 0,                    // X: N'INCOME SUDAH DIBAYAR (Odoo 2026+)
                $incRc > 0 ? $incRc : 0,                        // Y: INCOME (RENTCAR <=25)
                $paid2026,                                      // Z: INCOME (ODOO 26+)
                "=IF(ISNUMBER(Y{$r}),Y{$r},0)+IF(ISNUMBER(Z{$r}),Z{$r},0)", // AA: TOTAL INCOME
                "=AA{$r}-S{$r}",                                // AB: NET INCOME
                $purch,                                         // AC: PURCHASE VALUE
                $purchInt > $purch ? $purchInt : "=AC{$r}",     // AD: PURCHASE + INTEREST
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
            $calcCache["AA{$r}"] = $totIncRow;
            $calcCache["AB{$r}"] = $netInc;
            if ($purchInt <= $purch) {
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
            $sh->getStyle("U{$startRow}:U{$endRow}")->getNumberFormat()->setFormatCode('0.0');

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
}
