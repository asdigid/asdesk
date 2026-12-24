<?php

use App\Http\Controllers\ClientSettingsController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client/settings')->name('client.settings.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientSettingsController::class, 'index'])->name('index');
    Route::post('/', [ClientSettingsController::class, 'update'])->middleware('throttle:10,1')->name('update');
    Route::get('/verify', [ClientSettingsController::class, 'challenge'])->name('challenge');
    Route::post('/verify', [ClientSettingsController::class, 'verify'])->middleware('throttle:5,1')->name('verify');
});

Route::prefix('client/support')->name('client.support.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [\App\Http\Controllers\SupportTicketController::class, 'index'])->name('index');
    Route::get('/{ticket}', [\App\Http\Controllers\SupportTicketController::class, 'index'])->whereNumber('ticket')->name('show');
    Route::post('/', [\App\Http\Controllers\SupportTicketController::class, 'store'])->middleware('throttle:10,1')->name('store');
    Route::post('/{ticket}', [\App\Http\Controllers\SupportTicketController::class, 'update'])->whereNumber('ticket')->middleware('throttle:10,1')->name('update');
});
