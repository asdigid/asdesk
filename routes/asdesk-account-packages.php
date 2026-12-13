<?php

use App\Http\Controllers\AccountLimitsController;
use App\Http\Controllers\HostingFeatureSetController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::resource('hosting-feature-sets', HostingFeatureSetController::class)->except('show');
    Route::get('account-limits', AccountLimitsController::class)->name('account-limits.index');
});
