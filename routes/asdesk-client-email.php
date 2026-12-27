<?php

use App\Http\Controllers\ClientEmailController;
use App\Http\Controllers\ClientMailFollowUpController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client/email')->name('client.email.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientEmailController::class, 'index'])->middleware('throttle:90,1,client-mail-list')->name('index');
    Route::get('account', [ClientEmailController::class, 'index'])->defaults('section', 'accounts')->middleware('throttle:90,1,client-mail-list')->name('account');
    Route::get('protection', [ClientEmailController::class, 'index'])->defaults('section', 'protection')->middleware('throttle:90,1,client-mail-list')->name('protection');
    Route::get('activities', [ClientEmailController::class, 'index'])->defaults('section', 'activity')->middleware('throttle:90,1,client-mail-list')->name('activities');
    Route::get('export', [ClientEmailController::class, 'export'])->middleware('throttle:10,1,client-mail-export')->name('export');
    Route::post('operations', [ClientEmailController::class, 'store'])->middleware('throttle:10,1,client-mail-operation')->name('store');
    Route::post('refresh', [ClientEmailController::class, 'refresh'])->middleware('throttle:2,1,client-mail-refresh')->name('refresh');
    Route::get('operations/{id}', [ClientEmailController::class, 'progress'])->whereNumber('id')->middleware('throttle:60,1,client-mail-progress')->name('progress');
    Route::get('follow-ups', [ClientMailFollowUpController::class, 'index'])->middleware('throttle:90,1,client-mail-follow-ups')->name('follow-ups.index');
    Route::post('follow-ups', [ClientMailFollowUpController::class, 'store'])->middleware('throttle:10,1,client-mail-follow-up-create')->name('follow-ups.store');
    Route::post('follow-ups/{id}', [ClientMailFollowUpController::class, 'update'])->whereNumber('id')->middleware('throttle:10,1,client-mail-follow-up-update')->name('follow-ups.update');
});
