<?php

use App\Http\Controllers\Api\V1\IsoRecordController;
use App\Http\Middleware\Api\V1\AuthenticateWithSanctum;
use App\Http\Middleware\Api\V1\EnsureAccountIsUsable;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

Route::prefix('v1')
    ->withoutMiddleware(\App\Http\Middleware\Api\CheckApiKey::class)
    ->middleware([
        'throttle:60,1',
        AuthenticateWithSanctum::class,
        EnsureAccountIsUsable::class,
        CheckForAnyAbility::class . ':iso:write',
    ])
    ->group(function () {
        Route::post('records', [IsoRecordController::class, 'store'])->name('api.v1.records.store');
        Route::patch('records/{record}', [IsoRecordController::class, 'update'])->whereNumber('record')->name('api.v1.records.update');
    });
