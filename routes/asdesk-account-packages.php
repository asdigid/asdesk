<?php

use App\Http\Controllers\AccountLimitsController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('account-limits', AccountLimitsController::class)->name('account-limits.index');
});
