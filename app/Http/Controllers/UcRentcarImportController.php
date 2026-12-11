<?php

namespace App\Http\Controllers;

use App\Models\UcRentcarImport;
use App\Models\UcRentcarService;
use App\Models\UcRentcarServiceImport;
use App\Models\UcRentcarUnit;
use App\Services\UncoveredCost\RentcarExcelParser;
use App\Services\UncoveredCost\RentcarServiceExcelParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class UcRentcarImportController extends Controller
{
    private const PREVIEW_DIR = 'private/uc_previews';
    private const PREVIEW_TTL_SECONDS = 7200; // 2 hours
    private const SQLITE_SAFE_CHUNK_SIZE = 20; // 20 * 43 cols = 860 vars < 999 SQLite limit
    private const MYSQL_SAFE_CHUNK_SIZE = 200; // 200 * 43 cols = 8,600 vars < 65,535 MySQL placeholder limit

    public function index(Request $request): View
    {
        $this->pruneStalePreviews();

        $preview = null;
        $token = $request->session()->get('uc_preview_token');
        if (is_string($token) && preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            $preview = $this->loadPreviewMeta($token);
            if ($preview === null) {
                $request->session()->forget('uc_preview_token');
            }
        }

        $servicePreview = null;
        $svcToken = $request->session()->get('uc_svc_preview_token');
        if (is_string($svcToken) && preg_match('/^[A-Za-z0-9]{40}$/', $svcToken)) {
            $servicePreview = $this->loadServicePreviewMeta($svcToken);
            if ($servicePreview === null) {
                $request->session()->forget('uc_svc_preview_token');
            }
        }

        $batches = UcRentcarImport::orderByDesc('id')->get();
        $activeBatch = $batches->firstWhere('status', 'active');

        $serviceBatches = UcRentcarServiceImport::orderByDesc('id')->get();
        $activeServiceBatch = $serviceBatches->firstWhere('status', 'active');

        return view('uncovered_cost.import', compact(
            'batches',
            'activeBatch',
            'preview',
            'serviceBatches',
            'activeServiceBatch',
            'servicePreview'
        ));
    }

    public function preview(Request $request, RentcarExcelParser $parser): RedirectResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:65536',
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

        ini_set('memory_limit', '512M');
        set_time_limit(180);

        $this->pruneStalePreviews();
        $this->clearSessionPreview($request);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        $token = Str::random(40);

        $dir = $this->previewDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $excelFilename = "{$token}.{$ext}";
        $excelPath = $dir . DIRECTORY_SEPARATOR . $excelFilename;
        if (!@copy($file->getRealPath(), $excelPath)) {
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Failed to store temporary workbook for preview.');
        }

        try {
            $parsed = $parser->parse($excelPath);
        } catch (\Throwable $e) {
            @unlink($excelPath);
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Failed to inspect Rentcar workbook: ' . $e->getMessage());
        }

        $duplicateBatch = UcRentcarImport::where('file_hash', $parsed['file_hash'])
            ->latest('id')
            ->first();

        $summary = $parser->buildPreviewSummary($parsed);
        $meta = array_merge($summary, [
            'token' => $token,
            'original_filename' => $file->getClientOriginalName(),
            'excel_filename' => $excelFilename,
            'created_at' => time(),
            'duplicate_file_batch' => $duplicateBatch ? [
                'id' => $duplicateBatch->id,
                'filename' => $duplicateBatch->filename,
                'status' => $duplicateBatch->status,
                'imported_at' => optional($duplicateBatch->imported_at)->format('Y-m-d H:i:s'),
            ] : null,
        ]);

        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . "{$token}.json",
            json_encode($meta, JSON_UNESCAPED_UNICODE)
        );

        $request->session()->put('uc_preview_token', $token);

        return redirect()
            ->route('uc.import.index')
            ->with('info', 'Workbook inspected. Please review the sheet counts and anomalies below before confirming import.');
    }

    public function confirm(Request $request, RentcarExcelParser $parser): RedirectResponse
    {
        $request->validate([
            'token' => 'required|string|size:40|regex:/^[A-Za-z0-9]+$/',
        ]);

        $token = $request->input('token');
        if ($token !== $request->session()->get('uc_preview_token')) {
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Preview session expired or mismatched. Please upload the workbook again.');
        }

        $meta = $this->loadPreviewMeta($token);
        if ($meta === null) {
            $request->session()->forget('uc_preview_token');
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Preview files could not be found. Please upload the workbook again.');
        }

        $excelPath = $this->previewDir() . DIRECTORY_SEPARATOR . $meta['excel_filename'];
        if (!is_file($excelPath)) {
            $this->deletePreviewFiles($token, $meta['excel_filename']);
            $request->session()->forget('uc_preview_token');
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Temporary uploaded file expired. Please upload the workbook again.');
        }

        ini_set('memory_limit', '512M');
        set_time_limit(300);
        DB::disableQueryLog();

        try {
            $parsed = $parser->parse($excelPath);

            $batch = DB::transaction(function () use ($parsed, $meta): UcRentcarImport {
                UcRentcarImport::where('status', 'active')->update(['status' => 'archived']);

                $now = now();
                $batch = UcRentcarImport::create([
                    'filename' => $meta['original_filename'],
                    'file_hash' => $parsed['file_hash'],
                    'status' => 'active',
                    'total_rows' => $parsed['total_rows'],
                    'sheet_counts_json' => $parsed['sheet_counts'],
                    'warnings_json' => $parsed['warnings'],
                    'imported_by_id' => auth()->id(),
                    'imported_by_name' => auth()->user()?->name,
                    'imported_at' => $now,
                ]);

                $insertRows = [];
                foreach ($parsed['rows'] as $row) {
                    $row['import_id'] = $batch->id;
                    $row['created_at'] = $now;
                    $row['updated_at'] = $now;
                    $insertRows[] = $row;
                }

                $chunkSize = DB::connection()->getDriverName() === 'sqlite'
                    ? self::SQLITE_SAFE_CHUNK_SIZE
                    : self::MYSQL_SAFE_CHUNK_SIZE;

                foreach (array_chunk($insertRows, $chunkSize) as $chunk) {
                    UcRentcarUnit::insert($chunk);
                }

                return $batch;
            });
        } catch (\Throwable $e) {
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Import failed and rolled back safely: ' . $e->getMessage());
        }

        $this->deletePreviewFiles($token, $meta['excel_filename']);
        $request->session()->forget('uc_preview_token');

        return redirect()
            ->route('uc.import.index')
            ->with('success', "Batch #{$batch->id} imported successfully: " . number_format($batch->total_rows) . " unit rows saved from {$batch->filename}.");
    }

    public function cancelPreview(Request $request): RedirectResponse
    {
        $this->clearSessionPreview($request);

        return redirect()
            ->route('uc.import.index')
            ->with('info', 'Preview cancelled and temporary file removed.');
    }

    public function servicePreview(Request $request, RentcarServiceExcelParser $parser): RedirectResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:65536',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $ext = strtolower((string) $value->getClientOriginalExtension());
                    if ($ext !== 'xlsx') {
                        $fail('The uploaded Rentcar Service JO file must be a valid .xlsx workbook.');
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
                    if (!str_starts_with((string) $magic, "PK\x03\x04")) {
                        $fail('The uploaded file does not have a valid .xlsx zip header.');
                    }
                },
            ],
        ]);

        ini_set('memory_limit', '512M');
        set_time_limit(180);

        $this->pruneStalePreviews();
        $this->clearSessionServicePreview($request);

        $file = $request->file('file');
        $token = Str::random(40);
        $dir = $this->previewDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $excelFilename = "svc_{$token}.xlsx";
        $excelPath = $dir . DIRECTORY_SEPARATOR . $excelFilename;
        if (!@copy($file->getRealPath(), $excelPath)) {
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Failed to store temporary Service JO workbook for preview.');
        }

        try {
            $parsed = $parser->parse($excelPath, summaryOnly: true);
        } catch (\Throwable $e) {
            @unlink($excelPath);
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Failed to inspect Rentcar Service JO workbook: ' . $e->getMessage());
        }

        $duplicateBatch = UcRentcarServiceImport::where('file_hash', $parsed['file_hash'])
            ->latest('id')
            ->first();

        $meta = [
            'token' => $token,
            'original_filename' => $file->getClientOriginalName(),
            'excel_filename' => $excelFilename,
            'file_hash' => $parsed['file_hash'],
            'sheet_name' => $parsed['sheet_name'],
            'total_rows' => $parsed['total_rows'],
            'total_amount' => $parsed['total_amount'],
            'year_counts' => $parsed['year_counts'],
            'warnings' => $parsed['warnings'],
            'sample_rows' => $parsed['sample_rows'],
            'created_at' => time(),
            'duplicate_file_batch' => $duplicateBatch ? [
                'id' => $duplicateBatch->id,
                'filename' => $duplicateBatch->filename,
                'status' => $duplicateBatch->status,
                'imported_at' => optional($duplicateBatch->imported_at)->format('Y-m-d H:i:s'),
            ] : null,
        ];

        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . "svc_{$token}.json",
            json_encode($meta, JSON_UNESCAPED_UNICODE)
        );

        $request->session()->put('uc_svc_preview_token', $token);

        return redirect()
            ->route('uc.import.index')
            ->with('info', 'Rentcar Service JO workbook inspected (' . number_format($parsed['total_rows']) . ' JOs). Review summary below before confirming.');
    }

    public function serviceConfirm(Request $request, RentcarServiceExcelParser $parser): RedirectResponse
    {
        $request->validate([
            'token' => 'required|string|size:40|regex:/^[A-Za-z0-9]+$/',
        ]);

        $token = $request->input('token');
        if ($token !== $request->session()->get('uc_svc_preview_token')) {
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Service JO preview session expired or mismatched. Please upload again.');
        }

        $meta = $this->loadServicePreviewMeta($token);
        if ($meta === null) {
            $request->session()->forget('uc_svc_preview_token');
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Service JO preview file not found. Please upload again.');
        }

        $excelPath = $this->previewDir() . DIRECTORY_SEPARATOR . $meta['excel_filename'];
        if (!is_file($excelPath)) {
            $this->deleteServicePreviewFiles($token, $meta['excel_filename']);
            $request->session()->forget('uc_svc_preview_token');
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Temporary Service JO file expired. Please upload again.');
        }

        ini_set('memory_limit', '1024M');
        set_time_limit(600);
        DB::disableQueryLog();

        $chunkSize = DB::connection()->getDriverName() === 'sqlite' ? 35 : 400;

        try {
            $batch = DB::transaction(function () use ($parser, $excelPath, $meta, $chunkSize): UcRentcarServiceImport {
                UcRentcarServiceImport::where('status', 'active')->update(['status' => 'archived']);

                $now = now();
                $batch = UcRentcarServiceImport::create([
                    'filename' => $meta['original_filename'],
                    'file_hash' => $meta['file_hash'],
                    'status' => 'active',
                    'total_rows' => 0,
                    'total_amount' => 0,
                    'year_counts_json' => [],
                    'warnings_json' => [],
                    'imported_by_id' => auth()->id(),
                    'imported_by_name' => auth()->user()?->name,
                    'imported_at' => $now,
                ]);

                $result = $parser->parse(
                    $excelPath,
                    summaryOnly: false,
                    onBatch: function (array $rows) use ($batch, $now): void {
                        foreach ($rows as &$r) {
                            $r['import_id'] = $batch->id;
                            $r['created_at'] = $now;
                            $r['updated_at'] = $now;
                        }
                        unset($r);
                        UcRentcarService::insert($rows);
                    },
                    batchSize: $chunkSize
                );

                $batch->update([
                    'total_rows' => $result['total_rows'],
                    'total_amount' => $result['total_amount'],
                    'year_counts_json' => $result['year_counts'],
                    'warnings_json' => $result['warnings'],
                ]);

                return $batch;
            });
        } catch (\Throwable $e) {
            return redirect()
                ->route('uc.import.index')
                ->with('error', 'Rentcar Service JO import failed and rolled back: ' . $e->getMessage());
        }

        $this->deleteServicePreviewFiles($token, $meta['excel_filename']);
        $request->session()->forget('uc_svc_preview_token');

        return redirect()
            ->route('uc.import.index')
            ->with('success', "Rentcar Service Batch #{$batch->id} imported successfully: " . number_format($batch->total_rows) . ' JOs (Rp ' . number_format((float) $batch->total_amount, 0) . ') saved.');
    }

    public function serviceCancel(Request $request): RedirectResponse
    {
        $this->clearSessionServicePreview($request);

        return redirect()
            ->route('uc.import.index')
            ->with('info', 'Service JO preview cancelled and temporary file removed.');
    }

    /**
     * Return literal sheet-by-sheet rows & aggregates for an imported Rentcar batch.
     */
    public function sheetData(Request $request, UcRentcarImport $batch): JsonResponse
    {
        $sheetCounts = is_array($batch->sheet_counts_json) ? $batch->sheet_counts_json : [];

        // Fallback if sheet_counts_json is empty: derive directly from uc_rentcar_units
        if (empty($sheetCounts)) {
            $sheetCounts = UcRentcarUnit::where('import_id', $batch->id)
                ->selectRaw('sheet_name, COUNT(*) as cnt')
                ->groupBy('sheet_name')
                ->orderBy('sheet_name')
                ->pluck('cnt', 'sheet_name')
                ->map(fn ($v) => (int) $v)
                ->all();
        }

        // Filter out any non-Tahun summary sheet defensively
        $sheetNames = array_values(array_filter(
            array_keys($sheetCounts),
            fn (string $name): bool => (bool) preg_match('/^Tahun\s+\d{4}$/i', trim($name))
        ));
        if (empty($sheetNames)) {
            $sheetNames = array_keys($sheetCounts);
        }

        $scope = $request->input('scope') === 'all' ? 'all' : 'sheet';
        $requestedSheet = trim((string) $request->input('sheet', ''));
        $activeSheet = in_array($requestedSheet, $sheetNames, true)
            ? $requestedSheet
            : ($sheetNames[0] ?? '');

        $search = trim((string) $request->input('search', ''));
        $anomaly = trim((string) $request->input('anomaly', ''));
        $perPageRaw = (string) $request->input('per_page', '100');
        $page = max(1, (int) $request->input('page', 1));

        $query = UcRentcarUnit::where('import_id', $batch->id);

        if ($scope === 'sheet' && $activeSheet !== '') {
            $query->where('sheet_name', $activeSheet);
        }

        if ($search !== '') {
            $like = '%' . mb_strtolower($search) . '%';
            $query->where(function ($q) use ($like, $search): void {
                $q->whereRaw("LOWER(COALESCE(nopol_raw, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(nopol_norm, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(chassis, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(chassis_norm, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(customer, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(vehicle_type, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(keygroup, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(type_code, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(location, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(color, '')) LIKE ?", [$like]);

                if (ctype_digit($search)) {
                    $q->orWhere('source_no', (int) $search);
                }
            });
        }

        if ($anomaly === 'any') {
            $query->whereNotNull('anomalies_json')->where('anomalies_json', '!=', '')->where('anomalies_json', '!=', '[]');
        } elseif (in_array($anomaly, ['dup_nopol', 'dup_chassis', 'ac_zero', 'negative_paid', 'other5stem'], true)) {
            $query->where('anomalies_json', 'like', '%"' . $anomaly . '"%');
        }

        // Compute sheet/filtered totals in a single SQL query
        $agg = (clone $query)->selectRaw('
            COUNT(*) as row_count,
            COALESCE(SUM(harga_sewa), 0) as sum_harga_sewa,
            AVG(NULLIF(harga_sewa_dpp, 0)) as avg_harga_sewa_dpp,
            COALESCE(SUM(service_cost), 0) as sum_service_cost,
            COALESCE(SUM(stnk_cost), 0) as sum_stnk_cost,
            COALESCE(SUM(kir_cost), 0) as sum_kir_cost,
            COALESCE(SUM(insurance_cost), 0) as sum_insurance_cost,
            COALESCE(SUM(total_cost), 0) as sum_total_cost,
            AVG(umur_mobil) as avg_umur_mobil,
            AVG(NULLIF(pct_cost_dpp_year, 0)) as avg_pct_cost_dpp,
            COALESCE(SUM(income_rentcar), 0) as sum_income_rentcar,
            COALESCE(SUM(COALESCE(income_odoo_raw, 0)), 0) as sum_income_odoo_raw,
            COALESCE(SUM(COALESCE(income_rentcar, 0) + COALESCE(income_odoo_raw, 0)), 0) as sum_total_income,
            COALESCE(SUM((COALESCE(income_rentcar, 0) + COALESCE(income_odoo_raw, 0)) - COALESCE(total_cost, 0)), 0) as sum_net_income,
            COALESCE(SUM(purchase_value), 0) as sum_purchase_value,
            COALESCE(SUM(purchase_plus_interest), 0) as sum_purchase_plus_interest,
            COALESCE(SUM(COALESCE(purchase_plus_interest, 0) - ((COALESCE(income_rentcar, 0) + COALESCE(income_odoo_raw, 0)) - COALESCE(total_cost, 0))), 0) as sum_uncovered_cost,
            COALESCE(SUM(book_value), 0) as sum_book_value
        ')->first();

        $totalRows = (int) ($agg->row_count ?? 0);

        // Determine per-page size safely
        if ($perPageRaw === 'all') {
            $perPage = $scope === 'all' ? 500 : max(1, min($totalRows ?: 1, 2000));
        } else {
            $perPage = in_array((int) $perPageRaw, [50, 100, 250, 500], true) ? (int) $perPageRaw : 100;
        }

        $lastPage = max(1, (int) ceil($totalRows / $perPage));
        $page = min($page, $lastPage);
        $offset = ($page - 1) * $perPage;

        $orderedQuery = (clone $query);
        if ($scope === 'all') {
            $orderedQuery->orderBy('sheet_name')->orderBy('source_row');
        } else {
            $orderedQuery->orderBy('source_row');
        }

        $units = $orderedQuery->skip($offset)->take($perPage)->get();

        $rows = $units->map(static function (UcRentcarUnit $u): array {
            $incomeRentcar = (float) ($u->income_rentcar ?? 0);
            $incomeOdoo = $u->income_odoo_raw !== null ? (float) $u->income_odoo_raw : null;
            $totalIncome = $incomeRentcar + ($incomeOdoo ?? 0.0);
            $totalCost = (float) ($u->total_cost ?? 0);
            $netIncome = $totalIncome - $totalCost;
            $purchaseValue = (float) ($u->purchase_value ?? 0);
            $purchasePlusInterest = (float) ($u->purchase_plus_interest ?? 0);
            $uncoveredCost = $purchasePlusInterest - $netIncome;
            $ucPerDpp = $purchaseValue > 0 ? ($uncoveredCost / $purchaseValue) : 0.0;

            return [
                'id' => $u->id,
                'sheet_name' => $u->sheet_name,
                'source_row' => $u->source_row,
                'source_no' => $u->source_no,
                'keygroup' => $u->keygroup,
                'chassis' => $u->chassis,
                'nopol_raw' => $u->nopol_raw,
                'nopol_norm' => $u->nopol_norm,
                'type_code' => $u->type_code,
                'vehicle_type' => $u->vehicle_type,
                'vehicle_year' => $u->vehicle_year,
                'customer' => $u->customer,
                'start_sewa' => optional($u->start_sewa)->format('Y-m-d'),
                'end_sewa' => optional($u->end_sewa)->format('Y-m-d'),
                'periode_sewa' => $u->periode_sewa,
                'harga_sewa' => (float) ($u->harga_sewa ?? 0),
                'harga_sewa_dpp' => $u->harga_sewa_dpp,
                'service_cost' => (float) ($u->service_cost ?? 0),
                'stnk_cost' => (float) ($u->stnk_cost ?? 0),
                'kir_cost' => (float) ($u->kir_cost ?? 0),
                'insurance_cost' => (float) ($u->insurance_cost ?? 0),
                'total_cost' => $totalCost,
                'cut_off_date' => optional($u->cut_off_date)->format('Y-m-d'),
                'umur_mobil' => $u->umur_mobil,
                'pct_cost_dpp_year' => $u->pct_cost_dpp_year,
                'paid_date' => optional($u->paid_date)->format('Y-m-d'),
                'paid_raw' => $u->paid_raw,
                'n_income_paid' => $u->n_income_paid,
                'income_rentcar' => $incomeRentcar,
                'income_odoo_raw' => $incomeOdoo,
                'total_income' => $totalIncome,
                'net_income' => $netIncome,
                'purchase_value' => $purchaseValue,
                'purchase_plus_interest' => $purchasePlusInterest,
                'purchase_date' => optional($u->purchase_date)->format('Y-m-d'),
                'uncovered_cost' => $uncoveredCost,
                'uc_per_dpp' => $ucPerDpp,
                'book_value' => (float) ($u->book_value ?? 0),
                'stnk_date' => optional($u->stnk_date)->format('Y-m-d'),
                'asr_date' => optional($u->asr_date)->format('Y-m-d'),
                'color' => $u->color,
                'km' => $u->km,
                'location' => $u->location,
                'anomalies' => is_array($u->anomalies_json) ? $u->anomalies_json : [],
            ];
        })->values()->all();

        $sumPurchaseVal = (float) ($agg->sum_purchase_value ?? 0);
        $sumUncovered = (float) ($agg->sum_uncovered_cost ?? 0);

        $orderedSheetCounts = [];
        foreach ($sheetNames as $sn) {
            $orderedSheetCounts[$sn] = (int) ($sheetCounts[$sn] ?? 0);
        }

        return response()->json([
            'batch' => [
                'id' => $batch->id,
                'filename' => $batch->filename,
                'status' => $batch->status,
                'total_rows' => $batch->total_rows,
                'imported_at' => optional($batch->imported_at)->format('Y-m-d H:i:s'),
                'sheet_counts' => $orderedSheetCounts,
            ],
            'scope' => $scope,
            'active_sheet' => $activeSheet,
            'totals' => [
                'count' => $totalRows,
                'harga_sewa' => (float) ($agg->sum_harga_sewa ?? 0),
                'avg_harga_sewa_dpp' => $agg->avg_harga_sewa_dpp !== null ? (float) $agg->avg_harga_sewa_dpp : null,
                'service_cost' => (float) ($agg->sum_service_cost ?? 0),
                'stnk_cost' => (float) ($agg->sum_stnk_cost ?? 0),
                'kir_cost' => (float) ($agg->sum_kir_cost ?? 0),
                'insurance_cost' => (float) ($agg->sum_insurance_cost ?? 0),
                'total_cost' => (float) ($agg->sum_total_cost ?? 0),
                'avg_umur_mobil' => $agg->avg_umur_mobil !== null ? (float) $agg->avg_umur_mobil : null,
                'avg_pct_cost_dpp' => $agg->avg_pct_cost_dpp !== null ? (float) $agg->avg_pct_cost_dpp : null,
                'income_rentcar' => (float) ($agg->sum_income_rentcar ?? 0),
                'income_odoo_raw' => (float) ($agg->sum_income_odoo_raw ?? 0),
                'total_income' => (float) ($agg->sum_total_income ?? 0),
                'net_income' => (float) ($agg->sum_net_income ?? 0),
                'purchase_value' => $sumPurchaseVal,
                'purchase_plus_interest' => (float) ($agg->sum_purchase_plus_interest ?? 0),
                'uncovered_cost' => $sumUncovered,
                'uc_per_dpp' => $sumPurchaseVal > 0 ? ($sumUncovered / $sumPurchaseVal) : 0.0,
                'book_value' => (float) ($agg->sum_book_value ?? 0),
            ],
            'pagination' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $totalRows,
                'from' => $totalRows > 0 ? ($offset + 1) : 0,
                'to' => min($offset + $perPage, $totalRows),
            ],
            'rows' => $rows,
        ]);
    }

    private function previewDir(): string
    {
        return storage_path('app' . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'uc_previews');
    }

    private function loadPreviewMeta(string $token): ?array
    {
        $dir = $this->previewDir();
        $jsonPath = $dir . DIRECTORY_SEPARATOR . "{$token}.json";
        if (!is_file($jsonPath)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($jsonPath), true);
        if (!is_array($data) || empty($data['excel_filename'])) {
            return null;
        }
        $excelPath = $dir . DIRECTORY_SEPARATOR . $data['excel_filename'];
        if (!is_file($excelPath)) {
            return null;
        }

        return $data;
    }

    private function clearSessionPreview(Request $request): void
    {
        $token = $request->session()->pull('uc_preview_token');
        if (is_string($token) && preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            $meta = $this->loadPreviewMeta($token);
            $this->deletePreviewFiles($token, $meta['excel_filename'] ?? null);
        }
    }

    private function deletePreviewFiles(string $token, ?string $excelFilename): void
    {
        $dir = $this->previewDir();
        @unlink($dir . DIRECTORY_SEPARATOR . "{$token}.json");
        if ($excelFilename) {
            @unlink($dir . DIRECTORY_SEPARATOR . $excelFilename);
        }
    }

    private function loadServicePreviewMeta(string $token): ?array
    {
        $dir = $this->previewDir();
        $jsonPath = $dir . DIRECTORY_SEPARATOR . "svc_{$token}.json";
        if (!is_file($jsonPath)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($jsonPath), true);
        if (!is_array($data) || empty($data['excel_filename'])) {
            return null;
        }
        if (!is_file($dir . DIRECTORY_SEPARATOR . $data['excel_filename'])) {
            return null;
        }

        return $data;
    }

    private function clearSessionServicePreview(Request $request): void
    {
        $token = $request->session()->pull('uc_svc_preview_token');
        if (is_string($token) && preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            $meta = $this->loadServicePreviewMeta($token);
            $this->deleteServicePreviewFiles($token, $meta['excel_filename'] ?? null);
        }
    }

    private function deleteServicePreviewFiles(string $token, ?string $excelFilename): void
    {
        $dir = $this->previewDir();
        @unlink($dir . DIRECTORY_SEPARATOR . "svc_{$token}.json");
        if ($excelFilename) {
            @unlink($dir . DIRECTORY_SEPARATOR . $excelFilename);
        }
    }

    private function pruneStalePreviews(): void
    {
        $dir = $this->previewDir();
        if (!is_dir($dir)) {
            return;
        }

        $cutoff = time() - self::PREVIEW_TTL_SECONDS;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_file($path) && @filemtime($path) < $cutoff) {
                @unlink($path);
            }
        }
    }
}

