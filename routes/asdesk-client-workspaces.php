<?php

use App\Http\Controllers\ClientManagementController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::prefix('client')->name('client.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    $workspaces = [
        ['path' => 'files/disk-usage', 'name' => 'file-management.disk-usage', 'page' => 'disk'],
        ['path' => 'files/sftp', 'name' => 'file-management.sftp-accounts', 'page' => 'sftp', 'writable' => true],
        ['path' => 'file-management/disk-usage', 'name' => 'file-management.legacy.disk-usage', 'page' => 'disk'],
        ['path' => 'file-management/sftp-accounts', 'name' => 'file-management.legacy.sftp-accounts', 'page' => 'sftp', 'writable' => true],
        ['path' => 'security-center/directory-protection', 'name' => 'security-center.directory-protection', 'page' => 'protection', 'writable' => true],
        ['path' => 'backup-restore', 'name' => 'backup-restore', 'page' => 'backup', 'writable' => true],
        ['path' => 'backup-restore/restore', 'name' => 'backup-restore.restore', 'page' => 'restore', 'writable' => true],
        ['path' => 'backup', 'name' => 'backup', 'page' => 'backup', 'writable' => true],
        ['path' => 'backup/restore', 'name' => 'backup.restore', 'page' => 'restore', 'writable' => true],
        ['path' => 'scheduled-tasks', 'name' => 'scheduled-tasks', 'page' => 'cron', 'writable' => true],
        ['path' => 'security-center/ssh-keys', 'name' => 'security-center.ssh-keys', 'page' => 'ssh-keys', 'writable' => true],
        ['path' => 'security-center/shell-access', 'name' => 'security-center.shell-access', 'page' => 'shell'],
    ];

    foreach ($workspaces as $workspace) {
        Route::get($workspace['path'], [ClientManagementController::class, 'index'])
            ->defaults('page', $workspace['page'])
            ->name($workspace['name'].'.index');
        Route::get($workspace['path'].'/data', [ClientManagementController::class, 'read'])
            ->defaults('page', $workspace['page'])
            ->middleware('throttle:30,1')
            ->name($workspace['name'].'.data');

        if ($workspace['writable'] ?? false) {
            Route::post($workspace['path'], [ClientManagementController::class, 'store'])
                ->defaults('page', $workspace['page'])
                ->middleware('throttle:12,1')
                ->name($workspace['name'].'.store');
        }
    }

    Route::get('backup-restore/operations/{id}', [ClientManagementController::class, 'progress'])
        ->whereNumber('id')->name('backup-restore.progress');
    Route::get('backup-restore/backups/{id}/download', [ClientManagementController::class, 'download'])
        ->whereNumber('id')->name('backup-restore.download');
    Route::get('backup/operations/{id}', [ClientManagementController::class, 'progress'])
        ->whereNumber('id')->name('backup.progress');
    Route::get('backup/backups/{id}/download', [ClientManagementController::class, 'download'])
        ->whereNumber('id')->name('backup.download');
});
