<?php

use App\Http\Controllers\ClientFileToolsController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client/file-tools')->name('client.file-tools.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('{page}', [ClientFileToolsController::class, 'index'])->whereIn('page', ['lock', 'scan', 'ftp', 'logs', 'repair'])->name('index');
    Route::get('{page}/data', [ClientFileToolsController::class, 'data'])->whereIn('page', ['lock', 'scan', 'ftp', 'logs', 'repair'])->middleware('throttle:60,1')->name('data');
    Route::post('{page}/data', [ClientFileToolsController::class, 'data'])->whereIn('page', ['lock', 'scan', 'ftp', 'logs', 'repair'])->middleware('throttle:12,1')->name('store');
});

Route::prefix('client')->name('client.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    $workspaces = [
        ['path' => 'files/lock', 'name' => 'file-tools.lock', 'page' => 'lock'],
        ['path' => 'files/scan', 'name' => 'file-tools.scan', 'page' => 'scan'],
        ['path' => 'files/ftp', 'name' => 'file-tools.ftp', 'page' => 'ftp'],
        ['path' => 'files/logs', 'name' => 'file-tools.logs', 'page' => 'logs'],
        ['path' => 'files/fix-permission', 'name' => 'file-tools.repair', 'page' => 'repair'],
    ];

    foreach ($workspaces as $workspace) {
        Route::get($workspace['path'], [ClientFileToolsController::class, 'index'])
            ->defaults('page', $workspace['page'])
            ->name($workspace['name'].'.index');
        Route::get($workspace['path'].'/data', [ClientFileToolsController::class, 'data'])
            ->defaults('page', $workspace['page'])
            ->middleware('throttle:60,1')
            ->name($workspace['name'].'.data');
        Route::post($workspace['path'].'/data', [ClientFileToolsController::class, 'data'])
            ->defaults('page', $workspace['page'])
            ->middleware('throttle:12,1')
            ->name($workspace['name'].'.store');
    }
});
