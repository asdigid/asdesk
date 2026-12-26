<?php

use App\Http\Controllers\AdminSessionController;
use App\Http\Controllers\ClientCustomSslController;
use App\Http\Controllers\ClientDnsController;
use App\Http\Controllers\ClientDnsEditorController;
use App\Http\Controllers\ClientDomainsController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\ClientSslInventoryController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client')->name('client.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientPortalController::class, 'index'])->name('dashboard');
    Route::get('menu', [ClientPortalController::class, 'index'])->name('menu');
    Route::post('logout', [AdminSessionController::class, 'destroy'])->name('logout');
    Route::post('dns-zones', [ClientDnsController::class, 'store'])->middleware('throttle:5,1')->name('dns-zones.store');
    Route::post('dns-zones/{zone}/records', [ClientDnsEditorController::class, 'store'])->whereNumber('zone')->middleware('throttle:10,1')->name('dns-editor.store');
    Route::get('dns-operations/{operation}', [ClientDnsEditorController::class, 'progress'])->whereNumber('operation')->middleware('throttle:60,1')->name('dns-editor.progress');
    Route::post('custom-ssl', [ClientCustomSslController::class, 'store'])->middleware('throttle:5,1')->name('custom-ssl.store');
    Route::get('custom-ssl/{operation}', [ClientCustomSslController::class, 'progress'])->whereNumber('operation')->middleware('throttle:60,1')->name('custom-ssl.progress');
    Route::post('ssl-inventory', [ClientSslInventoryController::class, 'store'])->middleware('throttle:1,1')->name('ssl-inventory.store');
    Route::get('ssl-inventory/{operation}', [ClientSslInventoryController::class, 'progress'])->whereNumber('operation')->middleware('throttle:60,1')->name('ssl-inventory.progress');
    Route::get('domains', [ClientDomainsController::class, 'index'])->name('domains.index');
    Route::post('domains', [ClientDomainsController::class, 'store'])->middleware('throttle:5,1,client-domains-create')->name('domains.store');
    Route::get('domains/details/{kind}/{id}', [ClientDomainsController::class, 'detail'])->where('kind', 'primary|site')->whereNumber('id')->name('domains.detail');
    Route::post('domains/{id}/operations', [ClientDomainsController::class, 'operate'])->whereNumber('id')->middleware('throttle:10,1,client-domain-operation')->name('domains.operate');
    Route::get('domains/{id}/setup', [ClientDomainsController::class, 'setup'])->whereNumber('id')->middleware('throttle:60,1,client-domain-setup')->name('domains.setup');
    Route::get('domain-operations/{id}/progress', [ClientDomainsController::class, 'operationProgress'])->whereNumber('id')->middleware('throttle:60,1,client-domain-progress')->name('domains.operation-progress');
});
