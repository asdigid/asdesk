<?php

use App\Http\Controllers\ScriptInstallerController;
use App\Http\Middleware\RespectPanelMaintenance;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/scripts')->name('admin.scripts.')
    ->middleware(['auth', 'auth.session', 'can:accessAdmin,'.User::class])
    ->group(function (): void {
        Route::get('/', [ScriptInstallerController::class, 'index'])->name('index');
        Route::post('/', [ScriptInstallerController::class, 'store'])->middleware('throttle:5,1')->name('store');
        Route::get('/{operation}/progress', [ScriptInstallerController::class, 'progress'])->whereNumber('operation')->middleware('throttle:60,1')->name('progress');
    });

Route::prefix('client/scripts')->name('client.scripts.')
    ->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])
    ->group(function (): void {
        Route::get('/', [ScriptInstallerController::class, 'index'])->name('index');
        Route::post('/', [ScriptInstallerController::class, 'store'])->middleware('throttle:5,1')->name('store');
        Route::get('/{operation}/progress', [ScriptInstallerController::class, 'progress'])->whereNumber('operation')->middleware('throttle:60,1')->name('progress');
    });
