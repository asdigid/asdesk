<?php

use App\Http\Controllers\DatabaseRestoreController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/sql/restore')->name('admin.database-restore.')
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
        Route::get('/', [DatabaseRestoreController::class, 'index'])->name('index');
        Route::post('/', [DatabaseRestoreController::class, 'store'])->middleware('throttle:5,1')->name('store');
        Route::get('{job}', [DatabaseRestoreController::class, 'status'])
            ->where('job', '[a-f0-9]{32}')->middleware('throttle:60,1')->name('status');
    });
