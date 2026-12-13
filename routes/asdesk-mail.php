<?php

use App\Http\Controllers\MailManagerController;
use App\Http\Controllers\MailingListController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/email')->name('admin.email.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('/', [MailManagerController::class, 'index'])->name('index');
    Route::post('mailing-lists', [MailingListController::class, 'store'])->middleware('throttle:10,1')->name('mailing-lists.store');
    Route::get('export', [MailManagerController::class, 'export'])->middleware('throttle:10,1')->name('export');
    Route::post('operations', [MailManagerController::class, 'store'])->middleware('throttle:10,1')->name('operations.store');
    Route::get('operations/{mail_operation}', [MailManagerController::class, 'operation'])->whereNumber('mail_operation')->name('operations.show');
    Route::get('operations/{mail_operation}/progress', [MailManagerController::class, 'progress'])->whereNumber('mail_operation')->name('operations.progress');
});
