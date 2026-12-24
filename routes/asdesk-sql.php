<?php

use App\Http\Controllers\SqlManagerController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/sql')->name('admin.sql.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('databases', [SqlManagerController::class, 'index'])->name('index');
    Route::get('export', [SqlManagerController::class, 'export'])->middleware('throttle:10,1')->name('export');
    Route::post('bulk/preview', [SqlManagerController::class, 'preview'])->middleware('throttle:10,1')->name('bulk.preview');
    Route::post('bulk', [SqlManagerController::class, 'bulk'])->middleware('throttle:5,1')->name('bulk');
    Route::get('bulk/progress', [SqlManagerController::class, 'bulkProgress'])->name('bulk.progress');
    Route::post('operations', [SqlManagerController::class, 'store'])->middleware('throttle:10,1')->name('operations.store');
    Route::get('operations/{sql_operation}', [SqlManagerController::class, 'operation'])->whereNumber('sql_operation')->name('operations.show');
    Route::get('operations/{sql_operation}/progress', [SqlManagerController::class, 'progress'])->whereNumber('sql_operation')->name('operations.progress');
});

require __DIR__.'/asdesk-database-restore.php';
