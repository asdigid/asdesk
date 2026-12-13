<?php

use App\Http\Controllers\DomainController;
use App\Http\Controllers\DomainOperationController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('domains/directory-cleanup',[\App\Http\Controllers\DirectoryCleanupController::class,'index'])->name('directory-cleanup.index');
    Route::post('domains/directory-cleanup',[\App\Http\Controllers\DirectoryCleanupController::class,'store'])->middleware('throttle:5,1')->name('directory-cleanup.store');
    Route::get('directory-cleanup/{operation}',[\App\Http\Controllers\DirectoryCleanupController::class,'progress'])->whereNumber('operation')->middleware('throttle:60,1')->name('directory-cleanup.progress');
    Route::get('domains', [DomainController::class, 'index'])->name('domains.index');
    Route::post('domains/bulk/preview', [DomainOperationController::class, 'preview'])->middleware('throttle:10,1')->name('domains.bulk-preview');
    Route::post('domains/bulk', [DomainOperationController::class, 'bulk'])->middleware('throttle:5,1')->name('domains.bulk');
    Route::get('domains/details/{kind}/{id}', [DomainOperationController::class, 'dialog'])->where('kind', 'primary|site')->whereNumber('id')->name('domains.dialog');
    Route::post('domains/{hosting_domain}/operations', [DomainOperationController::class, 'store'])->whereNumber('hosting_domain')->middleware('throttle:10,1')->name('domains.operations');
    Route::get('domain-operations/{domain_operation}/progress', [DomainOperationController::class, 'progress'])->whereNumber('domain_operation')->name('domain-operations.progress');
    Route::get('domain-operations/{domain_operation}', [DomainOperationController::class, 'show'])->whereNumber('domain_operation')->name('domain-operations.show');
    Route::get('domains/create', [DomainController::class, 'create'])->name('domains.create');
    Route::post('domains', [DomainController::class, 'store'])->middleware('throttle:5,1')->name('domains.store');
    Route::get('domains/{hosting_domain}', [DomainController::class, 'show'])->whereNumber('hosting_domain')->name('domains.show');
    Route::get('domains/{hosting_domain}/progress', [DomainController::class, 'progress'])->whereNumber('hosting_domain')->name('domains.progress');
});
