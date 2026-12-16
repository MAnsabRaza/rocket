<?php

use App\Http\Controllers\FlinkISO\Admin\Catalog\CatalogExchangeController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\ClauseController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\EditionController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\FieldController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\FieldGroupController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\LookupController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\ModuleController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\StandardController;
use App\Http\Controllers\FlinkISO\Admin\Catalog\ValidationRuleController;
use App\Http\Controllers\FlinkISO\RecordController;
use App\Http\Controllers\FlinkISO\ReportController;
use App\Http\Controllers\IsoCatalog\MigrationController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/flinkiso/catalog')
    ->middleware(['auth', 'can:admin_iso_catalog_list'])
    ->as('admin.flinkiso.catalog.')
    ->group(function () {
        Route::get('export/{entity}', [CatalogExchangeController::class, 'export'])->name('export');
        Route::post('import/{entity}', [CatalogExchangeController::class, 'import'])->name('import');

        Route::post('standards/{standard}/publish', [StandardController::class, 'publish'])->name('standards.publish');
        Route::resource('standards', StandardController::class)->parameters(['standards' => 'standard']);
        Route::resource('editions', EditionController::class)->parameters(['editions' => 'edition']);
        Route::resource('clauses', ClauseController::class)->parameters(['clauses' => 'clause']);
        Route::resource('modules', ModuleController::class)->parameters(['modules' => 'module']);
        Route::resource('field-groups', FieldGroupController::class)->parameters(['field-groups' => 'field_group']);
        Route::resource('fields', FieldController::class)->parameters(['fields' => 'field']);
        Route::resource('lookups', LookupController::class)->parameters(['lookups' => 'lookup']);
        Route::resource('validation-rules', ValidationRuleController::class)->parameters(['validation-rules' => 'validation_rule']);

        // Nested list shortcuts retain the parent scope while CRUD resources remain addressable directly.
        Route::get('standards/{standard}/editions', [EditionController::class, 'index'])->name('nested.editions.index');
        Route::get('editions/{edition}/clauses', [ClauseController::class, 'index'])->name('nested.clauses.index');
        Route::get('modules/{module}/field-groups', [FieldGroupController::class, 'index'])->name('nested.field-groups.index');

        Route::get('clauses/{clause}/equivalences', [ClauseController::class, 'equivalences'])->name('clauses.equivalences');
        Route::put('clauses/{clause}/equivalences', [ClauseController::class, 'syncEquivalences'])->name('clauses.equivalences.sync');
        Route::get('fields/{field}/dependencies', [FieldController::class, 'dependencies'])->name('fields.dependencies');
        Route::post('fields/{field}/dependencies', [FieldController::class, 'storeDependency'])->name('fields.dependencies.store');
        Route::delete('fields/{field}/dependencies/{dependency}', [FieldController::class, 'destroyDependency'])->name('fields.dependencies.destroy');

        Route::get('lookups/{lookup}/values', [LookupController::class, 'values'])->name('lookups.values.index');
        Route::post('lookups/{lookup}/values', [LookupController::class, 'storeValue'])->name('lookups.values.store');
        Route::put('lookups/{lookup}/values/{value}', [LookupController::class, 'updateValue'])->name('lookups.values.update');
        Route::delete('lookups/{lookup}/values/{value}', [LookupController::class, 'destroyValue'])->name('lookups.values.destroy');
    });

Route::prefix('admin/flinkiso/records')->middleware(['auth', \App\Http\Middleware\AdminLocale::class])->as('flinkiso.records.')->group(function () {
    Route::get('/', [RecordController::class, 'index'])->middleware('can:admin_iso_records_list')->name('index');
    Route::get('/create', [RecordController::class, 'create'])->middleware('can:admin_iso_records_manage')->name('create');
    Route::post('/', [RecordController::class, 'store'])->middleware('can:admin_iso_records_manage')->name('store');
    Route::get('/{record}', [RecordController::class, 'show'])->middleware('can:admin_iso_records_list')->name('show');
    Route::get('/{record}/edit', [RecordController::class, 'edit'])->middleware('can:admin_iso_records_manage')->name('edit');
    Route::put('/{record}', [RecordController::class, 'update'])->middleware('can:admin_iso_records_manage')->name('update');
    Route::post('/{record}/submit', [RecordController::class, 'submit'])->middleware('can:admin_iso_records_submit')->name('submit');
    Route::post('/{record}/review', [RecordController::class, 'review'])->middleware('can:admin_iso_records_review')->name('review');
    Route::post('/{record}/approve', [RecordController::class, 'approve'])->middleware('can:admin_iso_records_approve')->name('approve');
    Route::post('/{record}/publish', [RecordController::class, 'publish'])->middleware('can:admin_iso_records_publish')->name('publish');
    Route::post('/{record}/archive', [RecordController::class, 'archive'])->middleware('can:admin_iso_records_publish')->name('archive');
    Route::post('/{record}/return', [RecordController::class, 'return'])->name('return');
    Route::get('/{record}/versions', [RecordController::class, 'versionHistory'])->middleware('can:admin_iso_records_list')->name('versions');
    Route::post('/{record}/versions/{version}/rollback', [RecordController::class, 'rollback'])->middleware('can:admin_iso_records_rollback')->name('rollback');
});

Route::prefix('admin/flinkiso/reports')->middleware(['auth','can:admin_iso_records_export'])->as('flinkiso.reports.')->group(function () {
    Route::get('/', [ReportController::class, 'index'])->name('index');
    Route::get('/{report}', [ReportController::class, 'show'])->name('show');
    Route::get('/{report}/export', [ReportController::class, 'export'])->name('export');
});

// M12.6: 8 frozen reports, 3 formats, permission-aware.
Route::prefix('iso-catalog/reports')->middleware(['auth', 'can:admin_iso_records_export'])->as('iso-catalog.reports.')->group(function () {
    Route::get('/', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'index'])->name('index');

    // M14.2: 3 additive reports. Registered before {reportId} so the static
    // segments win. The frozen 8 M12.6 reports keep their own endpoints.
    Route::get('/completeness', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'completeness'])->name('completeness');
    Route::get('/completeness/export/{format}', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'completenessExport'])->name('completeness.export');
    Route::get('/kpi', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'kpiThreshold'])->name('kpi');
    Route::get('/kpi/export/{format}', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'kpiThresholdExport'])->name('kpi.export');
    Route::get('/risk-summary', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'riskSummary'])->name('risk-summary');
    Route::get('/risk-summary/export/{format}', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'riskSummaryExport'])->name('risk-summary.export');

    Route::get('/{reportId}', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'show'])->name('show');
    Route::get('/{reportId}/export/csv', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'exportCsv'])->name('export.csv');
    Route::get('/{reportId}/export/xlsx', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'exportXlsx'])->name('export.xlsx');
    Route::get('/{reportId}/export/pdf', [\App\Http\Controllers\IsoCatalog\ReportController::class, 'exportPdf'])->name('export.pdf');
});

// M14.1: legacy data migration utilities (classification, dry-run, backup, rollback).
// The tools are additive; classification/dry-run/backup never change legacy rows.
Route::prefix('iso-catalog/migration')
    ->middleware(['auth', 'share', 'can:admin_iso_catalog_migrate'])
    ->as('iso-catalog.migration.')
    ->group(function () {
        Route::get('/', [MigrationController::class, 'index'])->name('index');
        Route::post('/dry-run', [MigrationController::class, 'dryRun'])->name('dry-run');
        Route::post('/backup', [MigrationController::class, 'backup'])->name('backup');
        Route::post('/rollback', [MigrationController::class, 'rollback'])->name('rollback');
    });

// M12.8: Catalog Administration CRUD (additive; existing admin/flinkiso/catalog routes untouched).
Route::prefix('iso-catalog/admin')
    ->middleware(['auth', 'share', 'can:admin_iso_catalog_list'])
    ->as('iso-catalog.admin.')
    ->group(function () {
        Route::get('exchange', [\App\Http\Controllers\IsoCatalog\Admin\CatalogExchangeController::class, 'index'])->name('exchange.index');
        Route::get('export', [\App\Http\Controllers\IsoCatalog\Admin\CatalogExchangeController::class, 'export'])->name('export');
        Route::post('import', [\App\Http\Controllers\IsoCatalog\Admin\CatalogExchangeController::class, 'import'])->name('import');

        Route::post('versions/{version}/publish', [\App\Http\Controllers\IsoCatalog\Admin\CatalogVersionController::class, 'publish'])->name('versions.publish');
        Route::post('versions/{version}/retire', [\App\Http\Controllers\IsoCatalog\Admin\CatalogVersionController::class, 'retire'])->name('versions.retire');
        Route::post('versions/{version}/comments', [\App\Http\Controllers\IsoCatalog\Admin\CatalogVersionController::class, 'comment'])->name('versions.comments.store');
        Route::post('versions/{version}/return', [\App\Http\Controllers\IsoCatalog\Admin\CatalogVersionController::class, 'returnToAdmin'])->name('versions.return');
        Route::resource('versions', \App\Http\Controllers\IsoCatalog\Admin\CatalogVersionController::class)
            ->only(['index', 'create', 'store', 'show'])->parameters(['versions' => 'version']);

        Route::resource('standards', \App\Http\Controllers\IsoCatalog\Admin\StandardController::class)->parameters(['standards' => 'standard']);
        Route::resource('editions', \App\Http\Controllers\IsoCatalog\Admin\EditionController::class)->parameters(['editions' => 'edition']);
        Route::resource('clauses', \App\Http\Controllers\IsoCatalog\Admin\ClauseController::class)->parameters(['clauses' => 'clause']);
        Route::resource('modules', \App\Http\Controllers\IsoCatalog\Admin\ModuleController::class)->parameters(['modules' => 'module']);
        Route::resource('field-groups', \App\Http\Controllers\IsoCatalog\Admin\FieldGroupController::class)->parameters(['field-groups' => 'field_group']);
        Route::resource('fields', \App\Http\Controllers\IsoCatalog\Admin\FieldController::class)->parameters(['fields' => 'field']);
        Route::resource('validation-rules', \App\Http\Controllers\IsoCatalog\Admin\ValidationRuleController::class)->parameters(['validation-rules' => 'validation_rule']);
        Route::resource('dependencies', \App\Http\Controllers\IsoCatalog\Admin\DependencyController::class)->parameters(['dependencies' => 'dependency']);

        Route::resource('lookup-sets', \App\Http\Controllers\IsoCatalog\Admin\LookupSetController::class)->parameters(['lookup-sets' => 'lookup_set']);
        Route::post('lookup-sets/{lookup_set}/values', [\App\Http\Controllers\IsoCatalog\Admin\LookupSetController::class, 'storeValue'])->name('lookup-sets.values.store');
        Route::put('lookup-sets/{lookup_set}/values/{value}', [\App\Http\Controllers\IsoCatalog\Admin\LookupSetController::class, 'updateValue'])->name('lookup-sets.values.update');
        Route::delete('lookup-sets/{lookup_set}/values/{value}', [\App\Http\Controllers\IsoCatalog\Admin\LookupSetController::class, 'destroyValue'])->name('lookup-sets.values.destroy');
    });
