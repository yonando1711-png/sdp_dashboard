<?php

use App\Http\Controllers\UcOdooSyncController;
use App\Http\Controllers\UcRentcarImportController;
use App\Http\Controllers\UcReportController;
use App\Http\Middleware\CheckItAdmin;
use App\Http\Middleware\CheckMenuPermission;
use Illuminate\Support\Facades\Route;

// Unified Uncovered Cost Report (Protected by Menu Permission)
Route::middleware(['auth', CheckMenuPermission::class . ':uncovered-cost'])->group(function () {
    Route::get('/uncovered-cost', [UcReportController::class, 'index'])->name('uc.report.index');
    Route::post('/uncovered-cost/apply-mode', [UcReportController::class, 'applyMode'])->middleware('throttle:30,1')->name('uc.report.apply-mode');
    Route::post('/uncovered-cost/reset-mode', [UcReportController::class, 'resetMode'])->middleware('throttle:30,1')->name('uc.report.reset-mode');
    Route::get('/uncovered-cost/detail-tab', [UcReportController::class, 'detailTabData'])->name('uc.report.detail-tab');
    Route::get('/uncovered-cost/benchmark-261', [UcReportController::class, 'benchmark261'])->middleware('throttle:20,1')->name('uc.report.benchmark261');
    Route::get('/uncovered-cost/benchmark-261/export', [UcReportController::class, 'exportBenchmark261'])->middleware('throttle:20,1')->name('uc.report.benchmark261.export');
    Route::get('/uncovered-cost/unit/{key}', [UcReportController::class, 'unitDetail'])->name('uc.report.unit');
    Route::match(['get', 'post'], '/uncovered-cost/export', [UcReportController::class, 'exportExcel'])->middleware('throttle:20,1')->name('uc.report.export');
    Route::post('/uncovered-cost/parse-nopol-excel', [UcReportController::class, 'parseNopolExcel'])->middleware('throttle:30,1')->name('uc.report.parse-nopol-excel');
});

// Uncovered Cost - IT Admin Utilities (Rentcar Import, Odoo Sync, Benchmark Management)
Route::middleware(['auth', CheckItAdmin::class])->group(function () {
    Route::post('/uncovered-cost/benchmark-261/upload', [UcReportController::class, 'uploadBenchmarkExcel'])->middleware('throttle:10,1')->name('uc.report.benchmark261.upload');
    Route::post('/uncovered-cost/benchmark-261/reset', [UcReportController::class, 'resetBenchmarkExcel'])->middleware('throttle:10,1')->name('uc.report.benchmark261.reset');

    Route::get('/uncovered-cost/import', [UcRentcarImportController::class, 'index'])->name('uc.import.index');
    Route::get('/uncovered-cost/import/batch/{batch}/sheet', [UcRentcarImportController::class, 'sheetData'])->name('uc.import.batch.sheet');
    Route::post('/uncovered-cost/import/preview', [UcRentcarImportController::class, 'preview'])->middleware('throttle:15,1')->name('uc.import.preview');
    Route::post('/uncovered-cost/import/confirm', [UcRentcarImportController::class, 'confirm'])->middleware('throttle:15,1')->name('uc.import.confirm');
    Route::post('/uncovered-cost/import/cancel', [UcRentcarImportController::class, 'cancelPreview'])->name('uc.import.cancel');

    Route::post('/uncovered-cost/import/service-preview', [UcRentcarImportController::class, 'servicePreview'])->middleware('throttle:15,1')->name('uc.import.service.preview');
    Route::post('/uncovered-cost/import/service-confirm', [UcRentcarImportController::class, 'serviceConfirm'])->middleware('throttle:15,1')->name('uc.import.service.confirm');
    Route::post('/uncovered-cost/import/service-cancel', [UcRentcarImportController::class, 'serviceCancel'])->name('uc.import.service.cancel');

    Route::get('/uncovered-cost/sync', [UcOdooSyncController::class, 'index'])->name('uc.sync.index');
    Route::post('/uncovered-cost/sync/trigger', [UcOdooSyncController::class, 'trigger'])->middleware('throttle:10,1')->name('uc.sync.trigger');
    Route::get('/uncovered-cost/sync/progress', [UcOdooSyncController::class, 'progress'])->name('uc.sync.progress');

    // Legacy /odoo-mirror redirect cleanly to unified /uncovered-cost
    Route::redirect('/uncovered-cost/odoo-mirror', '/uncovered-cost');
});
