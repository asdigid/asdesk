<?php

use App\Http\Controllers\SftpAccountController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('sftp-accounts', [SftpAccountController::class, 'index'])->name('sftp-accounts.index');
    Route::post('sftp-accounts', [SftpAccountController::class, 'store'])
        ->middleware('throttle:20,1,sftp-accounts:')->name('sftp-accounts.store');
});
