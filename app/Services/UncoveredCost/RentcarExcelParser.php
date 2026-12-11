<?php

namespace App\Services\UncoveredCost;

use DateTimeImmutable;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use ZipArchive;

/**
 * Parses Rentcar Master Workbook (.xlsx) into normalized UcRentcarUnit payloads
 * alongside per-sheet counts and data-quality anomaly flags.
 */
class RentcarExcelParser
{
    /** @var array<string, string> */
    private const HEADER_FIELD_MAP = [
        'NO.' => 'source_no',
        'NO' => 'source_no',
        'KEYGROUP' => 'keygroup',
        'CHASSIS' => 'chassis',
        'VECHICLE-TYPE' => 'vehicle_type',
        'VEHICLE-TYPE' => 'vehicle_type',
        'VEHICLE TYPE' => 'vehicle_type',
        'TAHUN' => 'vehicle_year',
        'YEAR' => 'vehicle_year',
        'CUSTOMER' => 'customer',
        'START SEWA' => 'start_sewa',
        'END SEWA' => 'end_sewa',
        'PERIODE SEWA' => 'periode_sewa',
        'HARGA SEWA (EXC. PPN)' => 'harga_sewa',
        'HARGA SEWA (EXC PPN)' => 'harga_sewa',
        'HARGA SEWA/ DPP' => 'harga_sewa_dpp',
        'HARGA SEWA / DPP' => 'harga_sewa_dpp',
        'SERVICE COST' => 'service_cost',
        'STNK COST' => 'stnk_cost',
        'KIR COST' => 'kir_cost',
        'INSURANCE COST' => 'insurance_cost',
        'TOTAL COST' => 'total_cost',
        'CUT OFF' => 'cut_off_date',
        'UMUR MOBIL' => 'umur_mobil',
        '%COST/DPP (SETAHUN)' => 'pct_cost_dpp_year',
        'PAID' => 'paid_raw',
        "N'INCOME SUDAH DIBAYAR" => 'n_income_paid',
        'N INCOME SUDAH DIBAYAR' => 'n_income_paid',
        'INCOME (RENTCAR)' => 'income_rentcar',
        'INCOME (ODOO)' => 'income_odoo_raw',
        'INCOME (ODOO 26+)' => 'income_odoo_raw',
        'PURCHASE VALUE' => 'purchase_value',
        'PURCHASE + INTEREST' => 'purchase_plus_interest',
        'PURCHASE DATE' => 'purchase_date',
        'BOOK VALUE' => 'book_value',
        'STNK DATE' => 'stnk_date',
        'ASR DATE' => 'asr_date',
        'COLOR' => 'color',
        'KM' => 'km',
        'LOKASI' => 'location',
        'LOCATION' => 'location',
        'TYPE CODE' => 'type_code',
    ];

    /** @var array<int, string> */
    private const EXCEL_ERROR_TOKENS = [
        '#VALUE!', '#N/A', '#REF!', '#DIV/0!', '#NAME?', '#NUM!', '#NULL!', '#GETTING_DATA',
    ];

    /**
     * Parse an uploaded Rentcar Excel workbook.
     *
     * @return array{
     *     file_hash: string,
     *     total_rows: int,
     *     sheet_counts: array<string, int>,
     *     skipped_sheets: array<int, array{name: string, reason: string}>,
     *     warnings: array<string, mixed>,
     *     rows: array<int, array<string, mixed>>
     * }
     */
    public function parse(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("Excel file not found: {$filePath}");
        }

        $fileHash = hash_file('sha256', $filePath);
        if ($fileHash === false) {
            throw new RuntimeException("Unable to hash Excel file: {$filePath}");
        }

        $sheetsData = $this->isZipWorkbook($filePath)
            ? $this->readXlsxViaZip($filePath)
            : $this->readViaPhpSpreadsheet($filePath);

        $rows = [];
        $sheetCounts = [];
        $skippedSheets = [];

        foreach ($sheetsData as $sheet) {
            $name = $sheet['name'];
            if ($sheet['state'] !== 'visible') {
                $skippedSheets[] = ['name' => $name, 'reason' => "state={$sheet['state']}"];
                continue;
            }
            if (!preg_match('/^Tahun\s+\d{4}$/i', trim($name))) {
                $skippedSheets[] = ['name' => $name, 'reason' => 'name does not match Tahun YYYY'];
                continue;
            }

            $parsedSheetRows = $this->parseSheetRows($name, $sheet['rows']);
            $sheetCounts[$name] = count($parsedSheetRows);
            array_push($rows, ...$parsedSheetRows);
        }

        if (empty($sheetCounts)) {
            throw new RuntimeException('No visible "Tahun YYYY" worksheets found in the uploaded workbook.');
        }

        $warnings = $this->detectAnomaliesAndAttach($rows);

        return [
            'file_hash' => $fileHash,
            'total_rows' => count($rows),
            'sheet_counts' => $sheetCounts,
            'skipped_sheets' => $skippedSheets,
            'warnings' => $warnings,
            'rows' => $rows,
        ];
    }

    /**
     * Summarize a parse result cleanly for JSON/session preview storage without full row payload.
     */
    public function buildPreviewSummary(array $parsed): array
    {
        return [
            'file_hash' => $parsed['file_hash'],
            'total_rows' => $parsed['total_rows'],
            'sheet_counts' => $parsed['sheet_counts'],
            'skipped_sheets' => $parsed['skipped_sheets'],
            'warnings' => $parsed['warnings'],
            'sample_rows' => array_slice(array_map(static function (array $row): array {
                return [
                    'sheet_name' => $row['sheet_name'],
                    'source_row' => $row['source_row'],
                    'source_no' => $row['source_no'],
                    'nopol_raw' => $row['nopol_raw'],
                    'nopol_norm' => $row['nopol_norm'],
                    'chassis_norm' => $row['chassis_norm'],
                    'customer' => $row['customer'],
                    'harga_sewa' => $row['harga_sewa'],
                    'income_rentcar' => $row['income_rentcar'],
                    'purchase_value' => $row['purchase_value'],
                    'paid_raw' => $row['paid_raw'],
                    'paid_date' => $row['paid_date'],
                    'anomalies' => $row['anomalies_json'] ? json_decode($row['anomalies_json'], true) : [],
                ];
            }, $parsed['rows']), 0, 10),
        ];
    }

    private function isZipWorkbook(string $filePath): bool
    {
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return false;
        }
        $magic = fread($fh, 2);
        fclose($fh);

        return $magic === 'PK';
    }

    /**
     * Fast, low-memory XLSX reader using native ZipArchive + SimpleXML.
     * Reads cached formula results (<v>) without PhpSpreadsheet ACL/formula overhead.
     *
     * @return array<int, array{name: string, state: string, rows: array<int, array<string, mixed>>}>
     */
    private function readXlsxViaZip(string $filePath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('Unable to open .xlsx archive.');
        }

        try {
            $wbContent = $zip->getFromName('xl/workbook.xml');
            $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($wbContent === false || $relsContent === false) {
                throw new RuntimeException('Invalid .xlsx workbook metadata.');
            }

            $wbXml = simplexml_load_string($wbContent);
            $relsXml = simplexml_load_string($relsContent);
            if ($wbXml === false || $relsXml === false) {
                throw new RuntimeException('Corrupted .xlsx workbook XML.');
            }

            $relMap = [];
            foreach ($relsXml->Relationship as $rel) {
                $relMap[(string) $rel['Id']] = (string) $rel['Target'];
            }

            $sharedStrings = $this->loadSharedStrings($zip);
            $result = [];

            foreach ($wbXml->sheets->sheet as $sh) {
                $attrs = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string) ($attrs['id'] ?? '');
                $target = ltrim($relMap[$rId] ?? '', '/');
                if ($target !== '' && !str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }

                $name = (string) $sh['name'];
                $state = (string) ($sh['state'] ?? 'visible');

                // Skip loading XML for hidden or non-Tahun sheets
                if ($state !== 'visible' || !preg_match('/^Tahun\s+\d{4}$/i', trim($name))) {
                    $result[] = ['name' => $name, 'state' => $state, 'rows' => []];
                    continue;
                }

                $sheetXmlStr = $zip->getFromName($target);
                if ($sheetXmlStr === false) {
                    throw new RuntimeException("Missing worksheet XML for {$name} ({$target}).");
                }

                $wsXml = simplexml_load_string($sheetXmlStr);
                if ($wsXml === false) {
                    throw new RuntimeException("Corrupted worksheet XML for {$name}.");
                }

                $sheetRows = [];
                foreach ($wsXml->sheetData->row as $rowEl) {
                    $rowNum = (int) $rowEl['r'];
                    $cells = [];
                    foreach ($rowEl->c as $c) {
                        $ref = (string) $c['r'];
                        $col = preg_replace('/\d+/', '', $ref);
                        $cells[$col] = $this->extractXmlCellValue($c, $sharedStrings);
                    }
                    $sheetRows[$rowNum] = $cells;
                }

                $result[] = [
                    'name' => $name,
                    'state' => $state,
                    'rows' => $sheetRows,
                ];
            }

            return $result;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<int, string>
     */
    private function loadSharedStrings(ZipArchive $zip): array
    {
        $ssData = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssData === false) {
            return [];
        }

        $ssXml = simplexml_load_string($ssData);
        if ($ssXml === false) {
            return [];
        }

        $strings = [];
        foreach ($ssXml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;
            } elseif (isset($si->r)) {
                $buf = '';
                foreach ($si->r as $r) {
                    $buf .= (string) $r->t;
                }
                $strings[] = $buf;
            } else {
                $strings[] = '';
            }
        }

        return $strings;
    }

    private function extractXmlCellValue(\SimpleXMLElement $c, array $sharedStrings): mixed
    {
        $type = (string) ($c['t'] ?? 'n');

        if ($type === 's') {
            $idx = (int) $c->v;
            return $sharedStrings[$idx] ?? null;
        }
        if ($type === 'inlineStr') {
            if (isset($c->is->t)) {
                return (string) $c->is->t;
            }
            if (isset($c->is->r)) {
                $buf = '';
                foreach ($c->is->r as $r) {
                    $buf .= (string) $r->t;
                }
                return $buf;
            }
            return null;
        }
        if ($type === 'str' || $type === 'e') {
            return isset($c->v) ? (string) $c->v : null;
        }
        if ($type === 'b') {
            return ((string) $c->v) === '1';
        }

        return isset($c->v) ? (string) $c->v : null;
    }

    /**
     * Fallback reader for legacy binary .xls workbooks.
     *
     * @return array<int, array{name: string, state: string, rows: array<int, array<string, mixed>>}>
     */
    private function readViaPhpSpreadsheet(string $filePath): array
    {
        $reader = IOFactory::createReaderForFile($filePath);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }
        $spreadsheet = $reader->load($filePath);
        $result = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $name = $sheet->getTitle();
            $state = $sheet->getSheetState() === Worksheet::SHEETSTATE_VISIBLE ? 'visible' : $sheet->getSheetState();

            if ($state !== 'visible' || !preg_match('/^Tahun\s+\d{4}$/i', trim($name))) {
                $result[] = ['name' => $name, 'state' => $state, 'rows' => []];
                continue;
            }

            $rawRows = $sheet->toArray(null, false, false, true);
            $result[] = [
                'name' => $name,
                'state' => $state,
                'rows' => $rawRows,
            ];
        }

        return $result;
    }

    /**
     * Map R2 headers and extract all numeric-NO data rows for one sheet.
     *
     * @param array<int, array<string, mixed>> $sheetRows
     * @return array<int, array<string, mixed>>
     */
    private function parseSheetRows(string $sheetName, array $sheetRows): array
    {
        $headerRow = $sheetRows[2] ?? ($sheetRows[1] ?? []);
        $colMap = $this->resolveHeaderColumnMap($headerRow);

        $rows = [];
        foreach ($sheetRows as $rowNum => $cells) {
            if ($rowNum < 3) {
                continue;
            }

            $noCol = $colMap['source_no'] ?? 'A';
            $rawNo = trim((string) ($cells[$noCol] ?? ''));
            if ($rawNo === '' || !is_numeric($rawNo)) {
                continue;
            }

            $rows[] = $this->mapSingleRow($sheetName, (int) $rowNum, $cells, $colMap);
        }

        return $rows;
    }

    /**
     * Map Excel column letters (A, B, ...) to DB field names from row 2 headers.
     * Handles the duplicate NOPOL columns (D=raw, E=normalized) and adjacent unlabeled type_code column (F).
     *
     * @param array<string, mixed> $headerRow
     * @return array<string, string> field_name => col_letter
     */
    private function resolveHeaderColumnMap(array $headerRow): array
    {
        $map = [];
        $nopolCount = 0;
        $secondNopolCol = null;

        foreach ($headerRow as $col => $rawLabel) {
            $label = strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($rawLabel ?? ''))));

            if ($label === 'NOPOL') {
                $nopolCount++;
                if ($nopolCount === 1) {
                    $map['nopol_raw'] = $col;
                } elseif ($nopolCount === 2) {
                    $map['nopol_norm'] = $col;
                    $secondNopolCol = $col;
                }
                continue;
            }

            if ($label === '' && $secondNopolCol !== null && !isset($map['type_code'])) {
                $map['type_code'] = $col;
                $secondNopolCol = null;
                continue;
            }

            $secondNopolCol = null;

            if (isset(self::HEADER_FIELD_MAP[$label]) && !isset($map[self::HEADER_FIELD_MAP[$label]])) {
                $map[self::HEADER_FIELD_MAP[$label]] = $col;
            }
        }

        return $map;
    }

    private function mapSingleRow(string $sheetName, int $rowNum, array $cells, array $colMap): array
    {
        $get = static fn (string $field): mixed => isset($colMap[$field]) ? ($cells[$colMap[$field]] ?? null) : null;

        $chassis = $this->cleanString($get('chassis'));
        $nopolRaw = $this->cleanString($get('nopol_raw'));
        $nopolNormCell = $this->cleanString($get('nopol_norm'));
        $nopolNorm = $this->normalizePlate($nopolNormCell ?: $nopolRaw);
        $chassisNorm = $this->normalizeChassis($chassis);

        $paidRaw = $this->cleanString($get('paid_raw'));
        $paidDate = $this->parseExcelDate($paidRaw);

        // Preserve non-error raw cell snapshot for audit/debugging
        $rawSnapshot = [];
        foreach ($colMap as $field => $col) {
            if (array_key_exists($col, $cells) && $cells[$col] !== null && $cells[$col] !== '') {
                $rawSnapshot[$field] = $cells[$col];
            }
        }

        return [
            'sheet_name' => $sheetName,
            'source_row' => $rowNum,
            'source_no' => $this->parseInt($get('source_no')),
            'keygroup' => $this->cleanString($get('keygroup')),
            'chassis' => $chassis,
            'chassis_norm' => $chassisNorm,
            'nopol_raw' => $nopolRaw,
            'nopol_norm' => $nopolNorm,
            'type_code' => $this->cleanString($get('type_code')),
            'vehicle_type' => $this->cleanString($get('vehicle_type')),
            'vehicle_year' => $this->parseInt($get('vehicle_year')),
            'customer' => $this->cleanString($get('customer')),
            'start_sewa' => $this->parseExcelDate($get('start_sewa')),
            'end_sewa' => $this->parseExcelDate($get('end_sewa')),
            'periode_sewa' => $this->parseDecimal($get('periode_sewa'), 2),
            'harga_sewa' => $this->parseDecimal($get('harga_sewa'), 2) ?? '0.00',
            'harga_sewa_dpp' => $this->parseDecimal($get('harga_sewa_dpp'), 6),
            'service_cost' => $this->parseDecimal($get('service_cost'), 2) ?? '0.00',
            'stnk_cost' => $this->parseDecimal($get('stnk_cost'), 2) ?? '0.00',
            'kir_cost' => $this->parseDecimal($get('kir_cost'), 2) ?? '0.00',
            'insurance_cost' => $this->parseDecimal($get('insurance_cost'), 2) ?? '0.00',
            'total_cost' => $this->parseDecimal($get('total_cost'), 2) ?? '0.00',
            'cut_off_date' => $this->parseExcelDate($get('cut_off_date')),
            'umur_mobil' => $this->parseDecimal($get('umur_mobil'), 4),
            'pct_cost_dpp_year' => $this->parseDecimal($get('pct_cost_dpp_year'), 6),
            'paid_raw' => $paidRaw !== null ? Str::limit($paidRaw, 50, '') : null,
            'paid_date' => $paidDate,
            'n_income_paid' => $this->parseInt($get('n_income_paid')),
            'income_rentcar' => $this->parseDecimal($get('income_rentcar'), 2) ?? '0.00',
            'income_odoo_raw' => $this->parseDecimal($get('income_odoo_raw'), 2),
            'purchase_value' => $this->parseDecimal($get('purchase_value'), 2) ?? '0.00',
            'purchase_plus_interest' => $this->parseDecimal($get('purchase_plus_interest'), 2) ?? '0.00',
            'purchase_date' => $this->parseExcelDate($get('purchase_date')),
            'book_value' => $this->parseDecimal($get('book_value'), 2) ?? '0.00',
            'stnk_date' => $this->parseExcelDate($get('stnk_date')),
            'asr_date' => $this->parseExcelDate($get('asr_date')),
            'color' => $this->cleanString($get('color')),
            'km' => $this->parseInt($get('km')),
            'location' => $this->cleanString($get('location')),
            'anomalies_json' => null,
            'raw_row_json' => json_encode($rawSnapshot, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Detect duplicates and Excel data anomalies across all parsed rows, tagging each row's anomalies_json.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function detectAnomaliesAndAttach(array &$rows): array
    {
        $nopolMap = [];
        $chassisMap = [];

        foreach ($rows as $idx => $row) {
            if (!empty($row['nopol_norm'])) {
                $nopolMap[$row['nopol_norm']][] = $idx;
            }
            if (!empty($row['chassis_norm'])) {
                $chassisMap[$row['chassis_norm']][] = $idx;
            }
        }

        $dupNopolList = [];
        foreach ($nopolMap as $plate => $indices) {
            if (count($indices) > 1) {
                $dupNopolList[] = [
                    'nopol_norm' => $plate,
                    'count' => count($indices),
                    'locations' => array_map(fn ($i) => $rows[$i]['sheet_name'] . ' R' . $rows[$i]['source_row'], $indices),
                ];
            }
        }

        $dupChassisList = [];
        foreach ($chassisMap as $chassis => $indices) {
            if (count($indices) > 1) {
                $dupChassisList[] = [
                    'chassis_norm' => $chassis,
                    'count' => count($indices),
                    'plates' => array_map(fn ($i) => ($rows[$i]['nopol_norm'] ?? $rows[$i]['nopol_raw']) . ' (' . $rows[$i]['sheet_name'] . ' R' . $rows[$i]['source_row'] . ')', $indices),
                ];
            }
        }

        $acZeroCount = 0;
        $negativePaidCount = 0;
        $other5stemCount = 0;
        $dupNopolRowCount = 0;
        $dupChassisRowCount = 0;

        foreach ($rows as $idx => &$row) {
            $flags = [];

            if (!empty($row['nopol_norm']) && count($nopolMap[$row['nopol_norm']] ?? []) > 1) {
                $flags[] = 'dup_nopol';
                $dupNopolRowCount++;
            }
            if (!empty($row['chassis_norm']) && count($chassisMap[$row['chassis_norm']] ?? []) > 1) {
                $flags[] = 'dup_chassis';
                $dupChassisRowCount++;
            }
            if ($row['purchase_value'] !== null && (float) $row['purchase_value'] == 0.0) {
                $flags[] = 'ac_zero';
                $acZeroCount++;
            }
            if ($row['paid_raw'] !== null && is_numeric($row['paid_raw']) && (float) $row['paid_raw'] < 0) {
                $flags[] = 'negative_paid';
                $negativePaidCount++;
            }
            if ($row['customer'] !== null && stripos($row['customer'], 'OTHER5STEM') !== false) {
                $flags[] = 'other5stem';
                $other5stemCount++;
            }

            $row['anomalies_json'] = !empty($flags) ? json_encode($flags) : null;
        }
        unset($row);

        return [
            'duplicate_nopol_groups' => count($dupNopolList),
            'duplicate_nopol_rows' => $dupNopolRowCount,
            'duplicate_nopol_samples' => array_slice($dupNopolList, 0, 20),
            'duplicate_chassis_groups' => count($dupChassisList),
            'duplicate_chassis_rows' => $dupChassisRowCount,
            'duplicate_chassis_samples' => array_slice($dupChassisList, 0, 20),
            'ac_zero_rows' => $acZeroCount,
            'negative_paid_rows' => $negativePaidCount,
            'other5stem_rows' => $other5stemCount,
        ];
    }

    public function normalizePlate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $norm = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        return $norm !== '' ? $norm : null;
    }

    public function normalizeChassis(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $norm = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        return $norm !== '' ? $norm : null;
    }

    private function isExcelError(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        return in_array(strtoupper(trim($value)), self::EXCEL_ERROR_TOKENS, true);
    }

    private function cleanString(mixed $value): ?string
    {
        if ($value === null || $value === '' || $this->isExcelError($value)) {
            return null;
        }
        $str = trim((string) $value);
        return $str !== '' ? $str : null;
    }

    private function parseInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || $this->isExcelError($value)) {
            return null;
        }
        if (is_numeric($value)) {
            return (int) round((float) $value);
        }
        $cleaned = preg_replace('/[^\d\-]/', '', (string) $value);
        return ($cleaned !== '' && is_numeric($cleaned)) ? (int) $cleaned : null;
    }

    private function parseDecimal(mixed $value, int $scale = 2): ?string
    {
        if ($value === null || $value === '' || $this->isExcelError($value)) {
            return null;
        }
        if (is_numeric($value)) {
            return number_format((float) $value, $scale, '.', '');
        }
        return null;
    }

    private function parseExcelDate(mixed $value): ?string
    {
        if ($value === null || $value === '' || $this->isExcelError($value)) {
            return null;
        }

        // Excel serial date (only valid positive serials >= 1954; negative/small numbers are non-date flags)
        if (is_numeric($value)) {
            $serial = (float) $value;
            if ($serial < 20000 || $serial > 100000) {
                return null;
            }
            $days = (int) floor($serial);
            $base = new DateTimeImmutable('1899-12-30');
            return $base->modify("+{$days} days")->format('Y-m-d');
        }

        $str = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $str)) {
            return substr($str, 0, 10);
        }

        return null;
    }
}

