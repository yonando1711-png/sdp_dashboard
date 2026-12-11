<?php

namespace App\Services\UncoveredCost;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Streams Rentcar-only Service Job Orders (.xlsx) using ZipArchive + XMLReader.
 * Automatically ignores any Odoo JO-* rows so pre-Odoo service baseline stays pure (<= 2025).
 */
class RentcarServiceExcelParser
{
    private const HEADER_MAP = [
        'NO' => 'no',
        'NO.' => 'no',
        'NOMOR_JOB' => 'nomor_job',
        'NOMOR JOB' => 'nomor_job',
        'TANGGAL_JOB' => 'tanggal_job',
        'TANGGAL JOB' => 'tanggal_job',
        'NOMOR_CHASSIS' => 'nomor_chassis',
        'NOMOR CHASSIS' => 'nomor_chassis',
        'CHASSIS' => 'nomor_chassis',
        'NOPOL' => 'nopol',
        'NOMOR_POLISI' => 'nopol',
        'TAHUN_UNIT' => 'tahun_unit',
        'TAHUN' => 'tahun_unit',
        'MODEL' => 'model',
        'NOMOR_INVOICE' => 'nomor_invoice',
        'SUP_INVOICE' => 'sup_invoice',
        'TANGGAL_INVOICE' => 'tanggal_invoice',
        'KODE_SUP' => 'kode_sup',
        'NAMA_SUPPLIER' => 'nama_supplier',
        'SUPPLIER' => 'nama_supplier',
        'CUSTOMER' => 'customer',
        'NAMA_CUSTOMER' => 'customer',
        'KODE_SERVIS' => 'kode_servis',
        'POSISI_KM' => 'posisi_km',
        'KM' => 'posisi_km',
        'HARGA_PART' => 'harga_part',
        'HARGA_OLI' => 'harga_oli',
        'HARGA_LBR' => 'harga_lbr',
        'HARGA_OTH' => 'harga_oth',
        'HARGA_TOTAL' => 'harga_total',
        'HARGA_PAJAK' => 'harga_pajak',
        'KETERANGAN' => 'keterangan',
    ];

    /**
     * Parse workbook in streaming mode. If $summaryOnly is true, does not buffer all rows in memory.
     *
     * @param  callable(array<int, array<string, mixed>>): void|null  $onBatch
     * @return array<string, mixed>
     */
    public function parse(string $filePath, bool $summaryOnly = false, ?callable $onBatch = null, int $batchSize = 500): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("Service JO Excel file not found: {$filePath}");
        }

        $fileHash = hash_file('sha256', $filePath);
        if ($fileHash === false) {
            throw new RuntimeException("Unable to hash Service JO Excel file: {$filePath}");
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('Unable to open .xlsx archive.');
        }

        $tmpSheet = null;
        try {
            $wbXml = @simplexml_load_string((string) $zip->getFromName('xl/workbook.xml'));
            $relsXml = @simplexml_load_string((string) $zip->getFromName('xl/_rels/workbook.xml.rels'));
            if ($wbXml === false || $relsXml === false) {
                throw new RuntimeException('Corrupted .xlsx workbook metadata.');
            }

            $relMap = [];
            foreach ($relsXml->Relationship as $rel) {
                $relMap[(string) $rel['Id']] = ltrim((string) $rel['Target'], '/');
            }

            $sharedStrings = $this->loadSharedStrings($zip);

            // Pick target sheet: prefer Rentcar_JO* or non-Ringkasan visible sheet
            $targetEntry = null;
            $sheetNameChosen = null;
            foreach ($wbXml->sheets->sheet as $sh) {
                $name = (string) $sh['name'];
                $state = (string) ($sh['state'] ?? 'visible');
                if ($state !== 'visible') {
                    continue;
                }
                $attrs = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string) ($attrs['id'] ?? '');
                $path = $relMap[$rId] ?? '';
                if ($path !== '' && !str_starts_with($path, 'xl/')) {
                    $path = 'xl/' . $path;
                }
                if ($path === '') {
                    continue;
                }
                if (stripos($name, 'rentcar') !== false || stripos($name, 'jo') !== false || stripos($name, 'htransaksi') !== false) {
                    $targetEntry = $path;
                    $sheetNameChosen = $name;
                    break;
                }
                if ($targetEntry === null && stripos($name, 'ringkasan') === false) {
                    $targetEntry = $path;
                    $sheetNameChosen = $name;
                }
            }

            if ($targetEntry === null) {
                throw new RuntimeException('No Rentcar Service JO worksheet found in the uploaded .xlsx workbook.');
            }

            $tmpSheet = tempnam(sys_get_temp_dir(), 'uc_svc_');
            $stream = $zip->getStream($targetEntry);
            if ($stream === false) {
                throw new RuntimeException("Unable to read worksheet {$targetEntry}.");
            }
            $out = fopen($tmpSheet, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);
        } finally {
            $zip->close();
        }

        $totalRows = 0;
        $totalAmount = 0.0;
        $skippedOdooRows = 0;
        $skippedEmptyRows = 0;
        $yearCounts = [];
        $sampleRows = [];
        $colMap = [];
        $batchBuffer = [];

        $reader = new XMLReader();
        if (!$reader->open($tmpSheet, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            @unlink($tmpSheet);
            throw new RuntimeException('Unable to stream worksheet XML.');
        }

        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                    continue;
                }

                $rowNum = (int) $reader->getAttribute('r');
                $cells = $this->readRowCells($reader, $sharedStrings);

                if (empty($colMap)) {
                    $candidateMap = $this->resolveHeaderMap($cells);
                    if (isset($candidateMap['nomor_job']) && (isset($candidateMap['nomor_chassis']) || isset($candidateMap['nopol']))) {
                        $colMap = $candidateMap;
                    }
                    continue;
                }

                if (empty($cells)) {
                    continue;
                }

                $get = static fn (string $field): mixed => isset($colMap[$field]) ? ($cells[$colMap[$field]] ?? null) : null;

                $nomorJob = $this->cleanStr($get('nomor_job'), 64);
                if ($nomorJob === null) {
                    $skippedEmptyRows++;
                    continue;
                }
                // Guard: ignore Odoo JO-* rows & footer TOTAL lines
                if (str_starts_with(strtoupper($nomorJob), 'JO') || strtoupper($nomorJob) === 'TOTAL') {
                    $skippedOdooRows++;
                    continue;
                }

                $tanggalJob = $this->parseDate($get('tanggal_job'));
                // Guard: strictly <= 2025-12-31
                if ($tanggalJob !== null && $tanggalJob >= '2026-01-01') {
                    $skippedOdooRows++;
                    continue;
                }

                $serviceYear = $tanggalJob !== null ? (int) substr($tanggalJob, 0, 4) : null;
                $chassisRaw = $this->cleanStr($get('nomor_chassis'), 64);
                $chassisNorm = $this->normalizeAlnum($chassisRaw);
                $nopolRaw = $this->cleanStr($get('nopol'), 64);
                $nopolNorm = $this->normalizeAlnum($nopolRaw);
                $hargaTotal = round($this->parseDecimal($get('harga_total')), 2);

                $rowPayload = [
                    'source_row' => $rowNum > 0 ? $rowNum : ($totalRows + 2),
                    'nomor_job' => $nomorJob,
                    'tanggal_job' => $tanggalJob,
                    'service_year' => $serviceYear,
                    'nomor_chassis' => $chassisRaw,
                    'chassis_norm' => $chassisNorm,
                    'nopol_raw' => $nopolRaw,
                    'nopol_norm' => $nopolNorm,
                    'tahun_unit' => $this->parseInt($get('tahun_unit')),
                    'model' => $this->cleanStr($get('model'), 255),
                    'nomor_invoice' => $this->cleanStr($get('nomor_invoice'), 64),
                    'sup_invoice' => $this->cleanStr($get('sup_invoice'), 128),
                    'tanggal_invoice' => $this->parseDate($get('tanggal_invoice')),
                    'kode_sup' => $this->cleanStr($get('kode_sup'), 64),
                    'nama_supplier' => $this->cleanStr($get('nama_supplier'), 255),
                    'customer' => $this->cleanStr($get('customer'), 255),
                    'kode_servis' => $this->cleanStr($get('kode_servis'), 64),
                    'posisi_km' => $this->parseInt($get('posisi_km')),
                    'harga_part' => round($this->parseDecimal($get('harga_part')), 2),
                    'harga_oli' => round($this->parseDecimal($get('harga_oli')), 2),
                    'harga_lbr' => round($this->parseDecimal($get('harga_lbr')), 2),
                    'harga_oth' => round($this->parseDecimal($get('harga_oth')), 2),
                    'harga_total' => $hargaTotal,
                    'harga_pajak' => round($this->parseDecimal($get('harga_pajak')), 2),
                    'keterangan' => $this->cleanStr($get('keterangan'), 4000),
                ];

                $totalRows++;
                $totalAmount += $hargaTotal;
                $yrKey = $serviceYear ? (string) $serviceYear : 'Unknown';
                if (!isset($yearCounts[$yrKey])) {
                    $yearCounts[$yrKey] = ['count' => 0, 'amount' => 0.0];
                }
                $yearCounts[$yrKey]['count']++;
                $yearCounts[$yrKey]['amount'] = round($yearCounts[$yrKey]['amount'] + $hargaTotal, 2);

                if (count($sampleRows) < 10) {
                    $sampleRows[] = $rowPayload;
                }

                if ($onBatch !== null) {
                    $batchBuffer[] = $rowPayload;
                    if (count($batchBuffer) >= $batchSize) {
                        $onBatch($batchBuffer);
                        $batchBuffer = [];
                    }
                } elseif (!$summaryOnly) {
                    $batchBuffer[] = $rowPayload;
                }
            }

            if ($onBatch !== null && !empty($batchBuffer)) {
                $onBatch($batchBuffer);
                $batchBuffer = [];
            }
        } finally {
            $reader->close();
            @unlink($tmpSheet);
        }

        if (empty($colMap) || $totalRows === 0) {
            throw new RuntimeException('No valid Rentcar Service JO rows (with NOMOR_JOB & CHASSIS/NOPOL) found in worksheet "' . ($sheetNameChosen ?? '?') . '".');
        }

        ksort($yearCounts);

        return [
            'file_hash' => $fileHash,
            'sheet_name' => $sheetNameChosen,
            'total_rows' => $totalRows,
            'total_amount' => round($totalAmount, 2),
            'year_counts' => $yearCounts,
            'warnings' => [
                'skipped_odoo_or_2026_rows' => $skippedOdooRows,
                'skipped_empty_rows' => $skippedEmptyRows,
                'missing_chassis_rows' => 0,
            ],
            'sample_rows' => $sampleRows,
            'rows' => $summaryOnly || $onBatch !== null ? [] : $batchBuffer,
        ];
    }

    private function loadSharedStrings(ZipArchive $zip): array
    {
        $ssData = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssData === false) {
            return [];
        }
        $ssXml = @simplexml_load_string($ssData);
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

    private function readRowCells(XMLReader $reader, array $sharedStrings): array
    {
        if ($reader->isEmptyElement) {
            return [];
        }
        $cells = [];
        $curCol = null;
        $curType = 'n';
        $inVal = false;
        $inInline = false;
        $buf = '';

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                break;
            }
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $ln = $reader->localName;
                if ($ln === 'c') {
                    $ref = (string) $reader->getAttribute('r');
                    $curCol = preg_replace('/\d+/', '', $ref);
                    $curType = (string) ($reader->getAttribute('t') ?? 'n');
                    $buf = '';
                } elseif ($ln === 'v') {
                    $inVal = true;
                    $buf = '';
                } elseif ($ln === 'is') {
                    $inInline = true;
                    $buf = '';
                } elseif ($ln === 't' && $inInline) {
                    $inVal = true;
                }
            } elseif (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA || $reader->nodeType === XMLReader::SIGNIFICANT_WHITESPACE) && $inVal) {
                $buf .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                $ln = $reader->localName;
                if ($ln === 'v' && !$inInline) {
                    $inVal = false;
                } elseif ($ln === 't' && $inInline) {
                    $inVal = false;
                } elseif ($ln === 'is') {
                    $inInline = false;
                } elseif ($ln === 'c' && $curCol !== null) {
                    if ($curType === 's') {
                        $cells[$curCol] = $sharedStrings[(int) $buf] ?? null;
                    } elseif ($curType === 'b') {
                        $cells[$curCol] = $buf === '1';
                    } else {
                        $cells[$curCol] = $buf !== '' ? $buf : null;
                    }
                    $curCol = null;
                }
            }
        }

        return $cells;
    }

    private function resolveHeaderMap(array $cells): array
    {
        $map = [];
        foreach ($cells as $col => $raw) {
            $label = strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($raw ?? ''))));
            if (isset(self::HEADER_MAP[$label]) && !isset($map[self::HEADER_MAP[$label]])) {
                $map[self::HEADER_MAP[$label]] = $col;
            }
        }

        return $map;
    }

    private function normalizeAlnum(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $n = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        return $n !== '' ? $n : null;
    }

    private function cleanStr(mixed $v, int $maxLen = 255): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if (mb_strlen($s) > $maxLen) {
            $s = mb_substr($s, 0, $maxLen);
        }
        return $s;
    }

    private function parseInt(mixed $v): ?int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        return (int) round((float) $v);
    }

    private function parseDecimal(mixed $v): float
    {
        if ($v === null || $v === '') {
            return 0.0;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        $clean = str_replace([',', ' '], '', (string) $v);
        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    private function parseDate(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $v)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }
        $s = substr(trim((string) $v), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return $s;
        }
        try {
            return (new DateTimeImmutable($s))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
