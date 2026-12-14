@extends('layouts.app')

@section('title', 'Uncovered Cost - SDP Dashboard')

@section('content')
<style>
    .uc-table-wrap { overflow-x: auto; max-height: 65vh; border-radius: 0.75rem; border: 1px solid #cbd5e1; }
    .dark .uc-table-wrap { border-color: #334155; }
    .uc-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 12px; }
    .uc-table thead th {
        position: sticky; top: 0; z-index: 10;
        background: #1e293b; color: #f8fafc; font-weight: 600;
        padding: 9px 10px; text-align: left; white-space: nowrap;
        border-bottom: 2px solid #0f172a; border-right: 1px solid #334155;
    }
    .uc-table tbody td {
        padding: 7px 10px; border-bottom: 1px solid #e2e8f0; border-right: 1px solid #f1f5f9;
        white-space: nowrap; vertical-align: middle;
    }
    .dark .uc-table tbody td { border-bottom-color: #1e293b; border-right-color: #1e293b; }
    .uc-table tbody tr:hover td { background: rgba(99, 102, 241, 0.06); }
    .uc-num { text-align: right; font-variant-numeric: tabular-nums; }
    .uc-tab-btn { padding: 8px 14px; font-size: 12px; font-weight: 600; border-radius: 0.6rem; transition: all .15s; cursor: pointer; }
    .uc-tab-active { background: #4f46e5; color: #ffffff; box-shadow: 0 2px 6px rgba(79,70,229,0.28); }
    .uc-tab-idle { background: #ffffff; color: #475569; border: 1px solid #cbd5e1; }
    .dark .uc-tab-idle { background: #1e293b; color: #cbd5e1; border-color: #334155; }
    .uc-yr-btn {
        padding: 6px 13px; font-size: 12px; font-weight: 700; border-radius: 0.5rem;
        transition: all .15s; cursor: pointer; white-space: nowrap;
    }
    .uc-yr-active { background: #4f46e5; color: #ffffff; box-shadow: 0 2px 5px rgba(79,70,229,0.3); }
    .uc-yr-idle { background: #f1f5f9; color: #475569; }
    .dark .uc-yr-idle { background: #1e293b; color: #cbd5e1; }
    .uc-yr-idle:hover { background: #e2e8f0; color: #0f172a; }
    .dark .uc-yr-idle:hover { background: #334155; color: #ffffff; }
    .uc-modal-backdrop {
        position: fixed; inset: 0; z-index: 60; background: rgba(15, 23, 42, 0.65);
        backdrop-filter: blur(3px); display: flex; align-items: center; justify-content: center; padding: 16px;
    }
    .uc-modal-box {
        width: 100%; max-width: 1180px; max-height: 90vh; display: flex; flex-direction: column;
        border-radius: 1rem; overflow: hidden; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.45);
    }
</style>

@php
    $meta = $dataset['meta'];
    $byYear = $dataset['by_year'];
    $yearsDesc = array_reverse($dataset['available_years']);
    $interestMode = $filters['interest_mode'] ?? 'manual';
    $manualRates = $filters['manual_rates'] ?? [1 => null, 2 => null, 3 => null, 4 => null, 5 => null, 6 => null];
    $manualParts = [];
    for ($__yr = 1; $__yr <= 6; $__yr++) {
        $__v = $manualRates[$__yr] ?? null;
        if ($__v !== null && $__v !== '') {
            $manualParts[] = "Y{$__yr}:" . rtrim(rtrim(number_format((float) $__v, 2, '.', ''), '0'), '.') . '%';
        }
    }
    $manualSummary = !empty($manualParts) ? implode(' ', $manualParts) : 'Belum Diisi (0%)';
    $interestLabel = match ($interestMode) {
        'manual' => "Manual ({$manualSummary})",
        'old' => 'Old Interest (5.5% / 14% / 21% + 3.5%/yr)',
        'new' => 'New Interest (5.5% -> +7% -> +7% + 3.5%/yr)',
        default => 'Tanpa Bunga (0% DPP)',
    };
    $queryParams = array_filter([
        'vehicle_year' => $filters['vehicle_year'] !== 'all' ? $filters['vehicle_year'] : null,
        'keygroup' => $filters['keygroup'] !== '' ? $filters['keygroup'] : null,
        'search' => $filters['search'] !== '' ? $filters['search'] : null,
        'cutoff_date' => $filters['cutoff_date'] ?? null,
        'interest_mode' => $interestMode !== 'none' ? $interestMode : null,
        'include_excluded' => $filters['include_excluded'] ? '1' : null,
    ], fn ($v) => $v !== null && $v !== '');
@endphp

<div class="max-w-full mx-auto px-4 sm:px-6 py-5 space-y-5"
     x-data="uncoveredCostApp()"
     x-init="init()">

    <!-- Header & Export -->
    <div class="flex flex-col xl:flex-row xl:items-center xl:justify-between gap-4 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-2xl p-5 shadow-sm">
        <div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="px-2.5 py-0.5 font-bold rounded-full bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                    Hybrid: Rentcar &le; 2025 + Odoo 2026+
                </span>
                <span class="px-2.5 py-0.5 font-bold rounded-full {{ $interestMode === 'manual' ? 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300' : ($interestMode === 'old' ? 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300' : ($interestMode === 'new' ? 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300')) }}">
                    Bunga: {{ $interestLabel }}
                </span>
                <span class="text-slate-500 dark:text-slate-400">
                    Odoo Sync: <strong>{{ $meta['last_synced_at'] ? \Carbon\Carbon::parse($meta['last_synced_at'])->format('d/m/Y H:i') : 'Belum sync' }}</strong>
                </span>
                @if($meta['master_batch'])
                    <span class="text-slate-500 dark:text-slate-400">
                        &bull; Master RC: <strong>#{{ $meta['master_batch']->id }}</strong> ({{ $meta['master_batch']->filename }})
                    </span>
                @else
                    <span class="text-amber-600 font-semibold">&bull; Master Rentcar belum diimport</span>
                @endif
                @if($meta['service_batch'])
                    <span class="text-slate-500 dark:text-slate-400">
                        &bull; Service JO RC: <strong>#{{ $meta['service_batch']->id }}</strong> ({{ number_format($meta['total_repairs_rentcar']) }} JOs)
                    </span>
                @else
                    <span class="text-amber-600 font-semibold">&bull; Service JO Rentcar belum diimport</span>
                @endif
            </div>
            <h1 class="text-2xl font-bold text-slate-800 dark:text-slate-100 mt-1.5">
                Uncovered Cost &mdash; Accounting Report
            </h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                Menggabungkan Income, STNK, KIR, Asuransi, dan Service JO Rentcar (&le; 31/12/2025) dengan Paid Invoice &amp; Service JO Odoo (&ge; 01/01/2026) tanpa double-counting.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <button type="button" @click="openBenchmarkModal()"
                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold border border-indigo-300 dark:border-indigo-700 bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-950/40 dark:hover:bg-indigo-900/60 text-indigo-700 dark:text-indigo-300 shadow-xs cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path>
                </svg>
                Benchmark Test (261 Unit)
            </button>

            <form method="POST" action="{{ route('uc.report.export') }}" class="inline">
                @csrf
                <template x-for="yr in selectedYears" :key="'ex-yr-' + yr">
                    <input type="hidden" name="vehicle_years[]" :value="yr">
                </template>
                <template x-for="kg in selectedKeygroups" :key="'ex-kg-' + kg">
                    <input type="hidden" name="keygroups[]" :value="kg">
                </template>
                <template x-for="vt in selectedVehicleTypes" :key="'ex-vt-' + vt">
                    <input type="hidden" name="vehicle_types[]" :value="vt">
                </template>
                <input type="hidden" name="search" :value="searchQuery">
                @if(!empty($filters['cutoff_date']))
                    <input type="hidden" name="cutoff_date" value="{{ $filters['cutoff_date'] }}">
                @endif
                <input type="hidden" name="interest_mode" value="{{ $interestMode }}">
                @if($interestMode === 'manual')
                    @for($yr = 1; $yr <= 6; $yr++)
                        <input type="hidden" name="manual_rates[{{ $yr }}]" :value="uiManualRates[{{ $yr }}] ?? ''">
                    @endfor
                @endif
                @if(!empty($filters['include_excluded']))
                    <input type="hidden" name="include_excluded" value="1">
                @endif
                <button type="submit"
                        class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold shadow-md cursor-pointer"
                        style="background:#059669;color:#ffffff;">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <span>Download Master Excel (.xlsx)</span>
                    <span class="px-1.5 py-0.5 rounded bg-black/20 text-[10px] font-extrabold"
                          x-text="fmt(filteredUnits.length) + ' Unit'"></span>
                </button>
            </form>
        </div>
    </div>

    <!-- 6 Financial KPI Cards -->
    <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
        <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 p-3.5">
            <div class="text-[11px] font-semibold uppercase text-slate-400">Jumlah Unit</div>
            <div class="text-xl font-bold text-slate-800 dark:text-slate-100 mt-0.5" x-text="fmt(filteredUnits.length)"></div>
            <div class="text-[10.5px] text-slate-500 mt-1">
                Purchase: <span class="font-semibold" x-text="'Rp ' + fmt(currentKpis.purchase_value)"></span>
            </div>
            <div class="text-[10.5px] text-amber-600 dark:text-amber-400 mt-0.5" x-show="currentKpis.interest_amount > 0">
                P+Int: <span class="font-semibold" x-text="'Rp ' + fmt(currentKpis.purchase_plus_interest)"></span>
                <span x-text="'(+' + fmt(currentKpis.interest_amount) + ')'"></span>
            </div>
        </div>

        <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 p-3.5">
            <div class="text-[11px] font-semibold uppercase text-slate-400">Service Cost (RC+Odoo)</div>
            <div class="text-base font-bold mt-1" style="color:#d97706;" x-text="'Rp ' + fmt(currentKpis.service_total)"></div>
            <div class="text-[10.5px] text-slate-500 mt-1" x-text="'RC: ' + fmt(currentKpis.service_rentcar) + ' | Odoo 26+: ' + fmt(currentKpis.service_2026)"></div>
        </div>

        <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 p-3.5">
            <div class="text-[11px] font-semibold uppercase text-slate-400">Total Cost (+Legal RC)</div>
            <div class="text-base font-bold mt-1" style="color:#b45309;" x-text="'Rp ' + fmt(currentKpis.total_cost)"></div>
            <div class="text-[10.5px] text-slate-500 mt-1" x-text="'STNK/KIR/Ins: Rp ' + fmt(currentKpis.stnk_cost + currentKpis.kir_cost + currentKpis.insurance_cost)"></div>
        </div>

        <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 p-3.5">
            <div class="text-[11px] font-semibold uppercase text-slate-400">Total Income (RC+26+)</div>
            <div class="text-base font-bold mt-1" style="color:#059669;" x-text="'Rp ' + fmt(currentKpis.total_income)"></div>
            <div class="text-[10.5px] text-slate-500 mt-1" x-text="'RC: ' + fmt(currentKpis.income_rentcar) + ' | 26+: ' + fmt(currentKpis.paid_2026)"></div>
        </div>

        <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 p-3.5">
            <div class="text-[11px] font-semibold uppercase text-slate-400">Net Income</div>
            <div class="text-base font-bold mt-1" style="color:#2563eb;" x-text="'Rp ' + fmt(currentKpis.net_income)"></div>
            <div class="text-[10.5px] text-slate-500 mt-1">Total Income &minus; Total Cost</div>
        </div>

        <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 p-3.5">
            <div class="text-[11px] font-semibold uppercase text-slate-400">Total Uncovered Cost</div>
            <div class="text-base font-bold mt-1" style="color:#dc2626;" x-text="'Rp ' + fmt(currentKpis.uncovered_cost)"></div>
            <div class="text-[10.5px] text-slate-500 mt-1">
                Recovery: <strong x-text="currentKpis.purchase_value > 0 ? (Math.round((currentKpis.total_income / currentKpis.purchase_value) * 1000) / 10 + '%') : '0%'"></strong>
                &bull; <span class="font-semibold">{{ $interestMode === 'manual' ? 'Manual Int.' : ($interestMode === 'old' ? 'Old Int.' : ($interestMode === 'new' ? 'New Int.' : 'DPP Only')) }}</span>
            </div>
        </div>
    </div>

    <!-- Horizontal Multi-Year Switcher -->
    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl p-3 shadow-xs">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2 px-1">
            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                Pilih Tahun Kendaraan (Multi-Select):
                <span class="font-normal normal-case text-slate-400 ml-1">&bull; Klik beberapa tahun untuk digabung</span>
            </span>
            <span class="text-xs text-indigo-600 dark:text-indigo-400 font-semibold"
                  x-text="selectedYearsLabel + ' (' + fmt(filteredUnits.length) + ' Unit)'">
            </span>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 overflow-x-auto pb-1">
            <button type="button" @click="selectAllYears()"
                    :class="selectedYears.length === 0 ? 'uc-yr-btn uc-yr-active' : 'uc-yr-btn uc-yr-idle'">
                Semua Tahun
            </button>
            @foreach($yearsDesc as $yr)
                <button type="button" @click="toggleYear('{{ $yr }}')"
                        :class="selectedYears.includes('{{ $yr }}') ? 'uc-yr-btn uc-yr-active' : 'uc-yr-btn uc-yr-idle'">
                    {{ $yr }}
                </button>
            @endforeach
        </div>
    </div>

    <!-- Search, Multi-Keygroup & Multi-Tipe-Mobil Filter Strip -->
    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl p-3 flex flex-wrap items-center gap-2.5">
        <!-- Multi-Select Keygroup -->
        <div class="relative" style="min-width:190px;" @click.away="kgDropdownOpen = false">
            <button type="button" @click="kgDropdownOpen = !kgDropdownOpen; vtDropdownOpen = false"
                    class="w-full px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs flex items-center justify-between gap-2 cursor-pointer">
                <span class="truncate font-semibold"
                      x-text="selectedKeygroups.length === 0 ? 'Semua Keygroup' : (selectedKeygroups.length === 1 ? selectedKeygroups[0] : (selectedKeygroups.length + ' Keygroup dipilih'))"></span>
                <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                </svg>
            </button>
            <div x-show="kgDropdownOpen" x-cloak
                 class="absolute z-40 left-0 mt-1.5 w-72 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-600 rounded-xl shadow-2xl p-2 space-y-2">
                <input type="text" x-model="kgSearch" placeholder="Cari Keygroup..."
                       class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-slate-50 dark:bg-slate-800 text-xs">
                <div class="flex items-center justify-between text-[11px] px-1">
                    <button type="button" @click="selectFilteredKeygroups()" class="font-bold text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer">Pilih Hasil Cari</button>
                    <button type="button" @click="selectedKeygroups = []; applyFilter()" class="font-bold text-rose-500 hover:underline cursor-pointer">Clear (<span x-text="selectedKeygroups.length"></span>)</button>
                </div>
                <div class="max-h-56 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800 text-xs">
                    <template x-for="kg in filteredKeygroupOptions" :key="'kg-' + kg">
                        <label class="flex items-center gap-2 px-2 py-1.5 hover:bg-indigo-50 dark:hover:bg-slate-800 cursor-pointer rounded">
                            <input type="checkbox" :value="kg" x-model="selectedKeygroups" @change="applyFilter()"
                                   class="w-3.5 h-3.5 rounded border-slate-300 text-indigo-600">
                            <span class="truncate font-medium" x-text="kg"></span>
                        </label>
                    </template>
                    <div x-show="filteredKeygroupOptions.length === 0" class="py-3 text-center text-slate-400">Tidak ditemukan</div>
                </div>
            </div>
        </div>

        <!-- Multi-Select Tipe Mobil (Vehicle Type) -->
        <div class="relative" style="min-width:225px; max-width:280px;" @click.away="vtDropdownOpen = false">
            <button type="button" @click="vtDropdownOpen = !vtDropdownOpen; kgDropdownOpen = false"
                    class="w-full px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs flex items-center justify-between gap-2 cursor-pointer">
                <span class="truncate font-semibold"
                      x-text="selectedVehicleTypes.length === 0 ? 'Semua Tipe Mobil' : (selectedVehicleTypes.length === 1 ? selectedVehicleTypes[0] : (selectedVehicleTypes.length + ' Tipe Mobil dipilih'))"></span>
                <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                </svg>
            </button>
            <div x-show="vtDropdownOpen" x-cloak
                 class="absolute z-40 left-0 mt-1.5 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-600 rounded-xl shadow-2xl p-2 space-y-2"
                 style="width: 580px; max-width: 90vw;">
                <input type="text" x-model="vtSearch" placeholder="Cari Tipe Mobil (mis. BLIND VAN, AVANZA)..."
                       class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-slate-50 dark:bg-slate-800 text-xs">
                <div class="flex items-center justify-between text-[11px] px-1">
                    <button type="button" @click="selectFilteredVehicleTypes()" class="font-bold text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer">Pilih Hasil Cari</button>
                    <button type="button" @click="selectedVehicleTypes = []; applyFilter()" class="font-bold text-rose-500 hover:underline cursor-pointer">Clear (<span x-text="selectedVehicleTypes.length"></span>)</button>
                </div>
                <div class="max-h-72 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800 text-xs">
                    <template x-for="vt in filteredVehicleTypeOptions" :key="'vt-' + vt">
                        <label class="flex items-start gap-2 px-2 py-2 hover:bg-indigo-50 dark:hover:bg-slate-800 cursor-pointer rounded">
                            <input type="checkbox" :value="vt" x-model="selectedVehicleTypes" @change="applyFilter()"
                                   class="w-3.5 h-3.5 mt-0.5 rounded border-slate-300 text-indigo-600 shrink-0">
                            <span class="font-medium leading-snug" style="white-space:normal;word-break:break-word;" x-text="vt"></span>
                        </label>
                    </template>
                    <div x-show="filteredVehicleTypeOptions.length === 0" class="py-3 text-center text-slate-400">Tidak ditemukan</div>
                </div>
            </div>
        </div>

        <div class="flex-1 flex items-center gap-2" style="min-width:280px;">
            <div class="flex-1 relative">
                <input type="text" x-model="searchQuery"
                       @input.debounce.250ms="onManualSearchInput()"
                       @paste="handleSearchPaste($event)"
                       placeholder="Cari NOPOL (bisa banyak: pisah koma / paste / import Excel) / Chassis / Customer..."
                       class="w-full px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs"
                       :class="searchTermCount > 1 ? 'pr-24' : (searchQuery ? 'pr-8' : '')">
                <div class="absolute right-2 top-1/2 -translate-y-1/2 flex items-center gap-1">
                    <span x-show="searchTermCount > 1" x-cloak
                          class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-100 text-indigo-700 dark:bg-indigo-900/70 dark:text-indigo-200 pointer-events-none"
                          x-text="searchTermCount + ' filter'"></span>
                    <button type="button" x-show="searchQuery && searchQuery.trim() !== ''" x-cloak
                            @click="clearSearchQuery()"
                            title="Hapus pencarian"
                            class="w-5 h-5 rounded-full flex items-center justify-center text-slate-400 hover:text-rose-500 hover:bg-slate-200/70 dark:hover:bg-slate-700 text-xs font-bold cursor-pointer">&times;</button>
                </div>
            </div>

            <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold border border-emerald-500/40 bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-950/40 dark:hover:bg-emerald-900/50 text-emerald-700 dark:text-emerald-300 cursor-pointer shrink-0 transition-colors"
                   :class="nopolImport.loading ? 'opacity-50 pointer-events-none' : ''"
                   title="Upload file Excel/CSV (.xlsx/.xls/.csv) berisi daftar NOPOL untuk langsung memfilter tabel & export">
                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                </svg>
                <span x-text="nopolImport.loading ? 'Membaca...' : 'Import NOPOL (.xlsx)'"></span>
                <input type="file" accept=".xlsx,.xls,.csv,.txt" class="hidden" @change="uploadNopolExcel($event)">
            </label>
        </div>

        <!-- Imported NOPOL Excel Audit Strip -->
        <div x-show="nopolImport.filename || nopolImport.error" x-cloak
             class="w-full basis-full rounded-lg px-3 py-2 text-xs flex flex-wrap items-center justify-between gap-2"
             :class="nopolImport.error ? 'bg-rose-50 dark:bg-rose-950/40 border border-rose-300 dark:border-rose-800 text-rose-700 dark:text-rose-300' : 'bg-emerald-50/70 dark:bg-emerald-950/30 border border-emerald-300/70 dark:border-emerald-800/70 text-emerald-800 dark:text-emerald-200'">
            <div class="flex flex-wrap items-center gap-2">
                <template x-if="nopolImport.error">
                    <span class="font-semibold" x-text="nopolImport.error"></span>
                </template>
                <template x-if="!nopolImport.error && nopolImport.filename">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-bold" x-text="'Excel: ' + nopolImport.filename"></span>
                        <span class="text-[11px] opacity-80" x-text="'(' + (nopolImport.detectedColumn || 'Auto') + ')'"></span>
                        <span>&bull;</span>
                        <span class="font-bold" x-text="nopolImport.importedPlates.length + ' NOPOL terdeteksi'"></span>
                        <span>&bull;</span>
                        <span class="font-bold text-emerald-700 dark:text-emerald-300" x-text="fmt(filteredUnits.length) + ' cocok di tabel'"></span>
                        <template x-if="nopolImport.missingPlates.length > 0">
                            <button type="button" @click="nopolImport.showMissing = !nopolImport.showMissing"
                                    class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800 dark:bg-amber-900/60 dark:text-amber-200 hover:underline cursor-pointer">
                                <span x-text="nopolImport.missingPlates.length + ' tidak ditemukan'"></span>
                                <span x-text="nopolImport.showMissing ? ' (sembunyikan)' : ' (lihat daftar)'"></span>
                            </button>
                        </template>
                    </div>
                </template>
            </div>
            <button type="button" @click="clearSearchQuery()"
                    class="text-[11px] font-bold text-slate-500 hover:text-rose-500 cursor-pointer">
                Hapus Import &times;
            </button>
            <div x-show="nopolImport.showMissing && nopolImport.missingPlates.length > 0" x-cloak
                 class="w-full basis-full pt-1.5 mt-1 border-t border-amber-300/50 dark:border-amber-800/50 text-[11px] text-amber-800 dark:text-amber-200 font-mono break-all">
                <span class="font-sans font-bold">NOPOL tidak ada di data saat ini:</span>
                <span x-text="nopolImport.missingPlates.join(', ')"></span>
            </div>
        </div>

        <form method="POST" action="{{ route('uc.report.apply-mode') }}" class="flex flex-wrap items-center gap-2">
            @csrf
            <template x-for="yr in selectedYears" :key="'hf-yr-' + yr">
                <input type="hidden" name="vehicle_years[]" :value="yr">
            </template>
            <template x-for="kg in selectedKeygroups" :key="'hf-kg-' + kg">
                <input type="hidden" name="keygroups[]" :value="kg">
            </template>
            <template x-for="vt in selectedVehicleTypes" :key="'hf-vt-' + vt">
                <input type="hidden" name="vehicle_types[]" :value="vt">
            </template>
            <input type="hidden" name="search" :value="searchQuery">

            <label class="text-[11px] font-semibold text-slate-500 dark:text-slate-400">Bunga:</label>
            <select name="interest_mode" x-model="uiInterestMode" onchange="this.form.submit()"
                    class="px-2.5 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs font-semibold">
                <option value="manual" {{ $interestMode === 'manual' ? 'selected' : '' }}>Manual Interest (Y1-Y6 Pro-rata)</option>
                <option value="none" {{ $interestMode === 'none' ? 'selected' : '' }}>Tanpa Bunga (0% / DPP)</option>
                <option value="old" {{ $interestMode === 'old' ? 'selected' : '' }}>Old Interest (5.5% / 14% / 21% + 3.5%/yr)</option>
                <option value="new" {{ $interestMode === 'new' ? 'selected' : '' }}>New Interest (5.5% &rarr; +7% &rarr; +7% + 3.5%/yr)</option>
            </select>

            <label class="text-[11px] font-semibold text-slate-500 dark:text-slate-400 ml-1">Cut-Off Odoo:</label>
            <input type="date" name="cutoff_date" value="{{ $filters['cutoff_date'] ?? '' }}"
                   class="px-2.5 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs">

            <!-- Clean Manual Interest Rate Bar (Y1-Y6) -->
            <div x-show="uiInterestMode === 'manual'" x-cloak
                 class="w-full basis-full flex flex-wrap items-center gap-2 pt-2.5 mt-1 border-t border-slate-200 dark:border-slate-700/80">
                <div class="text-[11px] font-bold text-indigo-600 dark:text-indigo-400 mr-1">
                    Manual Interest Rate (%):
                </div>
                @for($yr = 1; $yr <= 6; $yr++)
                    <label class="inline-flex items-center rounded-lg border border-slate-300 dark:border-slate-600 bg-slate-50 dark:bg-slate-800/90 overflow-hidden focus-within:border-indigo-500 focus-within:ring-1 focus-within:ring-indigo-500"
                           title="Tahun ke-{{ $yr }} &bull; {{ $yr <= 3 ? 'Compound (Purchase + Bunga sebelumnya)' : 'Simple (% dari Purchase Value awal)' }}">
                        <span class="px-2 py-1.5 text-[11px] font-bold bg-slate-200/70 dark:bg-slate-700/80 text-slate-700 dark:text-slate-200 border-r border-slate-300 dark:border-slate-600">
                            Thn {{ $yr }}
                        </span>
                        <input type="text"
                               inputmode="decimal"
                               autocomplete="off"
                               name="manual_rates[{{ $yr }}]"
                               x-model="uiManualRates[{{ $yr }}]"
                               placeholder="&mdash;"
                               style="width:54px;"
                               class="px-2 py-1.5 bg-transparent text-xs text-right font-bold text-slate-800 dark:text-white focus:outline-none">
                        <span class="pr-2 text-[11px] font-semibold text-slate-400 select-none">%</span>
                    </label>
                @endfor
                <button type="button"
                        @click="clearManualRates()"
                        class="px-2.5 py-1.5 rounded-lg text-[11px] font-semibold border border-slate-300 dark:border-slate-600 text-slate-500 dark:text-slate-400 hover:text-rose-500 hover:border-rose-400 cursor-pointer">
                    Kosongkan Rate
                </button>
            </div>

            <!-- Action Footer Row -->
            <div class="w-full basis-full flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/80 dark:border-slate-700/60">
                <span class="text-[10.5px] text-slate-400">
                    Keygroup, Tipe Mobil &amp; Pencarian langsung memfilter tabel &bull; Perubahan <strong>Manual Rate</strong> &amp; <strong>Cut-Off Odoo</strong> klik <strong>Terapkan</strong>
                </span>
                <div class="flex flex-wrap items-center gap-2 ml-auto">
                    <button type="submit" formaction="{{ route('uc.report.reset-mode') }}"
                            class="px-3 py-1.5 rounded-lg text-xs font-semibold border border-slate-300 dark:border-slate-600 text-slate-600 dark:text-slate-300 hover:text-rose-500 hover:border-rose-400 cursor-pointer">
                        Reset Filter
                    </button>
                    <button type="submit"
                            class="px-4 py-1.5 rounded-lg text-xs font-bold bg-indigo-600 hover:bg-indigo-700 text-white cursor-pointer shadow-xs">
                        Terapkan
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Navigation Tabs -->
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" @click="activeMainTab = 'units'"
                :class="activeMainTab === 'units' ? 'uc-tab-btn uc-tab-active' : 'uc-tab-btn uc-tab-idle'">
            1. Rincian Kendaraan (<span x-text="fmt(filteredUnits.length)"></span> Unit)
        </button>
        <button type="button" @click="activeMainTab = 'summary'"
                :class="activeMainTab === 'summary' ? 'uc-tab-btn uc-tab-active' : 'uc-tab-btn uc-tab-idle'">
            2. Ringkasan Total (Per-Tahun)
        </button>
        <button type="button" @click="switchDetailTab('contracts')"
                :class="activeMainTab === 'contracts' ? 'uc-tab-btn uc-tab-active' : 'uc-tab-btn uc-tab-idle'">
            3. Kontrak Odoo ({{ number_format($meta['total_contracts']) }})
        </button>
        <button type="button" @click="switchDetailTab('invoices')"
                :class="activeMainTab === 'invoices' ? 'uc-tab-btn uc-tab-active' : 'uc-tab-btn uc-tab-idle'">
            4. Invoice Odoo 26+ ({{ number_format($meta['total_invoices_2026']) }})
        </button>
        <button type="button" @click="switchDetailTab('repairs')"
                :class="activeMainTab === 'repairs' ? 'uc-tab-btn uc-tab-active' : 'uc-tab-btn uc-tab-idle'">
            5. Servis JO Odoo 26+ ({{ number_format($meta['total_repairs_2026']) }})
        </button>
        <button type="button" @click="switchDetailTab('repairs_rc')"
                :class="activeMainTab === 'repairs_rc' ? 'uc-tab-btn uc-tab-active' : 'uc-tab-btn uc-tab-idle'">
            6. Servis JO Rentcar &le;25 ({{ number_format($meta['total_repairs_rentcar']) }})
        </button>
    </div>

    <!-- TAB 1: RINCIAN KENDARAAN PER-NOPOL (39-COLUMN HYBRID TABLE) -->
    <div x-show="activeMainTab === 'units'" x-cloak class="space-y-4">
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl p-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="text-sm font-bold text-slate-800 dark:text-slate-100 flex items-center gap-2">
                    <span>Rincian Kendaraan</span>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300"
                          x-text="selectedYearsLabel"></span>
                    <span class="text-xs font-normal text-slate-400">
                        (<span x-text="fmt(filteredUnits.length)"></span> unit ditemukan)
                    </span>
                </div>

                <div class="flex items-center gap-3 text-xs">
                    <div class="flex items-center gap-1.5">
                        <span class="text-slate-400">Per hal:</span>
                        <select x-model.number="unitPerPage" @change="unitPage = 1"
                                class="px-2 py-1 rounded border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs">
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                            <option value="250">250</option>
                        </select>
                    </div>
                    <div class="flex items-center gap-1">
                        <button type="button" @click="unitPage = Math.max(1, unitPage - 1)" :disabled="unitPage <= 1"
                                class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 disabled:opacity-40 cursor-pointer">
                            &laquo; Prev
                        </button>
                        <span class="font-bold px-1" x-text="unitPage + ' / ' + maxUnitPage"></span>
                        <button type="button" @click="unitPage = Math.min(maxUnitPage, unitPage + 1)" :disabled="unitPage >= maxUnitPage"
                                class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 disabled:opacity-40 cursor-pointer">
                            Next &raquo;
                        </button>
                    </div>
                </div>
            </div>

            <div class="uc-table-wrap">
                <table class="uc-table">
                    <thead>
                        <tr>
                            <th>NO.</th>
                            <th>AKSI</th>
                            <th>NOPOL</th>
                            <th>CHASSIS</th>
                            <th>KEYGROUP</th>
                            <th>VEHICLE TYPE</th>
                            <th>TAHUN</th>
                            <th>CUSTOMER</th>
                            <th>START SEWA</th>
                            <th>END SEWA</th>
                            <th class="uc-num">DURASI (BLN)</th>
                            <th class="uc-num">HARGA SEWA / BLN</th>
                            <th class="uc-num">HARGA / DPP (%)</th>
                            <th class="uc-num" style="color:#fbbf24;" title="Rentcar (<=25) + Odoo JO (>=26)">SERVICE COST</th>
                            <th class="uc-num">STNK COST</th>
                            <th class="uc-num">KIR COST</th>
                            <th class="uc-num">INSURANCE COST</th>
                            <th class="uc-num">TOTAL COST</th>
                            <th>PAID DATE</th>
                            <th class="uc-num">BLN 26+</th>
                            <th class="uc-num" style="color:#fde047;">INCOME (RENTCAR &le;25)</th>
                            <th class="uc-num" style="color:#34d399;">INCOME (ODOO 26+)</th>
                            <th class="uc-num" style="color:#34d399;">TOTAL INCOME</th>
                            <th class="uc-num" style="color:#60a5fa;">NET INCOME</th>
                            <th class="uc-num">PURCHASE VALUE</th>
                            <th class="uc-num" style="color:#fbbf24;">PURCHASE + INTEREST</th>
                            <th>PURCHASE DATE</th>
                            <th class="uc-num" style="color:#f87171;">UNCOVERED COST</th>
                            <th class="uc-num">UC / DPP (%)</th>
                            <th class="uc-num">BOOK VALUE</th>
                            <th>STNK DATE</th>
                            <th>ASR DATE</th>
                            <th>COLOR</th>
                            <th>KM</th>
                            <th>LOKASI</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(u, idx) in pagedUnits" :key="u.unit_key">
                            <tr>
                                <td class="text-slate-400" x-text="((unitPage - 1) * unitPerPage) + idx + 1"></td>
                                <td>
                                    <button type="button" @click="openUnitModal(u.unit_key)"
                                            class="px-2 py-0.5 rounded text-[11px] font-bold text-white cursor-pointer"
                                            style="background:#4f46e5;">
                                        Detail
                                    </button>
                                </td>
                                <td>
                                    <button type="button" @click="openUnitModal(u.unit_key)"
                                            class="font-bold text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer"
                                            x-text="u.lot_name"></button>
                                </td>
                                <td class="font-mono text-xs" x-text="u.chassis || '-'"></td>
                                <td class="font-semibold" x-text="u.keygroup || '-'"></td>
                                <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;" :title="u.product_name || ''" x-text="u.product_name || '-'"></td>
                                <td class="font-bold text-center" x-text="u.vehicle_year || '-'"></td>
                                <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;" :title="u.customer_name || ''" x-text="u.customer_name || '-'"></td>
                                <td x-text="u.contract_start || '-'"></td>
                                <td x-text="u.contract_end || '-'"></td>
                                <td class="uc-num" x-text="u.duration_months > 0 ? u.duration_months : '-'"></td>
                                <td class="uc-num" x-text="fmt(u.monthly_price)"></td>
                                <td class="uc-num" x-text="u.price_per_dpp > 0 ? (u.price_per_dpp + '%') : '-'"></td>
                                <td class="uc-num font-semibold" style="color:#d97706;" :title="'RC <=25: ' + fmt(u.service_rentcar) + ' | Odoo 26+: ' + fmt(u.service_2026)" x-text="fmt(u.service_total)"></td>
                                <td class="uc-num" x-text="fmt(u.stnk_cost)"></td>
                                <td class="uc-num" x-text="fmt(u.kir_cost)"></td>
                                <td class="uc-num" x-text="fmt(u.insurance_cost)"></td>
                                <td class="uc-num font-semibold" style="color:#b45309;" x-text="fmt(u.total_cost)"></td>
                                <td x-text="u.last_paid_period || '-'"></td>
                                <td class="uc-num font-bold" x-text="u.paid_qty_2026"></td>
                                <td class="uc-num font-semibold bg-amber-50/40 dark:bg-amber-950/20" x-text="fmt(u.income_rentcar)"></td>
                                <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(u.paid_2026)"></td>
                                <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(u.total_income)"></td>
                                <td class="uc-num font-bold" style="color:#2563eb;" x-text="fmt(u.net_income)"></td>
                                <td class="uc-num" x-text="fmt(u.purchase_value)"></td>
                                <td class="uc-num font-semibold" :class="u.interest_amount > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-400'"
                                    :title="(u.interest_age_months > 0 ? ('Umur ' + u.interest_age_months + ' bln | ') : '') + (u.interest_tier > 0 ? ('Tier Yr ' + u.interest_tier + ': +' + u.interest_rate + '% (+' + fmt(u.interest_amount) + ')') : '0%')">
                                    <span x-text="fmt(u.purchase_plus_interest)"></span>
                                    <span x-show="u.interest_rate > 0" class="text-[10px] opacity-80" x-text="'(+' + u.interest_rate + '%)'"></span>
                                </td>
                                <td x-text="u.purchase_date || '-'"></td>
                                <td class="uc-num font-bold" style="color:#dc2626;" x-text="fmt(u.uncovered_cost)"></td>
                                <td class="uc-num font-bold" x-text="u.uc_per_dpp + '%'"></td>
                                <td class="uc-num" x-text="fmt(u.book_value)"></td>
                                <td x-text="u.stnk_date || '-'"></td>
                                <td x-text="u.asr_date || '-'"></td>
                                <td x-text="u.color || '-'"></td>
                                <td class="uc-num" x-text="u.km ? fmt(u.km) : '-'"></td>
                                <td x-text="u.location_branch || '-'"></td>
                            </tr>
                        </template>
                        <tr x-show="pagedUnits.length === 0">
                            <td colspan="35" class="text-center py-8 text-slate-400">Tidak ada unit yang cocok dengan filter tahun / kata kunci saat ini.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 2: RINGKASAN TOTAL PER TAHUN -->
    <div x-show="activeMainTab === 'summary'" x-cloak class="space-y-4">
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl p-4">
            <div class="flex items-center justify-between mb-3">
                <div class="text-sm font-bold text-slate-800 dark:text-slate-100">
                    Ringkasan Total Uncovered Cost Per Tahun (Rentcar &le; 2025 + Odoo 2026+)
                </div>
                <div class="text-xs text-slate-400">
                    Klik nama tahun untuk langsung melihat rincian mobil tahun tersebut
                </div>
            </div>

            <div class="uc-table-wrap">
                <table class="uc-table">
                    <thead>
                        <tr>
                            <th>TAHUN KENDARAAN</th>
                            <th class="uc-num">JUMLAH UNIT</th>
                            <th class="uc-num">PURCHASE VALUE (RP)</th>
                            <th class="uc-num" style="color:#fbbf24;">PURCHASE + INT (RP)</th>
                            <th class="uc-num" style="color:#fbbf24;">SERVICE COST (RP)</th>
                            <th class="uc-num">STNK COST (RP)</th>
                            <th class="uc-num">KIR COST (RP)</th>
                            <th class="uc-num">INSURANCE COST (RP)</th>
                            <th class="uc-num">TOTAL COST (RP)</th>
                            <th class="uc-num" style="color:#fde047;">INCOME RC &le;25 (RP)</th>
                            <th class="uc-num" style="color:#34d399;">INCOME ODOO 26+ (RP)</th>
                            <th class="uc-num" style="color:#34d399;">TOTAL INCOME (RP)</th>
                            <th class="uc-num" style="color:#60a5fa;">NET INCOME (RP)</th>
                            <th class="uc-num" style="color:#f87171;">UNCOVERED COST (RP)</th>
                            <th class="uc-num">% RECOVERY</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in filteredByYear" :key="'yrsum-' + row.vehicle_year">
                            <tr>
                                <td>
                                    <button type="button" @click="selectSingleYear(row.vehicle_year)"
                                            class="font-bold text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer"
                                            x-text="row.label + ' →'"></button>
                                </td>
                                <td class="uc-num font-semibold" x-text="fmt(row.unit_count)"></td>
                                <td class="uc-num" x-text="fmt(row.purchase_value)"></td>
                                <td class="uc-num font-semibold" style="color:#d97706;" x-text="fmt(row.purchase_plus_interest)"></td>
                                <td class="uc-num font-semibold" style="color:#d97706;" x-text="fmt(row.service_total)"></td>
                                <td class="uc-num" x-text="fmt(row.stnk_cost)"></td>
                                <td class="uc-num" x-text="fmt(row.kir_cost)"></td>
                                <td class="uc-num" x-text="fmt(row.insurance_cost)"></td>
                                <td class="uc-num font-semibold" style="color:#b45309;" x-text="fmt(row.total_cost)"></td>
                                <td class="uc-num" x-text="fmt(row.income_rentcar)"></td>
                                <td class="uc-num font-semibold" style="color:#059669;" x-text="fmt(row.paid_2026)"></td>
                                <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(row.total_income)"></td>
                                <td class="uc-num font-bold" style="color:#2563eb;" x-text="fmt(row.net_income)"></td>
                                <td class="uc-num font-bold" style="color:#dc2626;" x-text="fmt(row.uncovered_cost)"></td>
                                <td class="uc-num font-bold" x-text="(row.purchase_value > 0 ? (Math.round((row.total_income / row.purchase_value) * 1000) / 10) : 0) + '%'"></td>
                            </tr>
                        </template>
                        <tr x-show="filteredByYear.length === 0">
                            <td colspan="15" class="text-center py-6 text-slate-400">Tidak ada data tahun yang cocok dengan filter saat ini.</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="bg-slate-100 dark:bg-slate-800 font-bold border-t-2 border-slate-300 dark:border-slate-600">
                            <td>TOTAL KESELURUHAN</td>
                            <td class="uc-num" x-text="fmt(filteredUnits.length)"></td>
                            <td class="uc-num" x-text="fmt(currentKpis.purchase_value)"></td>
                            <td class="uc-num" style="color:#d97706;" x-text="fmt(currentKpis.purchase_plus_interest)"></td>
                            <td class="uc-num" style="color:#d97706;" x-text="fmt(currentKpis.service_total)"></td>
                            <td class="uc-num" x-text="fmt(currentKpis.stnk_cost)"></td>
                            <td class="uc-num" x-text="fmt(currentKpis.kir_cost)"></td>
                            <td class="uc-num" x-text="fmt(currentKpis.insurance_cost)"></td>
                            <td class="uc-num" style="color:#b45309;" x-text="fmt(currentKpis.total_cost)"></td>
                            <td class="uc-num" x-text="fmt(currentKpis.income_rentcar)"></td>
                            <td class="uc-num" style="color:#059669;" x-text="fmt(currentKpis.paid_2026)"></td>
                            <td class="uc-num" style="color:#059669;" x-text="fmt(currentKpis.total_income)"></td>
                            <td class="uc-num" style="color:#2563eb;" x-text="fmt(currentKpis.net_income)"></td>
                            <td class="uc-num" style="color:#dc2626;" x-text="fmt(currentKpis.uncovered_cost)"></td>
                            <td class="uc-num" x-text="(currentKpis.purchase_value > 0 ? (Math.round((currentKpis.total_income / currentKpis.purchase_value) * 1000) / 10) : 0) + '%'"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <!-- TABS 3-6: DETAIL TRANSAKSI -->
    <div x-show="activeMainTab !== 'summary' && activeMainTab !== 'units'" x-cloak
         class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="text-sm font-bold text-slate-800 dark:text-slate-100">
                <span x-show="activeMainTab === 'contracts'">Detail Kontrak Sewa Odoo (sale.order)</span>
                <span x-show="activeMainTab === 'invoices'">Detail Paid Invoices Odoo &ge; 2026-01-01</span>
                <span x-show="activeMainTab === 'repairs'">Detail Servis JO Odoo &ge; 2026-01-01 (repair.order close + done, incl. PPN)</span>
                <span x-show="activeMainTab === 'repairs_rc'">Detail Servis JO Rentcar &le; 2025-12-30 (Imported, incl. PPN)</span>
                <span class="ml-2 text-xs font-normal text-slate-500" x-text="'(' + fmt(detailTab.total) + ' baris' + (detailTab.sum_amount !== null ? (' | Total Rp ' + fmt(detailTab.sum_amount)) : '') + ')'"></span>
            </div>
            <div class="flex items-center gap-2 text-xs">
                <button type="button" @click="loadDetailTab(activeMainTab, detailTab.current_page - 1)" :disabled="detailTab.current_page <= 1 || detailTab.loading"
                        class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 cursor-pointer disabled:opacity-40">&laquo; Prev</button>
                <span class="font-bold" x-text="detailTab.current_page + ' / ' + detailTab.last_page"></span>
                <button type="button" @click="loadDetailTab(activeMainTab, detailTab.current_page + 1)" :disabled="detailTab.current_page >= detailTab.last_page || detailTab.loading"
                        class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 cursor-pointer disabled:opacity-40">Next &raquo;</button>
            </div>
        </div>

        <div x-show="detailTab.loading" class="py-10 text-center text-xs text-slate-400">Memuat data transaksi...</div>

        <!-- Contracts Table -->
        <div x-show="!detailTab.loading && activeMainTab === 'contracts'" class="uc-table-wrap">
            <table class="uc-table">
                <thead>
                    <tr>
                        <th>NOPOL</th><th>THN</th><th>NO. KONTRAK</th><th>CUSTOMER</th>
                        <th>START SEWA</th><th>END SEWA</th>
                        <th class="uc-num">DURASI (BLN)</th><th class="uc-num">HARGA/BLN</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="r in detailTab.data" :key="r.id">
                        <tr>
                            <td><button type="button" @click="openUnitModal(r.nopol_norm)" class="font-bold text-indigo-600 hover:underline cursor-pointer" x-text="r.nopol_norm || '-'"></button></td>
                            <td x-text="r.vehicle_year || '-'"></td>
                            <td class="font-mono font-semibold" x-text="r.odoo_order_name || '-'"></td>
                            <td x-text="r.customer_name || '-'"></td>
                            <td x-text="r.start_date || '-'"></td>
                            <td x-text="r.end_date || '-'"></td>
                            <td class="uc-num" x-text="r.duration_months || '-'"></td>
                            <td class="uc-num font-bold" x-text="fmt(r.monthly_price)"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <!-- Invoices 26+ Table -->
        <div x-show="!detailTab.loading && activeMainTab === 'invoices'" class="uc-table-wrap">
            <table class="uc-table">
                <thead>
                    <tr>
                        <th>NOPOL</th><th>THN</th><th>NO. INVOICE</th><th>TGL INVOICE</th><th>CUSTOMER</th>
                        <th>PERIODE START</th><th>PERIODE END</th>
                        <th class="uc-num">QTY (BLN)</th><th class="uc-num">TOTAL (EXC. PPN)</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="r in detailTab.data" :key="r.id">
                        <tr>
                            <td><button type="button" @click="openUnitModal(r.nopol_norm)" class="font-bold text-indigo-600 hover:underline cursor-pointer" x-text="r.nopol_norm || '-'"></button></td>
                            <td x-text="r.vehicle_year || '-'"></td>
                            <td class="font-mono font-semibold" x-text="r.invoice_name || '-'"></td>
                            <td x-text="r.invoice_date || '-'"></td>
                            <td x-text="r.customer_name || '-'"></td>
                            <td x-text="r.start_rental_period || '-'"></td>
                            <td x-text="r.end_rental_period || '-'"></td>
                            <td class="uc-num" x-text="r.rental_qty || 1"></td>
                            <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(r.price_subtotal)"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <!-- Odoo Repairs 26+ Table -->
        <div x-show="!detailTab.loading && activeMainTab === 'repairs'" class="uc-table-wrap">
            <table class="uc-table">
                <thead>
                    <tr>
                        <th>NOPOL</th><th>THN</th><th>NO. JO</th><th>TGL EFEKTIF</th><th>TIPE REPAIR</th>
                        <th>VENDOR</th><th>DESKRIPSI / PEKERJAAN</th><th class="uc-num">UNTAXED</th><th class="uc-num">TOTAL</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="r in detailTab.data" :key="r.id">
                        <tr>
                            <td><button type="button" @click="openUnitModal(r.nopol_norm)" class="font-bold text-indigo-600 hover:underline cursor-pointer" x-text="r.nopol_norm || '-'"></button></td>
                            <td x-text="r.vehicle_year || '-'"></td>
                            <td class="font-mono font-semibold" x-text="r.jo_name || '-'"></td>
                            <td x-text="r.effective_date || '-'"></td>
                            <td class="capitalize" x-text="r.repair_type || '-'"></td>
                            <td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;" x-text="r.vendor_name || '-'"></td>
                            <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;" :title="r.notes || ''" x-text="r.notes || '-'"></td>
                            <td class="uc-num" x-text="fmt(r.amount_untaxed)"></td>
                            <td class="uc-num font-bold" style="color:#d97706;" x-text="fmt(r.amount_total)"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <!-- Rentcar Repairs <= 25 Table -->
        <div x-show="!detailTab.loading && activeMainTab === 'repairs_rc'" class="uc-table-wrap">
            <table class="uc-table">
                <thead>
                    <tr>
                        <th>NOPOL</th><th>CHASSIS</th><th>THN</th><th>NO. JOB</th><th>TGL JOB</th>
                        <th>SUPPLIER</th><th>KETERANGAN</th><th class="uc-num">DPP</th><th class="uc-num">TOTAL (INCL. PPN)</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="r in detailTab.data" :key="r.id">
                        <tr>
                            <td><button type="button" @click="openUnitModal(r.nopol_norm)" class="font-bold text-indigo-600 hover:underline cursor-pointer" x-text="r.nopol_norm || '-'"></button></td>
                            <td class="font-mono text-xs" x-text="r.chassis_norm || '-'"></td>
                            <td x-text="r.tahun_unit || '-'"></td>
                            <td class="font-mono font-semibold" x-text="r.nomor_job || '-'"></td>
                            <td x-text="r.tanggal_job ? String(r.tanggal_job).slice(0,10) : '-'"></td>
                            <td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;" x-text="r.nama_supplier || r.kode_sup || '-'"></td>
                            <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;" :title="r.keterangan || ''" x-text="r.keterangan || '-'"></td>
                            <td class="uc-num" x-text="fmt(r.harga_total)"></td>
                            <td class="uc-num font-bold" style="color:#d97706;" x-text="fmt(Number(r.harga_total || 0) + Number(r.harga_pajak || 0))"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    <!-- MODAL: DETAIL KENDARAAN TUNGGAL -->
    <div x-show="modal.open" x-cloak class="uc-modal-backdrop" @click.self="modal.open = false" @keydown.escape.window="modal.open = false">
        <div class="uc-modal-box bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700">
            <div class="px-5 py-4 border-b border-slate-200 dark:border-slate-700 flex flex-wrap items-center justify-between gap-3" style="background:#0f172a;color:#ffffff;">
                <div>
                    <div class="flex items-center gap-2">
                        <span class="text-lg font-bold" x-text="modal.data ? modal.data.unit.lot_name : modal.plate"></span>
                        <span x-show="modal.data" class="px-2 py-0.5 rounded-full text-[11px] font-bold" style="background:#334155;color:#f8fafc;"
                              x-text="modal.data ? ('Tahun ' + (modal.data.unit.vehicle_year || '-')) : ''"></span>
                    </div>
                    <div class="text-xs opacity-80 mt-0.5" x-show="modal.data"
                         x-text="modal.data ? ((modal.data.unit.product_name || '') + ' | Chassis: ' + (modal.data.unit.chassis || '-') + ' | Lokasi: ' + (modal.data.unit.location_branch || '-')) : ''"></div>
                </div>
                <button type="button" @click="modal.open = false" class="px-3 py-2 rounded-lg text-xs font-bold cursor-pointer" style="background:#334155;color:#ffffff;">
                    Tutup &times;
                </button>
            </div>

            <div class="p-5 overflow-y-auto space-y-4 flex-1">
                <div x-show="modal.loading" class="py-16 text-center text-sm text-slate-400">Memuat data unit...</div>
                <div x-show="modal.error" class="p-4 rounded-xl bg-red-50 text-red-700 text-xs" x-text="modal.error"></div>

                <template x-if="!modal.loading && modal.data">
                    <div class="space-y-4">
                        <div class="grid grid-cols-2 md:grid-cols-5 gap-2.5 text-xs">
                            <div class="p-3 rounded-lg border border-slate-200 dark:border-slate-700">
                                <div class="text-slate-400">Purchase Value</div>
                                <div class="font-bold text-sm" x-text="'Rp ' + fmt(modal.data.summary.purchase_value)"></div>
                                <div class="text-[10.5px] text-amber-600 dark:text-amber-400" x-show="(modal.data.summary.interest_amount || 0) > 0 || (modal.data.summary.interest_age_months || 0) > 0"
                                     x-text="'P+Int (' + (modal.data.summary.interest_age_months ? (modal.data.summary.interest_age_months + ' bln, ') : '') + '+' + modal.data.summary.interest_rate + '%): Rp ' + fmt(modal.data.summary.purchase_plus_interest)"></div>
                                <div class="text-[10.5px] text-slate-500" x-text="'Book: Rp ' + fmt(modal.data.unit.book_value)"></div>
                            </div>
                            <div class="p-3 rounded-lg border border-slate-200 dark:border-slate-700">
                                <div class="text-slate-400">Total Income</div>
                                <div class="font-bold text-sm" style="color:#059669;" x-text="'Rp ' + fmt(modal.data.summary.total_income)"></div>
                                <div class="text-[10.5px] text-slate-500" x-text="'RC: ' + fmt(modal.data.summary.income_rentcar) + ' | 26+: ' + fmt(modal.data.summary.paid_2026)"></div>
                            </div>
                            <div class="p-3 rounded-lg border border-slate-200 dark:border-slate-700">
                                <div class="text-slate-400">Service Cost (JO)</div>
                                <div class="font-bold text-sm" style="color:#d97706;" x-text="'Rp ' + fmt(modal.data.summary.service_total)"></div>
                                <div class="text-[10.5px] text-slate-500" x-text="modal.data.summary.jo_count_rentcar + ' RC + ' + modal.data.summary.jo_count_2026 + ' Odoo 26+'"></div>
                            </div>
                            <div class="p-3 rounded-lg border border-slate-200 dark:border-slate-700">
                                <div class="text-slate-400">Legal (STNK/KIR/Ins)</div>
                                <div class="font-bold text-sm" style="color:#b45309;" x-text="'Rp ' + fmt(modal.data.summary.stnk_cost + modal.data.summary.kir_cost + modal.data.summary.insurance_cost)"></div>
                                <div class="text-[10.5px] text-slate-500" x-text="'Total Cost: Rp ' + fmt(modal.data.summary.total_cost)"></div>
                            </div>
                            <div class="p-3 rounded-lg border border-slate-200 dark:border-slate-700">
                                <div class="text-slate-400">Uncovered Cost</div>
                                <div class="font-bold text-sm" style="color:#dc2626;" x-text="'Rp ' + fmt(modal.data.summary.uncovered_cost)"></div>
                                <div class="text-[10.5px] text-slate-500" x-text="'Net Inc: Rp ' + fmt(modal.data.summary.net_income)"></div>
                            </div>
                        </div>

                        <!-- Paid Invoices 26+ -->
                        <div class="border border-slate-200 dark:border-slate-700 rounded-xl p-3.5 space-y-2">
                            <div class="text-xs font-bold text-slate-800 dark:text-slate-100">
                                Riwayat Paid Invoices Odoo (&ge; 2026-01-01)
                            </div>
                            <div class="uc-table-wrap">
                                <table class="uc-table">
                                    <thead>
                                        <tr>
                                            <th>NO. INVOICE</th><th>TGL INVOICE</th><th>CUSTOMER</th>
                                            <th>PERIODE SEWA</th><th class="uc-num">QTY</th><th class="uc-num">TOTAL (EXC. PPN)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="inv in modal.data.invoices" :key="inv.id">
                                            <tr>
                                                <td class="font-mono font-semibold" x-text="inv.invoice_name || '-'"></td>
                                                <td x-text="inv.invoice_date || '-'"></td>
                                                <td x-text="inv.customer_name || '-'"></td>
                                                <td x-text="(inv.start_rental_period || '') + ' s/d ' + (inv.end_rental_period || '')"></td>
                                                <td class="uc-num" x-text="inv.rental_qty"></td>
                                                <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(inv.price_subtotal)"></td>
                                            </tr>
                                        </template>
                                        <tr x-show="!modal.data.invoices || modal.data.invoices.length === 0">
                                            <td colspan="6" class="text-center py-4 text-slate-400">Belum ada paid invoice Odoo &ge; 2026-01-01 untuk unit ini.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Combined Service History (Rentcar <=25 + Odoo 26+) -->
                        <div class="border border-slate-200 dark:border-slate-700 rounded-xl p-3.5 space-y-2">
                            <div class="text-xs font-bold text-slate-800 dark:text-slate-100">
                                Riwayat Servis Gabungan (Rentcar &le; 2025 + Odoo &ge; 2026)
                            </div>
                            <div class="uc-table-wrap">
                                <table class="uc-table">
                                    <thead>
                                        <tr>
                                            <th>SUMBER</th><th>NO. JO</th><th>TGL</th><th>SUPPLIER / VENDOR</th>
                                            <th>KM</th><th>DESKRIPSI / KETERANGAN</th><th class="uc-num">TOTAL (DPP)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="(jo, jIdx) in modal.data.repairs" :key="jIdx">
                                            <tr>
                                                <td>
                                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                                          :class="jo.source === 'ODOO_26' ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'"
                                                          x-text="jo.source === 'ODOO_26' ? 'ODOO 26+' : 'RENTCAR <=25'"></span>
                                                </td>
                                                <td class="font-mono font-semibold" x-text="jo.jo_name || '-'"></td>
                                                <td x-text="jo.date || '-'"></td>
                                                <td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;" x-text="jo.vendor_or_supplier || '-'"></td>
                                                <td class="uc-num" x-text="jo.km ? fmt(jo.km) : '-'"></td>
                                                <td style="max-width:280px;overflow:hidden;text-overflow:ellipsis;" :title="jo.notes || ''" x-text="jo.notes || '-'"></td>
                                                <td class="uc-num font-bold" style="color:#d97706;" x-text="fmt(jo.amount)"></td>
                                            </tr>
                                        </template>
                                        <tr x-show="!modal.data.repairs || modal.data.repairs.length === 0">
                                            <td colspan="7" class="text-center py-4 text-slate-400">Belum ada riwayat JO servis untuk unit ini.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>
    <!-- MODAL: BENCHMARK TEST (EXCEL PARITY) -->
    <div x-show="bench.open" x-cloak class="uc-modal-backdrop" @click.self="bench.open = false" @keydown.escape.window="bench.open = false">
        <div class="uc-modal-box bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700" style="max-width: 95vw; max-height: 92vh;">
            <div class="px-5 py-4 border-b border-slate-200 dark:border-slate-700 flex flex-wrap items-center justify-between gap-3" style="background:#0f172a;color:#ffffff;">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-lg font-bold">Benchmark Acid-Test &mdash; Excel Parity</span>
                        <span x-show="bench.data" class="px-2 py-0.5 rounded-full text-[11px] font-bold" style="background:#059669;color:#ffffff;"
                              x-text="bench.data ? (bench.data.matched_units + ' / ' + bench.data.bench_units + ' Matched') : ''"></span>
                        <span x-show="bench.data && bench.data.is_custom" class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-500 text-slate-950">Custom Upload</span>
                    </div>
                    <div class="text-xs opacity-80 mt-0.5 flex flex-wrap items-center gap-2">
                        <span>Target:</span>
                        <code class="bg-slate-800 px-1.5 py-0.5 rounded" x-text="bench.data ? bench.data.source_name : 'UNIT BLIND VAN TAHUN 2023, 2025 & 2026 (261 UNIT).xlsx'"></code>
                        <span class="opacity-75">&bull; Odoo Cash Paid (<code>payment_date &le; Cut-Off</code>)</span>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <select x-model="bench.interestMode" @change="runBenchmark()"
                            class="px-2.5 py-1.5 rounded-lg text-xs bg-slate-800 border border-slate-600 text-white font-semibold">
                        <option value="manual">Bunga: Manual Interest (Y1-Y6 Pro-rata)</option>
                        <option value="none">Bunga: Tanpa Bunga (0%)</option>
                        <option value="old">Bunga: Old Interest (5.5% / 14% / 21% + 3.5%/yr)</option>
                        <option value="new">Bunga: New Interest (5.5% &rarr; +7% &rarr; +7% + 3.5%/yr)</option>
                    </select>
                    <div x-show="bench.interestMode === 'manual'" x-cloak class="flex flex-wrap items-center gap-1.5">
                        @for($yr = 1; $yr <= 6; $yr++)
                            <label class="inline-flex items-center rounded-lg border border-slate-600 bg-slate-900 overflow-hidden focus-within:border-indigo-400">
                                <span class="px-1.5 py-1 text-[10px] font-bold bg-slate-800 text-slate-300 border-r border-slate-600">Y{{ $yr }}</span>
                                <input type="text"
                                       inputmode="decimal"
                                       autocomplete="off"
                                       x-model="bench.manualRates[{{ $yr }}]"
                                       placeholder="&mdash;"
                                       style="width:46px;"
                                       class="px-1.5 py-1 bg-transparent text-white text-[11px] text-right font-bold focus:outline-none">
                                <span class="pr-1.5 text-[10px] text-slate-400 select-none">%</span>
                            </label>
                        @endfor
                    </div>
                    <input type="date" x-model="bench.cutoff"
                           class="px-2.5 py-1.5 rounded-lg text-xs bg-slate-800 border border-slate-600 text-white">
                    <button type="button" @click="runBenchmark()" :disabled="bench.loading || bench.uploading"
                            class="px-3 py-1.5 rounded-lg text-xs font-bold bg-indigo-600 hover:bg-indigo-500 text-white cursor-pointer disabled:opacity-50">
                        <span x-show="!bench.loading">Run Benchmark</span>
                        <span x-show="bench.loading">Memeriksa...</span>
                    </button>

                    @if(auth()->user()?->isItAdmin())
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold bg-sky-600 hover:bg-sky-500 text-white cursor-pointer"
                           :class="bench.uploading ? 'opacity-50 pointer-events-none' : ''">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                        </svg>
                        <span x-text="bench.uploading ? 'Mengupload...' : 'Upload Benchmark (.xlsx)'"></span>
                        <input type="file" accept=".xlsx,.xls" class="hidden" @change="uploadBenchmarkFile($event)">
                    </label>

                    <button type="button" x-show="bench.data && bench.data.is_custom" @click="resetBenchmarkFile()"
                            class="px-3 py-1.5 rounded-lg text-xs font-bold bg-amber-500 hover:bg-amber-400 text-slate-950 cursor-pointer">
                        Reset Default
                    </button>
                    @endif

                    <a :href="benchExportUrl"
                       class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold text-white cursor-pointer"
                       style="background:#059669;">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                        </svg>
                        Download Benchmark Excel (.xlsx)
                    </a>
                    <button type="button" @click="bench.open = false" class="px-3 py-1.5 rounded-lg text-xs font-bold cursor-pointer" style="background:#334155;color:#ffffff;">
                        Tutup &times;
                    </button>
                </div>
            </div>

            <div class="p-5 overflow-y-auto space-y-4 flex-1">
                <div x-show="bench.loading" class="py-16 text-center text-sm text-slate-400">Memuat &amp; menghitung benchmark...</div>
                <div x-show="bench.error" class="p-4 rounded-xl bg-red-50 text-red-700 text-xs" x-text="bench.error"></div>

                <template x-if="!bench.loading && bench.data">
                    <div class="space-y-4">
                        <!-- Summary Comparison Table -->
                        <div class="uc-table-wrap">
                            <table class="uc-table">
                                <thead>
                                    <tr>
                                        <th x-text="'KOMPONEN (' + bench.data.bench_units + ' UNIT)'"></th>
                                        <th class="uc-num" style="background:#0369a1;">DATA EXCEL USER (Benchmark)</th>
                                        <th class="uc-num" style="background:#047857;" x-text="'DATA APLIKASI KITA (@ ' + bench.data.cutoff_date + ')'"></th>
                                        <th class="uc-num">SELISIH (APP - USER)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="font-semibold">Purchase Value (DPP) <span class="text-[11px] font-normal text-slate-400">(App: Odoo Asset / RC Merged)</span></td>
                                        <td class="uc-num" x-text="fmt(bench.data.bench_totals.purchase_value)"></td>
                                        <td class="uc-num font-semibold" x-text="fmt(bench.data.live_totals.purchase_value)"></td>
                                        <td class="uc-num font-bold" :class="Math.abs(bench.data.live_totals.purchase_value - bench.data.bench_totals.purchase_value) > 1000 ? 'text-amber-600' : 'text-emerald-600'"
                                            x-text="fmt(bench.data.live_totals.purchase_value - bench.data.bench_totals.purchase_value)"></td>
                                    </tr>
                                    <tr class="text-[11px]"
                                        :class="bench.data.interest_mode !== 'none' ? 'bg-amber-50/40 dark:bg-amber-950/20 font-semibold' : 'opacity-80 italic'"
                                        x-show="bench.data.interest_mode !== 'none' || Math.abs((bench.data.bench_totals.purchase_interest || 0) - bench.data.bench_totals.purchase_value) > 1000">
                                        <td class="pl-5" x-text="bench.data.interest_mode === 'manual' ? 'Purchase + Interest (Manual Y1-Y6 Pro-rata)' : (bench.data.interest_mode === 'old' ? 'Purchase + Interest (Old Interest: 5.5%/14%/21% + 3.5%/yr)' : (bench.data.interest_mode === 'new' ? 'Purchase + Interest (New Interest: 5.5% -> +7% -> +7% + 3.5%/yr)' : 'Purchase + Interest (Info Kolom AD Excel User)'))"></td>
                                        <td class="uc-num" x-text="fmt(bench.data.bench_totals.purchase_interest)"></td>
                                        <td class="uc-num"
                                            :class="bench.data.interest_mode !== 'none' ? 'text-amber-600 dark:text-amber-400' : ''"
                                            x-text="bench.data.interest_mode !== 'none' ? fmt(bench.data.live_totals.purchase_interest) : '- (App tidak pakai bunga)'"></td>
                                        <td class="uc-num"
                                            :class="bench.data.interest_mode !== 'none' ? 'text-amber-600' : ''"
                                            x-text="bench.data.interest_mode !== 'none' ? fmt((bench.data.live_totals.purchase_interest || 0) - (bench.data.bench_totals.purchase_interest || 0)) : fmt(bench.data.bench_totals.purchase_value - bench.data.bench_totals.purchase_interest)"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-semibold">Income Rentcar (&le; 2025) <span class="text-[11px] font-normal text-slate-400">(App: RC Merged Kolom Y)</span></td>
                                        <td class="uc-num" x-text="fmt(bench.data.bench_totals.income_rc)"></td>
                                        <td class="uc-num font-semibold" x-text="fmt(bench.data.live_totals.income_rc)"></td>
                                        <td class="uc-num font-bold text-emerald-600" x-text="fmt(bench.data.live_totals.income_rc - bench.data.bench_totals.income_rc)"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-semibold">Income Odoo (2026+) <span class="text-[11px] font-normal text-slate-400">(App: Paid &le; Cut-Off)</span></td>
                                        <td class="uc-num" x-text="fmt(bench.data.bench_totals.income_odoo)"></td>
                                        <td class="uc-num font-semibold" x-text="fmt(bench.data.live_totals.income_odoo)"></td>
                                        <td class="uc-num font-bold text-emerald-600" x-text="fmt(bench.data.live_totals.income_odoo - bench.data.bench_totals.income_odoo)"></td>
                                    </tr>
                                    <tr class="bg-emerald-50/40 dark:bg-emerald-950/20">
                                        <td class="font-bold">TOTAL INCOME</td>
                                        <td class="uc-num font-bold" x-text="fmt(bench.data.bench_totals.total_income)"></td>
                                        <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(bench.data.live_totals.total_income)"></td>
                                        <td class="uc-num font-bold" style="color:#059669;" x-text="fmt(bench.data.live_totals.total_income - bench.data.bench_totals.total_income)"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-semibold">Service Rentcar (&le; 2025) <span class="text-[11px] font-normal text-slate-400">(App: JO Rentcar SQL)</span></td>
                                        <td class="uc-num" x-text="fmt(bench.data.bench_totals.service)"></td>
                                        <td class="uc-num font-semibold" x-text="fmt(bench.data.live_totals.service_rc)"></td>
                                        <td class="uc-num font-bold" :class="Math.abs(bench.data.live_totals.service_rc - bench.data.bench_totals.service) > 1000 ? 'text-amber-600' : 'text-emerald-600'"
                                            x-text="fmt(bench.data.live_totals.service_rc - bench.data.bench_totals.service)"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-semibold">Service Odoo (2026+) <span class="text-[11px] font-normal text-slate-400">(App: JO Odoo s/d Cut-Off; Excel User kosong)</span></td>
                                        <td class="uc-num text-slate-400">0</td>
                                        <td class="uc-num font-semibold text-amber-600" x-text="fmt(bench.data.live_totals.service_26)"></td>
                                        <td class="uc-num font-bold text-amber-600" x-text="fmt(bench.data.live_totals.service_26)"></td>
                                    </tr>
                                    <tr class="bg-amber-50/30 dark:bg-amber-950/20">
                                        <td class="font-bold">TOTAL SERVICE COST (RC &le;25 + Odoo 26+)</td>
                                        <td class="uc-num font-bold" x-text="fmt(bench.data.bench_totals.service)"></td>
                                        <td class="uc-num font-bold text-amber-600" x-text="fmt(bench.data.live_totals.service)"></td>
                                        <td class="uc-num font-bold text-amber-600" x-text="fmt(bench.data.live_totals.service - bench.data.bench_totals.service)"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-semibold">STNK + KIR + Insurance <span class="text-[11px] font-normal text-slate-400">(App: RC Merged Kolom P+Q+R)</span></td>
                                        <td class="uc-num" x-text="fmt(bench.data.bench_totals.stnk + bench.data.bench_totals.kir + bench.data.bench_totals.insurance)"></td>
                                        <td class="uc-num font-semibold" x-text="fmt(bench.data.live_totals.stnk + bench.data.live_totals.kir + bench.data.live_totals.insurance)"></td>
                                        <td class="uc-num font-bold" x-text="fmt((bench.data.live_totals.stnk + bench.data.live_totals.kir + bench.data.live_totals.insurance) - (bench.data.bench_totals.stnk + bench.data.bench_totals.kir + bench.data.bench_totals.insurance))"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-bold">NET INCOME</td>
                                        <td class="uc-num font-bold" x-text="fmt(bench.data.bench_totals.net_income)"></td>
                                        <td class="uc-num font-bold" style="color:#2563eb;" x-text="fmt(bench.data.live_totals.net_income)"></td>
                                        <td class="uc-num font-bold" style="color:#2563eb;" x-text="fmt(bench.data.live_totals.net_income - bench.data.bench_totals.net_income)"></td>
                                    </tr>
                                    <tr>
                                        <td class="font-bold" x-text="bench.data.interest_mode !== 'none' ? 'UNCOVERED COST (P+Int - Net)' : 'UNCOVERED COST (DPP - Net)'"></td>
                                        <td class="uc-num font-bold" x-text="fmt(bench.data.bench_totals.uncovered)"></td>
                                        <td class="uc-num font-bold" style="color:#dc2626;" x-text="fmt(bench.data.live_totals.uncovered)"></td>
                                        <td class="uc-num font-bold" style="color:#dc2626;" x-text="fmt(bench.data.live_totals.uncovered - bench.data.bench_totals.uncovered)"></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Per-Sheet Breakdown -->
                        <div class="uc-table-wrap" x-show="bench.data.by_sheet && bench.data.by_sheet.length > 0">
                            <table class="uc-table">
                                <thead>
                                    <tr>
                                        <th>RINGKASAN PER SHEET (KLIK FILTER)</th>
                                        <th class="uc-num">UNIT</th>
                                        <th class="uc-num">DIFF DPP</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: INC RC</th>
                                        <th class="uc-num" style="background:#047857;">APP: INC RC</th>
                                        <th class="uc-num">DIFF RC</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: INC ODOO</th>
                                        <th class="uc-num" style="background:#047857;">APP: INC ODOO</th>
                                        <th class="uc-num">DIFF ODOO</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: SVC</th>
                                        <th class="uc-num" style="background:#047857;">APP: SVC RC (&le;25)</th>
                                        <th class="uc-num">DIFF SVC RC</th>
                                        <th class="uc-num" style="background:#047857;">APP: SVC ODOO (26+)</th>
                                        <th class="uc-num">DIFF LEGAL</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="s in bench.data.by_sheet" :key="s.sheet">
                                        <tr @click="bench.sheetFilter = (bench.sheetFilter === s.sheet ? '' : s.sheet)"
                                            class="cursor-pointer"
                                            :class="bench.sheetFilter === s.sheet ? 'bg-indigo-50 dark:bg-indigo-950/40' : ''">
                                            <td class="font-bold text-indigo-600 dark:text-indigo-400" x-text="s.sheet"></td>
                                            <td class="uc-num font-semibold" x-text="s.matched + '/' + s.units"></td>
                                            <td class="uc-num" x-text="fmt(s.l_purch - s.b_purch)"></td>
                                            <td class="uc-num" x-text="fmt(s.b_inc_rc)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(s.l_inc_rc)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(s.l_inc_rc - s.b_inc_rc) > 1000 ? 'color:#059669;' : ''" x-text="fmt(s.l_inc_rc - s.b_inc_rc)"></td>
                                            <td class="uc-num" x-text="fmt(s.b_inc_od)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(s.l_inc_od)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(s.l_inc_od - s.b_inc_od) > 1000 ? 'color:#d97706;' : 'color:#059669;'" x-text="fmt(s.l_inc_od - s.b_inc_od)"></td>
                                            <td class="uc-num" x-text="fmt(s.b_svc)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(s.l_svc_rc)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(s.l_svc_rc - s.b_svc) > 1000 ? 'color:#dc2626;' : 'color:#059669;'" x-text="fmt(s.l_svc_rc - s.b_svc)"></td>
                                            <td class="uc-num text-amber-600 font-semibold" x-text="fmt(s.l_svc_26)"></td>
                                            <td class="uc-num" x-text="fmt(s.l_legal - s.b_legal)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <!-- Legend + Row Filter Strip -->
                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="font-bold text-slate-700 dark:text-slate-200">
                                    Detail Per-Unit (<span x-text="benchFilteredRows.length"></span> dari <span x-text="bench.data.bench_units"></span> unit)
                                </span>
                                <span class="inline-flex items-center gap-1.5 text-[11px] text-slate-500">
                                    <span class="px-1.5 py-0.5 rounded text-white font-bold" style="background:#0369a1;">BIRU = Excel User (Benchmark)</span>
                                    <span class="px-1.5 py-0.5 rounded text-white font-bold" style="background:#047857;">HIJAU = Data Aplikasi Kita (RC Merged / Live Odoo)</span>
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-2.5">
                                <select x-model="bench.sheetFilter"
                                        class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs">
                                    <option value="">Semua Sheet</option>
                                    <template x-for="s in bench.data.by_sheet" :key="'opt_' + s.sheet">
                                        <option :value="s.sheet" x-text="s.sheet + ' (' + s.units + ')'"></option>
                                    </template>
                                </select>
                                <select x-model="bench.diffField"
                                        class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs">
                                    <option value="all">Selisih: Semua Kolom</option>
                                    <option value="purch">Selisih Purchase (DPP)</option>
                                    <option value="inc_rc">Selisih Income Rentcar</option>
                                    <option value="inc_od">Selisih Income Odoo</option>
                                    <option value="svc">Selisih Service Cost</option>
                                    <option value="legal">Selisih Legal (STNK/KIR/INS)</option>
                                </select>
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="checkbox" x-model="bench.onlyDiffs" class="rounded border-slate-300 text-indigo-600">
                                    <span>Hanya yang berselisih (&gt; Rp 1.000)</span>
                                </label>
                                <input type="text" x-model="bench.search" placeholder="Cari Nopol / Chassis..."
                                       class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-xs">
                            </div>
                        </div>

                        <!-- Per-Row Detailed Audit Table (Separate User vs App Columns) -->
                        <div class="uc-table-wrap" style="max-height:36vh;">
                            <table class="uc-table">
                                <thead>
                                    <tr>
                                        <th>SHEET</th><th>NOPOL</th><th>CHASSIS</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: DPP</th>
                                        <th class="uc-num" style="background:#047857;">APP: DPP</th>
                                        <th class="uc-num">DIFF DPP</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: INC RC</th>
                                        <th class="uc-num" style="background:#047857;">APP (RC): INC RC</th>
                                        <th class="uc-num">DIFF RC</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: INC ODOO</th>
                                        <th class="uc-num" style="background:#047857;">APP (ODOO): INC 26+</th>
                                        <th class="uc-num">DIFF ODOO</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: SVC</th>
                                        <th class="uc-num" style="background:#047857;">APP (RC): SVC &le;25</th>
                                        <th class="uc-num" style="background:#047857;">APP (ODOO): SVC 26+</th>
                                        <th class="uc-num">DIFF SVC TOTAL</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: LEGAL</th>
                                        <th class="uc-num" style="background:#047857;">APP (RC): LEGAL</th>
                                        <th class="uc-num">DIFF LEGAL</th>
                                        <th class="uc-num" style="background:#0369a1;">USER: UC (DPP-NET)</th>
                                        <th class="uc-num" style="background:#047857;">APP: UC (DPP-NET)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(r, idx) in benchFilteredRows" :key="r.chassis + '_' + idx">
                                        <tr>
                                            <td class="text-[11px]" x-text="r.sheet"></td>
                                            <td>
                                                <button type="button" @click="if(r.unit_key) openUnitModal(r.unit_key)"
                                                        class="font-bold text-indigo-600 hover:underline cursor-pointer" x-text="r.nopol"></button>
                                            </td>
                                            <td class="font-mono text-[11px]" x-text="r.chassis"></td>
                                            <td class="uc-num" x-text="fmt(r.b_purch)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(r.l_purch)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(r.diff_purch) > 1000 ? 'color:#d97706;' : 'color:#94a3b8;'" x-text="fmt(r.diff_purch)"></td>
                                            <td class="uc-num" x-text="fmt(r.b_inc_rc)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(r.l_inc_rc)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(r.diff_inc_rc) > 1000 ? 'color:#059669;' : 'color:#94a3b8;'" x-text="fmt(r.diff_inc_rc)"></td>
                                            <td class="uc-num" x-text="fmt(r.b_inc_od)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(r.l_inc_od)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(r.diff_inc_od) > 1000 ? 'color:#dc2626;' : 'color:#059669;'" x-text="fmt(r.diff_inc_od)"></td>
                                            <td class="uc-num" x-text="fmt(r.b_svc)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(r.l_svc_rc)"></td>
                                            <td class="uc-num font-semibold text-amber-600" x-text="fmt(r.l_svc_26)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(r.diff_svc) > 1000 ? 'color:#d97706;' : 'color:#059669;'" x-text="fmt(r.diff_svc)"></td>
                                            <td class="uc-num" x-text="fmt(r.b_legal)"></td>
                                            <td class="uc-num font-semibold" x-text="fmt(r.l_legal)"></td>
                                            <td class="uc-num font-bold" :style="Math.abs(r.diff_legal) > 1000 ? 'color:#d97706;' : 'color:#94a3b8;'" x-text="fmt(r.diff_legal)"></td>
                                            <td class="uc-num" x-text="fmt(r.b_uc)"></td>
                                            <td class="uc-num font-bold" style="color:#dc2626;" x-text="fmt(r.l_uc)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>
</div>

<script>
function uncoveredCostApp() {
    return {
        activeMainTab: 'units',
        rawUnits: @json($dataset['rows']),
        allKeygroups: @json($dataset['available_keygroups'] ?? []),
        allVehicleTypes: @json($dataset['available_vehicle_types'] ?? []),
        filteredUnits: [],
        unitPage: 1,
        unitPerPage: 50,
        selectedYears: @json($filters['vehicle_years'] ?? []),
        selectedKeygroups: @json($filters['keygroups'] ?? []),
        selectedVehicleTypes: @json($filters['vehicle_types'] ?? []),
        kgDropdownOpen: false,
        vtDropdownOpen: false,
        kgSearch: '',
        vtSearch: '',
        searchQuery: @json($filters['search'] ?? ''),
        nopolImport: {
            loading: false,
            error: '',
            filename: '',
            detectedColumn: '',
            importedPlates: [],
            missingPlates: [],
            showMissing: false,
        },
        uiInterestMode: @js($interestMode),
        uiManualRates: {
            1: @js($manualRates[1] ?? ''),
            2: @js($manualRates[2] ?? ''),
            3: @js($manualRates[3] ?? ''),
            4: @js($manualRates[4] ?? ''),
            5: @js($manualRates[5] ?? ''),
            6: @js($manualRates[6] ?? ''),
        },
        detailTab: {
            current_page: 1,
            last_page: 1,
            total: 0,
            sum_amount: null,
            data: [],
            loading: false,
        },
        modal: {
            open: false,
            loading: false,
            error: '',
            plate: '',
            data: null,
        },
        bench: {
            open: false,
            loading: false,
            uploading: false,
            error: '',
            cutoff: '{{ $filters['cutoff_date'] ?? '2026-10-31' }}',
            interestMode: '{{ $interestMode }}',
            manualRates: {
                1: @js($manualRates[1] ?? ''),
                2: @js($manualRates[2] ?? ''),
                3: @js($manualRates[3] ?? ''),
                4: @js($manualRates[4] ?? ''),
                5: @js($manualRates[5] ?? ''),
                6: @js($manualRates[6] ?? ''),
            },
            sheetFilter: '',
            diffField: 'all',
            onlyDiffs: false,
            search: '',
            data: null,
        },

        init() {
            this.applyFilter();
        },

        get benchFilteredRows() {
            if (!this.bench.data || !this.bench.data.rows) return [];
            let rows = this.bench.data.rows;
            if (this.bench.sheetFilter !== '') {
                rows = rows.filter(r => r.sheet === this.bench.sheetFilter);
            }
            if (this.bench.diffField !== 'all') {
                const f = this.bench.diffField;
                rows = rows.filter(r => {
                    if (f === 'purch') return Math.abs(r.diff_purch || 0) > 1000;
                    if (f === 'inc_rc') return Math.abs(r.diff_inc_rc || 0) > 1000;
                    if (f === 'inc_od') return Math.abs(r.diff_inc_od || 0) > 1000;
                    if (f === 'svc') return Math.abs(r.diff_svc || 0) > 1000;
                    if (f === 'legal') return Math.abs(r.diff_legal || 0) > 1000;
                    return true;
                });
            }
            if (this.bench.onlyDiffs) {
                rows = rows.filter(r =>
                    Math.abs(r.diff_inc) > 1000 ||
                    Math.abs(r.diff_svc) > 1000 ||
                    Math.abs(r.diff_purch || 0) > 1000 ||
                    Math.abs(r.diff_legal || 0) > 1000 ||
                    !r.matched
                );
            }
            if (this.bench.search && this.bench.search.trim() !== '') {
                const q = this.bench.search.toUpperCase().trim();
                rows = rows.filter(r => (r.nopol + ' ' + r.chassis + ' ' + r.sheet).toUpperCase().includes(q));
            }
            return rows;
        },

        get maxUnitPage() {
            return Math.max(1, Math.ceil(this.filteredUnits.length / this.unitPerPage));
        },

        get pagedUnits() {
            const start = (this.unitPage - 1) * this.unitPerPage;
            return this.filteredUnits.slice(start, start + this.unitPerPage);
        },

        get currentKpis() {
            let purchase = 0, intAmt = 0, purchInt = 0, book = 0, sRc = 0, s26 = 0, sTot = 0;
            let stnk = 0, kir = 0, ins = 0, totCost = 0;
            let incRc = 0, p26 = 0, totInc = 0, net = 0, uc = 0;
            for (let i = 0; i < this.filteredUnits.length; i++) {
                const u = this.filteredUnits[i];
                purchase += Number(u.purchase_value || 0);
                intAmt += Number(u.interest_amount || 0);
                purchInt += Number(u.purchase_plus_interest ?? u.purchase_value ?? 0);
                book += Number(u.book_value || 0);
                sRc += Number(u.service_rentcar || 0);
                s26 += Number(u.service_2026 || 0);
                sTot += Number(u.service_total || 0);
                stnk += Number(u.stnk_cost || 0);
                kir += Number(u.kir_cost || 0);
                ins += Number(u.insurance_cost || 0);
                totCost += Number(u.total_cost || 0);
                incRc += Number(u.income_rentcar || 0);
                p26 += Number(u.paid_2026 || 0);
                totInc += Number(u.total_income || 0);
                net += Number(u.net_income || 0);
                uc += Number(u.uncovered_cost || 0);
            }
            return {
                purchase_value: purchase,
                interest_amount: intAmt,
                purchase_plus_interest: purchInt,
                book_value: book,
                service_rentcar: sRc,
                service_2026: s26,
                service_total: sTot,
                stnk_cost: stnk,
                kir_cost: kir,
                insurance_cost: ins,
                total_cost: totCost,
                income_rentcar: incRc,
                paid_2026: p26,
                total_income: totInc,
                net_income: net,
                uncovered_cost: uc,
            };
        },

        get selectedYearsLabel() {
            if (!this.selectedYears || this.selectedYears.length === 0) {
                return 'Semua Tahun';
            }
            return 'Tahun: ' + this.selectedYears.join(', ');
        },

        get exportUrl() {
            const p = new URLSearchParams();
            (this.selectedYears || []).forEach(y => p.append('vehicle_years[]', y));
            (this.selectedKeygroups || []).forEach(k => p.append('keygroups[]', k));
            (this.selectedVehicleTypes || []).forEach(v => p.append('vehicle_types[]', v));
            if (this.searchQuery && this.searchQuery.trim() !== '') {
                p.set('search', this.searchQuery.trim());
            }
            const cutoff = @js($filters['cutoff_date'] ?? null);
            if (cutoff) p.set('cutoff_date', cutoff);
            const mode = @js($interestMode);
            if (mode) p.set('interest_mode', mode);
            if (mode === 'manual') {
                for (let y = 1; y <= 6; y++) {
                    const v = this.uiManualRates[y];
                    p.set(`manual_rates[${y}]`, v !== null && v !== undefined ? String(v) : '');
                }
            }
            if (@js(!empty($filters['include_excluded']))) p.set('include_excluded', '1');
            const qs = p.toString();
            return '{{ route('uc.report.export') }}' + (qs ? ('?' + qs) : '');
        },

        get benchExportUrl() {
            const p = new URLSearchParams();
            p.set('cutoff_date', this.bench.cutoff || '2026-10-31');
            const mode = this.bench.interestMode || 'manual';
            p.set('interest_mode', mode);
            if (mode === 'manual') {
                for (let y = 1; y <= 6; y++) {
                    const v = this.bench.manualRates[y];
                    p.set(`manual_rates[${y}]`, v !== null && v !== undefined ? String(v) : '');
                }
            }
            return '{{ route('uc.report.benchmark261.export') }}?' + p.toString();
        },

        get filteredKeygroupOptions() {
            const q = (this.kgSearch || '').toUpperCase().trim();
            if (!q) return this.allKeygroups || [];
            return (this.allKeygroups || []).filter(k => String(k).toUpperCase().includes(q));
        },

        get filteredVehicleTypeOptions() {
            const q = (this.vtSearch || '').toUpperCase().trim();
            if (!q) return this.allVehicleTypes || [];
            return (this.allVehicleTypes || []).filter(v => String(v).toUpperCase().includes(q));
        },

        get filteredByYear() {
            const map = {};
            for (let i = 0; i < this.filteredUnits.length; i++) {
                const u = this.filteredUnits[i];
                const yr = u.vehicle_year ? Number(u.vehicle_year) : 0;
                if (!map[yr]) {
                    map[yr] = {
                        vehicle_year: yr,
                        label: yr > 0 ? ('Tahun ' + yr) : 'Tanpa Tahun',
                        unit_count: 0,
                        purchase_value: 0,
                        purchase_plus_interest: 0,
                        service_total: 0,
                        stnk_cost: 0,
                        kir_cost: 0,
                        insurance_cost: 0,
                        total_cost: 0,
                        income_rentcar: 0,
                        paid_2026: 0,
                        total_income: 0,
                        net_income: 0,
                        uncovered_cost: 0,
                    };
                }
                const b = map[yr];
                b.unit_count++;
                b.purchase_value += Number(u.purchase_value || 0);
                b.purchase_plus_interest += Number(u.purchase_plus_interest ?? u.purchase_value ?? 0);
                b.service_total += Number(u.service_total || 0);
                b.stnk_cost += Number(u.stnk_cost || 0);
                b.kir_cost += Number(u.kir_cost || 0);
                b.insurance_cost += Number(u.insurance_cost || 0);
                b.total_cost += Number(u.total_cost || 0);
                b.income_rentcar += Number(u.income_rentcar || 0);
                b.paid_2026 += Number(u.paid_2026 || 0);
                b.total_income += Number(u.total_income || 0);
                b.net_income += Number(u.net_income || 0);
                b.uncovered_cost += Number(u.uncovered_cost || 0);
            }
            return Object.values(map).sort((a, b) => {
                if (a.vehicle_year === 0) return 1;
                if (b.vehicle_year === 0) return -1;
                return a.vehicle_year - b.vehicle_year;
            });
        },

        selectAllYears() {
            this.selectedYears = [];
            this.unitPage = 1;
            this.applyFilter();
        },

        selectSingleYear(yr) {
            const s = String(yr);
            this.selectedYears = (s && s !== '0' && s !== 'all') ? [s] : [];
            this.unitPage = 1;
            this.activeMainTab = 'units';
            this.applyFilter();
        },

        toggleYear(yr) {
            const s = String(yr);
            const idx = this.selectedYears.indexOf(s);
            if (idx >= 0) {
                this.selectedYears = this.selectedYears.filter(y => y !== s);
            } else {
                this.selectedYears = [...this.selectedYears, s].sort((a, b) => Number(b) - Number(a));
            }
            this.unitPage = 1;
            this.applyFilter();
            if (this.activeMainTab !== 'units' && this.activeMainTab !== 'summary') {
                this.loadDetailTab(this.activeMainTab, 1);
            }
        },

        selectFilteredKeygroups() {
            const set = new Set(this.selectedKeygroups || []);
            (this.filteredKeygroupOptions || []).forEach(k => set.add(k));
            this.selectedKeygroups = Array.from(set);
            this.applyFilter();
        },

        selectFilteredVehicleTypes() {
            const set = new Set(this.selectedVehicleTypes || []);
            (this.filteredVehicleTypeOptions || []).forEach(v => set.add(v));
            this.selectedVehicleTypes = Array.from(set);
            this.applyFilter();
        },

        parseSearchTerms(rawStr) {
            if (!rawStr || !String(rawStr).trim()) return [];
            const parts = String(rawStr).toUpperCase().split(/[,;|\r\n\t]+/);
            const out = [];
            for (let i = 0; i < parts.length; i++) {
                const raw = parts[i].trim();
                if (!raw) continue;
                const alnum = raw.replace(/[^A-Z0-9]/g, '');
                out.push({ raw, alnum });
            }
            return out;
        },

        get searchTermCount() {
            return this.parseSearchTerms(this.searchQuery).length;
        },

        handleSearchPaste(evt) {
            const txt = (evt.clipboardData || window.clipboardData)?.getData('text') || '';
            if (/[\r\n\t]/.test(txt)) {
                evt.preventDefault();
                const cleaned = txt
                    .split(/[\r\n\t,;]+/)
                    .map(s => s.trim())
                    .filter(Boolean)
                    .join(', ');
                this.searchQuery = cleaned;
                this.applyFilter();
            }
        },

        onManualSearchInput() {
            if (!this.searchQuery || this.searchQuery.trim() === '') {
                this.resetNopolImportState();
            }
            this.applyFilter();
        },

        resetNopolImportState() {
            this.nopolImport.error = '';
            this.nopolImport.filename = '';
            this.nopolImport.detectedColumn = '';
            this.nopolImport.importedPlates = [];
            this.nopolImport.missingPlates = [];
            this.nopolImport.showMissing = false;
        },

        clearSearchQuery() {
            this.searchQuery = '';
            this.resetNopolImportState();
            this.applyFilter();
        },

        uploadNopolExcel(event) {
            const file = event.target.files && event.target.files[0];
            if (!file) return;
            this.nopolImport.loading = true;
            this.nopolImport.error = '';
            this.nopolImport.showMissing = false;

            const fd = new FormData();
            fd.append('file', file);

            fetch('{{ route('uc.report.parse-nopol-excel') }}', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                },
                body: fd,
            })
                .then(async (r) => {
                    const data = await r.json().catch(() => ({}));
                    if (!r.ok || !data.ok) {
                        const firstErr = data.errors && Object.values(data.errors)[0] && Object.values(data.errors)[0][0];
                        throw new Error(data.error || firstErr || data.message || ('HTTP ' + r.status));
                    }
                    return data;
                })
                .then((res) => {
                    const list = Array.isArray(res.nopols) ? res.nopols : [];
                    this.nopolImport.filename = res.filename || file.name;
                    this.nopolImport.detectedColumn = res.detected_column || '';
                    this.nopolImport.importedPlates = list;
                    this.searchQuery = list.join(', ');
                    this.applyFilter();
                    this.recomputeMissingImportedPlates();
                })
                .catch((err) => {
                    this.resetNopolImportState();
                    this.nopolImport.error = err.message || 'Gagal membaca file Excel NOPOL.';
                })
                .finally(() => {
                    this.nopolImport.loading = false;
                    event.target.value = '';
                });
        },

        recomputeMissingImportedPlates() {
            if (!this.nopolImport.importedPlates || this.nopolImport.importedPlates.length === 0) {
                this.nopolImport.missingPlates = [];
                return;
            }
            const foundSet = new Set();
            for (let i = 0; i < this.filteredUnits.length; i++) {
                const u = this.filteredUnits[i];
                const p1 = String(u.nopol_norm || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
                const p2 = String(u.lot_name || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
                if (p1) foundSet.add(p1);
                if (p2) foundSet.add(p2);
            }
            const missing = [];
            for (let i = 0; i < this.nopolImport.importedPlates.length; i++) {
                const pl = String(this.nopolImport.importedPlates[i]).toUpperCase().replace(/[^A-Z0-9]/g, '');
                if (pl && !foundSet.has(pl)) {
                    missing.push(this.nopolImport.importedPlates[i]);
                }
            }
            this.nopolImport.missingPlates = missing;
        },

        applyFilter() {
            let res = this.rawUnits;
            if (this.selectedYears && this.selectedYears.length > 0) {
                const yrSet = new Set(this.selectedYears.map(y => String(y)));
                res = res.filter(u => yrSet.has(String(u.vehicle_year || 0)));
            }
            if (this.selectedKeygroups && this.selectedKeygroups.length > 0) {
                const kgSet = new Set(this.selectedKeygroups.map(k => String(k).toUpperCase().trim()));
                res = res.filter(u => kgSet.has(String(u.keygroup || '').toUpperCase().trim()));
            }
            if (this.selectedVehicleTypes && this.selectedVehicleTypes.length > 0) {
                const vtSet = new Set(this.selectedVehicleTypes.map(v => String(v).toUpperCase().trim()));
                res = res.filter(u => vtSet.has(String(u.product_name || '').toUpperCase().trim()));
            }
            const terms = this.parseSearchTerms(this.searchQuery);
            if (terms.length > 0) {
                const alnumSet = new Set();
                for (let i = 0; i < terms.length; i++) {
                    if (terms[i].alnum.length >= 4) alnumSet.add(terms[i].alnum);
                }
                res = res.filter(u => {
                    const plateAlnum = String(u.nopol_norm || u.lot_name || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
                    const chassisAlnum = String(u.chassis || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
                    if (alnumSet.size > 0 && (alnumSet.has(plateAlnum) || alnumSet.has(chassisAlnum))) {
                        return true;
                    }
                    const text = [
                        u.lot_name || '',
                        u.nopol_norm || '',
                        u.chassis || '',
                        u.customer_name || '',
                        u.product_name || '',
                        u.keygroup || ''
                    ].join(' ').toUpperCase();
                    for (let i = 0; i < terms.length; i++) {
                        const t = terms[i];
                        if (text.includes(t.raw)) return true;
                        if (t.alnum.length >= 3 && (plateAlnum.includes(t.alnum) || chassisAlnum.includes(t.alnum))) {
                            return true;
                        }
                    }
                    return false;
                });
            }
            this.filteredUnits = res;
            this.unitPage = 1;
            if (this.nopolImport.importedPlates && this.nopolImport.importedPlates.length > 0) {
                this.recomputeMissingImportedPlates();
            }
            if (this.activeMainTab !== 'units' && this.activeMainTab !== 'summary') {
                this.loadDetailTab(this.activeMainTab, 1);
            }
        },

        clearManualRates() {
            this.uiManualRates = { 1: '', 2: '', 3: '', 4: '', 5: '', 6: '' };
        },

        resetFilters() {
            this.selectedYears = [];
            this.selectedKeygroups = [];
            this.selectedVehicleTypes = [];
            this.kgSearch = '';
            this.vtSearch = '';
            this.searchQuery = '';
            this.applyFilter();
            if (window.location.search) {
                window.history.replaceState({}, '', window.location.pathname);
            }
        },

        fmt(n) {
            if (n === null || n === undefined || isNaN(n)) return '0';
            return Math.round(Number(n)).toLocaleString('id-ID');
        },

        switchDetailTab(tabName) {
            this.activeMainTab = tabName;
            this.loadDetailTab(tabName, 1);
        },

        loadDetailTab(tabName, page) {
            this.detailTab.loading = true;
            const p = new URLSearchParams();
            p.set('tab', tabName);
            p.set('page', page);
            if (this.selectedYears && this.selectedYears.length > 0) {
                p.set('vehicle_years', this.selectedYears.join(','));
            }
            if (this.searchQuery && this.searchQuery.trim() !== '') {
                p.set('search', this.searchQuery.trim());
            }
            const url = `{{ route('uc.report.detail-tab') }}?${p.toString()}`;
            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(res => {
                    this.detailTab.data = res.data || [];
                    this.detailTab.current_page = res.current_page || 1;
                    this.detailTab.last_page = res.last_page || 1;
                    this.detailTab.total = res.total || 0;
                    this.detailTab.sum_amount = res.sum_amount ?? null;
                    this.detailTab.loading = false;
                })
                .catch(err => {
                    this.detailTab.loading = false;
                    console.error('Failed to load detail tab', err);
                });
        },

        openUnitModal(unitKey) {
            if (!unitKey) return;
            this.modal.plate = unitKey;
            this.modal.open = true;
            this.modal.loading = true;
            this.modal.error = '';
            this.modal.data = null;

            const params = new URLSearchParams();
            if (@js($filters['cutoff_date'] ?? null)) params.set('cutoff_date', @js($filters['cutoff_date'] ?? ''));
            const mode = @js($interestMode);
            if (mode) params.set('interest_mode', mode);
            if (mode === 'manual') {
                for (let y = 1; y <= 6; y++) {
                    const v = this.uiManualRates[y];
                    params.set(`manual_rates[${y}]`, v !== null && v !== undefined ? String(v) : '');
                }
            }
            const qs = params.toString() ? ('?' + params.toString()) : '';
            const url = `{{ url('/uncovered-cost/unit') }}/${encodeURIComponent(unitKey)}${qs}`;
            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(r => {
                    if (!r.ok) throw new Error('Unit tidak ditemukan');
                    return r.json();
                })
                .then(res => {
                    this.modal.data = res;
                    this.modal.loading = false;
                })
                .catch(err => {
                    this.modal.error = err.message;
                    this.modal.loading = false;
                });
        },

        openBenchmarkModal() {
            this.bench.open = true;
            if (!this.bench.data) {
                this.runBenchmark();
            }
        },

        runBenchmark() {
            this.bench.loading = true;
            this.bench.error = '';
            const p = new URLSearchParams();
            p.set('cutoff_date', this.bench.cutoff || '2026-10-31');
            const mode = this.bench.interestMode || 'manual';
            p.set('interest_mode', mode);
            if (mode === 'manual') {
                for (let y = 1; y <= 6; y++) {
                    const v = this.bench.manualRates[y];
                    p.set(`manual_rates[${y}]`, v !== null && v !== undefined ? String(v) : '');
                }
            }
            const url = `{{ route('uc.report.benchmark261') }}?${p.toString()}`;
            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(async r => {
                    const data = await r.json();
                    if (!r.ok) throw new Error(data.error || 'Benchmark gagal dijalankan');
                    return data;
                })
                .then(res => {
                    this.bench.data = res;
                    this.bench.loading = false;
                })
                .catch(err => {
                    this.bench.error = err.message;
                    this.bench.loading = false;
                });
        },

        uploadBenchmarkFile(event) {
            const file = event.target.files?.[0];
            if (!file) return;
            this.bench.uploading = true;
            this.bench.error = '';
            const fd = new FormData();
            fd.append('file', file);

            fetch(`{{ route('uc.report.benchmark261.upload') }}`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json',
                },
                body: fd,
            })
                .then(async r => {
                    const data = await r.json();
                    if (!r.ok) throw new Error(data.error || 'Upload benchmark gagal');
                    return data;
                })
                .then(() => {
                    this.bench.uploading = false;
                    this.bench.sheetFilter = '';
                    event.target.value = '';
                    this.runBenchmark();
                })
                .catch(err => {
                    this.bench.error = err.message;
                    this.bench.uploading = false;
                    event.target.value = '';
                });
        },

        resetBenchmarkFile() {
            this.bench.loading = true;
            this.bench.error = '';
            fetch(`{{ route('uc.report.benchmark261.reset') }}`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json',
                },
            })
                .then(() => {
                    this.bench.sheetFilter = '';
                    this.runBenchmark();
                })
                .catch(err => {
                    this.bench.error = err.message;
                    this.bench.loading = false;
                });
        }
    };
}
</script>
@endsection
