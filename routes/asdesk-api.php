<?php

use App\Http\Controllers\AdminApiReadController;
use App\Http\Controllers\OperationReviewController;
use App\Http\Controllers\PanelFeatureSettingsController;
use App\Http\Middleware\AuthorizeAdminApiToken;
use App\PanelFeatureSettings;
use Illuminate\Support\Facades\Route;

Route::get('internal/webmail/{provider}', [PanelFeatureSettingsController::class, 'authorizeWebmail'])
    ->whereIn('provider', array_keys(PanelFeatureSettings::WEBMAIL));

Route::prefix('v1')->name('asdig-api.v1.')->middleware('throttle:60,1,asdig-admin-api')->group(function (): void {
    Route::middleware(AuthorizeAdminApiToken::class.':accounts:read')->group(function (): void {
        Route::get('accounts', [AdminApiReadController::class, 'accounts'])->name('accounts.index');
        Route::get('accounts/{id}', [AdminApiReadController::class, 'account'])->whereNumber('id')->name('accounts.show');
    });

    Route::middleware(AuthorizeAdminApiToken::class.':domains:read')->group(function (): void {
        Route::get('domains', [AdminApiReadController::class, 'domains'])->name('domains.index');
        Route::get('domains/{source}/{id}', [AdminApiReadController::class, 'domain'])
            ->whereIn('source', ['primary', 'site'])->whereNumber('id')->name('domains.show');
    });

    Route::get('operations/{module}/{id}', [AdminApiReadController::class, 'operation'])
        ->whereIn('module', array_keys(OperationReviewController::MODULES))->whereNumber('id')
        ->middleware(AuthorizeAdminApiToken::class.':operations:read')->name('operations.show');
});
