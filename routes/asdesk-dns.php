<?php

use App\Http\Controllers\DnsIntegrationController;
use App\Http\Controllers\DnsZoneController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/dns')->name('admin.dns.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('zones', [DnsZoneController::class, 'index'])->name('zones.index');
    Route::get('zones/providers', [DnsZoneController::class, 'providers'])->name('zones.providers');
    Route::get('zones/external', [DnsIntegrationController::class, 'external'])->middleware('throttle:30,1')->name('zones.external');
    Route::post('zones/external', [DnsIntegrationController::class, 'publish'])->middleware('throttle:10,1')->name('zones.external.publish');
    Route::post('zones/nameservers/glue', [DnsIntegrationController::class, 'glue'])->middleware('throttle:10,1')->name('zones.nameservers.glue');
    Route::get('zones/advanced', [DnsZoneController::class, 'advanced'])->name('zones.advanced');
    Route::get('zones/cluster', [DnsZoneController::class, 'cluster'])->name('zones.cluster');
    Route::get('zones/secondary', [DnsZoneController::class, 'secondary'])->name('zones.secondary');
    Route::get('zones/nameservers', [DnsZoneController::class, 'nameservers'])->name('zones.nameservers');
    Route::get('zones/configuration', [DnsZoneController::class, 'configuration'])->name('zones.configuration');
    Route::get('zones/create', [DnsZoneController::class, 'create'])->name('zones.create');
    Route::post('zones', [DnsZoneController::class, 'storeZone'])->middleware('throttle:10,1')->name('zones.store');
    Route::get('zones/{dns_zone}', [DnsZoneController::class, 'show'])->whereNumber('dns_zone')->name('zones.show');
    Route::get('zones/{dns_zone}/export', [DnsZoneController::class, 'export'])->whereNumber('dns_zone')->middleware('throttle:10,1')->name('zones.export');
    Route::post('zones/{dns_zone}/records', [DnsZoneController::class, 'store'])->whereNumber('dns_zone')->middleware('throttle:10,1,dns-zone-write:')->name('zones.records');
    Route::get('operations/{dns_operation}', [DnsZoneController::class, 'operation'])->whereNumber('dns_operation')->name('operations.show');
    Route::get('operations/{dns_operation}/restore-preview', [DnsZoneController::class, 'restorePreview'])->whereNumber('dns_operation')->name('operations.restore-preview');
    Route::get('operations/{dns_operation}/progress', [DnsZoneController::class, 'progress'])->whereNumber('dns_operation')->name('operations.progress');
});

Route::get('admin/setup-progress/dns-operation/{dns_operation}', [DnsZoneController::class, 'setupProgress'])->whereNumber('dns_operation')->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.setup-progress.dns-operation');
