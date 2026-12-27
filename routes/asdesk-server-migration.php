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
        Route::post('preflight', [AsdigServerMigrationController::class, 'preflight'])
            ->middleware('throttle:5,1,asdig-server-migration:')->name('preflight');
        Route::post('stage', [AsdigServerMigrationController::class, 'stage'])
            ->middleware('throttle:5,1,asdig-server-migration:')->name('stage');
    });
