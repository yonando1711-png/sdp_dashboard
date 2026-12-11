<?php

namespace App\Services\UncoveredCost;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Generates the exact 261-unit Benchmark Excel (.xlsx) matching the 3 sheets
 * and 39-column (A..AM) structure of UNIT BLIND VAN TAHUN 2023, 2025 & 2026 (261 UNIT).xlsx,
 * filled with Live Hybrid values (Rentcar <= 2025 + Odoo 2026+ up to Cut-Off Date)
 * plus a 4th 'Parity Compare' sheet for side-by-side audit.
 */
class Benchmark261Exporter
{
    public const BASELINE_CACHE_FILE = 'app/uc_bench_261_baseline.json';
    public const CUSTOM_EXCEL_FILE = 'app/uc_bench_custom.xlsx';
    public const CUSTOM_META_FILE = 'app/uc_bench_custom.meta.json';

    /**
     * @return array{path: string, name: string, is_custom: bool}
     */
    public function resolveBenchmarkSource(): array
    {
        $customPath = storage_path(self::CUSTOM_EXCEL_FILE);
        $metaPath = storage_path(self::CUSTOM_META_FILE);
        if (is_file($customPath)) {
            $meta = is_file($metaPath) ? json_decode((string) @file_get_contents($metaPath), true) : null;
            $name = is_array($meta) && !empty($meta['original_name'])
                ? (string) $meta['original_name']
                : 'Uploaded Benchmark.xlsx';

            return [
                'path' => $customPath,
                'name' => $name,
                'is_custom' => true,
            ];
        }

        $defaultName = 'UNIT BLIND VAN TAHUN 2023, 2025 & 2026 (261 UNIT).xlsx';

        return [
            'path' => base_path($defaultName),
            'name' => $defaultName,
            'is_custom' => false,
        ];
    }

    public function invalidateBaselineCache(): void
    {
        $cachePath = storage_path(self::BASELINE_CACHE_FILE);
        if (is_file($cachePath)) {
            @unlink($cachePath);
        }
    }

    public function clearCustomBenchmark(): void
    {
        foreach ([self::CUSTOM_EXCEL_FILE, self::CUSTOM_META_FILE, self::BASELINE_CACHE_FILE] as $rel) {
            $p = storage_path($rel);
            if (is_file($p)) {
                @unlink($p);
            }
        }
    }

    /**
     * Load parsed benchmark baseline (default 261-unit file or uploaded custom Excel),
     * cached in storage/app/uc_bench_261_baseline.json keyed by path+mtime+filesize.
     *
     * @return array{version: int, path: string, source_name: string, is_custom: bool, mtime: int, size: int, sheets: array<int, array{title: string, units: array<int, array<string, mixed>>}>, all_chassis: array<int, string>, all_plates: array<int, string>}
     */
    public function loadCachedBaseline(): array
    {
        $src = $this->resolveBenchmarkSource();
        $benchPath = $src['path'];
        if (!is_file($benchPath)) {
            throw new RuntimeException("Benchmark file {$src['name']} not found.");
        }

        $mtime = (int) filemtime($benchPath);
        $size = (int) filesize($benchPath);
        $cachePath = storage_path(self::BASELINE_CACHE_FILE);
        $version = 2;

        if (is_file($cachePath)) {
            $raw = @file_get_contents($cachePath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (
                is_array($decoded)
                && ($decoded['version'] ?? 0) === $version
                && ($decoded['path'] ?? '') === $benchPath
                && ($decoded['is_custom'] ?? null) === $src['is_custom']
                && ($decoded['mtime'] ?? null) === $mtime
                && ($decoded['size'] ?? null) === $size
                && isset($decoded['sheets'], $decoded['all_chassis'], $decoded['all_plates'])
            ) {
                return $decoded;
            }
        }

        ini_set('memory_limit', '1024M');
        $benchSs = IOFactory::load($benchPath);
        $sheets = [];
        $chassisSet = [];
        $plateSet = [];

        foreach ($benchSs->getAllSheets() as $benchSheet) {
            $title = $benchSheet->getTitle();
            if (str_contains(strtolower($title), 'ringkasan') || str_contains(strtolower($title), 'parity compare')) {
                continue;
            }

            $hr = $benchSheet->getHighestRow();
            [$hdrRow, $colMap] = $this->detectSheetColumns($benchSheet, $hr);
            if ($hdrRow === null) {
                continue;
            }

            $units = [];
            for ($r = $hdrRow + 1; $r <= $hr; $r++) {
                $no = $benchSheet->getCell(($colMap['no'] ?? 'A') . $r)->getCalculatedValue();
                if (!is_numeric($no)) {
                    continue;
                }
                $chRaw = (string) $benchSheet->getCell(($colMap['chassis'] ?? 'C') . $r)->getCalculatedValue();
                $plRaw = (string) $benchSheet->getCell(($colMap['nopol_norm'] ?? ($colMap['nopol_raw'] ?? 'E')) . $r)->getCalculatedValue();
                $ch = strtoupper(preg_replace('/[^A-Z0-9]/', '', $chRaw));
                $pl = strtoupper(preg_replace('/[^A-Z0-9]/', '', $plRaw));
                if ($ch === '' && $pl === '') {
                    continue;
                }

                if ($ch !== '') {
                    $chassisSet[$ch] = true;
                }
                if ($pl !== '') {
                    $plateSet[$pl] = true;
                }

                $bRc = round((float) $benchSheet->getCell(($colMap['b_inc_rc'] ?? 'Y') . $r)->getCalculatedValue(), 2);
                $bOd = round((float) $benchSheet->getCell(($colMap['b_inc_od'] ?? 'Z') . $r)->getCalculatedValue(), 2);
                $bTotRaw = $benchSheet->getCell(($colMap['b_inc_tot'] ?? 'AA') . $r)->getCalculatedValue();
                $bTot = is_numeric($bTotRaw) ? round((float) $bTotRaw, 2) : round($bRc + $bOd, 2);

                $units[] = [
                    'no' => (int) $no,
                    'keygroup' => (string) $benchSheet->getCell(($colMap['keygroup'] ?? 'B') . $r)->getCalculatedValue(),
                    'chassis' => $chRaw,
                    'ch_norm' => $ch,
                    'nopol_raw' => (string) $benchSheet->getCell(($colMap['nopol_raw'] ?? 'D') . $r)->getCalculatedValue(),
                    'nopol_norm' => $pl,
                    'type_code' => (string) $benchSheet->getCell(($colMap['type_code'] ?? 'F') . $r)->getCalculatedValue(),
                    'vehicle_type' => (string) $benchSheet->getCell(($colMap['vehicle_type'] ?? 'G') . $r)->getCalculatedValue(),
                    'tahun' => (string) $benchSheet->getCell(($colMap['tahun'] ?? 'H') . $r)->getCalculatedValue(),
                    'b_purch' => round((float) $benchSheet->getCell(($colMap['b_purch'] ?? 'AC') . $r)->getCalculatedValue(), 2),
                    'b_purch_int' => round((float) $benchSheet->getCell(($colMap['b_purch_int'] ?? 'AD') . $r)->getCalculatedValue(), 2),
                    'b_svc' => round((float) $benchSheet->getCell(($colMap['b_svc'] ?? 'O') . $r)->getCalculatedValue(), 2),
                    'b_stnk' => round((float) $benchSheet->getCell(($colMap['b_stnk'] ?? 'P') . $r)->getCalculatedValue(), 2),
                    'b_kir' => round((float) $benchSheet->getCell(($colMap['b_kir'] ?? 'Q') . $r)->getCalculatedValue(), 2),
                    'b_ins' => round((float) $benchSheet->getCell(($colMap['b_ins'] ?? 'R') . $r)->getCalculatedValue(), 2),
                    'b_inc_rc' => $bRc,
                    'b_inc_od' => $bOd,
                    'b_inc_tot' => $bTot,
                ];
            }

            if (!empty($units)) {
                $sheets[] = [
                    'title' => $title,
                    'units' => $units,
                ];
            }
        }

        if (empty($sheets)) {
            throw new RuntimeException("Tidak ada data unit valid pada file {$src['name']}. Pastikan format kolom sesuai template (CHASSIS, NOPOL, PURCHASE VALUE, SERVICE COST, INCOME, dll).");
        }

        $payload = [
            'version' => $version,
            'path' => $benchPath,
            'source_name' => $src['name'],
            'is_custom' => $src['is_custom'],
            'mtime' => $mtime,
            'size' => $size,
            'sheets' => $sheets,
            'all_chassis' => array_keys($chassisSet),
            'all_plates' => array_keys($plateSet),
        ];

        $dir = dirname($cachePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cachePath, json_encode($payload, JSON_UNESCAPED_UNICODE));

        return $payload;
    }

    /**
     * Detect header row & column letters dynamically by header text, with standard A..AM fallbacks.
     *
     * @return array{0: int|null, 1: array<string, string>}
     */
    private function detectSheetColumns(Worksheet $sh, int $maxRow): array
    {
        $scanMax = min($maxRow, 6);
        $highestCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sh->getHighestColumn());
        $scanCols = min($highestCol, 55);

        for ($r = 1; $r <= $scanMax; $r++) {
            $map = [];
            $nopolCols = [];
            for ($c = 1; $c <= $scanCols; $c++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                $hdr = strtoupper(trim((string) $sh->getCell($colLetter . $r)->getValue()));
                $hdrClean = preg_replace('/\s+/', ' ', $hdr);

                if ($hdrClean === 'NO' || $hdrClean === 'NO.') {
                    $map['no'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'KEYGROUP')) {
                    $map['keygroup'] ??= $colLetter;
                } elseif ($hdrClean === 'CHASSIS' || str_contains($hdrClean, 'RANGKA')) {
                    $map['chassis'] ??= $colLetter;
                } elseif ($hdrClean === 'NOPOL') {
                    $nopolCols[] = $colLetter;
                } elseif (str_contains($hdrClean, 'TYPE CODE')) {
                    $map['type_code'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'VECHICLE') || str_contains($hdrClean, 'VEHICLE')) {
                    $map['vehicle_type'] ??= $colLetter;
                } elseif ($hdrClean === 'YEAR' || $hdrClean === 'TAHUN') {
                    $map['tahun'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'SERVICE COST')) {
                    $map['b_svc'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'STNK COST')) {
                    $map['b_stnk'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'KIR COST')) {
                    $map['b_kir'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'INSURANCE COST')) {
                    $map['b_ins'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'INCOME (RENTCAR)')) {
                    $map['b_inc_rc'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'INCOME (ODOO')) {
                    $map['b_inc_od'] ??= $colLetter;
                } elseif ($hdrClean === 'TOTAL INCOME') {
                    $map['b_inc_tot'] ??= $colLetter;
                } elseif ($hdrClean === 'PURCHASE VALUE') {
                    $map['b_purch'] ??= $colLetter;
                } elseif (str_contains($hdrClean, 'PURCHASE + INTEREST')) {
                    $map['b_purch_int'] ??= $colLetter;
                }
            }

            if (isset($map['chassis']) || !empty($nopolCols)) {
                if (!empty($nopolCols)) {
                    $map['nopol_raw'] = $nopolCols[0];
                    $map['nopol_norm'] = $nopolCols[1] ?? $nopolCols[0];
                }
                return [$r, $map];
            }
        }

        return [null, []];
    }

    public function generate(string $cutoffDate, array $dataset): string
    {
        $baseline = $this->loadCachedBaseline();

        $liveByCh = [];
        $liveByPl = [];
        foreach ($dataset['rows'] as $row) {
            $ch = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($row['chassis'] ?? '')));
            $pl = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($row['nopol_norm'] ?? $row['lot_name'])));
            if ($ch !== '') {
                $liveByCh[$ch] = $row;
            }
            if ($pl !== '') {
                $liveByPl[$pl] = $row;
            }
        }

        $cutoffCarbon = Carbon::parse($cutoffDate);
        $cutoffExcel = ExcelDate::PHPToExcel($cutoffCarbon);

        $outSs = new Spreadsheet();
        $outSs->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $compareRows = [];
        $sheetIdx = 0;

        foreach ($baseline['sheets'] as $sheetData) {
            $title = $sheetData['title'];
            $sh = $sheetIdx === 0 ? $outSs->getActiveSheet()->setTitle($title) : $outSs->createSheet()->setTitle($title);
            $sheetIdx++;

            $unitRows = [];
            foreach ($sheetData['units'] as $bVals) {
                $ch = $bVals['ch_norm'];
                $pl = $bVals['nopol_norm'];
                $lr = $liveByCh[$ch] ?? ($liveByPl[$pl] ?? null);
                $unitRows[] = [$bVals, $lr];
                $compareRows[] = [$title, $bVals, $lr];
            }

            $this->populateBenchmarkUnitSheet($sh, $title, $unitRows, $cutoffDate, $cutoffExcel);
        }

        // Sheet 4: Parity Compare
        $cmpSheet = $outSs->createSheet()->setTitle('Parity Compare');
        $this->populateParitySheet($cmpSheet, $compareRows, $cutoffDate);

        $outSs->setActiveSheetIndex(0);

        $tmp = tempnam(sys_get_temp_dir(), 'uc_bench261_') . '.xlsx';
        $writer = new Xlsx($outSs);
        $writer->setPreCalculateFormulas(false);
        $writer->save($tmp);

        return $tmp;
    }

    private function populateBenchmarkUnitSheet(Worksheet $sh, string $title, array $unitRows, string $cutoffDate, float $cutoffExcel): void
    {
        $headers = [
            'NO.',                   // A
            'KEYGROUP',              // B
            'CHASSIS',               // C
            'NOPOL',                 // D
            'NOPOL',                 // E
            'TYPE CODE',             // F
            'VECHICLE-TYPE',         // G
            'TAHUN',                 // H
            'CUSTOMER',              // I
            'START SEWA',            // J
            'END SEWA',              // K
            'PERIODE SEWA',          // L
            'HARGA SEWA (EXC. PPN)', // M
            'HARGA SEWA/ DPP',       // N
            'SERVICE COST',          // O
            'STNK COST',             // P
            'KIR COST',              // Q
            'INSURANCE COST',        // R
            'TOTAL COST',            // S
            'CUT OFF',               // T
            'UMUR MOBIL',            // U
            '%COST/DPP (SETAHUN)',   // V
            'PAID',                  // W
            "N'INCOME SUDAH DIBAYAR",// X
            'INCOME (RENTCAR)',      // Y
            'INCOME (ODOO 26+)',     // Z
            'TOTAL INCOME',          // AA
            'NET INCOME',            // AB
            'PURCHASE VALUE',        // AC
            'PURCHASE + INTEREST',   // AD
            'PURCHASE DATE',         // AE
            'UNCOVERED COST',        // AF
            'UC/DPP',                // AG
            'BOOK VALUE',            // AH
            'STNK DATE',             // AI
            'ASR DATE',              // AJ
            'COLOR',                 // AK
            'KM',                    // AL
            'LOKASI',                // AM
        ];

        $out = [
            ["LIVE SYSTEM EXPORT — {$title} (Cut-Off Odoo <= {$cutoffDate})"],
            $headers,
        ];

        $startRow = 3;
        $r = $startRow;
        $calcCache = [];

        foreach ($unitRows as [$b, $u]) {
            $purch = $u ? round((float) $u['purchase_value'], 2) : 0.0;
            $purchInt = $u ? round((float) ($u['purchase_plus_interest'] ?? $purch), 2) : 0.0;
            $serv = $u ? round((float) $u['service_total'], 2) : 0.0;
            $stnk = $u ? round((float) ($u['stnk_cost'] ?? 0), 2) : 0.0;
            $kir = $u ? round((float) ($u['kir_cost'] ?? 0), 2) : 0.0;
            $ins = $u ? round((float) ($u['insurance_cost'] ?? 0), 2) : 0.0;
            $totCost = round($serv + $stnk + $kir + $ins, 2);
            $incRc = $u ? round((float) ($u['income_rentcar'] ?? 0), 2) : 0.0;
            $paid2026 = $u ? round((float) ($u['paid_2026'] ?? 0), 2) : 0.0;
            $totInc = round($incRc + $paid2026, 2);
            $paidQty = $u ? (float) ($u['paid_qty_2026'] ?? 0) : 0.0;
            $bookVal = $u ? round((float) ($u['book_value'] ?? 0), 2) : 0.0;
            $mPrice = $u ? round((float) ($u['monthly_price'] ?? 0), 2) : 0.0;
            $netInc = round($totInc - $totCost, 2);
            $ucVal = round($purchInt - $netInc, 2);
            $ucDpp = $purch > 0 ? round($ucVal / $purch, 4) : 0.0;
            $priceDpp = $purch > 0 ? round($mPrice / $purch, 4) : 0.0;

            $out[] = [
                $b['no'],                                                   // A
                $u['keygroup'] ?? $b['keygroup'],                           // B
                $u['chassis'] ?? $b['chassis'],                             // C
                $u['lot_name'] ?? $b['nopol_raw'],                          // D
                $u['nopol_norm'] ?? $b['nopol_norm'],                       // E
                $u['keygroup'] ?? $b['type_code'],                          // F
                $u['product_name'] ?? $b['vehicle_type'],                   // G
                $u['vehicle_year'] ?? $b['tahun'],                          // H
                $u['customer_name'] ?? '',                                  // I
                $this->toExcelDate($u['contract_start'] ?? null),           // J
                $this->toExcelDate($u['contract_end'] ?? null),             // K
                ($u && $u['duration_months'] > 0) ? $u['duration_months'] : null, // L
                $mPrice,                                                    // M
                "=IF(AC{$r}>0,M{$r}/AC{$r},0)",                             // N
                $serv,                                                      // O
                $stnk,                                                      // P
                $kir,                                                       // Q
                $ins,                                                       // R
                "=O{$r}+IF(ISNUMBER(P{$r}),P{$r},0)+IF(ISNUMBER(Q{$r}),Q{$r},0)+IF(ISNUMBER(R{$r}),R{$r},0)", // S
                $cutoffExcel,                                               // T
                "=IF(AE{$r}>0,(T{$r}-AE{$r})/365*12,0)",                    // U
                "=IF(AND(AC{$r}>0,U{$r}>0),S{$r}/AC{$r}/U{$r}*12,0)",       // V
                $this->toExcelDate($u['last_paid_period'] ?? null),         // W
                $paidQty,                                                   // X
                $incRc > 0 ? $incRc : 0,                                    // Y
                $paid2026,                                                  // Z
                "=IF(ISNUMBER(Y{$r}),Y{$r},0)+IF(ISNUMBER(Z{$r}),Z{$r},0)", // AA
                "=AA{$r}-S{$r}",                                            // AB
                $purch,                                                     // AC
                $purchInt > $purch ? $purchInt : "=AC{$r}",                 // AD
                $this->toExcelDate($u['purchase_date'] ?? null),            // AE
                "=AD{$r}-AB{$r}",                                           // AF
                "=IF(AC{$r}>0,AF{$r}/AC{$r},0)",                            // AG
                $bookVal,                                                   // AH
                $this->toExcelDate($u['stnk_date'] ?? null),                // AI
                $this->toExcelDate($u['asr_date'] ?? null),                 // AJ
                $u['color'] ?? '',                                          // AK
                $u['km'] ?? null,                                           // AL
                $u['location_branch'] ?? '',                                // AM
            ];

            $calcCache["N{$r}"] = $priceDpp;
            $calcCache["S{$r}"] = $totCost;
            $calcCache["AA{$r}"] = $totInc;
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
        $count = count($unitRows);

        if ($count > 0) {
            $out[] = [
                'TOTAL',
                null, null, null, null, null, null, null, null, null, null, null,
                "=SUM(M{$startRow}:M{$endRow})",
                null,
                "=SUM(O{$startRow}:O{$endRow})",
                "=SUM(P{$startRow}:P{$endRow})",
                "=SUM(Q{$startRow}:Q{$endRow})",
                "=SUM(R{$startRow}:R{$endRow})",
                "=SUM(S{$startRow}:S{$endRow})",
                null, null, null, null, null,
                "=SUM(Y{$startRow}:Y{$endRow})",
                "=SUM(Z{$startRow}:Z{$endRow})",
                "=SUM(AA{$startRow}:AA{$endRow})",
                "=SUM(AB{$startRow}:AB{$endRow})",
                "=SUM(AC{$startRow}:AC{$endRow})",
                "=SUM(AD{$startRow}:AD{$endRow})",
                null,
                "=SUM(AF{$startRow}:AF{$endRow})",
                "=IF(AC{$totalRow}>0,AF{$totalRow}/AC{$totalRow},0)",
                "=SUM(AH{$startRow}:AH{$endRow})",
                null, null, null, null, null,
            ];
        }

        $sh->fromArray($out, null, 'A1', false);
        foreach ($calcCache as $coord => $val) {
            $sh->getCell($coord)->setCalculatedValue($val);
        }

        $sh->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '0F172A']]]);
        $sh->getStyle('A2:AM2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sh->getRowDimension(2)->setRowHeight(28);

        if ($count > 0) {
            $sh->getStyle("A{$startRow}:AM{$totalRow}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
            ]);
            $sh->getStyle("A{$totalRow}:AM{$totalRow}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
                'borders' => [
                    'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0F172A']],
                    'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '0F172A']],
                ],
            ]);
            $sh->getStyle("M{$startRow}:S{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
            $sh->getStyle("Y{$startRow}:AD{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
            $sh->getStyle("AF{$startRow}:AH{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
            $sh->getStyle("N{$startRow}:N{$totalRow}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("V{$startRow}:V{$totalRow}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("AG{$startRow}:AG{$totalRow}")->getNumberFormat()->setFormatCode('0.00%');
            $sh->getStyle("J{$startRow}:K{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("T{$startRow}:T{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("W{$startRow}:W{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("AE{$startRow}:AE{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
            $sh->getStyle("AI{$startRow}:AJ{$endRow}")->getNumberFormat()->setFormatCode('YYYY-MM-DD');
        }

        foreach ([
            'A'=>6,'B'=>16,'C'=>19,'D'=>14,'E'=>13,'F'=>16,'G'=>28,'H'=>8,'I'=>24,
            'J'=>12,'K'=>12,'L'=>12,'M'=>16,'N'=>13,'O'=>15,'P'=>14,'Q'=>12,'R'=>16,
            'S'=>16,'T'=>12,'U'=>12,'V'=>15,'W'=>12,'X'=>14,'Y'=>18,'Z'=>18,'AA'=>18,
            'AB'=>18,'AC'=>18,'AD'=>18,'AE'=>13,'AF'=>18,'AG'=>12,'AH'=>16,'AI'=>12,
            'AJ'=>12,'AK'=>14,'AL'=>10,'AM'=>16,
        ] as $col => $w) {
            $sh->getColumnDimension($col)->setWidth($w);
        }
    }

    private function populateParitySheet(Worksheet $sh, array $compareRows, string $cutoffDate): void
    {
        $out = [
            ["PARITY COMPARE — USER BENCHMARK (261 UNIT) VS LIVE SYSTEM (@ {$cutoffDate})"],
            ['Selisih = Live System - Benchmark User. Kolom warna merah/kuning menandakan ada perbedaan untuk diaudit.'],
            [''],
            [
                'SHEET', 'NOPOL', 'CHASSIS',
                'BENCH INC RC', 'LIVE INC RC', 'DIFF INC RC',
                'BENCH INC ODOO', 'LIVE INC ODOO', 'DIFF INC ODOO',
                'BENCH TOTAL INC', 'LIVE TOTAL INC', 'DIFF TOTAL INC',
                'BENCH SVC', 'LIVE SVC (RC+26+)', 'DIFF SVC',
                'BENCH STNK', 'LIVE STNK', 'BENCH KIR', 'LIVE KIR', 'BENCH INS', 'LIVE INS',
            ],
        ];

        $r = 5;
        foreach ($compareRows as [$sheetTitle, $b, $u]) {
            $lRc = $u ? round((float) ($u['income_rentcar'] ?? 0), 2) : 0.0;
            $lOd = $u ? round((float) ($u['paid_2026'] ?? 0), 2) : 0.0;
            $lTot = round($lRc + $lOd, 2);
            $lSvc = $u ? round((float) ($u['service_total'] ?? 0), 2) : 0.0;
            $lStnk = $u ? round((float) ($u['stnk_cost'] ?? 0), 2) : 0.0;
            $lKir = $u ? round((float) ($u['kir_cost'] ?? 0), 2) : 0.0;
            $lIns = $u ? round((float) ($u['insurance_cost'] ?? 0), 2) : 0.0;

            $out[] = [
                $sheetTitle,
                $b['nopol_norm'],
                $b['chassis'],
                $b['b_inc_rc'],
                $lRc,
                "=E{$r}-D{$r}",
                $b['b_inc_od'],
                $lOd,
                "=H{$r}-G{$r}",
                $b['b_inc_tot'],
                $lTot,
                "=K{$r}-J{$r}",
                $b['b_svc'],
                $lSvc,
                "=N{$r}-M{$r}",
                $b['b_stnk'],
                $lStnk,
                $b['b_kir'],
                $lKir,
                $b['b_ins'],
                $lIns,
            ];
            $r++;
        }

        $endRow = $r - 1;
        $out[] = [
            'TOTAL', null, null,
            "=SUM(D5:D{$endRow})", "=SUM(E5:E{$endRow})", "=SUM(F5:F{$endRow})",
            "=SUM(G5:G{$endRow})", "=SUM(H5:H{$endRow})", "=SUM(I5:I{$endRow})",
            "=SUM(J5:J{$endRow})", "=SUM(K5:K{$endRow})", "=SUM(L5:L{$endRow})",
            "=SUM(M5:M{$endRow})", "=SUM(N5:N{$endRow})", "=SUM(O5:O{$endRow})",
            "=SUM(P5:P{$endRow})", "=SUM(Q5:Q{$endRow})", "=SUM(R5:R{$endRow})",
            "=SUM(S5:S{$endRow})", "=SUM(T5:T{$endRow})", "=SUM(U5:U{$endRow})",
        ];

        $sh->fromArray($out, null, 'A1', false);
        $totRow = $endRow + 1;
        $sh->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 13]]);
        $sh->getStyle('A4:U4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sh->getStyle("D5:U{$totRow}")->getNumberFormat()->setFormatCode('#,##0;(#,##0);"-"');
        $sh->getStyle("A{$totRow}:U{$totRow}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
        ]);
        foreach (range('A', 'U') as $col) {
            $sh->getColumnDimension($col)->setWidth($col === 'C' ? 20 : 15);
        }
    }

    private function toExcelDate(?string $dateStr): ?float
    {
        if (empty($dateStr)) {
            return null;
        }
        try {
            return ExcelDate::PHPToExcel(Carbon::parse($dateStr));
        } catch (\Throwable) {
            return null;
        }
    }
}
