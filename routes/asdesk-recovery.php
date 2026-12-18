<?php

use App\Http\Controllers\CwpMigrationController;
use App\Http\Controllers\FileWorkspaceController;
use App\Http\Controllers\ServerFileAccessController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('file-manager', [FileWorkspaceController::class, 'index'])->name('file-workspace.index');
    Route::get('file-manager/server-access', [ServerFileAccessController::class, 'challenge'])->block(35, 10)->name('file-workspace.server-access');
    Route::post('file-manager/server-access', [ServerFileAccessController::class, 'verify'])->middleware('throttle:15,1,server-file-mfa:')->block(35, 10)->name('file-workspace.server-verify');
    Route::post('file-manager/server-lock', [ServerFileAccessController::class, 'lock'])->block(35, 10)->name('file-workspace.server-lock');
    Route::get('file-manager/explorer', [FileWorkspaceController::class, 'explorer'])->block(35, 10)->name('file-workspace.explorer');
    Route::post('file-manager/actions', [FileWorkspaceController::class, 'operate'])->middleware('throttle:60,1,file-workspace:')->block(35, 10)->name('file-workspace.operate');
    Route::view('backup-recovery', 'account-recovery', ['mode' => 'native'])->name('account-recovery.index');
    Route::view('migration', 'migration-workspace')->name('migration.index');
    Route::get('migration/cwp', [CwpMigrationController::class, 'index'])->name('migration.cwp');
    Route::view('migration/cwp/guide', 'account-recovery', ['mode' => 'cwp'])->name('migration.cwp.guide');
});
