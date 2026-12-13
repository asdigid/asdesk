<?php

use App\Http\Controllers\DomainActionProgressController;
use App\Http\Controllers\SqlBatchProgressController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('admin/setup-progress/domain-operation/{domain_operation}', [DomainActionProgressController::class, 'show'])
    ->whereNumber('domain_operation')->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.setup-progress.domain-operation');
Route::get('admin/setup-progress/sql-bulk/{batch}', [SqlBatchProgressController::class, 'show'])
    ->whereNumber('batch')->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.setup-progress.sql-bulk');
