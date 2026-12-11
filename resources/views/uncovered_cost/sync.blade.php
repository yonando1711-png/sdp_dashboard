@extends('layouts.app')

@section('title', 'Odoo Sync (Uncovered Cost) - SDP Dashboard')

@section('content')
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6"
     x-data="{
        syncing: {{ ($latestRun && $latestRun->status === 'running') ? 'true' : 'false' }},
        progressPct: {{ $latestRun ? (int) $latestRun->progress_pct : 0 }},
        currentStep: @js($latestRun?->current_step ?? 'Ready to sync Odoo data.'),
        statusMsg: '',
        errorMsg: '',
        pollTimer: null,

        init() {
            if (this.syncing) {
                this.startPolling();
            }
        },

        async startSync(syncType) {
            if (this.syncing) return;
            this.syncing = true;
            this.errorMsg = '';
            this.statusMsg = 'Starting Odoo sync (' + syncType + ')...';
            this.progressPct = 2;
            this.startPolling();

            try {
                const resp = await fetch('{{ route('uc.sync.trigger') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({ sync_type: syncType })
                });
                const data = await resp.json();
                if (!resp.ok || data.success === false) {
                    this.errorMsg = data.message || 'Odoo sync failed.';
                    this.syncing = false;
                    this.stopPolling();
                    return;
                }
                this.progressPct = 100;
                this.currentStep = 'Sync completed cleanly. Reloading statistics...';
                this.statusMsg = data.message || 'Completed.';
                this.syncing = false;
                this.stopPolling();
                setTimeout(() => window.location.reload(), 800);
            } catch (err) {
                this.errorMsg = 'Request failed: ' + err.message;
                this.syncing = false;
                this.stopPolling();
            }
        },

        startPolling() {
            this.stopPolling();
            this.pollTimer = setInterval(async () => {
                try {
                    const r = await fetch('{{ route('uc.sync.progress') }}', { headers: { 'Accept': 'application/json' } });
                    const p = await r.json();
                    if (typeof p.progress_pct === 'number') {
                        this.progressPct = p.progress_pct;
                    }
                    if (p.current_step) {
                        this.currentStep = p.current_step;
                    }
                    if (p.status === 'completed' && !this.syncing) {
                        this.stopPolling();
                    }
                    if (p.status === 'failed') {
                        this.errorMsg = p.error_message || p.current_step || 'Sync failed.';
                        this.syncing = false;
                        this.stopPolling();
                    }
                } catch (_) {}
            }, 1500);
        },

        stopPolling() {
            if (this.pollTimer) {
                clearInterval(this.pollTimer);
                this.pollTimer = null;
            }
        }
     }">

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
                Odoo Sync &mdash; Uncovered Cost (2026+ Cutoff)
            </h1>
            <p class="text-sm text-slate-500 dark:text-slate-400 mt-1">
                Syncs Odoo vehicle assets, contracts, paid invoices, and closed service JOs (<code class="text-xs bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 rounded">price_subtotal</code> &amp; <code class="text-xs bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 rounded">repair.order</code>). Report combines Rentcar <code class="text-xs bg-slate-100 dark:bg-slate-800 px-1 rounded">&le; 2025-12-31</code> + Odoo <code class="text-xs bg-slate-100 dark:bg-slate-800 px-1 rounded">&ge; 2026-01-01</code>.
            </p>
        </div>

        <div class="bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-3 text-xs">
            <div class="font-semibold text-slate-700 dark:text-slate-200">
                Last Odoo Snapshot
            </div>
            <div class="text-slate-500 dark:text-slate-400 mt-0.5">
                {{ $unitStats['last_synced_at'] ? \Carbon\Carbon::parse($unitStats['last_synced_at'])->format('Y-m-d H:i:s') : 'Not synced yet' }}
            </div>
        </div>
    </div>

    <!-- Error / Status Alerts -->
    <div x-show="errorMsg !== ''" x-cloak
         class="rounded-xl bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 p-4 text-sm text-red-800 dark:text-red-200"
         x-text="errorMsg"></div>

    <div x-show="statusMsg !== '' && errorMsg === ''" x-cloak
         class="rounded-xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 p-4 text-sm text-emerald-800 dark:text-emerald-200"
         x-text="statusMsg"></div>

    <!-- KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Odoo Reportable Units</div>
            <div class="text-2xl font-bold text-slate-800 dark:text-slate-100 mt-1">{{ number_format($unitStats['reportable']) }}</div>
            <div class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                Total lots: {{ number_format($unitStats['total']) }} &bull;
                Assets matched: {{ number_format($unitStats['with_assets']) }}
            </div>
        </div>

        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Odoo Contracts</div>
            <div class="text-2xl font-bold text-slate-800 dark:text-slate-100 mt-1">{{ number_format($contractStats['total']) }}</div>
            <div class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                Across {{ number_format($contractStats['distinct_units']) }} unique lots
            </div>
        </div>

        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Odoo Paid Income (2026+)</div>
            <div class="text-2xl font-bold text-emerald-600 dark:text-emerald-400 mt-1">
                Rp {{ number_format($incomeStats['amount_2026'], 0) }}
            </div>
            <div class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                {{ number_format($incomeStats['lines_2026']) }} lines &bull;
                Excluded &le;2025: {{ number_format($incomeStats['lines_2025']) }} (Rp {{ number_format($incomeStats['amount_2025'], 0) }})
            </div>
        </div>

        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Odoo Closed JOs (2026+)</div>
            <div class="text-2xl font-bold text-amber-600 dark:text-amber-400 mt-1">
                Rp {{ number_format($repairStats['amount_2026'], 0) }}
            </div>
            <div class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                {{ number_format($repairStats['jo_2026']) }} JOs &bull;
                Excluded 2025 overlap: {{ number_format($repairStats['jo_2025']) }} (Rp {{ number_format($repairStats['amount_2025'], 0) }})
            </div>
        </div>
    </div>

    <!-- Sync Actions & Live Progress -->
    <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-6 space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold text-slate-800 dark:text-slate-100">Run Odoo Sync</h2>
                <p class="text-sm text-slate-500 dark:text-slate-400 mt-0.5">
                    Updates Odoo tables cleanly without touching Rentcar Master or Rentcar Service JO baselines. Scheduled hourly via <code class="text-xs bg-slate-100 dark:bg-slate-900 px-1 rounded">uc:sync</code>.
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <button type="button" @click="startSync('full')" :disabled="syncing"
                        class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-sm font-semibold transition-colors">
                    <span x-show="!syncing">Full Sync (Odoo)</span>
                    <span x-show="syncing" x-cloak>Sync Running...</span>
                </button>
                <button type="button" @click="startSync('units')" :disabled="syncing"
                        class="px-3.5 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-50 text-xs font-semibold transition-colors">
                    Units &amp; Assets
                </button>
                <button type="button" @click="startSync('contracts')" :disabled="syncing"
                        class="px-3.5 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-50 text-xs font-semibold transition-colors">
                    Contracts
                </button>
                <button type="button" @click="startSync('invoices')" :disabled="syncing"
                        class="px-3.5 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-50 text-xs font-semibold transition-colors">
                    Paid Invoices
                </button>
                <button type="button" @click="startSync('repairs')" :disabled="syncing"
                        class="px-3.5 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-50 text-xs font-semibold transition-colors">
                    Repair JOs
                </button>
            </div>
        </div>

        <div class="space-y-2 pt-2">
            <div class="flex items-center justify-between text-xs">
                <span class="font-medium text-slate-600 dark:text-slate-300" x-text="currentStep"></span>
                <span class="font-bold text-indigo-600 dark:text-indigo-400" x-text="progressPct + '%'"></span>
            </div>
            <div class="w-full h-2.5 bg-slate-200 dark:bg-slate-700 rounded-full overflow-hidden">
                <div class="h-full bg-indigo-600 transition-all duration-300 rounded-full"
                     :style="'width: ' + progressPct + '%'"></div>
            </div>
        </div>
    </div>

    <!-- Active Rentcar Baselines + Golden Benchmark -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-6 space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-slate-800 dark:text-slate-100">
                    Active Rentcar Baselines (&le; 2025)
                </h2>
                <a href="{{ route('uc.import.index') }}" class="text-xs font-semibold text-indigo-600 hover:underline">Manage &rarr;</a>
            </div>
            <div class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3 text-xs space-y-1">
                <div class="font-semibold text-slate-700 dark:text-slate-200">
                    Master Excel:
                    @if($rentcarBaseline['master_batch'])
                        #{{ $rentcarBaseline['master_batch']->id }} ({{ $rentcarBaseline['master_batch']->filename }})
                    @else
                        <span class="text-red-500">Not imported</span>
                    @endif
                </div>
                <div class="flex justify-between"><span>Income Rentcar (&le;25)</span><strong>Rp {{ number_format($rentcarBaseline['master_income'], 0) }}</strong></div>
                <div class="flex justify-between"><span>STNK Cost</span><strong>Rp {{ number_format($rentcarBaseline['master_stnk'], 0) }}</strong></div>
                <div class="flex justify-between"><span>KIR Cost</span><strong>Rp {{ number_format($rentcarBaseline['master_kir'], 0) }}</strong></div>
                <div class="flex justify-between"><span>Insurance Cost</span><strong>Rp {{ number_format($rentcarBaseline['master_insurance'], 0) }}</strong></div>
            </div>

            <div class="rounded-xl border border-amber-200 dark:border-amber-800/60 bg-amber-50/50 dark:bg-amber-950/20 p-3 text-xs space-y-1">
                <div class="font-semibold text-slate-700 dark:text-slate-200">
                    Service JO Excel:
                    @if($rentcarBaseline['service_batch'])
                        #{{ $rentcarBaseline['service_batch']->id }} ({{ $rentcarBaseline['service_batch']->filename }})
                    @else
                        <span class="text-red-500">Not imported</span>
                    @endif
                </div>
                <div class="flex justify-between"><span>Rentcar Service JOs (&le;25)</span><strong>Rp {{ number_format($rentcarBaseline['service_amount'], 0) }}</strong></div>
            </div>
        </div>

        <div class="lg:col-span-2 bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-6">
            <h2 class="text-base font-semibold text-slate-800 dark:text-slate-100 mb-1">
                Golden-Sample Boundary Verification (Rentcar &le; 2025 + Odoo 2026+)
            </h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 mb-4">
                Live verification combining active Rentcar Master &amp; Service JO baselines with Odoo <code class="bg-slate-100 dark:bg-slate-900 px-1 rounded">&ge; 2026-01-01</code>.
            </p>
            <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-700 text-xs">
                    <thead class="bg-slate-50 dark:bg-slate-900/60 text-slate-500 dark:text-slate-400">
                        <tr>
                            <th class="px-3 py-2 text-left font-semibold">Plate</th>
                            <th class="px-3 py-2 text-right font-semibold">RC Income (&le;25)</th>
                            <th class="px-3 py-2 text-right font-semibold">Odoo Inc (26+)</th>
                            <th class="px-3 py-2 text-right font-semibold">RC Service (&le;25)</th>
                            <th class="px-3 py-2 text-right font-semibold">Odoo JO (26+)</th>
                            <th class="px-3 py-2 text-right font-semibold">Contracts</th>
                            <th class="px-3 py-2 text-right font-semibold">Book Value</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @foreach($benchmarks as $bm)
                        <tr>
                            <td class="px-3 py-2 font-mono font-semibold">{{ $bm['plate'] }}</td>
                            <td class="px-3 py-2 text-right">{{ number_format($bm['rentcar_income'], 0) }}</td>
                            <td class="px-3 py-2 text-right font-semibold text-emerald-600 dark:text-emerald-400">{{ number_format($bm['odoo_income_26'], 0) }}</td>
                            <td class="px-3 py-2 text-right">{{ number_format($bm['rc_service'], 0) }}</td>
                            <td class="px-3 py-2 text-right font-semibold text-amber-600 dark:text-amber-400">{{ number_format($bm['odoo_service_26'], 0) }}</td>
                            <td class="px-3 py-2 text-right">{{ $bm['contracts_count'] }}</td>
                            <td class="px-3 py-2 text-right">{{ number_format($bm['odoo_book'], 0) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Sync Execution History -->
    <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 p-6">
        <h2 class="text-lg font-semibold text-slate-800 dark:text-slate-100 mb-4">Recent Sync Runs</h2>
        @if($runs->isEmpty())
            <p class="text-sm text-slate-500 dark:text-slate-400">No Odoo sync runs recorded yet.</p>
        @else
            <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-700 text-xs">
                    <thead class="bg-slate-50 dark:bg-slate-900/60 text-slate-500 dark:text-slate-400">
                        <tr>
                            <th class="px-3 py-2 text-left font-semibold">Run</th>
                            <th class="px-3 py-2 text-left font-semibold">Type</th>
                            <th class="px-3 py-2 text-left font-semibold">Status</th>
                            <th class="px-3 py-2 text-left font-semibold">Step / Summary</th>
                            <th class="px-3 py-2 text-left font-semibold">Counts</th>
                            <th class="px-3 py-2 text-left font-semibold">Triggered By</th>
                            <th class="px-3 py-2 text-left font-semibold">Started / Finished</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @foreach($runs as $r)
                        <tr>
                            <td class="px-3 py-2 font-semibold">#{{ $r->id }}</td>
                            <td class="px-3 py-2 uppercase font-mono">{{ $r->sync_type }}</td>
                            <td class="px-3 py-2">
                                @if($r->status === 'completed')
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300 font-semibold">completed</span>
                                @elseif($r->status === 'running')
                                    <span class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300 font-semibold">running ({{ $r->progress_pct }}%)</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 dark:bg-red-900/50 dark:text-red-300 font-semibold">failed</span>
                                @endif
                            </td>
                            <td class="px-3 py-2">{{ $r->current_step }}</td>
                            <td class="px-3 py-2 font-mono text-[11px]">{{ json_encode($r->counts_json ?? []) }}</td>
                            <td class="px-3 py-2">{{ $r->triggered_by_name ?? 'CLI / System' }}</td>
                            <td class="px-3 py-2 whitespace-nowrap">
                                {{ optional($r->started_at)->format('Y-m-d H:i:s') }}
                                @if($r->finished_at)
                                    &rarr; {{ $r->finished_at->format('H:i:s') }}
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
