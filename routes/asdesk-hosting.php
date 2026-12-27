<?php

use App\Http\Controllers\AccountBackupController;
use App\Http\Controllers\AccountDialogController;
use App\Http\Controllers\AccountOperationController;
use App\Http\Controllers\AccountToolsController;
use App\Http\Controllers\BackupConfigurationController;
use App\Http\Controllers\BackupDeletionController;
use App\Http\Controllers\BackupRestoreController;
use App\Http\Controllers\ClientApiLoginController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\HostingAccountController;
use App\Http\Controllers\HostingPackageController;
use App\Http\Controllers\NativeRecoveryController;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')
    ->middleware(['auth', 'can:accessAdmin,'.User::class])
    ->group(function (): void {
        Route::post('restore-backup/{review}/files', [AccountOperationController::class, 'restoreFiles'])->whereNumber('review')->name('backup-restore.files');
        Route::get('backup-recovery/native', [NativeRecoveryController::class, 'index'])->name('native-recovery.index');
        Route::post('backup-recovery/native/provision', [NativeRecoveryController::class, 'provision'])
            ->middleware('throttle:5,1,native-provision:')->name('native-recovery.provision');
        Route::post('backup-recovery/native/{operation}', [NativeRecoveryController::class, 'store'])
            ->whereIn('operation', ['inspect', 'register', 'verify'])->middleware('throttle:5,1,native-recovery:')->name('native-recovery.store');
        Route::get('backup-recovery/native/jobs/{job}', [NativeRecoveryController::class, 'status'])
            ->where('job', '[a-f0-9]{32}')->middleware('throttle:60,1,native-status:')->name('native-recovery.status');
        Route::post('restore-backup/operations/{account_operation}/signoff', [AccountOperationController::class, 'signOffRestore'])
            ->whereNumber('account_operation')->name('backup-restore.signoff');
        Route::post('restore-backup/{review}/components', [AccountOperationController::class, 'restoreComponents'])->whereNumber('review')->name('backup-restore.components');
        Route::post('restore-backup/{review}/database', [AccountOperationController::class, 'restoreDatabase'])->whereNumber('review')->name('backup-restore.database');
        Route::post('restore-backup/{review}/mailbox', [AccountOperationController::class, 'restoreMailbox'])->whereNumber('review')->name('backup-restore.mailbox');
        Route::get('restore-backup', [BackupRestoreController::class, 'index'])->name('backup-restore.index');
        Route::post('backups/{backup}/review', [AccountOperationController::class, 'reviewBackup'])->whereNumber('backup')->name('backup-restore.review');
        Route::get('backup-configuration/status', [BackupConfigurationController::class, 'status'])->name('backup-configuration.status');
        Route::get('backup-configuration', [BackupConfigurationController::class, 'index'])->name('backup-configuration.index');
        Route::post('backup-configuration', [BackupConfigurationController::class, 'store'])->middleware('throttle:5,1')->name('backup-configuration.store');
        Route::post('backups/delete', [BackupDeletionController::class, 'store'])->middleware('throttle:5,1')->name('account-backups.delete');
        Route::post('backups', [AccountOperationController::class, 'backupAccount'])->middleware('throttle:5,1')->name('account-backups.store');
        Route::get('backups/history', [AccountBackupController::class, 'history'])->name('account-backups.history');
        Route::get('backups', [AccountBackupController::class, 'index'])->name('account-backups.index');
        Route::get('backups/{account_operation}/download', [AccountBackupController::class, 'download'])->whereNumber('account_operation')->middleware('throttle:5,1')->name('account-backups.download');
        Route::get('accounts', [HostingAccountController::class, 'index'])->name('hosting-accounts.index');
        Route::get('accounts/export', [HostingAccountController::class, 'export'])->middleware('throttle:10,1')->name('hosting-accounts.export');
        Route::post('accounts/bulk/preview', [AccountOperationController::class, 'bulkPreview'])->middleware('throttle:10,1')->name('hosting-accounts.bulk-preview');
        Route::post('accounts/bulk', [AccountOperationController::class, 'bulk'])->middleware('throttle:5,1')->name('hosting-accounts.bulk');
        Route::get('accounts/fix-permissions', [AccountToolsController::class, 'permissions'])->name('account-tools.permissions');
        Route::get('accounts/email-all', [AccountToolsController::class, 'announcements'])->name('account-tools.announcements');
        Route::post('accounts/email-all/preview', [AccountToolsController::class, 'previewAnnouncement'])->middleware('throttle:10,1,account-announcement-preview')->name('account-tools.announcements.preview');
        Route::post('accounts/email-all', [AccountToolsController::class, 'queueAnnouncement'])->middleware('throttle:3,1,account-announcement-queue')->name('account-tools.announcements.queue');
        Route::get('accounts/create', [HostingAccountController::class, 'create'])->name('hosting-accounts.create');
        Route::post('accounts', [HostingAccountController::class, 'store'])->name('hosting-accounts.store');
        Route::get('accounts/{hosting_account}', [HostingAccountController::class, 'show'])
            ->whereNumber('hosting_account')->name('hosting-accounts.show');

        Route::post('accounts/{hosting_account}/client-login', [ClientPortalController::class, 'saveLogin'])
            ->whereNumber('hosting_account')->middleware('throttle:10,1')->name('hosting-accounts.client-login');

        Route::get('accounts/{hosting_account}/dialog', [AccountDialogController::class, 'show'])->whereNumber('hosting_account')->name('account-dialog.show');
        Route::post('accounts/{hosting_account}/credentials', [AccountOperationController::class, 'credentials'])->whereNumber('hosting_account')->middleware('throttle:5,1')->name('hosting-accounts.credentials');
        Route::get('account-operations/{account_operation}/progress', [AccountDialogController::class, 'operation'])->whereNumber('account_operation')->name('account-dialog.operation');

        Route::get('accounts/{hosting_account}/edit', [AccountOperationController::class, 'edit'])
            ->whereNumber('hosting_account')->name('hosting-accounts.edit');
        Route::patch('accounts/{hosting_account}', [AccountOperationController::class, 'update'])
            ->whereNumber('hosting_account')->middleware('throttle:10,1')->name('hosting-accounts.update');
        Route::get('accounts/{hosting_account}/delete', [AccountOperationController::class, 'create'])
            ->whereNumber('hosting_account')->name('account-operations.delete');
        Route::get('accounts/{hosting_account}/manage', [AccountOperationController::class, 'create'])
            ->whereNumber('hosting_account')->name('account-operations.create');
        Route::post('accounts/{hosting_account}/operations', [AccountOperationController::class, 'store'])
            ->whereNumber('hosting_account')->middleware('throttle:10,1')->name('account-operations.store');
        Route::get('account-operations/{account_operation}', [AccountOperationController::class, 'show'])
            ->whereNumber('account_operation')->name('account-operations.show');

        Route::get('packages', [HostingPackageController::class, 'index'])->name('hosting-packages.index');
        Route::get('packages/create', [HostingPackageController::class, 'create'])->name('hosting-packages.create');
        Route::post('packages', [HostingPackageController::class, 'store'])->name('hosting-packages.store');
        Route::get('packages/{hosting_package}/edit', [HostingPackageController::class, 'edit'])->whereNumber('hosting_package')->name('hosting-packages.edit');
        Route::patch('packages/{hosting_package}', [HostingPackageController::class, 'update'])->whereNumber('hosting_package')->name('hosting-packages.update');
        Route::delete('packages/{hosting_package}', [HostingPackageController::class, 'destroy'])->whereNumber('hosting_package')->name('hosting-packages.destroy');

        Route::redirect('hosting-accounts', '/admin/accounts', 301);
        Route::redirect('hosting-accounts/create', '/admin/accounts/create', 301);
        Route::get('hosting-accounts/{hosting_account}', function (HostingAccount $hostingAccount): RedirectResponse {
            return redirect()->route('admin.hosting-accounts.show', $hostingAccount, 301);
        })->whereNumber('hosting_account');
        // Existing open forms can still submit safely to the previous URL.
        Route::post('hosting-accounts', [HostingAccountController::class, 'store']);
    });

Route::get('client/api-login/{token}', [ClientApiLoginController::class, 'consume'])
    ->middleware(['throttle:20,1', RespectPanelMaintenance::class])->name('client.api-login.consume');

require __DIR__.'/asdesk-domains.php';
