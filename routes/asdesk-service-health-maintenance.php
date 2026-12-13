<?php

use App\Http\Controllers\ServiceHealthMaintenanceController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::post('/admin/service-health/maintenance', [ServiceHealthMaintenanceController::class, 'store'])
        ->name('admin.service-health.maintenance.store');
    Route::delete('/admin/service-health/maintenance/{window}', [ServiceHealthMaintenanceController::class, 'destroy'])
        ->where('window', '[a-f0-9]{32}')->name('admin.service-health.maintenance.destroy');
});
