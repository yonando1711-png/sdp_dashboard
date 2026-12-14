<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\UcPureOdooContract;
use App\Models\UcPureOdooInvoice;
use App\Models\UcPureOdooRepair;
use App\Models\UcRentcarImport;
use App\Models\UcRentcarService;
use App\Models\UcRentcarServiceImport;
use App\Models\UcSyncRun;
use App\Services\UncoveredCost\Benchmark261Exporter;
use App\Services\UncoveredCost\PureOdooReportService;
use App\Services\UncoveredCost\ReversedManagerTemplateExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Unified Hybrid Uncovered Cost Report Controller
 * (Rentcar <= 2025-12-31 + Live Odoo >= 2026-01-01).
 */
class UcReportController extends Controller
{
    private const SETTING_MANUAL_RATES = 'uc_manual_interest_rates';
    private const SESSION_REPORT_MODE = 'uc_report_mode';

    public function index(Request $request, PureOdooReportService $reportService): View
    {
        $filters = $this->extractFilters($request, true);
        // Load all eligible units for the selected interest_mode/cutoff_date so client-side
        // year/keygroup/type switching and "Reset Filter" always have the complete unit list.
        $dataset = $this->getCachedSummaryDataset($reportService, $filters);

        return view('uncovered_cost.report', compact('dataset', 'filters'));
    }

    /**
     * Cache the heavy summary dataset (gzipped JSON ~0.9 MB) keyed by active sync/import versions,
     * cut-off date, interest mode, and manual rates so refreshes and Reset Filter are near-instant.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function getCachedSummaryDataset(PureOdooReportService $reportService, array $filters): array
    {
        $latestRun = UcSyncRun::where('status', 'completed')->latest('id')->first();
        $activeMaster = UcRentcarImport::where('status', 'active')->latest('id')->first();
        $activeService = UcRentcarServiceImport::where('status', 'active')->latest('id')->first();

        $cutoffKey = $filters['cutoff_date'] ?? ('today_' . now()->toDateString());
        $interestMode = (string) ($filters['interest_mode'] ?? PureOdooReportService::INTEREST_MANUAL);
        $manualRates = $filters['manual_rates'] ?? [];
        $ratesHash = $interestMode === PureOdooReportService::INTEREST_MANUAL
            ? md5((string) json_encode($manualRates))
            : '0';
        $inclKey = !empty($filters['include_excluded']) ? '1' : '0';

        $cacheKey = sprintf(
            'uc_report_ds_v2_%s_%s_%s_%s_%d_%d_%d',
            $cutoffKey,
            $interestMode,
            $ratesHash,
            $inclKey,
            (int) ($latestRun?->id ?? 0),
            (int) ($activeMaster?->id ?? 0),
            (int) ($activeService?->id ?? 0)
        );

        try {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                $raw = function_exists('gzuncompress') ? @gzuncompress((string) base64_decode($cached, true)) : $cached;
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded) && isset($decoded['rows'], $decoded['meta'])) {
                        $decoded['meta']['latest_run'] = $latestRun;
                        $decoded['meta']['master_batch'] = $activeMaster;
                        $decoded['meta']['service_batch'] = $activeService;
                        return $decoded;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Fall through and rebuild cleanly if cache read fails
        }

        $dataset = $reportService->buildSummaryDataset([
            'cutoff_date' => $filters['cutoff_date'],
            'interest_mode' => $interestMode,
            'manual_rates' => $manualRates,
            'include_excluded' => !empty($filters['include_excluded']),
        ]);

        try {
            $toCache = $dataset;
            $toCache['meta']['latest_run'] = null;
            $toCache['meta']['master_batch'] = null;
            $toCache['meta']['service_batch'] = null;

            $json = json_encode($toCache);
            if (is_string($json) && $json !== '') {
                $payload = function_exists('gzcompress')
                    ? base64_encode((string) gzcompress($json, 5))
                    : $json;
                Cache::put($cacheKey, $payload, now()->addHours(6));
            }
        } catch (\Throwable $e) {
            // Non-fatal: still return freshly built dataset
        }

        return $dataset;
    }

    /**
     * CSRF-protected POST handler to apply interest mode, manual Y1-Y6 rates, and cut-off date
     * without mutating database state on GET or exposing filter parameters in the browser URL.
     */
    public function applyMode(Request $request): RedirectResponse
    {
        $interestMode = PureOdooReportService::normalizeInterestMode($request->input('interest_mode'));
        $cutoffRaw = trim((string) $request->input('cutoff_date', ''));
        $cutoffDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoffRaw) ? $cutoffRaw : null;

        if ($interestMode === PureOdooReportService::INTEREST_MANUAL && $request->has('manual_rates') && is_array($request->input('manual_rates'))) {
            $rates = PureOdooReportService::normalizeManualRates($request->input('manual_rates'));
            Setting::set(self::SETTING_MANUAL_RATES, json_encode($rates));
        }

        $request->session()->put(self::SESSION_REPORT_MODE, [
            'interest_mode' => $interestMode,
            'cutoff_date' => $cutoffDate,
            'include_excluded' => $request->boolean('include_excluded', false),
        ]);

        return redirect()
            ->route('uc.report.index')
            ->with('uc_ui_filters', [
                'vehicle_years' => $this->parseStringArrayInput($request->input('vehicle_years')),
                'keygroups' => $this->parseStringArrayInput($request->input('keygroups')),
                'vehicle_types' => $this->parseStringArrayInput($request->input('vehicle_types')),
                'search' => trim((string) $request->input('search', '')),
            ]);
    }

    /**
     * CSRF-protected POST handler to reset active interest mode & cut-off date back to default.
     */
    public function resetMode(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_REPORT_MODE);

        return redirect()->route('uc.report.index');
    }

    public function exportExcel(
        Request $request,
        PureOdooReportService $reportService,
        ReversedManagerTemplateExporter $exporter
    ): BinaryFileResponse {
        ini_set('memory_limit', '2048M');
        set_time_limit(600);

        $filters = $this->extractFilters($request);
        $dataset = $reportService->buildSummaryDataset($filters);

        $fileName = $this->buildFriendlyExportFilename($filters, $dataset);
        $tmpPath = $exporter->generateToTempFile($dataset);

        return response()->download($tmpPath, $fileName)->deleteFileAfterSend(true);
    }

    /**
     * Auto-detect and extract vehicle license plates (NOPOL) from an uploaded .xlsx/.xls/.csv/.txt file
     * without saving the file to disk, so users can bulk-filter & export Uncovered Cost immediately.
     */
    public function parseNopolExcel(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:5120', // 5 MB max
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $ext = strtolower((string) $value->getClientOriginalExtension());
                    if (!in_array($ext, ['xlsx', 'xls', 'csv', 'txt'], true)) {
                        $fail('File harus berformat .xlsx, .xls, .csv, atau .txt.');
                        return;
                    }
                    if (in_array($ext, ['xlsx', 'xls'], true)) {
                        $realPath = $value->getRealPath();
                        $fh = $realPath ? @fopen($realPath, 'rb') : false;
                        if ($fh === false) {
                            $fail('Gagal membaca file Excel.');
                            return;
                        }
                        $magic = fread($fh, 4);
                        fclose($fh);
                        if ($ext === 'xlsx') {
                            if (!str_starts_with((string) $magic, "PK\x03\x04")) {
                                $fail('Header file .xlsx tidak valid (bukan arsip .xlsx asli).');
                                return;
                            }
                            if (class_exists(ZipArchive::class)) {
                                $zip = new ZipArchive();
                                if ($zip->open($realPath) !== true) {
                                    $fail('File .xlsx rusak atau tidak dapat dibuka.');
                                    return;
                                }
                                if ($zip->numFiles > 500) {
                                    $zip->close();
                                    $fail('Struktur file .xlsx terlalu kompleks untuk diproses.');
                                    return;
                                }
                                $uncompressedBytes = 0;
                                for ($zi = 0; $zi < $zip->numFiles; $zi++) {
                                    $stat = $zip->statIndex($zi);
                                    if (is_array($stat)) {
                                        $uncompressedBytes += (int) ($stat['size'] ?? 0);
                                        if ($uncompressedBytes > 52428800) { // 50 MB uncompressed limit
                                            $zip->close();
                                            $fail('Ukuran isi file .xlsx melebihi batas aman (50 MB uncompressed).');
                                            return;
                                        }
                                    }
                                }
                                $zip->close();
                            }
                        } elseif ($ext === 'xls' && $magic !== "\xD0\xCF\x11\xE0") {
                            $fail('Header file .xls tidak valid (bukan file Excel 97-2003 asli).');
                        }
                    }
                },
            ],
        ]);

        $file = $request->file('file');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $realPath = (string) $file->getRealPath();
        $origName = basename((string) $file->getClientOriginalName());

        $headerKeywords = [
            'NOPOL', 'NO POL', 'NO. POL', 'NO POLISI', 'NO. POLISI', 'NOMOR POLISI',
            'PLAT', 'NO PLAT', 'NO. PLAT', 'NOMOR PLAT', 'PLATE', 'LICENSE PLATE',
            'LOT', 'LOT NAME', 'NO KENDARAAN', 'NO. KENDARAAN',
        ];
        $skipWords = array_merge($headerKeywords, [
            'NO', 'TOTAL', 'SUBTOTAL', 'JUMLAH', 'GRAND TOTAL', 'SUMMARY', 'KETERANGAN',
        ]);
        // Indonesian plate format: 1-2 letters + 1-4 digits + 0-3 letters (e.g. B2543BRQ, H1348FW, KT1407YM, A1105RQ)
        $plateRegex = '/^[A-Z]{1,2}\d{1,4}[A-Z]{0,3}$/';

        $nopols = [];
        $seen = [];
        $detectedSheet = null;
        $detectedCol = null;

        try {
            if (in_array($ext, ['csv', 'txt'], true)) {
                $detectedSheet = strtoupper($ext);
                $detectedCol = 'Auto';
                $lines = @file($realPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                $firstRowCells = !empty($lines) ? str_getcsv((string) $lines[0]) : [];
                $colIdx = null;
                foreach ($firstRowCells as $idx => $cellVal) {
                    $cleanH = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $cellVal) ?? ''));
                    if (in_array($cleanH, $headerKeywords, true)) {
                        $colIdx = $idx;
                        $detectedCol = 'Col ' . ($idx + 1) . ' (' . $cleanH . ')';
                        break;
                    }
                }
                foreach ($lines as $rIdx => $line) {
                    if ($colIdx !== null && $rIdx === 0) {
                        continue;
                    }
                    $cells = str_getcsv((string) $line);
                    $candidates = $colIdx !== null ? [($cells[$colIdx] ?? '')] : $cells;
                    foreach ($candidates as $rawCell) {
                        foreach (preg_split('/[,;|\t]+/', (string) $rawCell) ?: [] as $part) {
                            $rawUpper = strtoupper(trim($part));
                            $alnum = preg_replace('/[^A-Z0-9]/', '', $rawUpper) ?? '';
                            if ($alnum === '' || in_array($rawUpper, $skipWords, true) || in_array($alnum, $skipWords, true)) {
                                continue;
                            }
                            if (preg_match($plateRegex, $alnum) && !isset($seen[$alnum])) {
                                $seen[$alnum] = true;
                                $nopols[] = $alnum;
                                if (count($nopols) >= 2000) {
                                    break 3;
                                }
                            }
                        }
                    }
                }
            } else {
                $reader = $ext === 'xls' ? new Xls() : new Xlsx();
                $reader->setReadDataOnly(true);
                $spreadsheet = $reader->load($realPath);

                foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                    $maxRow = min($sheet->getHighestDataRow(), 10000);
                    $maxColIdx = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 50);
                    if ($maxRow < 1 || $maxColIdx < 1) {
                        continue;
                    }

                    // 1. Try finding an explicit NOPOL header column in rows 1..10
                    $headerCol = null;
                    $headerRow = 0;
                    $headerTitle = null;
                    for ($r = 1; $r <= min($maxRow, 10); $r++) {
                        for ($c = 1; $c <= $maxColIdx; $c++) {
                            $colLetter = Coordinate::stringFromColumnIndex($c);
                            $val = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $sheet->getCell($colLetter . $r)->getValue()) ?? ''));
                            if ($val !== '' && in_array($val, $headerKeywords, true)) {
                                $headerCol = $c;
                                $headerRow = $r;
                                $headerTitle = $val;
                                break 2;
                            }
                        }
                    }

                    $sheetPlates = [];
                    if ($headerCol !== null) {
                        $colLetter = Coordinate::stringFromColumnIndex($headerCol);
                        for ($r = $headerRow + 1; $r <= $maxRow; $r++) {
                            $rawVal = strtoupper(trim((string) $sheet->getCell($colLetter . $r)->getValue()));
                            $alnum = preg_replace('/[^A-Z0-9]/', '', $rawVal) ?? '';
                            if ($alnum === '' || strlen($alnum) < 4 || strlen($alnum) > 14) {
                                continue;
                            }
                            if (in_array($rawVal, $skipWords, true) || in_array($alnum, $skipWords, true) || ctype_digit($alnum)) {
                                continue;
                            }
                            $sheetPlates[] = $alnum;
                        }
                        if (!empty($sheetPlates)) {
                            $detectedSheet = $sheet->getTitle();
                            $detectedCol = "Kolom {$colLetter} ({$headerTitle})";
                        }
                    }

                    // 2. Fallback: score every column by Indonesian plate pattern matches (handles headerless files!)
                    if (empty($sheetPlates)) {
                        $bestCol = null;
                        $bestMatches = [];
                        for ($c = 1; $c <= $maxColIdx; $c++) {
                            $colLetter = Coordinate::stringFromColumnIndex($c);
                            $colMatches = [];
                            for ($r = 1; $r <= $maxRow; $r++) {
                                $rawVal = strtoupper(trim((string) $sheet->getCell($colLetter . $r)->getValue()));
                                $alnum = preg_replace('/[^A-Z0-9]/', '', $rawVal) ?? '';
                                if ($alnum !== '' && !in_array($rawVal, $skipWords, true) && preg_match($plateRegex, $alnum)) {
                                    $colMatches[] = $alnum;
                                }
                            }
                            if (count($colMatches) > count($bestMatches)) {
                                $bestMatches = $colMatches;
                                $bestCol = $colLetter;
                            }
                        }
                        if (!empty($bestMatches)) {
                            $sheetPlates = $bestMatches;
                            $detectedSheet = $sheet->getTitle();
                            $detectedCol = "Kolom {$bestCol} (Auto-Detect)";
                        }
                    }

                    foreach ($sheetPlates as $pl) {
                        if (!isset($seen[$pl])) {
                            $seen[$pl] = true;
                            $nopols[] = $pl;
                            if (count($nopols) >= 2000) {
                                break 2;
                            }
                        }
                    }

                    // Stop after first sheet that yields valid NOPOLs
                    if (!empty($nopols)) {
                        break;
                    }
                }
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
            }
        } catch (\Throwable $e) {
            Log::warning('parseNopolExcel failed', [
                'user_id' => auth()->id(),
                'filename' => $origName,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'File Excel/CSV gagal dibaca. Pastikan format file benar dan tidak terproteksi password.',
            ], 422);
        }

        if (empty($nopols)) {
            return response()->json([
                'ok' => false,
                'error' => 'Tidak ditemukan NOPOL yang valid di dalam file "' . $origName . '". Pastikan ada kolom berisi daftar NOPOL (mis. B2543BRQ).',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'filename' => $origName,
            'sheet_name' => $detectedSheet,
            'detected_column' => $detectedCol,
            'count' => count($nopols),
            'nopols' => $nopols,
        ]);
    }

    /**
     * Build a clear, human-readable Excel filename reflecting active filters, unit count, and cut-off date.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $dataset
     */
    private function buildFriendlyExportFilename(array $filters, array $dataset): string
    {
        $parts = ['Uncovered_Cost'];
        $rows = $dataset['rows'] ?? [];
        $unitCount = count($rows);

        $search = trim((string) ($filters['search'] ?? ''));
        $years = $filters['vehicle_years'] ?? [];
        $keygroups = $filters['keygroups'] ?? [];
        $vehicleTypes = $filters['vehicle_types'] ?? [];

        if ($search !== '') {
            if ($unitCount >= 1 && $unitCount <= 3) {
                $plates = [];
                foreach ($rows as $r) {
                    $p = preg_replace('/[^A-Za-z0-9]/', '', (string) ($r['nopol_norm'] ?? $r['lot_name'] ?? '')) ?? '';
                    if ($p !== '') {
                        $plates[] = $p;
                    }
                }
                if (!empty($plates)) {
                    $parts[] = implode('-', $plates);
                }
            } else {
                $terms = PureOdooReportService::parseSearchTerms($search);
                if (count($terms) === 1) {
                    $slug = preg_replace('/[^A-Za-z0-9]+/', '_', $terms[0]['raw']) ?? '';
                    $slug = trim(substr($slug, 0, 24), '_');
                    if ($slug !== '') {
                        $parts[] = $slug;
                    }
                }
            }
        }

        if (!empty($years)) {
            $sortedYears = $years;
            sort($sortedYears);
            $parts[] = count($sortedYears) <= 4 ? implode('-', $sortedYears) : (count($sortedYears) . 'Thn');
        } elseif ($search === '' && empty($keygroups) && empty($vehicleTypes)) {
            $parts[] = 'All';
        }

        if (!empty($keygroups) && count($keygroups) <= 2) {
            $kgSlug = preg_replace('/[^A-Za-z0-9-]+/', '_', implode('-', $keygroups)) ?? '';
            $kgSlug = trim(substr($kgSlug, 0, 32), '_');
            if ($kgSlug !== '') {
                $parts[] = $kgSlug;
            }
        }

        if ($unitCount !== 1 || $search === '') {
            $parts[] = $unitCount . 'Unit';
        }

        if (!empty($filters['cutoff_date'])) {
            $parts[] = 'Cutoff_' . preg_replace('/[^0-9-]/', '', (string) $filters['cutoff_date']);
        } else {
            $parts[] = now()->format('Y-m-d');
        }

        $safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', implode('_', $parts)) ?? 'Uncovered_Cost_Report';
        $safe = trim(preg_replace('/_+/', '_', $safe) ?? $safe, '_');

        return substr($safe, 0, 120) . '.xlsx';
    }

    public function detailTabData(Request $request): JsonResponse
    {
        $tab = $request->input('tab', 'invoices');
        $years = $this->parseStringArrayInput($request->input('vehicle_years'));
        if (empty($years)) {
            $singleYr = $request->input('vehicle_year');
            if ($singleYr !== null && $singleYr !== '' && $singleYr !== 'all') {
                $years = [(string) $singleYr];
            }
        }
        $yearInts = array_values(array_unique(array_map('intval', array_filter($years, 'is_numeric'))));
        $search = trim((string) $request->input('search', ''));
        $searchTerms = array_slice(PureOdooReportService::parseSearchTerms($search), 0, 200);
        $perPage = max(25, min(200, (int) $request->input('per_page', 100)));

        if ($tab === 'contracts') {
            $q = UcPureOdooContract::query()
                ->select([
                    'id', 'nopol_norm', 'vehicle_year', 'odoo_order_name',
                    'customer_name', 'start_date', 'end_date', 'duration_months', 'monthly_price',
                ])
                ->orderByDesc('start_date')
                ->orderByDesc('id');
            if (!empty($yearInts)) {
                $q->whereIn('vehicle_year', $yearInts);
            }
            if (!empty($searchTerms)) {
                $q->where(function ($outer) use ($searchTerms) {
                    foreach ($searchTerms as $term) {
                        $like = '%' . $term['raw'] . '%';
                        $alnumLike = strlen($term['alnum']) >= 3 ? ('%' . $term['alnum'] . '%') : null;
                        $outer->orWhere(function ($w) use ($like, $alnumLike) {
                            $w->where('nopol_norm', 'like', $alnumLike ?? $like)
                                ->orWhere('odoo_order_name', 'like', $like)
                                ->orWhere('customer_name', 'like', $like);
                        });
                    }
                });
            }
            $page = $q->paginate($perPage);
            return response()->json([
                'data' => $page->items(),
                'total' => $page->total(),
                'sum_amount' => null,
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ]);
        }

        if ($tab === 'invoices') {
            $q = UcPureOdooInvoice::query()
                ->select([
                    'id', 'nopol_norm', 'vehicle_year', 'invoice_name', 'invoice_date',
                    'payment_date', 'customer_name', 'start_rental_period', 'end_rental_period',
                    'rental_qty', 'price_subtotal',
                ])
                ->where('payment_date', '>=', PureOdooReportService::ODOO_CUTOFF_DATE)
                ->orderByDesc('payment_date')
                ->orderByDesc('id');
            if (!empty($yearInts)) {
                $q->whereIn('vehicle_year', $yearInts);
            }
            if (!empty($searchTerms)) {
                $q->where(function ($outer) use ($searchTerms) {
                    foreach ($searchTerms as $term) {
                        $like = '%' . $term['raw'] . '%';
                        $alnumLike = strlen($term['alnum']) >= 3 ? ('%' . $term['alnum'] . '%') : null;
                        $outer->orWhere(function ($w) use ($like, $alnumLike) {
                            $w->where('nopol_norm', 'like', $alnumLike ?? $like)
                                ->orWhere('invoice_name', 'like', $like)
                                ->orWhere('customer_name', 'like', $like)
                                ->orWhere('odoo_order_name', 'like', $like);
                        });
                    }
                });
            }
            $sumAmount = (float) (clone $q)->sum('price_subtotal');
            $page = $q->paginate($perPage);
            return response()->json([
                'data' => $page->items(),
                'total' => $page->total(),
                'sum_amount' => round($sumAmount, 2),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ]);
        }

        if ($tab === 'repairs_rc') {
            $activeSvcId = UcRentcarServiceImport::where('status', 'active')->latest('id')->value('id');
            if (!$activeSvcId) {
                return response()->json([
                    'data' => [],
                    'total' => 0,
                    'sum_amount' => 0,
                    'current_page' => 1,
                    'last_page' => 1,
                ]);
            }
            $q = UcRentcarService::query()
                ->select([
                    'id', 'nopol_norm', 'chassis_norm', 'tahun_unit', 'nomor_job',
                    'tanggal_job', 'nama_supplier', 'kode_sup', 'keterangan', 'harga_total', 'harga_pajak',
                ])
                ->where('import_id', $activeSvcId)
                ->orderByDesc('tanggal_job')
                ->orderByDesc('id');
            if (!empty($yearInts)) {
                $q->whereIn('tahun_unit', $yearInts);
            }
            if (!empty($searchTerms)) {
                $q->where(function ($outer) use ($searchTerms) {
                    foreach ($searchTerms as $term) {
                        $like = '%' . $term['raw'] . '%';
                        $alnumLike = strlen($term['alnum']) >= 3 ? ('%' . $term['alnum'] . '%') : null;
                        $outer->orWhere(function ($w) use ($like, $alnumLike) {
                            $w->where('nopol_norm', 'like', $alnumLike ?? $like)
                                ->orWhere('chassis_norm', 'like', $alnumLike ?? $like)
                                ->orWhere('nomor_job', 'like', $like)
                                ->orWhere('nama_supplier', 'like', $like)
                                ->orWhere('keterangan', 'like', $like);
                        });
                    }
                });
            }
            $sumAmount = (float) (clone $q)->sum(DB::raw('harga_total + harga_pajak'));
            $page = $q->paginate($perPage);
            return response()->json([
                'data' => $page->items(),
                'total' => $page->total(),
                'sum_amount' => round($sumAmount, 2),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ]);
        }

        // Default: repairs (Odoo >= 2026-01-01, incl. PPN via amount_total)
        $q = UcPureOdooRepair::query()
            ->select([
                'id', 'nopol_norm', 'vehicle_year', 'jo_name', 'effective_date',
                'repair_type', 'vendor_name', 'notes', 'amount_untaxed', 'amount_total',
            ])
            ->where('effective_date', '>=', PureOdooReportService::ODOO_CUTOFF_DATE)
            ->orderByDesc('effective_date')
            ->orderByDesc('id');
        if (!empty($yearInts)) {
            $q->whereIn('vehicle_year', $yearInts);
        }
        if (!empty($searchTerms)) {
            $q->where(function ($outer) use ($searchTerms) {
                foreach ($searchTerms as $term) {
                    $like = '%' . $term['raw'] . '%';
                    $alnumLike = strlen($term['alnum']) >= 3 ? ('%' . $term['alnum'] . '%') : null;
                    $outer->orWhere(function ($w) use ($like, $alnumLike) {
                        $w->where('nopol_norm', 'like', $alnumLike ?? $like)
                            ->orWhere('jo_name', 'like', $like)
                            ->orWhere('vendor_bill_names', 'like', $like)
                            ->orWhere('vendor_name', 'like', $like)
                            ->orWhere('notes', 'like', $like);
                    });
                }
            });
        }
        $sumAmount = (float) (clone $q)->sum('amount_total');
        $page = $q->paginate($perPage);

        return response()->json([
            'data' => $page->items(),
            'total' => $page->total(),
            'sum_amount' => round($sumAmount, 2),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function unitDetail(Request $request, string $key, PureOdooReportService $reportService): JsonResponse
    {
        $cutoff = trim((string) $request->input('cutoff_date', '')) ?: null;
        $interestMode = PureOdooReportService::normalizeInterestMode($request->input('interest_mode'));
        $manualRates = $this->resolveManualRates($request, $interestMode);
        $detail = $reportService->buildSingleUnitDetail($key, $cutoff, $interestMode, $manualRates);

        if ($detail === null) {
            return response()->json(['error' => "Unit '{$key}' tidak ditemukan."], 404);
        }

        return response()->json($detail);
    }

    /**
     * Benchmark comparison against UNIT BLIND VAN TAHUN 2023, 2025 & 2026 (261 UNIT).xlsx.
     */
    public function benchmark261(
        Request $request,
        PureOdooReportService $reportService,
        Benchmark261Exporter $exporter
    ): JsonResponse {
        try {
            $baseline = $exporter->loadCachedBaseline();
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        $cutoff = trim((string) $request->input('cutoff_date', '2026-10-31')) ?: '2026-10-31';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff)) {
            $cutoff = '2026-10-31';
        }
        $interestMode = PureOdooReportService::normalizeInterestMode($request->input('interest_mode'));
        $manualRates = $this->resolveManualRates($request, $interestMode);
        $ratesHash = $interestMode === PureOdooReportService::INTEREST_MANUAL
            ? md5(json_encode($manualRates))
            : '0';

        $syncId = (int) (UcSyncRun::max('id') ?? 0);
        $masterId = (int) (UcRentcarImport::where('status', 'active')->max('id') ?? 0);
        $svcId = (int) (UcRentcarServiceImport::where('status', 'active')->max('id') ?? 0);
        $cacheKey = sprintf(
            'uc_bench261_v5_%s_%s_%s_%s_%d_%d_%d_%d_%d',
            $cutoff,
            $interestMode,
            $ratesHash,
            md5($baseline['path']),
            $syncId,
            $masterId,
            $svcId,
            $baseline['mtime'],
            $baseline['size']
        );

        $payload = Cache::remember($cacheKey, now()->addHours(12), function () use ($reportService, $baseline, $cutoff, $interestMode, $manualRates) {
            ini_set('memory_limit', '1024M');
            set_time_limit(180);

            $ds = $reportService->buildSummaryDataset([
                'cutoff_date' => $cutoff,
                'interest_mode' => $interestMode,
                'manual_rates' => $manualRates,
                'only_chassis' => $baseline['all_chassis'],
                'only_plates' => $baseline['all_plates'],
            ]);

            $liveByCh = [];
            $liveByPl = [];
            foreach ($ds['rows'] as $row) {
                $ch = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($row['chassis'] ?? '')));
                $pl = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($row['nopol_norm'] ?? $row['lot_name'])));
                if ($ch !== '') {
                    $liveByCh[$ch] = $row;
                }
                if ($pl !== '') {
                    $liveByPl[$pl] = $row;
                }
            }

            $benchTotals = [
                'units' => 0, 'purchase_value' => 0.0, 'purchase_interest' => 0.0, 'service' => 0.0,
                'stnk' => 0.0, 'kir' => 0.0, 'insurance' => 0.0, 'total_cost' => 0.0,
                'income_rc' => 0.0, 'income_odoo' => 0.0, 'total_income' => 0.0,
                'net_income' => 0.0, 'uncovered' => 0.0,
            ];
            $liveTotals = [
                'units' => 0, 'purchase_value' => 0.0, 'purchase_interest' => 0.0, 'service' => 0.0,
                'service_rc' => 0.0, 'service_26' => 0.0,
                'stnk' => 0.0, 'kir' => 0.0, 'insurance' => 0.0, 'total_cost' => 0.0,
                'income_rc' => 0.0, 'income_odoo' => 0.0, 'total_income' => 0.0,
                'net_income' => 0.0, 'uncovered' => 0.0,
            ];
            $bySheet = [];
            $rowsOut = [];
            $matchedCount = 0;
            $useInterestUc = ($interestMode !== PureOdooReportService::INTEREST_NONE);

            foreach ($baseline['sheets'] as $sheetData) {
                $sheetName = $sheetData['title'];
                $sBucket = [
                    'sheet' => $sheetName, 'units' => 0, 'matched' => 0,
                    'b_purch' => 0.0, 'l_purch' => 0.0,
                    'b_purch_int' => 0.0, 'l_purch_int' => 0.0,
                    'b_inc_rc' => 0.0, 'l_inc_rc' => 0.0,
                    'b_inc_od' => 0.0, 'l_inc_od' => 0.0,
                    'b_inc' => 0.0, 'l_inc' => 0.0,
                    'b_svc' => 0.0, 'l_svc_rc' => 0.0, 'l_svc_26' => 0.0, 'l_svc' => 0.0,
                    'b_legal' => 0.0, 'l_legal' => 0.0,
                    'b_uc' => 0.0, 'l_uc' => 0.0,
                ];

                foreach ($sheetData['units'] as $bVals) {
                    $ch = $bVals['ch_norm'];
                    $pl = $bVals['nopol_norm'];
                    $bPurch = (float) $bVals['b_purch'];
                    $bPurchInt = (float) ($bVals['b_purch_int'] ?? $bPurch);
                    if ($bPurchInt <= 0) {
                        $bPurchInt = $bPurch;
                    }
                    $bSvc = (float) $bVals['b_svc'];
                    $bStnk = (float) $bVals['b_stnk'];
                    $bKir = (float) $bVals['b_kir'];
                    $bIns = (float) $bVals['b_ins'];
                    $bCost = round($bSvc + $bStnk + $bKir + $bIns, 2);
                    $bIncRc = (float) $bVals['b_inc_rc'];
                    $bIncOd = (float) $bVals['b_inc_od'];
                    $bIncTot = (float) $bVals['b_inc_tot'];
                    $bNet = round($bIncTot - $bCost, 2);
                    $bUc = round(($useInterestUc ? $bPurchInt : $bPurch) - $bNet, 2);
                    $bLegal = round($bStnk + $bKir + $bIns, 2);

                    $benchTotals['units']++;
                    $benchTotals['purchase_value'] += $bPurch;
                    $benchTotals['purchase_interest'] += $bPurchInt;
                    $benchTotals['service'] += $bSvc;
                    $benchTotals['stnk'] += $bStnk;
                    $benchTotals['kir'] += $bKir;
                    $benchTotals['insurance'] += $bIns;
                    $benchTotals['total_cost'] += $bCost;
                    $benchTotals['income_rc'] += $bIncRc;
                    $benchTotals['income_odoo'] += $bIncOd;
                    $benchTotals['total_income'] += $bIncTot;
                    $benchTotals['net_income'] += $bNet;
                    $benchTotals['uncovered'] += $bUc;

                    $sBucket['units']++;
                    $sBucket['b_purch'] += $bPurch;
                    $sBucket['b_purch_int'] += $bPurchInt;
                    $sBucket['b_inc_rc'] += $bIncRc;
                    $sBucket['b_inc_od'] += $bIncOd;
                    $sBucket['b_inc'] += $bIncTot;
                    $sBucket['b_svc'] += $bSvc;
                    $sBucket['b_legal'] += $bLegal;
                    $sBucket['b_uc'] += $bUc;

                    $lr = $liveByCh[$ch] ?? ($liveByPl[$pl] ?? null);
                    if ($lr !== null) {
                        $matchedCount++;
                        $sBucket['matched']++;

                        $lPurch = round((float) $lr['purchase_value'], 2);
                        $lPurchInt = round((float) ($lr['purchase_plus_interest'] ?? $lPurch), 2);
                        $lSvcRc = round((float) $lr['service_rentcar'], 2);
                        $lSvc26 = round((float) $lr['service_2026'], 2);
                        $lSvc = round((float) $lr['service_total'], 2);
                        $lStnk = round((float) $lr['stnk_cost'], 2);
                        $lKir = round((float) $lr['kir_cost'], 2);
                        $lIns = round((float) $lr['insurance_cost'], 2);
                        $lCost = round((float) $lr['total_cost'], 2);
                        $lIncRc = round((float) $lr['income_rentcar'], 2);
                        $lIncOd = round((float) $lr['paid_2026'], 2);
                        $lIncTot = round((float) $lr['total_income'], 2);
                        $lNet = round((float) $lr['net_income'], 2);
                        $lUc = round((float) $lr['uncovered_cost'], 2);
                        $lLegal = round($lStnk + $lKir + $lIns, 2);

                        $liveTotals['units']++;
                        $liveTotals['purchase_value'] += $lPurch;
                        $liveTotals['purchase_interest'] += $lPurchInt;
                        $liveTotals['service_rc'] += $lSvcRc;
                        $liveTotals['service_26'] += $lSvc26;
                        $liveTotals['service'] += $lSvc;
                        $liveTotals['stnk'] += $lStnk;
                        $liveTotals['kir'] += $lKir;
                        $liveTotals['insurance'] += $lIns;
                        $liveTotals['total_cost'] += $lCost;
                        $liveTotals['income_rc'] += $lIncRc;
                        $liveTotals['income_odoo'] += $lIncOd;
                        $liveTotals['total_income'] += $lIncTot;
                        $liveTotals['net_income'] += $lNet;
                        $liveTotals['uncovered'] += $lUc;

                        $sBucket['l_purch'] += $lPurch;
                        $sBucket['l_purch_int'] += $lPurchInt;
                        $sBucket['l_inc_rc'] += $lIncRc;
                        $sBucket['l_inc_od'] += $lIncOd;
                        $sBucket['l_inc'] += $lIncTot;
                        $sBucket['l_svc_rc'] += $lSvcRc;
                        $sBucket['l_svc_26'] += $lSvc26;
                        $sBucket['l_svc'] += $lSvc;
                        $sBucket['l_legal'] += $lLegal;
                        $sBucket['l_uc'] += $lUc;

                        $rowsOut[] = [
                            'sheet' => $sheetName,
                            'unit_key' => $lr['unit_key'],
                            'nopol' => $pl,
                            'chassis' => $ch,
                            'matched' => true,
                            'b_purch' => $bPurch, 'l_purch' => $lPurch,
                            'diff_purch' => round($lPurch - $bPurch, 2),
                            'b_purch_int' => $bPurchInt, 'l_purch_int' => $lPurchInt,
                            'diff_purch_int' => round($lPurchInt - $bPurchInt, 2),
                            'b_inc_rc' => $bIncRc, 'l_inc_rc' => $lIncRc,
                            'diff_inc_rc' => round($lIncRc - $bIncRc, 2),
                            'b_inc_od' => $bIncOd, 'l_inc_od' => $lIncOd,
                            'diff_inc_od' => round($lIncOd - $bIncOd, 2),
                            'b_inc_tot' => $bIncTot, 'l_inc_tot' => $lIncTot,
                            'diff_inc' => round($lIncTot - $bIncTot, 2),
                            'b_svc' => $bSvc, 'l_svc' => $lSvc,
                            'l_svc_rc' => $lSvcRc, 'l_svc_26' => $lSvc26,
                            'diff_svc' => round($lSvc - $bSvc, 2),
                            'b_legal' => $bLegal,
                            'l_legal' => $lLegal,
                            'diff_legal' => round($lLegal - $bLegal, 2),
                            'b_uc' => $bUc,
                            'l_uc' => $lUc,
                            'diff_uc' => round($lUc - $bUc, 2),
                        ];
                    } else {
                        $rowsOut[] = [
                            'sheet' => $sheetName,
                            'unit_key' => null,
                            'nopol' => $pl,
                            'chassis' => $ch,
                            'matched' => false,
                            'b_purch' => $bPurch, 'l_purch' => 0,
                            'diff_purch' => round(-$bPurch, 2),
                            'b_purch_int' => $bPurchInt, 'l_purch_int' => 0,
                            'diff_purch_int' => round(-$bPurchInt, 2),
                            'b_inc_rc' => $bIncRc, 'l_inc_rc' => 0,
                            'diff_inc_rc' => round(-$bIncRc, 2),
                            'b_inc_od' => $bIncOd, 'l_inc_od' => 0,
                            'diff_inc_od' => round(-$bIncOd, 2),
                            'b_inc_tot' => $bIncTot, 'l_inc_tot' => 0,
                            'diff_inc' => round(-$bIncTot, 2),
                            'b_svc' => $bSvc, 'l_svc' => 0,
                            'l_svc_rc' => 0, 'l_svc_26' => 0,
                            'diff_svc' => round(-$bSvc, 2),
                            'b_legal' => $bLegal,
                            'l_legal' => 0,
                            'diff_legal' => round(-$bLegal, 2),
                            'b_uc' => $bUc,
                            'l_uc' => 0,
                            'diff_uc' => round(-$bUc, 2),
                        ];
                    }
                }
                $bySheet[] = $sBucket;
            }

            return [
                'source_name' => $baseline['source_name'],
                'is_custom' => $baseline['is_custom'],
                'cutoff_date' => $cutoff,
                'interest_mode' => $interestMode,
                'bench_units' => $benchTotals['units'],
                'matched_units' => $matchedCount,
                'unmatched_units' => $benchTotals['units'] - $matchedCount,
                'bench_totals' => $benchTotals,
                'live_totals' => $liveTotals,
                'by_sheet' => $bySheet,
                'rows' => $rowsOut,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Download the benchmark Excel (.xlsx) filled with Live Hybrid values
     * in the exact same sheets + 39 columns (+ Parity Compare tab) for Excel parity audit.
     */
    public function exportBenchmark261(
        Request $request,
        PureOdooReportService $reportService,
        Benchmark261Exporter $exporter
    ): BinaryFileResponse {
        $cutoff = trim((string) $request->input('cutoff_date', '2026-10-31')) ?: '2026-10-31';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff)) {
            $cutoff = '2026-10-31';
        }
        $interestMode = PureOdooReportService::normalizeInterestMode($request->input('interest_mode'));
        $manualRates = $this->resolveManualRates($request, $interestMode);

        ini_set('memory_limit', '1536M');
        set_time_limit(300);

        try {
            $baseline = $exporter->loadCachedBaseline();
        } catch (RuntimeException $e) {
            abort(404, $e->getMessage());
        }
        $dataset = $reportService->buildSummaryDataset([
            'cutoff_date' => $cutoff,
            'interest_mode' => $interestMode,
            'manual_rates' => $manualRates,
            'only_chassis' => $baseline['all_chassis'],
            'only_plates' => $baseline['all_plates'],
        ]);
        $tmpPath = $exporter->generate($cutoff, $dataset);
        $countUnits = count($baseline['all_chassis'] ?: $baseline['all_plates']);
        $fileName = "UC_Benchmark_{$countUnits}_Unit_{$cutoff}.xlsx";

        return response()->download($tmpPath, $fileName)->deleteFileAfterSend(true);
    }

    /**
     * Upload a custom user/manager Benchmark Excel (.xlsx) to compare against Live Hybrid DB.
     */
    public function uploadBenchmarkExcel(Request $request, Benchmark261Exporter $exporter): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:51200',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $ext = strtolower((string) $value->getClientOriginalExtension());
                    if (!in_array($ext, ['xlsx', 'xls'], true)) {
                        $fail('The uploaded file must be a valid .xlsx or .xls workbook.');
                        return;
                    }
                    $realPath = $value->getRealPath();
                    $fh = $realPath ? @fopen($realPath, 'rb') : false;
                    if ($fh === false) {
                        $fail('Unable to read the uploaded workbook.');
                        return;
                    }
                    $magic = fread($fh, 4);
                    fclose($fh);
                    $isXlsx = str_starts_with((string) $magic, "PK\x03\x04");
                    $isXls = $magic === "\xD0\xCF\x11\xE0";
                    if (!$isXlsx && !$isXls) {
                        $fail('The uploaded file does not have a valid Excel binary header.');
                    }
                },
            ],
        ]);

        $file = $request->file('file');
        $customPath = storage_path(Benchmark261Exporter::CUSTOM_EXCEL_FILE);
        $metaPath = storage_path(Benchmark261Exporter::CUSTOM_META_FILE);
        $dir = dirname($customPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $hadPrior = is_file($customPath);
        $priorBytes = $hadPrior ? @file_get_contents($customPath) : null;
        $priorMeta = is_file($metaPath) ? @file_get_contents($metaPath) : null;

        $file->move($dir, basename($customPath));
        @file_put_contents($metaPath, json_encode([
            'original_name' => $file->getClientOriginalName(),
            'uploaded_at' => now()->toDateTimeString(),
        ]));
        $exporter->invalidateBaselineCache();

        try {
            $baseline = $exporter->loadCachedBaseline();
        } catch (RuntimeException $e) {
            if ($hadPrior && $priorBytes !== false) {
                @file_put_contents($customPath, $priorBytes);
                if ($priorMeta !== false) {
                    @file_put_contents($metaPath, $priorMeta);
                }
            } else {
                $exporter->clearCustomBenchmark();
            }
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $unitCount = 0;
        foreach ($baseline['sheets'] as $s) {
            $unitCount += count($s['units']);
        }

        return response()->json([
            'ok' => true,
            'source_name' => $baseline['source_name'],
            'total_units' => $unitCount,
            'sheets' => count($baseline['sheets']),
        ]);
    }

    /**
     * Reset uploaded custom benchmark back to the default 261-unit Blind Van file.
     */
    public function resetBenchmarkExcel(Benchmark261Exporter $exporter): JsonResponse
    {
        $exporter->clearCustomBenchmark();

        return response()->json(['ok' => true]);
    }

    private function extractFilters(Request $request, bool $useSessionDefaults = false): array
    {
        $sessionMode = $useSessionDefaults ? (array) $request->session()->get(self::SESSION_REPORT_MODE, []) : [];
        $flashedUi = $useSessionDefaults ? (array) $request->session()->get('uc_ui_filters', []) : [];

        $years = $this->parseStringArrayInput($request->input('vehicle_years'));
        if (empty($years)) {
            $singleYear = trim((string) $request->input('vehicle_year', 'all'));
            if ($singleYear !== '' && strtolower($singleYear) !== 'all' && is_numeric($singleYear)) {
                $years = [$singleYear];
            } elseif (!empty($flashedUi['vehicle_years'])) {
                $years = $this->parseStringArrayInput($flashedUi['vehicle_years']);
            }
        }

        $keygroups = $this->parseStringArrayInput($request->input('keygroups'));
        if (empty($keygroups)) {
            $singleKg = trim((string) $request->input('keygroup', ''));
            if ($singleKg !== '') {
                $keygroups = [$singleKg];
            } elseif (!empty($flashedUi['keygroups'])) {
                $keygroups = $this->parseStringArrayInput($flashedUi['keygroups']);
            }
        }

        $vehicleTypes = $this->parseStringArrayInput($request->input('vehicle_types'));
        if (empty($vehicleTypes) && !empty($flashedUi['vehicle_types'])) {
            $vehicleTypes = $this->parseStringArrayInput($flashedUi['vehicle_types']);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search === '' && !empty($flashedUi['search'])) {
            $search = trim((string) $flashedUi['search']);
        }

        $rawMode = $request->has('interest_mode')
            ? $request->input('interest_mode')
            : ($sessionMode['interest_mode'] ?? null);
        $interestMode = PureOdooReportService::normalizeInterestMode(is_string($rawMode) ? $rawMode : null);

        $cutoffRaw = $request->has('cutoff_date')
            ? trim((string) $request->input('cutoff_date', ''))
            : trim((string) ($sessionMode['cutoff_date'] ?? ''));
        $cutoffDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoffRaw) ? $cutoffRaw : null;

        $includeExcluded = $request->has('include_excluded')
            ? $request->boolean('include_excluded', false)
            : (bool) ($sessionMode['include_excluded'] ?? false);

        $manualRates = $this->resolveManualRates($request, $interestMode);

        return [
            'vehicle_year' => count($years) === 1 ? $years[0] : 'all',
            'vehicle_years' => $years,
            'search' => $search,
            'keygroup' => count($keygroups) === 1 ? $keygroups[0] : '',
            'keygroups' => $keygroups,
            'vehicle_types' => $vehicleTypes,
            'cutoff_date' => $cutoffDate,
            'interest_mode' => $interestMode,
            'manual_rates' => $manualRates,
            'include_excluded' => $includeExcluded,
        ];
    }

    /**
     * Strictly read-only resolver for manual yearly interest rates (1..6).
     * Never writes to Settings on GET; persisting is handled exclusively by POST applyMode().
     *
     * @return array<int, ?float>
     */
    private function resolveManualRates(Request $request, string $interestMode): array
    {
        if ($interestMode === PureOdooReportService::INTEREST_MANUAL && $request->has('manual_rates') && is_array($request->input('manual_rates'))) {
            return PureOdooReportService::normalizeManualRates($request->input('manual_rates'));
        }

        return $this->loadSavedManualRates();
    }

    /**
     * @return array<int, ?float>
     */
    private function loadSavedManualRates(): array
    {
        $raw = Setting::get(self::SETTING_MANUAL_RATES);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return PureOdooReportService::normalizeManualRates($decoded);
            }
        }
        return PureOdooReportService::normalizeManualRates([]);
    }

    /**
     * @return array<int, string>
     */
    private function parseStringArrayInput(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $s = trim((string) $item);
            if ($s !== '' && strtolower($s) !== 'all') {
                $out[] = $s;
            }
        }
        return array_values(array_unique($out));
    }
}
