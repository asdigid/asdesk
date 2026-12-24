<?php

use App\Http\Controllers\PanelMaintenanceController;
use App\Http\Controllers\ServerToolsController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('maintenance-mode', [PanelMaintenanceController::class, 'index'])->name('maintenance-mode.index');
    Route::post('maintenance-mode', [PanelMaintenanceController::class, 'store'])->name('maintenance-mode.store');
    foreach (['network-configuration', 'root-crontab', 'user-crontabs', 'database-server', 'dnf-packages', 'reboot-server'] as $page) {
        Route::get($page, [ServerToolsController::class, 'index'])->name($page.'.index');
        Route::post($page, [ServerToolsController::class, 'store'])
            ->middleware('throttle:12,1,server-tools:')->name($page.'.store');
    }
});
