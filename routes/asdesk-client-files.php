<?php

use App\Http\Controllers\ClientFileManagerController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client/files/manager')->name('client.files.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientFileManagerController::class, 'index'])->name('index');
    Route::post('actions', [ClientFileManagerController::class, 'operate'])->middleware('throttle:180,1,client-file-actions')->name('operate');
});

Route::prefix('client/file-manager')->name('client.files.legacy.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientFileManagerController::class, 'index'])->name('index');
    Route::post('actions', [ClientFileManagerController::class, 'operate'])->middleware('throttle:180,1,client-file-actions')->name('operate');
});
