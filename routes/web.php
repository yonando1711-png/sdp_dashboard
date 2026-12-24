<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\LorController;
use App\Http\Controllers\LorListSoController;
use App\Http\Controllers\SuratKuasaController;
use App\Http\Controllers\DisposalController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\AccountingController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\WarehouseHistoryController;
use App\Http\Middleware\CheckItAdmin;
use App\Http\Middleware\CheckMenuPermission;

// Authentication Routes
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->name('login.post');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Protected Routes (Require Login)
Route::middleware(['auth'])->group(function () {

    // Main Dashboard & Analytics
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/stock-nasional', [DashboardController::class, 'stockNasional'])->middleware(CheckMenuPermission::class . ':stock-nasional')->name('stock-nasional');
    Route::get('/stock-nasional/export-excel', [DashboardController::class, 'exportStockNasionalExcel'])->middleware(CheckMenuPermission::class . ':stock-nasional')->name('stock-nasional.export-excel');
    Route::get('/stock-nasional/export-pdf', [DashboardController::class, 'exportStockNasionalPdf'])->middleware(CheckMenuPermission::class . ':stock-nasional')->name('stock-nasional.export-pdf');
    Route::get('/details', [DashboardController::class, 'details'])->name('details');
    Route::get('/export', [DashboardController::class, 'export'])->name('export');
    Route::get('/print', [DashboardController::class, 'print'])->name('print');

    // Total Stock Pages
    Route::get('/total-stock', [DashboardController::class, 'totalStock'])->middleware(CheckMenuPermission::class . ':total-stock')->name('total.stock');
    Route::post('/total-stock/filter', [DashboardController::class, 'filterTotalStock'])->middleware(CheckMenuPermission::class . ':total-stock')->name('total.stock.filter');
    Route::post('/total-stock/export', [DashboardController::class, 'exportTotalStock'])->middleware(CheckMenuPermission::class . ':total-stock')->name('total.stock.export');

    // Rental Pairs
    Route::get('/rental-pairs', [DashboardController::class, 'rentalPairs'])->middleware(CheckMenuPermission::class . ':rental-pairs')->name('rental.pairs');

    // Active Rentals & Reports
    Route::get('/summary', [DashboardController::class, 'summary'])->name('summary');
    Route::get('/help', function () { return view('help'); })->name('help');
    Route::post('/generate', [DashboardController::class, 'upload'])->name('summary.generate');
    Route::get('/active-rentals/by-customer', [DashboardController::class, 'activeRentalsByCustomer'])->name('active-rentals.by-customer');
    Route::get('/active-rentals/by-customer/export', [DashboardController::class, 'exportActiveRentalsByCustomer'])->name('active-rentals.by-customer.export');

    // APIs
    Route::get('/api/suggestions', [DashboardController::class, 'suggestions'])->name('api.suggestions');
    Route::get('/api/repair-history/{lotNumber}', [DashboardController::class, 'repairHistory'])->name('api.repair.history');
    Route::get('/api/traceability/{lotNumber}', [DashboardController::class, 'traceabilityReport'])->name('api.traceability');
    Route::get('/api/location-history', [DashboardController::class, 'apiLocationHistory'])->name('api.location.history');
    Route::get('/api/settings/targets', [SettingsController::class, 'getTargets'])->name('api.settings.targets');

    // LoR SMD Route (Protected by SMD Access Permission)
    Route::get('/lor/smd', [LorController::class, 'indexSmd'])->middleware(CheckMenuPermission::class . ':lor-smd')->name('lor.smd');

    // ET Report Routes under LoR SMD (Protected by ET Report Permission)
    Route::get('/lor/smd/et-report', [LorController::class, 'etReport'])->middleware(CheckMenuPermission::class . ':et-report')->name('lor.et-report');
    Route::get('/lor/smd/et-report/export', [LorController::class, 'exportEtReport'])->middleware(CheckMenuPermission::class . ':et-report')->name('lor.et-report.export');

    // Cadangan Biaya Report Routes under LoR SMD (Protected by Cadangan Biaya Permission)
    Route::get('/lor/smd/cadangan-biaya', [LorController::class, 'cadanganBiaya'])->middleware(CheckMenuPermission::class . ':cadangan-biaya')->name('lor.cadangan-biaya');
    Route::get('/lor/smd/cadangan-biaya/export', [LorController::class, 'exportCadanganBiaya'])->middleware(CheckMenuPermission::class . ':cadangan-biaya')->name('lor.cadangan-biaya.export');

    // List SO Report Routes under LoR SMD (Protected by List SO Permission)
    Route::get('/lor/smd/list-so', [LorListSoController::class, 'index'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so');
    Route::get('/lor/smd/list-so/preview', [LorListSoController::class, 'previewPdf'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.preview');
    Route::post('/lor/smd/list-so/sync', [LorListSoController::class, 'sync'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.sync');
    Route::post('/lor/smd/list-so/print', [LorListSoController::class, 'printBatch'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.print');
    Route::get('/lor/smd/list-so/batch/{id}/download', [LorListSoController::class, 'downloadBatchPdf'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.batch.download');
    Route::get('/lor/smd/list-so/batch/{id}/preview', [LorListSoController::class, 'previewBatch'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.batch.preview');
    Route::post('/lor/smd/list-so/batch/{id}/reset', [LorListSoController::class, 'resetBatch'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.batch.reset');
    Route::post('/lor/smd/list-so/batch/{batchId}/item/{itemId}/reset', [LorListSoController::class, 'resetItem'])->middleware(CheckMenuPermission::class . ':list-so')->name('lor.list-so.batch.item.reset');

    // LoR Routes (Protected by Menu Permission & Secondary Password)
    Route::middleware([CheckMenuPermission::class . ':lor'])->group(function () {
        Route::get('/lor', [LorController::class, 'index'])->name('lor.index');
        Route::get('/lor/export', [LorController::class, 'export'])->name('lor.export');
        Route::get('/lor/full-history', [LorController::class, 'getFullHistory'])->name('lor.full-history');
        Route::post('/lor/auth', [LorController::class, 'authenticate'])->middleware('throttle:lor-auth')->name('lor.auth');
        Route::post('/settings/lor', [LorController::class, 'updatePassword'])->middleware(CheckItAdmin::class)->name('lor.settings.update');
        Route::get('/lor/rental-details', [LorController::class, 'getRentalDetails'])->name('lor.rental-details');
    });

    // CRM Routes (Protected by Menu Permission & Secondary Password)
    Route::middleware([CheckMenuPermission::class . ':crm'])->group(function () {
        Route::get('/crm', [CrmController::class, 'index'])->name('crm.index');
        Route::post('/crm/auth', [CrmController::class, 'authenticate'])->middleware('throttle:crm-auth')->name('crm.auth');
        Route::get('/settings/crm', [CrmController::class, 'settings'])->middleware(CheckItAdmin::class)->name('crm.settings');
        Route::post('/settings/crm', [CrmController::class, 'updatePassword'])->middleware(CheckItAdmin::class)->name('crm.settings.update');
    });

    // Surat Kuasa Routes (Protected by Menu Permission & Secondary Password)
    Route::middleware([CheckMenuPermission::class . ':surat-kuasa'])->group(function () {
        Route::get('/surat-kuasa', [SuratKuasaController::class, 'index'])->name('surat-kuasa.index');
        Route::get('/surat-kuasa/report', [SuratKuasaController::class, 'report'])->name('surat-kuasa.report');
        Route::post('/surat-kuasa/auth', [SuratKuasaController::class, 'authenticate'])->middleware('throttle:surat-kuasa-auth')->name('surat-kuasa.auth');
        Route::post('/surat-kuasa/sync-odoo', [SuratKuasaController::class, 'syncOdooData'])->name('surat-kuasa.sync-odoo');
        Route::post('/surat-kuasa/fast-sync', [SuratKuasaController::class, 'fastSync'])->name('surat-kuasa.fast-sync');
        Route::get('/surat-kuasa/print/{id}', [SuratKuasaController::class, 'print'])->name('surat-kuasa.print');
        Route::get('/surat-kuasa/download-docx/{id}', [SuratKuasaController::class, 'downloadDocx'])->name('surat-kuasa.download-docx');
        Route::get('/surat-kuasa/download-pdf/{id}', [SuratKuasaController::class, 'downloadPdf'])->name('surat-kuasa.download-pdf');
        Route::post('/surat-kuasa/email/{id}', [SuratKuasaController::class, 'sendEmail'])->name('surat-kuasa.send-email');
        Route::post('/surat-kuasa/test-email', [SuratKuasaController::class, 'testEmail'])->name('surat-kuasa.test-email');
        Route::get('/surat-kuasa/export', [SuratKuasaController::class, 'export'])->name('surat-kuasa.export');

        // IT Admin Only: Surat Kuasa password, log deletion, auto-flag reset, and system logs
        Route::middleware([CheckItAdmin::class])->group(function () {
            Route::delete('/surat-kuasa/report/{id}', [SuratKuasaController::class, 'deleteLog'])->name('surat-kuasa.report.delete');
            Route::post('/surat-kuasa/report/clear-all', [SuratKuasaController::class, 'clearAllLogs'])->name('surat-kuasa.report.clear-all');
            Route::post('/settings/surat-kuasa-password', [SuratKuasaController::class, 'updatePassword'])->name('surat-kuasa.settings.update');
            Route::post('/surat-kuasa/reset-auto-flag/{id}', [SuratKuasaController::class, 'resetAutoFlag'])->name('surat-kuasa.reset-auto-flag');
            Route::get('/surat-kuasa/logs', [SuratKuasaController::class, 'systemLogs'])->name('surat-kuasa.logs');
            Route::delete('/surat-kuasa/logs/clear', [SuratKuasaController::class, 'clearSystemLogs'])->name('surat-kuasa.logs.clear');
            Route::delete('/surat-kuasa/logs/{id}', [SuratKuasaController::class, 'deleteSystemLog'])->name('surat-kuasa.logs.delete');
        });
    });

    // Disposal Fleet Lifecycle Module Routes (Protected by permission and secondary auth)
    Route::middleware([CheckMenuPermission::class . ':disposal'])->group(function () {
        Route::get('/disposal', [DisposalController::class, 'index'])->name('disposal.index');
        Route::post('/disposal/auth', [DisposalController::class, 'authenticate'])->middleware('throttle:disposal-auth')->name('disposal.auth');
        Route::get('/disposal/export', [DisposalController::class, 'export'])->name('disposal.export');
        Route::post('/disposal/sync', [DisposalController::class, 'sync'])->name('disposal.sync');
        Route::post('/settings/disposal-password', [DisposalController::class, 'updatePassword'])->middleware(CheckItAdmin::class)->name('disposal.settings.update');
    });

    // Warehouse Module Routes (Strictly permitted via menu_permissions: history-mobil)
    Route::middleware([CheckMenuPermission::class . ':history-mobil'])->group(function () {
        Route::get('/warehouse/history-mobil', [WarehouseHistoryController::class, 'index'])->name('warehouse.history-mobil');
        Route::get('/warehouse/history-mobil/suggest', [WarehouseHistoryController::class, 'suggest'])->name('warehouse.history-mobil.suggest');
    });

    // Accounting Report Module Routes (Protected by two-tier permissions)
    Route::middleware([CheckMenuPermission::class . ':accounting-report'])->group(function () {
        Route::middleware([CheckMenuPermission::class . ':summary-rented-vehicle'])->group(function () {
            Route::get('/accounting/summary-rented-vehicle', [AccountingController::class, 'summaryRentedVehicle'])->name('accounting.summary-rented-vehicle');
            Route::post('/accounting/summary-rented-vehicle/sync', [AccountingController::class, 'triggerSync'])->name('accounting.summary-rented-vehicle.sync');
            Route::get('/accounting/summary-rented-vehicle/sync-progress', [AccountingController::class, 'getSyncProgress'])->name('accounting.summary-rented-vehicle.sync-progress');
            Route::get('/accounting/summary-rented-vehicle/export', [AccountingController::class, 'exportSummaryRentedVehicle'])->name('accounting.summary-rented-vehicle.export');
            Route::get('/accounting/summary-rented-vehicle/export-pdf', [AccountingController::class, 'exportSummaryRentedVehiclePdf'])->name('accounting.summary-rented-vehicle.export-pdf');
        });

        Route::middleware([CheckMenuPermission::class . ':uninvoiced-accounting'])->group(function () {
            Route::get('/accounting/uninvoiced', [AccountingController::class, 'uninvoiced'])->name('accounting.uninvoiced');
            Route::post('/accounting/uninvoiced/sync', [AccountingController::class, 'triggerUninvoicedSync'])->name('accounting.uninvoiced.sync');
            Route::get('/accounting/uninvoiced/sync-progress', [AccountingController::class, 'getUninvoicedSyncProgress'])->name('accounting.uninvoiced.sync-progress');
            Route::get('/accounting/uninvoiced/export', [AccountingController::class, 'exportUninvoiced'])->name('accounting.uninvoiced.export');
            Route::get('/accounting/uninvoiced/export-pdf', [AccountingController::class, 'exportUninvoicedPdf'])->name('accounting.uninvoiced.export-pdf');
        });
    });

    // IT Admin Only Routes (Utilities & User Management)
    Route::middleware([CheckItAdmin::class])->group(function () {
        // User & Branch Management
        Route::get('/settings/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/settings/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/settings/users/{id}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/settings/users/{id}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::post('/hq/branch/switch', [UserController::class, 'setHqBranch'])->name('hq.branch.switch');

        // Import & Odoo Utilities
        Route::get('/import', [ImportController::class, 'index'])->name('import');
        Route::post('/import/excel', [ImportController::class, 'uploadExcel'])->name('import.excel');
        Route::post('/import/odoo/config', [ImportController::class, 'saveOdooConfig'])->name('import.odoo.config');
        Route::post('/import/odoo/test', [ImportController::class, 'testOdooConnection'])->name('import.odoo.test');
        Route::post('/import/odoo/sync', [ImportController::class, 'syncOdoo'])->name('import.odoo.sync');
        Route::get('/import/odoo/schedule', [ImportController::class, 'getSchedule'])->name('import.odoo.schedule.get');
        Route::post('/import/odoo/schedule', [ImportController::class, 'saveSchedule'])->name('import.odoo.schedule.save');
        Route::get('/import/history', [ImportController::class, 'history'])->name('import.history');

        // Settings
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
        Route::post('/settings/targets', [SettingsController::class, 'updateTargets'])->name('settings.targets');
        Route::post('/settings/odoo', [SettingsController::class, 'updateOdoo'])->name('settings.odoo');
        Route::post('/settings/surat-kuasa', [SettingsController::class, 'updateSuratKuasaSettings'])->name('settings.surat-kuasa');
        Route::post('/settings/surat-kuasa-auto', [SettingsController::class, 'updateSuratKuasaAutoSettings'])->name('settings.surat-kuasa-auto');

        // Database Backups (IT Admin Only)
        Route::get('/settings/backups', [BackupController::class, 'index'])->name('backups.index');
        Route::post('/settings/backups/create', [BackupController::class, 'create'])->name('backups.create');
        Route::post('/settings/backups/schedule', [BackupController::class, 'updateSchedule'])->name('backups.schedule');
        Route::get('/settings/backups/download/{filename}', [BackupController::class, 'download'])->name('backups.download');
        Route::delete('/settings/backups/delete/{filename}', [BackupController::class, 'delete'])->name('backups.delete');
        Route::post('/settings/backups/prune', [BackupController::class, 'prune'])->name('backups.prune');

        // Migration / Cutover Control Panel (3-Toggle Freeze & Redirect)
        Route::get('/settings/cutover', [\App\Http\Controllers\CutoverController::class, 'index'])->name('cutover.index');
        Route::post('/settings/cutover/toggle', [\App\Http\Controllers\CutoverController::class, 'toggle'])->name('cutover.toggle');
        Route::post('/settings/cutover/settings', [\App\Http\Controllers\CutoverController::class, 'updateSettings'])->name('cutover.settings');
        Route::get('/settings/cutover/status', [\App\Http\Controllers\CutoverController::class, 'status'])->name('cutover.status');
    });
});

// Local Uncovered Cost routes (only if routes/uncovered_cost.php exists)
if (file_exists(__DIR__ . '/uncovered_cost.php')) {
    require __DIR__ . '/uncovered_cost.php';
}
