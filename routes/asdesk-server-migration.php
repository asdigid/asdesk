<?php

use App\Http\Controllers\AsdigServerMigrationController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('admin/server-migration/asdig', [AsdigServerMigrationController::class, 'redirectLegacy'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])
    ->name('admin.asdig-server-migration.legacy');

Route::prefix('admin/migration/asdesk')->name('admin.asdig-server-migration.')
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
        Route::get('/', [AsdigServerMigrationController::class, 'index'])->name('index');
        Route::post('connect', [AsdigServerMigrationController::class, 'connect'])
            ->middleware('throttle:3,1,asdig-server-migration-connect:')->name('connect');
        Route::get('connections/{connection}/history', [AsdigServerMigrationController::class, 'connectionHistory'])
            ->whereNumber('connection')->name('connections.history');
        Route::delete('connections/{connection}', [AsdigServerMigrationController::class, 'deleteConnection'])
            ->whereNumber('connection')->name('connections.destroy');
        Route::post('preflight-accounts', [AsdigServerMigrationController::class, 'preflightAccounts'])
            ->middleware('throttle:5,1,asdig-server-migration-preflight:')->name('preflight-accounts');
        Route::post('package-mappings', [AsdigServerMigrationController::class, 'savePackageMappings'])
            ->middleware('throttle:5,1,asdig-server-migration-mappings:')->name('package-mappings');
        Route::post('start', [AsdigServerMigrationController::class, 'start'])
            ->middleware('throttle:2,1,asdig-server-migration-start:')->name('start');
        Route::get('jobs/{job}', [AsdigServerMigrationController::class, 'migrationStatus'])
            ->where('job', '[a-f0-9]{32}')->name('jobs.status');
        Route::post('preflight', [AsdigServerMigrationController::class, 'preflight'])
            ->middleware('throttle:5,1,asdig-server-migration:')->name('preflight');
        Route::post('stage', [AsdigServerMigrationController::class, 'stage'])
            ->middleware('throttle:5,1,asdig-server-migration:')->name('stage');
        Route::post('backups/{backup}/complete-account', [AsdigServerMigrationController::class, 'completeAccount'])
            ->whereNumber('backup')->middleware('throttle:10,1,asdig-server-migration-complete:')->name('backups.complete-account');
    });
