<?php

use App\Http\Controllers\ClientManagementController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client/management')->name('client.management.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('operations/{id}', [ClientManagementController::class, 'progress'])->whereNumber('id')->name('progress');
    Route::get('backups/{id}/download', [ClientManagementController::class, 'download'])->whereNumber('id')->name('download');
    Route::get('{page}', [ClientManagementController::class, 'index'])->whereIn('page', ['disk', 'sftp', 'protection', 'backup', 'restore', 'cron', 'ssh-keys', 'shell'])->name('index');
    Route::get('{page}/data', [ClientManagementController::class, 'read'])->whereIn('page', ['disk', 'sftp', 'protection', 'backup', 'restore', 'cron', 'ssh-keys', 'shell'])->middleware('throttle:30,1')->name('read');
    Route::post('{page}', [ClientManagementController::class, 'store'])->whereIn('page', ['sftp', 'protection', 'backup', 'restore', 'cron', 'ssh-keys'])->middleware('throttle:12,1')->name('store');
});
