<?php

use App\Http\Controllers\ClientEmailController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client/email')->name('client.email.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientEmailController::class, 'index'])->middleware('throttle:90,1,client-mail-list')->name('index');
    Route::get('export', [ClientEmailController::class, 'export'])->middleware('throttle:10,1,client-mail-export')->name('export');
    Route::post('operations', [ClientEmailController::class, 'store'])->middleware('throttle:10,1,client-mail-operation')->name('store');
    Route::post('refresh', [ClientEmailController::class, 'refresh'])->middleware('throttle:2,1,client-mail-refresh')->name('refresh');
    Route::post('mailing-lists', [ClientEmailController::class, 'lists'])->middleware('throttle:10,1,client-mailing-list')->name('lists');
    Route::get('operations/{id}', [ClientEmailController::class, 'progress'])->whereNumber('id')->middleware('throttle:60,1,client-mail-progress')->name('progress');
});
