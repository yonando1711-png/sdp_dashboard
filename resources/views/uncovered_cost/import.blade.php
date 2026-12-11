@extends('layouts.app')

@section('title', 'Rentcar Import (Uncovered Cost) - SDP Dashboard')

@section('content')
<div class="max-w-[98rem] mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-0.5 text-xs font-semibold rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300">
                    Uncovered Cost Module
                </span>
                <span class="px-2.5 py-0.5 text-xs font-semibold rounded-full bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                    IT Admin Only
                </span>
            </div>
            <h1 class="text-2xl font-bold text-slate-800 dark:text-slate-100 mt-1">
                Import Data Rentcar (Baseline &le; 2025-12-31)
            </h1>
            <p class="text-sm text-slate-500 dark:text-slate-400 mt-1">
                Upload the Rentcar master workbook (<code class="text-xs bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 rounded">.xlsx</code>). Only visible <code class="text-xs bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 rounded">Tahun YYYY</code> sheets are imported; existing batches are archived cleanly, never overwritten.
            </p>
        </div>

        @if($activeBatch || $activeServiceBatch)
        <div class="flex flex-wrap items-center gap-3">
            @if($activeBatch)
            <a href="#imported-sheet-explorer"
               class="px-3.5 py-2.5 rounded-xl bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-950/60 dark:hover:bg-indigo-900/60 border border-indigo-200 dark:border-indigo-800 text-indigo-700 dark:text-indigo-300 text-xs font-semibold transition-colors">
                Browse Imported Sheets &darr;
            </a>
            <div class="bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-200 dark:border-emerald-800 rounded-xl px-4 py-2.5 text-xs">
                <div class="font-semibold text-emerald-800 dark:text-emerald-300">
                    Master Batch #{{ $activeBatch->id }} &bull; {{ number_format($activeBatch->total_rows) }} units
                </div>
                <div class="text-emerald-700 dark:text-emerald-400 mt-0.5">
                    {{ $activeBatch->filename }} &bull; {{ optional($activeBatch->imported_at)->format('Y-m-d H:i') }}
                </div>
            </div>
            @endif
            @if($activeServiceBatch)
            <div class="bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 rounded-xl px-4 py-2.5 text-xs">
                <div class="font-semibold text-amber-800 dark:text-amber-300">
                    Service JO Batch #{{ $activeServiceBatch->id }} &bull; {{ number_format($activeServiceBatch->total_rows) }} JOs (Rp {{ number_format((float)$activeServiceBatch->total_amount, 0) }})
                </div>
                <div class="text-amber-700 dark:text-amber-400 mt-0.5">
                    {{ $activeServiceBatch->filename }} &bull; {{ optional($activeServiceBatch->imported_at)->format('Y-m-d H:i') }}
                </div>
            </div>
            @endif
        </div>
        @else
        <div class="bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 rounded-xl px-4 py-3 text-xs text-amber-800 dark:text-amber-300 font-medium">
            No active Rentcar batch imported yet.
        </div>
        @endif
    </div>

    <!-- Flash & Validation Alerts -->
    @if(session('success'))
    <div class="rounded-xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 p-4 text-sm text-emerald-800 dark:text-emerald-200">
        {{ session('success') }}
    </div>
    @endif

    @if(session('info'))
    <div class="rounded-xl bg-indigo-50 dark:bg-indigo-950/40 border border-indigo-200 dark:border-indigo-800 p-4 text-sm text-indigo-800 dark:text-indigo-200">
        {{ session('info') }}
    </div>
    @endif

    @if(session('error'))
    <div class="rounded-xl bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 p-4 text-sm text-red-800 dark:text-red-200">
        {{ session('error') }}
    </div>
    @endif

    @if($errors->any())
    <div class="rounded-xl bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 p-4 text-sm text-red-800 dark:text-red-200">
        <ul class="list-disc pl-5 space-y-1">
            @foreach($errors->all() as $err)
            <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    <!-- Step 1: 2 Upload Boxes (Master Excel & Rentcar Service JO) -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6">
        <!-- Box 1: Upload Master Workbook -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700 p-6"
             x-data="{ fileName: '', submitting: false }">
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider rounded bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300">
                    Box 1 &bull; Master Baseline
                </span>
            </div>
            <h2 class="text-lg font-semibold text-slate-800 dark:text-slate-100">
                1. Upload Master Excel (Income &le; 2025, STNK, KIR, Insurance)
            </h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                Upload <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">UC_Merged_RC_Odoo_NEW.xlsx</code> (or <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">Tahun YYYY</code> master). Only <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">INCOME (RENTCAR)</code>, <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">STNK</code>, <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">KIR</code>, and <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">INSURANCE</code> are used as Rentcar baseline.
            </p>

            <form action="{{ route('uc.import.preview') }}" method="POST" enctype="multipart/form-data"
                  @submit="submitting = true" class="mt-4 flex flex-col sm:flex-row sm:items-end gap-3">
                @csrf
                <div class="flex-1">
                    <label class="block text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5">
                        Master Workbook (.xlsx / .xls, max 64 MB)
                    </label>
                    <input type="file" name="file" accept=".xlsx,.xls" required
                           @change="fileName = $event.target.files[0]?.name || ''"
                           class="block w-full text-xs text-slate-600 dark:text-slate-300
                                  file:mr-3 file:py-2 file:px-3 file:rounded-xl file:border-0
                                  file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700
                                  dark:file:bg-indigo-950/60 dark:file:text-indigo-300
                                  hover:file:bg-indigo-100 dark:hover:file:bg-indigo-900/60
                                  border border-slate-200 dark:border-slate-700 rounded-xl bg-slate-50 dark:bg-slate-900 p-1.5">
                </div>
                <button type="submit" :disabled="submitting"
                        class="px-4 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white font-semibold text-xs transition-colors shrink-0">
                    <span x-show="!submitting">Inspect Master Excel</span>
                    <span x-show="submitting" x-cloak>Inspecting...</span>
                </button>
            </form>
        </div>

        <!-- Box 2: Upload Rentcar Service JO Workbook -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-amber-200 dark:border-amber-800/60 p-6"
             x-data="{ fileName: '', submitting: false }">
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider rounded bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300">
                    Box 2 &bull; Service JOs &le; 2025
                </span>
            </div>
            <h2 class="text-lg font-semibold text-slate-800 dark:text-slate-100">
                2. Upload Rentcar Service JOs (Rentcar_Service_JO_2005_2025.xlsx)
            </h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                Upload the extracted Rentcar-only JO workbook (<code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">&le; 2025-12-31</code>). Any <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">JO-*</code> / <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">2026+</code> rows are automatically excluded so Odoo JOs never double-count.
            </p>

            <form action="{{ route('uc.import.service.preview') }}" method="POST" enctype="multipart/form-data"
                  @submit="submitting = true" class="mt-4 flex flex-col sm:flex-row sm:items-end gap-3">
                @csrf
                <div class="flex-1">
                    <label class="block text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5">
                        Rentcar Service JO Workbook (.xlsx, max 64 MB)
                    </label>
                    <input type="file" name="file" accept=".xlsx" required
                           @change="fileName = $event.target.files[0]?.name || ''"
                           class="block w-full text-xs text-slate-600 dark:text-slate-300
                                  file:mr-3 file:py-2 file:px-3 file:rounded-xl file:border-0
                                  file:text-xs file:font-semibold file:bg-amber-50 file:text-amber-800
                                  dark:file:bg-amber-950/60 dark:file:text-amber-300
                                  hover:file:bg-amber-100 dark:hover:file:bg-amber-900/60
                                  border border-slate-200 dark:border-slate-700 rounded-xl bg-slate-50 dark:bg-slate-900 p-1.5">
                </div>
                <button type="submit" :disabled="submitting"
                        class="px-4 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 disabled:opacity-60 text-white font-semibold text-xs transition-colors shrink-0">
                    <span x-show="!submitting">Inspect Service JOs</span>
                    <span x-show="submitting" x-cloak>Streaming XML...</span>
                </button>
            </form>
        </div>
    </div>

    <!-- Step 2: Preview & Confirmation Panel -->
    @if($preview)
    @php($w = $preview['warnings'] ?? [])
    <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border-2 border-indigo-400 dark:border-indigo-500 p-6 space-y-6">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 border-b border-slate-200 dark:border-slate-700 pb-4">
            <div>
                <div class="text-xs font-semibold uppercase tracking-wider text-indigo-600 dark:text-indigo-400">
                    2. Ready to Confirm Import (Not Yet Saved)
                </div>
                <h2 class="text-xl font-bold text-slate-800 dark:text-slate-100 mt-0.5">
                    {{ $preview['original_filename'] }} &mdash; {{ number_format($preview['total_rows']) }} unit rows detected
                </h2>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                    SHA-256: <code class="font-mono">{{ substr($preview['file_hash'], 0, 24) }}...</code>
                </p>
            </div>

            <div class="flex items-center gap-3 shrink-0" x-data="{ confirming: false }">
                <form action="{{ route('uc.import.cancel') }}" method="POST">
                    @csrf
                    <button type="submit"
                            class="px-4 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 text-sm font-medium transition-colors">
                        Cancel Preview
                    </button>
                </form>

                <form action="{{ route('uc.import.confirm') }}" method="POST" @submit="confirming = true">
                    @csrf
                    <input type="hidden" name="token" value="{{ $preview['token'] }}">
                    <button type="submit" :disabled="confirming"
                            class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 text-white text-sm font-semibold transition-colors shadow-sm">
                        <span x-show="!confirming">Confirm &amp; Save Batch ({{ number_format($preview['total_rows']) }} rows)</span>
                        <span x-show="confirming" x-cloak>Saving batch...</span>
                    </button>
                </form>
            </div>
        </div>

        @if(!empty($preview['duplicate_file_batch']))
        <div class="rounded-xl bg-amber-50 dark:bg-amber-950/40 border border-amber-300 dark:border-amber-700 p-4 text-sm text-amber-900 dark:text-amber-200">
            <strong>Identical file hash already exists:</strong>
            Batch #{{ $preview['duplicate_file_batch']['id'] }} ({{ $preview['duplicate_file_batch']['filename'] }}, imported {{ $preview['duplicate_file_batch']['imported_at'] }}, currently <strong>{{ $preview['duplicate_file_batch']['status'] }}</strong>) has the exact same SHA-256 hash. Confirming will archive the previous active batch and create a new active batch without deleting older records.
        </div>
        @endif

        @if(!empty($preview['skipped_sheets']))
        <div class="rounded-xl bg-slate-50 dark:bg-slate-900/60 border border-slate-200 dark:border-slate-700 p-3 text-xs text-slate-600 dark:text-slate-300">
            <strong>Skipped sheets:</strong>
            @foreach($preview['skipped_sheets'] as $sk)
                <span class="inline-block bg-slate-200 dark:bg-slate-700 px-2 py-0.5 rounded mr-1">{{ $sk['name'] }} ({{ $sk['reason'] }})</span>
            @endforeach
        </div>
        @endif

        <!-- Sheet Row Counts -->
        <div>
            <h3 class="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-3">Rows per Visible Worksheet</h3>
            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
                @foreach($preview['sheet_counts'] as $sheetName => $cnt)
                <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3 text-center">
                    <div class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ $sheetName }}</div>
                    <div class="text-lg font-bold text-slate-800 dark:text-slate-100 mt-1">{{ number_format($cnt) }}</div>
                </div>
                @endforeach
            </div>
        </div>

        <!-- Data Quality / Anomalies Flagged -->
        <div class="space-y-3">
            <h3 class="text-sm font-semibold text-slate-700 dark:text-slate-200">Flagged Anomalies (Preserved &amp; Tagged for Audit)</h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <div class="rounded-xl border border-amber-200 dark:border-amber-800/70 bg-amber-50/70 dark:bg-amber-950/20 p-3">
                    <div class="text-xs text-amber-700 dark:text-amber-300 font-medium">Duplicate Nopol</div>
                    <div class="text-lg font-bold text-amber-900 dark:text-amber-100 mt-0.5">
                        {{ $w['duplicate_nopol_groups'] ?? 0 }} group(s) <span class="text-xs font-normal">({{ $w['duplicate_nopol_rows'] ?? 0 }} rows)</span>
                    </div>
                </div>
                <div class="rounded-xl border border-amber-200 dark:border-amber-800/70 bg-amber-50/70 dark:bg-amber-950/20 p-3">
                    <div class="text-xs text-amber-700 dark:text-amber-300 font-medium">Duplicate Chassis</div>
                    <div class="text-lg font-bold text-amber-900 dark:text-amber-100 mt-0.5">
                        {{ $w['duplicate_chassis_groups'] ?? 0 }} group(s) <span class="text-xs font-normal">({{ $w['duplicate_chassis_rows'] ?? 0 }} rows)</span>
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3">
                    <div class="text-xs text-slate-500 dark:text-slate-400 font-medium">Purchase Value = 0</div>
                    <div class="text-lg font-bold text-slate-800 dark:text-slate-100 mt-0.5">
                        {{ number_format($w['ac_zero_rows'] ?? 0) }} rows
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3">
                    <div class="text-xs text-slate-500 dark:text-slate-400 font-medium">Negative PAID Date</div>
                    <div class="text-lg font-bold text-slate-800 dark:text-slate-100 mt-0.5">
                        {{ number_format($w['negative_paid_rows'] ?? 0) }} rows
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3">
                    <div class="text-xs text-slate-500 dark:text-slate-400 font-medium">OTHER5STEM Customer</div>
                    <div class="text-lg font-bold text-slate-800 dark:text-slate-100 mt-0.5">
                        {{ number_format($w['other5stem_rows'] ?? 0) }} rows
                    </div>
                </div>
            </div>

            @if(!empty($w['duplicate_nopol_samples']) || !empty($w['duplicate_chassis_samples']))
            <div class="rounded-xl border border-amber-200 dark:border-amber-800/60 bg-amber-50/40 dark:bg-amber-950/10 p-4 text-xs space-y-2 text-slate-700 dark:text-slate-300">
                @if(!empty($w['duplicate_nopol_samples']))
                <div>
                    <strong class="text-amber-800 dark:text-amber-300">Duplicate Plates:</strong>
                    @foreach($w['duplicate_nopol_samples'] as $dup)
                        <span class="inline-block bg-white dark:bg-slate-800 border border-amber-200 dark:border-amber-700 rounded px-2 py-0.5 mr-1 mb-1">
                            <strong>{{ $dup['nopol_norm'] }}</strong>: {{ implode(', ', $dup['locations']) }}
                        </span>
                    @endforeach
                </div>
                @endif
                @if(!empty($w['duplicate_chassis_samples']))
                <div>
                    <strong class="text-amber-800 dark:text-amber-300">Duplicate Chassis:</strong>
                    @foreach($w['duplicate_chassis_samples'] as $dup)
                        <span class="inline-block bg-white dark:bg-slate-800 border border-amber-200 dark:border-amber-700 rounded px-2 py-0.5 mr-1 mb-1">
                            <strong>{{ $dup['chassis_norm'] }}</strong>: {{ implode(' vs ', $dup['plates']) }}
                        </span>
                    @endforeach
                </div>
                @endif
            </div>
            @endif
        </div>

        <!-- Sample Parsed Rows -->
        @if(!empty($preview['sample_rows']))
        <div>
            <h3 class="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-2">Sample Parsed Rows (First 10)</h3>
            <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-700 text-xs">
                    <thead class="bg-slate-50 dark:bg-slate-900/60 text-slate-500 dark:text-slate-400">
                        <tr>
                            <th class="px-3 py-2 text-left font-semibold">Sheet / Row</th>
                            <th class="px-3 py-2 text-left font-semibold">Plate (Norm)</th>
                            <th class="px-3 py-2 text-left font-semibold">Chassis</th>
                            <th class="px-3 py-2 text-left font-semibold">Customer</th>
                            <th class="px-3 py-2 text-right font-semibold">Harga Sewa</th>
                            <th class="px-3 py-2 text-right font-semibold">Income Rentcar</th>
                            <th class="px-3 py-2 text-right font-semibold">Purchase Value</th>
                            <th class="px-3 py-2 text-left font-semibold">Paid Date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @foreach($preview['sample_rows'] as $row)
                        <tr>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $row['sheet_name'] }} R{{ $row['source_row'] }}</td>
                            <td class="px-3 py-2 font-mono">{{ $row['nopol_norm'] ?? '-' }}</td>
                            <td class="px-3 py-2 font-mono">{{ $row['chassis_norm'] ?? '-' }}</td>
                            <td class="px-3 py-2">{{ $row['customer'] ?? '-' }}</td>
                            <td class="px-3 py-2 text-right">{{ $row['harga_sewa'] !== null ? number_format((float)$row['harga_sewa'], 0) : '-' }}</td>
                            <td class="px-3 py-2 text-right">{{ $row['income_rentcar'] !== null ? number_format((float)$row['income_rentcar'], 0) : '-' }}</td>
                            <td class="px-3 py-2 text-right">{{ $row['purchase_value'] !== null ? number_format((float)$row['purchase_value'], 0) : '-' }}</td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $row['paid_date'] ?? ($row['paid_raw'] ? 'RAW: ' . $row['paid_raw'] : '-') }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif
    </div>
    @endif

    <!-- Step 2B: Service JO Preview & Confirmation Panel -->
    @if(!empty($servicePreview))
    <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border-2 border-amber-400 dark:border-amber-500 p-6 space-y-5">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 border-b border-slate-200 dark:border-slate-700 pb-4">
            <div>
                <div class="text-xs font-semibold uppercase tracking-wider text-amber-600 dark:text-amber-400">
                    2B. Ready to Confirm Rentcar Service JO Import (Not Yet Saved)
                </div>
                <h2 class="text-xl font-bold text-slate-800 dark:text-slate-100 mt-0.5">
                    {{ $servicePreview['original_filename'] }} &mdash; {{ number_format($servicePreview['total_rows']) }} JOs (Rp {{ number_format((float)$servicePreview['total_amount'], 0) }})
                </h2>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                    Sheet: <code class="font-mono">{{ $servicePreview['sheet_name'] }}</code> &bull;
                    SHA-256: <code class="font-mono">{{ substr($servicePreview['file_hash'], 0, 24) }}...</code> &bull;
                    Skipped Odoo/2026+ rows: <strong>{{ number_format($servicePreview['warnings']['skipped_odoo_or_2026_rows'] ?? 0) }}</strong>
                </p>
            </div>
            <div class="flex items-center gap-3 shrink-0" x-data="{ confirming: false }">
                <form action="{{ route('uc.import.service.cancel') }}" method="POST">
                    @csrf
                    <button type="submit"
                            class="px-4 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 text-sm font-medium transition-colors">
                        Cancel Preview
                    </button>
                </form>
                <form action="{{ route('uc.import.service.confirm') }}" method="POST" @submit="confirming = true">
                    @csrf
                    <input type="hidden" name="token" value="{{ $servicePreview['token'] }}">
                    <button type="submit" :disabled="confirming"
                            class="px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 disabled:opacity-60 text-white text-sm font-semibold transition-colors shadow-sm">
                        <span x-show="!confirming">Confirm &amp; Save Service JOs ({{ number_format($servicePreview['total_rows']) }} rows)</span>
                        <span x-show="confirming" x-cloak>Importing 88k+ rows...</span>
                    </button>
                </form>
            </div>
        </div>

        @if(!empty($servicePreview['duplicate_file_batch']))
        <div class="rounded-xl bg-amber-50 dark:bg-amber-950/40 border border-amber-300 dark:border-amber-700 p-4 text-sm text-amber-900 dark:text-amber-200">
            <strong>Identical file hash already exists:</strong>
            Service Batch #{{ $servicePreview['duplicate_file_batch']['id'] }} ({{ $servicePreview['duplicate_file_batch']['filename'] }}, currently <strong>{{ $servicePreview['duplicate_file_batch']['status'] }}</strong>). Confirming will archive the previous batch and save this new active batch.
        </div>
        @endif

        <div>
            <h3 class="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-3">Service JOs per Year (&le; 2025)</h3>
            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2.5">
                @foreach($servicePreview['year_counts'] as $yr => $info)
                <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-2.5 text-center">
                    <div class="text-xs font-semibold text-slate-500 dark:text-slate-400">{{ $yr }}</div>
                    <div class="text-sm font-bold text-slate-800 dark:text-slate-100 mt-0.5">{{ number_format($info['count']) }} JO</div>
                    <div class="text-[11px] text-amber-700 dark:text-amber-400">Rp {{ number_format((float)$info['amount'], 0) }}</div>
                </div>
                @endforeach
            </div>
        </div>

        @if(!empty($servicePreview['sample_rows']))
        <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
            <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-700 text-xs">
                <thead class="bg-slate-50 dark:bg-slate-900/60 text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-3 py-2 text-left font-semibold">No. Job</th>
                        <th class="px-3 py-2 text-left font-semibold">Tgl Job</th>
                        <th class="px-3 py-2 text-left font-semibold">Nopol</th>
                        <th class="px-3 py-2 text-left font-semibold">Chassis</th>
                        <th class="px-3 py-2 text-left font-semibold">Supplier</th>
                        <th class="px-3 py-2 text-right font-semibold">Harga Total (DPP)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                    @foreach($servicePreview['sample_rows'] as $sr)
                    <tr>
                        <td class="px-3 py-2 font-mono">{{ $sr['nomor_job'] }}</td>
                        <td class="px-3 py-2">{{ $sr['tanggal_job'] ?? '-' }}</td>
                        <td class="px-3 py-2 font-mono">{{ $sr['nopol_norm'] ?? '-' }}</td>
                        <td class="px-3 py-2 font-mono">{{ $sr['chassis_norm'] ?? '-' }}</td>
                        <td class="px-3 py-2">{{ $sr['nama_supplier'] ?? ($sr['kode_sup'] ?? '-') }}</td>
                        <td class="px-3 py-2 text-right font-semibold">{{ number_format((float)$sr['harga_total'], 0) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>
    @endif

    <!-- Step 3: Import History (Master + Service JO) -->
    <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700 p-6">
        <h2 class="text-lg font-semibold text-slate-800 dark:text-slate-100 mb-4">Rentcar Service JO Batch History (&le; 2025)</h2>
        @if($serviceBatches->isEmpty())
            <p class="text-sm text-slate-500 dark:text-slate-400">No Rentcar Service JO batches imported yet. Use <strong>Box 2</strong> above to upload <code class="text-xs bg-slate-100 dark:bg-slate-900 px-1 rounded">Rentcar_Service_JO_2005_2025.xlsx</code>.</p>
        @else
            <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-700 text-xs">
                    <thead class="bg-slate-50 dark:bg-slate-900/60 text-slate-500 dark:text-slate-400">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold">Batch</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Status</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Filename &amp; SHA-256</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Total JOs</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Total DPP</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Imported By</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Imported At</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @foreach($serviceBatches as $sb)
                        <tr>
                            <td class="px-3 py-2.5 font-semibold">#{{ $sb->id }}</td>
                            <td class="px-3 py-2.5">
                                @if($sb->status === 'active')
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300 font-semibold">active</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300">archived</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5">
                                <div class="font-medium">{{ $sb->filename }}</div>
                                <div class="font-mono text-[11px] text-slate-400">{{ substr($sb->file_hash, 0, 16) }}...</div>
                            </td>
                            <td class="px-3 py-2.5 text-right font-semibold">{{ number_format($sb->total_rows) }}</td>
                            <td class="px-3 py-2.5 text-right font-semibold text-amber-700 dark:text-amber-400">Rp {{ number_format((float)$sb->total_amount, 0) }}</td>
                            <td class="px-3 py-2.5">{{ $sb->imported_by_name ?? '-' }}</td>
                            <td class="px-3 py-2.5 whitespace-nowrap">{{ optional($sb->imported_at)->format('Y-m-d H:i:s') }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700 p-6">
        <h2 class="text-lg font-semibold text-slate-800 dark:text-slate-100 mb-4">Master Excel Import Batch History</h2>
        @if($batches->isEmpty())
            <p class="text-sm text-slate-500 dark:text-slate-400">No Rentcar imports recorded yet.</p>
        @else
            <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-700 text-xs">
                    <thead class="bg-slate-50 dark:bg-slate-900/60 text-slate-500 dark:text-slate-400">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold">Batch</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Status</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Filename &amp; SHA-256</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Total Rows</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Anomalies Summary</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Imported By</th>
                            <th class="px-3 py-2.5 text-left font-semibold">Imported At</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Preview</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @foreach($batches as $batch)
                        @php($bw = $batch->warnings_json ?? [])
                        <tr>
                            <td class="px-3 py-2.5 font-semibold">#{{ $batch->id }}</td>
                            <td class="px-3 py-2.5">
                                @if($batch->status === 'active')
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300 font-semibold">active</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300">archived</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5">
                                <div class="font-medium">{{ $batch->filename }}</div>
                                <div class="font-mono text-[11px] text-slate-400">{{ substr($batch->file_hash, 0, 16) }}...</div>
                            </td>
                            <td class="px-3 py-2.5 text-right font-semibold">{{ number_format($batch->total_rows) }}</td>
                            <td class="px-3 py-2.5">
                                dupNopol={{ $bw['duplicate_nopol_groups'] ?? 0 }},
                                dupChassis={{ $bw['duplicate_chassis_groups'] ?? 0 }},
                                acZero={{ $bw['ac_zero_rows'] ?? 0 }},
                                negPaid={{ $bw['negative_paid_rows'] ?? 0 }},
                                other5stem={{ $bw['other5stem_rows'] ?? 0 }}
                            </td>
                            <td class="px-3 py-2.5">{{ $batch->imported_by_name ?? '-' }}</td>
                            <td class="px-3 py-2.5 whitespace-nowrap">{{ optional($batch->imported_at)->format('Y-m-d H:i:s') }}</td>
                            <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                <button type="button"
                                        onclick="window.dispatchEvent(new CustomEvent('uc-load-batch', { detail: { batchId: {{ $batch->id }} } }))"
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-950/60 dark:hover:bg-indigo-900/60 text-indigo-700 dark:text-indigo-300 font-semibold text-xs transition-colors">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M3 14h18m-9-4v8m-7 0h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                    <span>View Sheets</span>
                                </button>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <!-- Step 4: Complete Imported Workbook Explorer (Sheet-by-Sheet Literal Preview) -->
    @if($batches->isNotEmpty())
    @php($initialBatch = $activeBatch ?? $batches->first())
    <div id="imported-sheet-explorer"
         class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700 overflow-hidden"
         x-data="ucSheetExplorer({
             initialBatchId: {{ $initialBatch->id }},
             endpointTemplate: '{{ route('uc.import.batch.sheet', ['batch' => '__BATCH_ID__']) }}'
         })"
         x-init="init()"
         @uc-load-batch.window="switchBatch($event.detail.batchId)">

        <!-- Explorer Header -->
        <div class="p-6 pb-4 border-b border-slate-200 dark:border-slate-700 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2 py-0.5 text-[11px] font-bold uppercase tracking-wider rounded-md bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300">
                        Literal Excel Preview
                    </span>
                    <template x-if="batch">
                        <span class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-slate-100 dark:bg-slate-900 text-slate-600 dark:text-slate-300">
                            Batch #<span x-text="batch.id"></span> (<span x-text="batch.status"></span>) &bull; <span x-text="batch.filename"></span>
                        </span>
                    </template>
                </div>
                <h2 class="text-lg font-bold text-slate-800 dark:text-slate-100 mt-1.5">
                    Imported Rentcar Workbook &mdash; Sheet-by-Sheet Data Viewer
                </h2>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                    Displaying all 39 literal Excel columns (<code class="text-[11px] bg-slate-100 dark:bg-slate-900 px-1 rounded">A</code>&ndash;<code class="text-[11px] bg-slate-100 dark:bg-slate-900 px-1 rounded">AM</code>) for every imported <code class="text-[11px] bg-slate-100 dark:bg-slate-900 px-1 rounded">Tahun YYYY</code> worksheet (Sheet 1 summary <code class="text-[11px] bg-slate-100 dark:bg-slate-900 px-1 rounded">Ringkasan Total</code> excluded).
                </p>
            </div>

            <!-- Batch Switcher Dropdown -->
            <div class="flex items-center gap-2 shrink-0">
                <label class="text-xs font-semibold text-slate-500 dark:text-slate-400">Batch:</label>
                <select x-model.number="batchId" @change="switchBatch(batchId, false)"
                        class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 text-xs font-semibold text-slate-700 dark:text-slate-200 px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                    @foreach($batches as $b)
                        <option value="{{ $b->id }}">
                            #{{ $b->id }} [{{ strtoupper($b->status) }}] {{ $b->filename }} ({{ number_format($b->total_rows) }})
                        </option>
                    @endforeach
                </select>
            </div>
        </div>

        <!-- Excel-style Sheet Tabs Bar -->
        <div class="px-6 pt-3 bg-slate-50/80 dark:bg-slate-900/60 border-b border-slate-200 dark:border-slate-700 flex items-center gap-1.5 overflow-x-auto">
            <template x-for="(count, sheetName) in sheetCounts" :key="sheetName">
                <button type="button"
                        @click="selectSheet(sheetName)"
                        style="border-top-left-radius: 0.75rem; border-top-right-radius: 0.75rem;"
                        class="px-3.5 py-2 text-xs font-semibold whitespace-nowrap border border-b-0 transition-colors flex items-center gap-2"
                        :class="(scope === 'sheet' && activeSheet === sheetName)
                            ? 'bg-white dark:bg-slate-800 text-indigo-600 dark:text-indigo-400 border-slate-200 dark:border-slate-700 shadow-sm -mb-px'
                            : 'bg-transparent text-slate-600 dark:text-slate-400 border-transparent hover:bg-slate-200/60 dark:hover:bg-slate-800/60 hover:text-slate-800 dark:hover:text-slate-200'">
                    <span x-text="sheetName"></span>
                    <span class="px-1.5 py-0.5 rounded-full text-[10px] font-bold"
                          :class="(scope === 'sheet' && activeSheet === sheetName)
                              ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-950 dark:text-indigo-300'
                              : 'bg-slate-200/80 text-slate-600 dark:bg-slate-700 dark:text-slate-300'"
                          x-text="fmtInt(count)"></span>
                </button>
            </template>

            <button type="button"
                    @click="selectAllSheets()"
                    style="border-top-left-radius: 0.75rem; border-top-right-radius: 0.75rem;"
                    class="ml-auto px-3.5 py-2 text-xs font-semibold whitespace-nowrap border border-b-0 transition-colors flex items-center gap-1.5"
                    :class="scope === 'all'
                        ? 'bg-white dark:bg-slate-800 text-emerald-600 dark:text-emerald-400 border-slate-200 dark:border-slate-700 shadow-sm -mb-px'
                        : 'bg-transparent text-slate-500 dark:text-slate-400 border-transparent hover:bg-slate-200/60 dark:hover:bg-slate-800/60'">
                <span>All Sheets</span>
                <span class="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-slate-200/80 dark:bg-slate-700 text-slate-600 dark:text-slate-300"
                      x-text="batch ? fmtInt(batch.total_rows) : '0'"></span>
            </button>
        </div>

        <!-- Sheet Totals KPI Strip -->
        <div class="px-6 py-4 bg-white dark:bg-slate-800 border-b border-slate-200 dark:border-slate-700 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-3 py-2">
                <div class="text-[10px] uppercase tracking-wider font-semibold text-slate-400">Units Shown / Sheet</div>
                <div class="text-sm font-bold text-slate-800 dark:text-slate-100 mt-0.5 tabular-nums" x-text="fmtInt(totals.count)">0</div>
            </div>
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-3 py-2">
                <div class="text-[10px] uppercase tracking-wider font-semibold text-slate-400">Purchase Value (DPP)</div>
                <div class="text-sm font-bold text-slate-800 dark:text-slate-100 mt-0.5 tabular-nums" x-text="fmtRp(totals.purchase_value)">0</div>
            </div>
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-3 py-2">
                <div class="text-[10px] uppercase tracking-wider font-semibold text-slate-400">Purchase + Interest</div>
                <div class="text-sm font-bold text-slate-800 dark:text-slate-100 mt-0.5 tabular-nums" x-text="fmtRp(totals.purchase_plus_interest)">0</div>
            </div>
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-3 py-2">
                <div class="text-[10px] uppercase tracking-wider font-semibold text-slate-400">Total Cost (Ops)</div>
                <div class="text-sm font-bold text-amber-600 dark:text-amber-400 mt-0.5 tabular-nums" x-text="fmtRp(totals.total_cost)">0</div>
            </div>
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-3 py-2">
                <div class="text-[10px] uppercase tracking-wider font-semibold text-slate-400">Net Income</div>
                <div class="text-sm font-bold text-emerald-600 dark:text-emerald-400 mt-0.5 tabular-nums" x-text="fmtRp(totals.net_income)">0</div>
            </div>
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-3 py-2">
                <div class="text-[10px] uppercase tracking-wider font-semibold text-slate-400">Uncovered Cost</div>
                <div class="text-sm font-bold mt-0.5 tabular-nums"
                     :class="(totals.uncovered_cost || 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'"
                     x-text="fmtRp(totals.uncovered_cost)">0</div>
            </div>
        </div>

        <!-- Filter & Search Controls -->
        <div class="px-6 py-3.5 bg-slate-50/50 dark:bg-slate-900/30 border-b border-slate-200 dark:border-slate-700 flex flex-col md:flex-row md:items-center gap-3">
            <div class="relative flex-1 min-w-[220px]">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                <input type="text"
                       x-model="search"
                       @input.debounce.300ms="page = 1; fetchSheet()"
                       placeholder="Search NOPOL, Chassis, Customer, Vehicle Type, Keygroup, Lokasi, or No..."
                       class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs text-slate-700 dark:text-slate-200 placeholder-slate-400 focus:ring-2 focus:ring-indigo-500">
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <select x-model="anomaly" @change="page = 1; fetchSheet()"
                        class="rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs text-slate-700 dark:text-slate-200 px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                    <option value="">All Rows (No Anomaly Filter)</option>
                    <option value="any">Flagged Anomalies Only</option>
                    <option value="dup_nopol">Duplicate Nopol</option>
                    <option value="dup_chassis">Duplicate Chassis</option>
                    <option value="ac_zero">Purchase Value = 0</option>
                    <option value="negative_paid">Negative PAID Date</option>
                    <option value="other5stem">OTHER5STEM Customer</option>
                </select>

                <select x-model="perPage" @change="page = 1; fetchSheet()"
                        class="rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs text-slate-700 dark:text-slate-200 px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                    <option value="50">50 rows / page</option>
                    <option value="100">100 rows / page</option>
                    <option value="250">250 rows / page</option>
                    <option value="500">500 rows / page</option>
                    <option value="all">Show Entire Sheet (All Rows)</option>
                </select>

                <button type="button"
                        x-show="search !== '' || anomaly !== ''"
                        @click="search = ''; anomaly = ''; page = 1; fetchSheet()"
                        class="px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Clear
                </button>

                <div x-show="loading" class="inline-flex items-center gap-1.5 text-xs text-indigo-600 dark:text-indigo-400 font-semibold px-2">
                    <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                    <span>Loading...</span>
                </div>
            </div>
        </div>

        <!-- Error Banner -->
        <div x-show="errorMsg" x-cloak class="mx-6 mt-4 rounded-xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800 p-3 text-xs text-rose-700 dark:text-rose-300" x-text="errorMsg"></div>

        <!-- Literal 39-Column Excel Spreadsheet Table -->
        <style>
            .uc-excel-grid .tabular-nums { font-variant-numeric: tabular-nums; }
        </style>
        <div class="uc-excel-grid relative overflow-auto border-b border-slate-200 dark:border-slate-700" style="max-height: 68vh;">
            <table class="min-w-max w-full border-collapse text-[11px]">
                <thead class="sticky top-0 z-20">
                    <!-- Row 1: Excel Column Letters -->
                    <tr class="bg-slate-200/90 dark:bg-slate-950 text-slate-500 dark:text-slate-400 text-[10px] font-mono border-b border-slate-300 dark:border-slate-700">
                        <th class="sticky left-0 z-30 bg-slate-200 dark:bg-slate-950 px-2.5 py-1 text-center border-r border-slate-300 dark:border-slate-700" style="width: 64px; min-width: 64px;">A</th>
                        <th x-show="scope === 'all'" class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">SHEET</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">B</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">C</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">D</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">E</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">F</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">G</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">H</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">I</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">J</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">K</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">L</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">M</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">N</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">O</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">P</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">Q</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">R</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">S</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">T</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">U</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">V</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">W</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">X</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">Y</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">Z</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AA</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AB</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AC</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AD</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AE</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AF</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AG</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AH</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AI</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AJ</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AK</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AL</th>
                        <th class="px-2 py-1 text-center border-r border-slate-300 dark:border-slate-800">AM</th>
                        <th class="px-2 py-1 text-center">AUDIT</th>
                    </tr>
                    <!-- Row 2: Literal Excel Column Headers -->
                    <tr class="bg-slate-100 dark:bg-slate-900 text-slate-700 dark:text-slate-200 uppercase text-[10px] font-bold tracking-wider border-b-2 border-slate-300 dark:border-slate-700">
                        <th class="sticky left-0 z-30 bg-slate-100 dark:bg-slate-900 px-2.5 py-2.5 text-center border-r border-slate-300 dark:border-slate-700 whitespace-nowrap">NO.</th>
                        <th x-show="scope === 'all'" class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">SHEET</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">KEYGROUP</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">CHASSIS</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">NOPOL</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">NOPOL (NORM)</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">TYPE CODE</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">VEHICLE-TYPE</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">TAHUN</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">CUSTOMER</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">START SEWA</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">END SEWA</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">PERIODE SEWA</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">HARGA SEWA (EXC. PPN)</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">HARGA SEWA / DPP</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">SERVICE COST</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">STNK COST</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">KIR COST</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">INSURANCE COST</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap bg-amber-50/60 dark:bg-amber-950/30">TOTAL COST</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">CUT OFF</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">UMUR MOBIL</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">%COST/DPP (SETAHUN)</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">PAID</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">N'INCOME DIBAYAR</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">INCOME (RENTCAR)</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">INCOME (ODOO)</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap bg-sky-50/60 dark:bg-sky-950/30">TOTAL INCOME</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap bg-emerald-50/60 dark:bg-emerald-950/30">NET INCOME</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">PURCHASE VALUE</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">PURCHASE + INTEREST</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">PURCHASE DATE</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap bg-rose-50/60 dark:bg-rose-950/30">UNCOVERED COST</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">UC / DPP</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">BOOK VALUE</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">STNK DATE</th>
                        <th class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">ASR DATE</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">COLOR</th>
                        <th class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">KM</th>
                        <th class="px-2.5 py-2.5 text-left border-r border-slate-200 dark:border-slate-800 whitespace-nowrap">LOKASI</th>
                        <th class="px-2.5 py-2.5 text-left whitespace-nowrap">ANOMALY FLAGS</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-slate-100 dark:divide-slate-700/60 text-slate-700 dark:text-slate-200">
                    <template x-if="!loading && rows.length === 0">
                        <tr>
                            <td colspan="41" class="px-6 py-10 text-center text-sm text-slate-400">
                                No matching rows found in this worksheet.
                            </td>
                        </tr>
                    </template>

                    <template x-for="row in rows" :key="row.id">
                        <tr class="hover:bg-indigo-50/40 dark:hover:bg-slate-700/40 transition-colors"
                            :class="row.anomalies && row.anomalies.length > 0 ? 'bg-amber-50/25 dark:bg-amber-950/10' : ''">
                            <!-- A: NO. (sticky left) -->
                            <td class="sticky left-0 z-10 px-2.5 py-1.5 text-center font-mono font-semibold border-r border-slate-200 dark:border-slate-700 whitespace-nowrap"
                                :class="row.anomalies && row.anomalies.length > 0 ? 'bg-amber-50 dark:bg-slate-800 text-amber-700 dark:text-amber-300' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300'"
                                :title="'Excel Row ' + row.source_row">
                                <span x-text="row.source_no ?? '-'"></span>
                            </td>
                            <!-- Optional Sheet Column when viewing All Sheets -->
                            <td x-show="scope === 'all'" class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 font-semibold text-indigo-600 dark:text-indigo-400" x-text="row.sheet_name"></td>
                            <!-- B: KEYGROUP -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 font-mono text-slate-600 dark:text-slate-300" x-text="row.keygroup || '-'"></td>
                            <!-- C: CHASSIS -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.chassis || '-'"></td>
                            <!-- D: NOPOL RAW -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.nopol_raw || '-'"></td>
                            <!-- E: NOPOL NORM -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 font-mono font-bold text-indigo-700 dark:text-indigo-300" x-text="row.nopol_norm || '-'"></td>
                            <!-- F: TYPE CODE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 font-mono text-slate-500 dark:text-slate-400" x-text="row.type_code || '-'"></td>
                            <!-- G: VEHICLE-TYPE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 truncate" style="max-width: 260px;" :title="row.vehicle_type || ''" x-text="row.vehicle_type || '-'"></td>
                            <!-- H: TAHUN -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.vehicle_year ?? '-'"></td>
                            <!-- I: CUSTOMER -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800 truncate" style="max-width: 240px;" :title="row.customer || ''" x-text="row.customer || '-'"></td>
                            <!-- J: START SEWA -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.start_sewa || '-'"></td>
                            <!-- K: END SEWA -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.end_sewa || '-'"></td>
                            <!-- L: PERIODE SEWA -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtDec(row.periode_sewa, 1)"></td>
                            <!-- M: HARGA SEWA -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.harga_sewa)"></td>
                            <!-- N: HARGA SEWA / DPP -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtPct(row.harga_sewa_dpp)"></td>
                            <!-- O: SERVICE COST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.service_cost)"></td>
                            <!-- P: STNK COST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.stnk_cost)"></td>
                            <!-- Q: KIR COST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.kir_cost)"></td>
                            <!-- R: INSURANCE COST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.insurance_cost)"></td>
                            <!-- S: TOTAL COST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums font-semibold bg-amber-50/30 dark:bg-amber-950/10" x-text="fmtRp(row.total_cost)"></td>
                            <!-- T: CUT OFF -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.cut_off_date || '-'"></td>
                            <!-- U: UMUR MOBIL -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtDec(row.umur_mobil, 1)"></td>
                            <!-- V: %COST/DPP (SETAHUN) -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtPct(row.pct_cost_dpp_year)"></td>
                            <!-- W: PAID -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono">
                                <span x-show="row.paid_date" x-text="row.paid_date"></span>
                                <span x-show="!row.paid_date && row.paid_raw" class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300 text-[10px]" x-text="'RAW: ' + row.paid_raw"></span>
                                <span x-show="!row.paid_date && !row.paid_raw" class="text-slate-400">-</span>
                            </td>
                            <!-- X: N'INCOME DIBAYAR -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="row.n_income_paid !== null ? fmtDec(row.n_income_paid, 0) : '-'"></td>
                            <!-- Y: INCOME (RENTCAR) -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.income_rentcar)"></td>
                            <!-- Z: INCOME (ODOO) -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums text-slate-400" x-text="row.income_odoo_raw !== null ? fmtRp(row.income_odoo_raw) : '-'"></td>
                            <!-- AA: TOTAL INCOME -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums font-semibold bg-sky-50/30 dark:bg-sky-950/10" x-text="fmtRp(row.total_income)"></td>
                            <!-- AB: NET INCOME -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums font-semibold bg-emerald-50/30 dark:bg-emerald-950/10 text-emerald-700 dark:text-emerald-300" x-text="fmtRp(row.net_income)"></td>
                            <!-- AC: PURCHASE VALUE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.purchase_value)"></td>
                            <!-- AD: PURCHASE + INTEREST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums font-semibold" x-text="fmtRp(row.purchase_plus_interest)"></td>
                            <!-- AE: PURCHASE DATE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.purchase_date || '-'"></td>
                            <!-- AF: UNCOVERED COST -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums font-bold bg-rose-50/30 dark:bg-rose-950/10"
                                :class="row.uncovered_cost > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'"
                                x-text="fmtRp(row.uncovered_cost)"></td>
                            <!-- AG: UC / DPP -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtDec(row.uc_per_dpp, 2)"></td>
                            <!-- AH: BOOK VALUE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="fmtRp(row.book_value)"></td>
                            <!-- AI: STNK DATE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.stnk_date || '-'"></td>
                            <!-- AJ: ASR DATE -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-center border-r border-slate-100 dark:border-slate-800 font-mono" x-text="row.asr_date || '-'"></td>
                            <!-- AK: COLOR -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800" x-text="row.color || '-'"></td>
                            <!-- AL: KM -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap text-right border-r border-slate-100 dark:border-slate-800 tabular-nums" x-text="row.km !== null ? fmtInt(row.km) : '-'"></td>
                            <!-- AM: LOKASI -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap border-r border-slate-100 dark:border-slate-800" x-text="row.location || '-'"></td>
                            <!-- AUDIT FLAGS -->
                            <td class="px-2.5 py-1.5 whitespace-nowrap">
                                <template x-if="!row.anomalies || row.anomalies.length === 0">
                                    <span class="text-slate-400">&mdash;</span>
                                </template>
                                <div class="inline-flex items-center gap-1" x-show="row.anomalies && row.anomalies.length > 0">
                                    <template x-for="flag in row.anomalies" :key="flag">
                                        <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900/60 dark:text-amber-300" x-text="flag"></span>
                                    </template>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>

                <!-- Sticky Footer: Excel TOTAL / AVERAGE Row -->
                <tfoot class="sticky bottom-0 z-20 bg-slate-100 dark:bg-slate-900 border-t-2 border-slate-300 dark:border-slate-600 text-[11px] font-bold text-slate-800 dark:text-slate-100">
                    <tr>
                        <td class="sticky left-0 z-30 bg-slate-100 dark:bg-slate-900 px-2.5 py-2.5 text-center border-r border-slate-300 dark:border-slate-700">&Sigma;</td>
                        <td x-show="scope === 'all'" class="px-2.5 py-2.5 border-r border-slate-200 dark:border-slate-800">ALL</td>
                        <td colspan="11" class="px-2.5 py-2.5 border-r border-slate-200 dark:border-slate-800 text-left uppercase tracking-wider text-[10px] text-slate-600 dark:text-slate-300">
                            TOTAL / AVERAGE (<span x-text="fmtInt(totals.count)"></span> UNIT)
                        </td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.harga_sewa)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtPct(totals.avg_harga_sewa_dpp)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.service_cost)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.stnk_cost)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.kir_cost)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.insurance_cost)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums text-amber-700 dark:text-amber-300" x-text="fmtRp(totals.total_cost)"></td>
                        <td class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800">-</td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtDec(totals.avg_umur_mobil, 1)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtPct(totals.avg_pct_cost_dpp)"></td>
                        <td class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800">-</td>
                        <td class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800">-</td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.income_rentcar)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.income_odoo_raw)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums text-sky-700 dark:text-sky-300" x-text="fmtRp(totals.total_income)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums text-emerald-700 dark:text-emerald-300" x-text="fmtRp(totals.net_income)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.purchase_value)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.purchase_plus_interest)"></td>
                        <td class="px-2.5 py-2.5 text-center border-r border-slate-200 dark:border-slate-800">-</td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums"
                            :class="(totals.uncovered_cost || 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'"
                            x-text="fmtRp(totals.uncovered_cost)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtDec(totals.uc_per_dpp, 2)"></td>
                        <td class="px-2.5 py-2.5 text-right border-r border-slate-200 dark:border-slate-800 tabular-nums" x-text="fmtRp(totals.book_value)"></td>
                        <td colspan="6" class="px-2.5 py-2.5 text-left text-[10px] text-slate-400"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- Pagination Footer -->
        <div class="px-6 py-3.5 bg-slate-50/70 dark:bg-slate-900/40 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 text-xs text-slate-600 dark:text-slate-300">
            <div>
                Showing
                <strong x-text="fmtInt(pagination.from)">0</strong>&ndash;<strong x-text="fmtInt(pagination.to)">0</strong>
                of <strong x-text="fmtInt(pagination.total)">0</strong> rows
                <span x-show="scope === 'sheet' && activeSheet">in <strong class="text-indigo-600 dark:text-indigo-400" x-text="activeSheet"></strong></span>
                <span x-show="scope === 'all'">across <strong>All Sheets</strong></span>
            </div>

            <div class="flex items-center gap-1.5">
                <button type="button" @click="goPage(1)" :disabled="pagination.current_page <= 1 || loading"
                        class="px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 font-semibold">
                    &laquo; First
                </button>
                <button type="button" @click="goPage(pagination.current_page - 1)" :disabled="pagination.current_page <= 1 || loading"
                        class="px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 font-semibold">
                    &lsaquo; Prev
                </button>
                <span class="px-3 py-1.5 font-mono text-[11px]">
                    Page <strong x-text="pagination.current_page">1</strong> / <strong x-text="pagination.last_page">1</strong>
                </span>
                <button type="button" @click="goPage(pagination.current_page + 1)" :disabled="pagination.current_page >= pagination.last_page || loading"
                        class="px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 font-semibold">
                    Next &rsaquo;
                </button>
                <button type="button" @click="goPage(pagination.last_page)" :disabled="pagination.current_page >= pagination.last_page || loading"
                        class="px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 font-semibold">
                    Last &raquo;
                </button>
            </div>
        </div>
    </div>

    <script>
    function ucSheetExplorer(config) {
        return {
            batchId: config.initialBatchId,
            endpointTemplate: config.endpointTemplate,
            batch: null,
            sheetCounts: {},
            scope: 'sheet',
            activeSheet: '',
            search: '',
            anomaly: '',
            perPage: '100',
            page: 1,
            loading: false,
            errorMsg: '',
            rows: [],
            totals: {
                count: 0,
                harga_sewa: 0,
                avg_harga_sewa_dpp: null,
                service_cost: 0,
                stnk_cost: 0,
                kir_cost: 0,
                insurance_cost: 0,
                total_cost: 0,
                avg_umur_mobil: null,
                avg_pct_cost_dpp: null,
                income_rentcar: 0,
                income_odoo_raw: 0,
                total_income: 0,
                net_income: 0,
                purchase_value: 0,
                purchase_plus_interest: 0,
                uncovered_cost: 0,
                uc_per_dpp: 0,
                book_value: 0,
            },
            pagination: {
                current_page: 1,
                last_page: 1,
                per_page: 100,
                total: 0,
                from: 0,
                to: 0,
            },

            init() {
                this.fetchSheet();
            },

            switchBatch(newBatchId, scroll = true) {
                this.batchId = Number(newBatchId);
                this.scope = 'sheet';
                this.activeSheet = '';
                this.page = 1;
                this.fetchSheet();
                if (scroll) {
                    const el = document.getElementById('imported-sheet-explorer');
                    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            },

            selectSheet(sheetName) {
                this.scope = 'sheet';
                this.activeSheet = sheetName;
                this.page = 1;
                this.fetchSheet();
            },

            selectAllSheets() {
                this.scope = 'all';
                this.page = 1;
                this.fetchSheet();
            },

            goPage(p) {
                if (p < 1 || p > this.pagination.last_page) return;
                this.page = p;
                this.fetchSheet();
            },

            async fetchSheet() {
                this.loading = true;
                this.errorMsg = '';
                try {
                    const base = this.endpointTemplate.replace('__BATCH_ID__', String(this.batchId));
                    const params = new URLSearchParams({
                        scope: this.scope,
                        sheet: this.activeSheet,
                        search: this.search,
                        anomaly: this.anomaly,
                        per_page: this.perPage,
                        page: String(this.page),
                    });
                    const res = await fetch(`${base}?${params.toString()}`, {
                        headers: { 'Accept': 'application/json' }
                    });
                    if (!res.ok) {
                        throw new Error(`Failed to load sheet data (HTTP ${res.status})`);
                    }
                    const data = await res.json();
                    this.batch = data.batch;
                    this.sheetCounts = data.batch?.sheet_counts || {};
                    this.scope = data.scope || 'sheet';
                    this.activeSheet = data.active_sheet || '';
                    this.totals = data.totals || this.totals;
                    this.pagination = data.pagination || this.pagination;
                    this.rows = data.rows || [];
                } catch (err) {
                    this.errorMsg = err.message || 'Failed to load imported sheet preview.';
                } finally {
                    this.loading = false;
                }
            },

            fmtInt(val) {
                if (val === null || val === undefined || val === '') return '-';
                return Number(val).toLocaleString('en-US', { maximumFractionDigits: 0 });
            },

            fmtRp(val) {
                if (val === null || val === undefined || val === '') return '-';
                return Math.round(Number(val)).toLocaleString('en-US');
            },

            fmtDec(val, digits = 2) {
                if (val === null || val === undefined || val === '') return '-';
                return Number(val).toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits });
            },

            fmtPct(val) {
                if (val === null || val === undefined || val === '') return '-';
                return (Number(val) * 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '%';
            },
        };
    }
    </script>
    @endif
</div>
@endsection

