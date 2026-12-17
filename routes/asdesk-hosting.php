<?php

use App\Http\Controllers\AccountBackupController;
use App\Http\Controllers\AccountDialogController;
use App\Http\Controllers\AccountOperationController;
use App\Http\Controllers\AccountToolsController;
use App\Http\Controllers\AdminSessionController;
use App\Http\Controllers\BackupConfigurationController;
use App\Http\Controllers\BackupDeletionController;
use App\Http\Controllers\BackupRestoreController;
use App\Http\Controllers\ClientManagementController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\ClientSettingsController;
use App\Http\Controllers\CreationProgressController;
use App\Http\Controllers\DedicatedHostingIpController;
use App\Http\Controllers\DomainActionProgressController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\DomainOperationController;
use App\Http\Controllers\HostingAccountController;
use App\Http\Controllers\HostingPackageController;
use App\Http\Controllers\MongoBrowserController;
use App\Http\Controllers\NativeRecoveryController;
use App\Http\Controllers\ResellerAccountsController;
use App\Http\Controllers\ResellerController;
use App\Http\Controllers\ResellerHostingController;
use App\Http\Controllers\ResellerLifecycleController;
use App\Http\Controllers\ResellerNavigationController;
use App\Http\Controllers\ResellerPackageController;
use App\Http\Controllers\ResellerPortalController;
use App\Http\Controllers\ResellerSettingsController;
use App\Http\Controllers\ResellerSslController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Middleware\RequireResellerWorkspace;
use App\Http\Middleware\RespectPanelMaintenance;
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

        Route::middleware(RequireResellerWorkspace::class)->group(function (): void {
            Route::get('resellers/ip-pools', [DedicatedHostingIpController::class, 'index'])->name('resellers.ips.index');
            Route::post('resellers/ip-pools', [DedicatedHostingIpController::class, 'allocate'])->middleware('throttle:10,1')->name('resellers.ips.allocate');
            Route::delete('resellers/ip-pools/{ip}', [DedicatedHostingIpController::class, 'release'])->whereNumber('ip')->middleware('throttle:10,1')->name('resellers.ips.release');
            Route::post('resellers/ip-pools/accounts/{account}/shared', [DedicatedHostingIpController::class, 'assign'])->whereNumber('account')->middleware('throttle:5,1')->name('resellers.ips.restore');
            Route::get('resellers/settings', [ResellerNavigationController::class, 'edit'])->name('resellers.navigation.edit');
            Route::post('resellers/settings', [ResellerNavigationController::class, 'update'])
                ->middleware('throttle:10,1')->name('resellers.navigation.update');
            Route::get('resellers/ownership', [ResellerController::class, 'ownership'])->name('resellers.ownership');
            Route::post('resellers/ownership', [ResellerController::class, 'transfer'])->middleware('throttle:5,1')->name('resellers.transfer');
            Route::get('resellers/export', [ResellerController::class, 'export'])->middleware('throttle:10,1')->name('resellers.export');
            Route::post('resellers/bulk', [ResellerController::class, 'bulk'])->middleware('throttle:10,1')->name('resellers.bulk');
            Route::post('resellers/ownership/preview', [ResellerController::class, 'previewTransfer'])->middleware('throttle:10,1')->name('resellers.preview');
            Route::get('resellers/{reseller}/settings', [ResellerSettingsController::class, 'edit'])->whereNumber('reseller')->name('resellers.settings');
            Route::post('resellers/{reseller}/settings', [ResellerSettingsController::class, 'save'])->whereNumber('reseller')->middleware('throttle:10,1')->name('resellers.settings.save');
            Route::get('resellers/packages', [ResellerPackageController::class, 'index'])->name('resellers.packages.index');
            Route::post('resellers/packages', [ResellerPackageController::class, 'store'])->middleware('throttle:10,1')->name('resellers.packages.store');
            Route::patch('resellers/packages/{package}', [ResellerPackageController::class, 'update'])->whereNumber('package')->middleware('throttle:10,1')->name('resellers.packages.update');
            Route::get('resellers/lifecycle', [ResellerLifecycleController::class, 'index'])->name('resellers.lifecycle.index');
            Route::get('resellers/{reseller}/lifecycle', [ResellerLifecycleController::class, 'manage'])->whereNumber('reseller')->name('resellers.lifecycle');
            Route::post('resellers/{reseller}/lifecycle', [ResellerLifecycleController::class, 'save'])->whereNumber('reseller')->middleware('throttle:10,1')->name('resellers.lifecycle.save');
            Route::get('resellers/packages/{package}/assignment', [ResellerLifecycleController::class, 'package'])->whereNumber('package')->name('resellers.packages.assignment');
            Route::post('resellers/packages/{package}/assignment/preview', [ResellerLifecycleController::class, 'previewPackage'])->whereNumber('package')->middleware('throttle:10,1')->name('resellers.packages.assignment.preview');
            Route::post('resellers/packages/{package}/assignment', [ResellerLifecycleController::class, 'applyPackage'])->whereNumber('package')->middleware('throttle:5,1')->name('resellers.packages.assignment.apply');
            Route::resource('resellers', ResellerController::class)->except(['destroy']);
        });

        Route::redirect('hosting-accounts', '/admin/accounts', 301);
        Route::redirect('hosting-accounts/create', '/admin/accounts/create', 301);
        Route::get('hosting-accounts/{hosting_account}', function (HostingAccount $hostingAccount): RedirectResponse {
            return redirect()->route('admin.hosting-accounts.show', $hostingAccount, 301);
        })->whereNumber('hosting_account');
        // Existing open forms can still submit safely to the previous URL.
        Route::post('hosting-accounts', [HostingAccountController::class, 'store']);
    });

require __DIR__.'/asdesk-domains.php';

Route::prefix('reseller')->name('reseller.')->middleware([RespectPanelMaintenance::class, RequireResellerWorkspace::class])->group(function (): void {
    Route::get('login', [AdminSessionController::class, 'create'])->name('login');
    Route::post('login', [AdminSessionController::class, 'store'])->name('login.store');
    Route::middleware(['auth', 'auth.session'])->group(function (): void {
        Route::get('/', [ResellerPortalController::class, 'index'])->name('dashboard');
        Route::post('appearance', [ClientSettingsController::class, 'updateResellerAppearance'])->middleware('throttle:10,1')->name('appearance.update');
        Route::get('hosting/{account}', [ResellerHostingController::class, 'show'])->whereNumber('account')->name('hosting.show');
        Route::get('hosting/{account}/dns/{zone}', [ResellerHostingController::class, 'exportDns'])
            ->whereNumber(['account', 'zone'])->middleware('throttle:60,1')->name('hosting.dns.export');
        Route::post('hosting/{account}/dns/{zone}', [ResellerHostingController::class, 'dnsRecord'])
            ->whereNumber(['account', 'zone'])->middleware('throttle:20,1')->name('hosting.dns.store');
        Route::post('hosting/{account}/ssl', [ResellerHostingController::class, 'ssl'])
            ->whereNumber('account')->middleware('throttle:5,1')->name('hosting.ssl.store');
        Route::post('hosting/{account}/ip', [DedicatedHostingIpController::class, 'assign'])
            ->whereNumber('account')->middleware('throttle:5,1')->name('hosting.ip.assign');
        Route::post('hosting/{account}/backup', [ResellerHostingController::class, 'backup'])
            ->whereNumber('account')->middleware('throttle:5,1')->name('hosting.backup.store');
        Route::get('backups', [ClientManagementController::class, 'resellerWorkspace'])->name('backup-workspace.index');
        Route::post('backups', [ClientManagementController::class, 'resellerStore'])
            ->middleware('throttle:12,1')->name('backup-workspace.store');
        Route::post('operations', [ResellerPortalController::class, 'reviewOperations'])->middleware('throttle:20,1')->name('operations.review');
        Route::post('nameservers', [ResellerHostingController::class, 'nameservers'])->name('nameservers.save');
        Route::get('support', [SupportTicketController::class, 'index'])->name('support.index');
        Route::get('support/{ticket}', [SupportTicketController::class, 'index'])->whereNumber('ticket')->name('support.show');
        Route::post('support/{ticket}', [SupportTicketController::class, 'update'])
            ->whereNumber('ticket')->middleware('throttle:30,1')->name('support.update');
        Route::post('password', [ResellerPortalController::class, 'changePassword'])->middleware('throttle:5,1')->name('password.update');
        Route::post('logout', [AdminSessionController::class, 'destroy'])->withoutMiddleware(RequireResellerWorkspace::class)->name('logout');
        Route::post('ssl', [ResellerSslController::class, 'store'])
            ->middleware('throttle:30,1')->name('ssl.store');
        $workspaceSections = ['nameservers', 'ip', 'domains', 'dns', 'ssl', 'backups', 'operations', 'profile'];
        Route::get('{section}', [ResellerPortalController::class, 'workspace'])
            ->whereIn('section', $workspaceSections)->name('workspace.show');
        Route::get('workspace/{section}', [ResellerPortalController::class, 'redirectWorkspace'])
            ->whereIn('section', [...$workspaceSections, 'support'])->name('workspace.legacy');
        Route::get('domains/create', [DomainController::class, 'create'])->name('domains.create');
        Route::post('domains', [DomainController::class, 'store'])->middleware('throttle:5,1')->name('domains.store');
        Route::get('domains/details/{kind}/{id}', [DomainOperationController::class, 'dialog'])->where('kind', 'primary|site')->whereNumber('id')->name('domains.dialog');
        Route::get('domains/{hosting_domain}', [DomainController::class, 'resellerShow'])->whereNumber('hosting_domain')->name('domains.show');
        Route::get('domains/{hosting_domain}/progress', [DomainController::class, 'resellerProgress'])->whereNumber('hosting_domain')->name('domains.progress');
        Route::get('domains/{hosting_domain}/setup-progress', [CreationProgressController::class, 'resellerDomain'])->whereNumber('hosting_domain')->name('domains.setup-progress');
        Route::post('domains/{hosting_domain}/operations', [DomainOperationController::class, 'store'])->whereNumber('hosting_domain')->middleware('throttle:10,1')->name('domains.operations');
        Route::get('domain-operations/{domain_operation}/progress', [DomainActionProgressController::class, 'resellerShow'])->whereNumber('domain_operation')->name('domain-operations.progress');
        Route::post('accounts/bulk/preview', [AccountOperationController::class, 'bulkPreview'])->middleware('throttle:10,1')->name('accounts.bulk-preview');
        Route::post('accounts/bulk', [AccountOperationController::class, 'bulk'])->middleware('throttle:5,1')->name('accounts.bulk');
        Route::get('accounts', [ResellerAccountsController::class, 'index'])->name('accounts.index');
        Route::get('accounts/create', [ResellerAccountsController::class, 'create'])->name('accounts.create');
        Route::get('accounts/packages', [ResellerAccountsController::class, 'packages'])->name('accounts.packages');
        Route::post('accounts/packages', [HostingPackageController::class, 'store'])->middleware('throttle:10,1')->name('accounts.packages.store');
        Route::patch('accounts/packages', [HostingPackageController::class, 'updateReseller'])->middleware('throttle:10,1')->name('accounts.packages.update');
        Route::get('accounts/{account}', [ResellerAccountsController::class, 'show'])->whereNumber('account')->name('accounts.show');
        Route::get('accounts/{account}/manage', [ResellerAccountsController::class, 'manage'])->whereNumber('account')->name('accounts.manage');
        Route::get('accounts/{account}/edit', [ResellerAccountsController::class, 'edit'])->whereNumber('account')->name('accounts.edit');
        Route::patch('accounts/{account}', [ResellerAccountsController::class, 'update'])->whereNumber('account')->middleware('throttle:10,1')->name('accounts.update');
        Route::post('accounts', [HostingAccountController::class, 'store'])->middleware('throttle:5,1')->name('accounts.store');
        Route::post('accounts/{account}/operate', [ResellerPortalController::class, 'operate'])->whereNumber('account')->middleware('throttle:10,1')->name('accounts.operate');
    });
});

Route::prefix('admin/database-tools/mongodb')->name('admin.mongo-browser.')
    ->middleware(['auth', 'auth.session', 'can:accessAdmin,'.User::class])
    ->group(function (): void {
        Route::get('/', [MongoBrowserController::class, 'index'])->name('index');
        Route::post('/', [MongoBrowserController::class, 'operate'])
            ->middleware('throttle:30,1,mongo-browser')->name('operate');
    });

Route::prefix('client')->name('client.')->middleware(RespectPanelMaintenance::class)->group(function (): void {
    Route::get('login', [AdminSessionController::class, 'create'])->name('login');
    Route::post('login', [AdminSessionController::class, 'store'])->name('login.store');
    Route::middleware(['auth', 'auth.session'])->group(function (): void {
        Route::get('/', [ClientPortalController::class, 'index'])->name('dashboard');
        Route::post('logout', [AdminSessionController::class, 'destroy'])->name('logout');
    });
});
