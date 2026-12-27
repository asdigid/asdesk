<?php

use App\Http\Controllers\AdminApiBillingController;
use App\Http\Controllers\AdminApiMigrationController;
use App\Http\Controllers\AdminApiReadController;
use App\Http\Controllers\ClientApiLoginController;
use App\Http\Controllers\HostingAccountController;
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

    Route::get('packages', [AdminApiReadController::class, 'packages'])
        ->middleware(AuthorizeAdminApiToken::class.':packages:read')->name('packages.index');

    Route::post('accounts', [HostingAccountController::class, 'store'])
        ->middleware(AuthorizeAdminApiToken::class.':accounts:create,idempotent')->name('accounts.store');
    Route::put('accounts/{hostingAccount}/suspension', [AdminApiBillingController::class, 'suspend'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':accounts:suspend,idempotent')->name('accounts.suspension.update');
    Route::delete('accounts/{hostingAccount}/suspension', [AdminApiBillingController::class, 'resume'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':accounts:resume,idempotent')->name('accounts.suspension.destroy');
    Route::put('accounts/{hostingAccount}/package', [AdminApiBillingController::class, 'package'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':accounts:package:update,idempotent')->name('accounts.package.update');
    Route::put('accounts/{hostingAccount}/password', [AdminApiBillingController::class, 'password'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':accounts:password:update,idempotent')->name('accounts.password.update');
    Route::delete('accounts/{hostingAccount}', [AdminApiBillingController::class, 'destroy'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':accounts:delete,idempotent')->name('accounts.destroy');
    Route::get('accounts/{hostingAccount}/usage', [AdminApiBillingController::class, 'usage'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':usage:read')->name('accounts.usage');
    Route::post('accounts/{hostingAccount}/login-links', [ClientApiLoginController::class, 'store'])
        ->whereNumber('hostingAccount')->middleware(AuthorizeAdminApiToken::class.':sessions:create')->name('accounts.login-links.store');

    Route::middleware(AuthorizeAdminApiToken::class.':domains:read')->group(function (): void {
        Route::get('domains', [AdminApiReadController::class, 'domains'])->name('domains.index');
        Route::get('domains/{source}/{id}', [AdminApiReadController::class, 'domain'])
            ->whereIn('source', ['primary', 'site'])->whereNumber('id')->name('domains.show');
    });

    Route::post('migrations/preflights', [AdminApiMigrationController::class, 'preflight'])
        ->middleware(AuthorizeAdminApiToken::class.':migrations:create,idempotent')->name('migrations.preflights.store');
    Route::post('migrations/stages', [AdminApiMigrationController::class, 'stage'])
        ->middleware(AuthorizeAdminApiToken::class.':migrations:create,idempotent')->name('migrations.stages.store');
    Route::get('migrations/{job}', [AdminApiMigrationController::class, 'show'])
        ->where('job', '[a-f0-9]{32}')->middleware(AuthorizeAdminApiToken::class.':migrations:read')->name('migrations.show');

    Route::get('operations/{module}/{id}', [AdminApiReadController::class, 'operation'])
        ->whereIn('module', array_keys(OperationReviewController::MODULES))->whereNumber('id')
        ->middleware(AuthorizeAdminApiToken::class.':operations:read')->name('operations.show');
});
