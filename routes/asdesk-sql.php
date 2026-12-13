<?php

use App\Http\Controllers\MongoDbManagerController;
use App\Http\Controllers\SqlManagerController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/sql')->name('admin.sql.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('databases', [SqlManagerController::class, 'index'])->name('index');
    Route::post('mongodb', [MongoDbManagerController::class, 'store'])->middleware('throttle:120,1,mongodb')->name('mongodb.store');
    Route::post('postgresql', [SqlManagerController::class, 'storePostgresql'])->middleware('throttle:5,1')->name('postgresql.store');
    Route::post('postgresql/schema-preview', [SqlManagerController::class, 'storePostgresql'])
        ->middleware('throttle:60,1,postgresql-schema-preview')->name('postgresql.schema-preview');
    Route::post('postgresql/bulk-delete', [SqlManagerController::class, 'storePostgresql'])
        ->middleware('throttle:240,1,postgresql-bulk')->name('postgresql.bulk-delete');
    Route::get('export', [SqlManagerController::class, 'export'])->middleware('throttle:10,1')->name('export');
    Route::post('bulk/preview', [SqlManagerController::class, 'preview'])->middleware('throttle:10,1')->name('bulk.preview');
    Route::post('bulk', [SqlManagerController::class, 'bulk'])->middleware('throttle:5,1')->name('bulk');
    Route::get('bulk/progress', [SqlManagerController::class, 'bulkProgress'])->name('bulk.progress');
    Route::post('operations', [SqlManagerController::class, 'store'])->middleware('throttle:10,1')->name('operations.store');
    Route::get('operations/{sql_operation}', [SqlManagerController::class, 'operation'])->whereNumber('sql_operation')->name('operations.show');
    Route::get('operations/{sql_operation}/progress', [SqlManagerController::class, 'progress'])->whereNumber('sql_operation')->name('operations.progress');
});

require __DIR__.'/asdesk-database-restore.php';
