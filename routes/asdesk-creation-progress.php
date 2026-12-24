<?php

use App\Http\Controllers\AccountDialogController;
use App\Http\Controllers\CreationProgressController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/setup-progress')->name('admin.setup-progress.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('account-operation/{account_operation}', [AccountDialogController::class, 'setupProgress'])->whereNumber('account_operation')->name('account-operation');
    Route::get('account/{hosting_account}', [CreationProgressController::class, 'account'])->whereNumber('hosting_account')->name('account');
    Route::get('domain/{hosting_domain}', [CreationProgressController::class, 'domain'])->whereNumber('hosting_domain')->name('domain');
    Route::get('sql/{sql_operation}', [CreationProgressController::class, 'sql'])->whereNumber('sql_operation')->name('sql');
});
