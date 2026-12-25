<?php

use App\Http\Controllers\AdminApiManagerController;
use App\Http\Controllers\AdminAppearanceController;
use App\Http\Controllers\AsdigSettingsController;
use App\Http\Controllers\BindConfigurationController;
use App\Http\Controllers\DateTimeSettingsController;
use App\Http\Controllers\DiskQuotaController;
use App\Http\Controllers\DiskUsageController;
use App\Http\Controllers\IoncubeController;
use App\Http\Controllers\LiveInventoryController;
use App\Http\Controllers\PanelSecondFactorController;
use App\Http\Controllers\PhpExtensionController;
use App\Http\Controllers\PhpIniController;
use App\Http\Controllers\PhpReleaseController;
use App\Http\Controllers\PhpRuntimeController;
use App\Http\Controllers\PhpSettingsController;
use App\Http\Controllers\PhpToolsController;
use App\Http\Controllers\PhpVersionsController;
use App\Http\Controllers\RootPasswordController;
use App\Http\Controllers\ServerSettingsController;
use App\Http\Controllers\ServiceMonitorController;
use App\Http\Controllers\StartupServicesController;
use App\Http\Controllers\TaskQueueMonitorController;
use App\Http\Controllers\WebServerController;
use App\Http\Controllers\WebSiteDiagnosticsController;
use App\Http\Controllers\WebSiteLogController;
use App\Http\Controllers\WebTerminalController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('admin/web-terminal/authorize', [WebTerminalController::class, 'authorizeProxy'])
    ->name('admin.web-terminal.authorize');

Route::middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::post('admin/bind-configuration/operations', [BindConfigurationController::class, 'store'])->name('admin.bind-configuration.store');
    Route::get('admin/bind-configuration/result/{operation}', [BindConfigurationController::class, 'result'])->whereNumber('operation')->name('admin.bind-configuration.result');
    Route::post('admin/settings/api-manager/tokens', [AdminApiManagerController::class, 'store'])
        ->middleware('throttle:10,1,asdig-api-token-create')->name('admin.api-manager.tokens.store');
    Route::post('admin/settings/api-manager/tokens/{token}/revoke', [AdminApiManagerController::class, 'revoke'])
        ->whereNumber('token')->name('admin.api-manager.tokens.revoke');
    Route::post('admin/settings/themes-languages', [AdminAppearanceController::class, 'update'])
        ->name('admin.asdig-settings.appearance.update');
    Route::post('admin/settings/support-email', [AsdigSettingsController::class, 'saveSupportEmail'])
        ->name('admin.asdig-settings.support-email.update');
    Route::post('admin/settings/security', [PanelSecondFactorController::class, 'save'])
        ->middleware('throttle:5,1,admin-mfa-policy')->block()->name('admin.mfa.policy');
    Route::post('admin/settings/security/enroll', [PanelSecondFactorController::class, 'enroll'])
        ->middleware('throttle:10,1,admin-mfa-enroll')->block()->name('admin.mfa.enroll');
    Route::get('admin/mfa', [PanelSecondFactorController::class, 'challenge'])->name('admin.mfa.challenge');
    Route::post('admin/mfa', [PanelSecondFactorController::class, 'verify'])
        ->middleware('throttle:5,1,admin-mfa-verify')->block()->name('admin.mfa.verify');
    Route::get('admin/settings/{section?}', [AsdigSettingsController::class, 'index'])
        ->whereIn('section', ['general', 'features', 'outbound-mail', 'ip-nat', 'ip-manager', 'api-manager', 'themes-languages', 'security'])->name('admin.asdig-settings.index');
    Route::get('admin/asdig-settings/{section?}', function (?string $section = null) {
        return redirect()->route('admin.asdig-settings.index', $section ? ['section' => $section] : []);
    })->whereIn('section', ['general', 'features', 'outbound-mail', 'ip-nat', 'ip-manager', 'api-manager', 'themes-languages', 'security']);
    Route::post('admin/live-inventory', [LiveInventoryController::class, 'store'])->middleware('throttle:30,1,live-inventory-create:')->name('admin.live-inventory.store');
    Route::get('admin/live-inventory/{operation}', [LiveInventoryController::class, 'show'])->whereNumber('operation')->middleware('throttle:120,1,live-inventory-poll:')->name('admin.live-inventory.show');
    Route::get('admin/web-server', [WebServerController::class, 'index'])->name('admin.web-server.index');
    Route::post('admin/web-server/site-diagnostics', WebSiteDiagnosticsController::class)
        ->name('admin.web-server.site-diagnostics');
    Route::post('admin/web-server/site-logs', [WebSiteLogController::class, 'store'])
        ->middleware('throttle:10,1')->name('admin.web-server.site-log.store');
    Route::post('admin/workspaces/monitoring/snapshots', [WebSiteLogController::class, 'storeSnapshot'])
        ->middleware('throttle:10,1')->name('admin.monitoring.snapshot.store');
    Route::get('admin/web-server/site-logs/{operation}', [WebSiteLogController::class, 'show'])
        ->whereNumber('operation')->name('admin.web-server.site-log.show');
    Route::get('admin/web-server/status', [WebServerController::class, 'status'])->name('admin.web-server.status');
    Route::post('admin/web-server/operations', [WebServerController::class, 'store'])->middleware('throttle:5,1,web-server-operations:')->name('admin.web-server.store');
    Route::post('admin/php-releases/operations', [PhpReleaseController::class, 'store'])->name('admin.php-releases.store');

    Route::post('admin/php-extensions/operations', [PhpExtensionController::class, 'store'])->name('admin.php-extensions.store');

    Route::get('admin/php-tools', [PhpToolsController::class, 'index'])->name('admin.php-tools.index');
    Route::get('admin/php-tools/status', [PhpToolsController::class, 'status'])->name('admin.php-tools.status');
    Route::post('admin/php-tools/operations', [PhpToolsController::class, 'store'])->name('admin.php-tools.store');

    Route::post('admin/php-ioncube/operations', [IoncubeController::class, 'store'])->name('admin.php-ioncube.store');
    Route::get('admin/php-ioncube/result/{operation}', [IoncubeController::class, 'result'])->whereNumber('operation')->name('admin.php-ioncube.result');

    Route::get('admin/php-ini', [PhpIniController::class, 'index'])->name('admin.php-ini.index');
    Route::post('admin/php-ini/operations', [PhpIniController::class, 'store'])->name('admin.php-ini.store');
    Route::get('admin/php-ini/result/{operation}', [PhpIniController::class, 'result'])->whereNumber('operation')->name('admin.php-ini.result');

    Route::get('admin/php-versions', [PhpVersionsController::class, 'index'])->name('admin.php-versions.index');
    Route::get('admin/php-versions/status', [PhpVersionsController::class, 'status'])->name('admin.php-versions.status');
    Route::post('admin/php-versions/operations', [PhpVersionsController::class, 'store'])->name('admin.php-versions.store');
    Route::get('admin/php-runtime', [PhpRuntimeController::class, 'index'])->name('admin.php-runtime.index');
    Route::post('admin/php-runtime/website-default', [PhpRuntimeController::class, 'storeWebsiteDefault'])->middleware('throttle:10,1')->name('admin.php-runtime.website-default');
    Route::get('admin/php-runtime/status', [PhpRuntimeController::class, 'status'])->name('admin.php-runtime.status');
    Route::post('admin/php-runtime/operations', [PhpRuntimeController::class, 'store'])->name('admin.php-runtime.store');
    Route::get('admin/disk-quota', [DiskQuotaController::class, 'index'])->name('admin.disk-quota.index');
    Route::post('admin/disk-quota', [DiskQuotaController::class, 'store'])->middleware('throttle:5,1')->name('admin.disk-quota.store');
    Route::get('admin/root-password', [RootPasswordController::class, 'index'])->name('admin.root-password.index');
    Route::post('admin/root-password', [RootPasswordController::class, 'apply'])
        ->middleware('throttle:5,1,root-password-apply:')->name('admin.root-password.apply');
    Route::get('admin/disk-usage', [DiskUsageController::class, 'index'])->name('admin.disk-usage.index');
    Route::get('admin/disk-usage/status', [DiskUsageController::class, 'status'])->name('admin.disk-usage.status');
    Route::post('admin/disk-usage/operations', [DiskUsageController::class, 'store'])->name('admin.disk-usage.store');
    Route::get('admin/startup-services', [StartupServicesController::class, 'index'])->name('admin.startup-services.index');
    Route::get('admin/startup-services/status', [StartupServicesController::class, 'status'])->name('admin.startup-services.status');
    Route::post('admin/startup-services/operations', [StartupServicesController::class, 'store'])->name('admin.startup-services.store');
    Route::get('admin/service-monitor', [ServiceMonitorController::class, 'index'])->name('admin.service-monitor.index');
    Route::get('admin/web-terminal', [WebTerminalController::class, 'show'])->name('admin.web-terminal.show');
    foreach (['monit', 'terminal', 'shell-commands', 'screen-sessions'] as $tool) {
        Route::get('admin/service-monitor/'.$tool, [ServiceMonitorController::class, 'tools'])
            ->name('admin.service-monitor.'.$tool);
    }
    Route::get('admin/service-monitor/status', [ServiceMonitorController::class, 'status'])->name('admin.service-monitor.status');
    Route::post('admin/service-monitor/operations', [ServiceMonitorController::class, 'store'])->name('admin.service-monitor.store');
    Route::get('admin/date-time', [DateTimeSettingsController::class, 'index'])->name('admin.date-time.index');
    Route::get('admin/date-time/status', [DateTimeSettingsController::class, 'status'])->name('admin.date-time.status');
    Route::post('admin/date-time/operations', [DateTimeSettingsController::class, 'store'])->middleware('throttle:5,1')->name('admin.date-time.store');
    Route::get('admin/php-settings', [PhpSettingsController::class, 'index'])->name('admin.php-settings.index');
    Route::get('admin/php-settings/status', [PhpSettingsController::class, 'status'])->name('admin.php-settings.status');
    Route::post('admin/php-settings/operations', [PhpSettingsController::class, 'store'])->middleware('throttle:5,1')->name('admin.php-settings.store');
    Route::get('admin/task-queue', TaskQueueMonitorController::class)->name('admin.task-queue.index');
    Route::post('admin/task-queue/{queue}/wake', [TaskQueueMonitorController::class, 'wake'])
        ->middleware('throttle:6,1,task-queue-wake:')->name('admin.task-queue.wake');
    Route::get('admin/server-settings', [ServerSettingsController::class, 'index'])->name('admin.server-settings.index');
    Route::get('admin/server-settings/history', [ServerSettingsController::class, 'history'])->name('admin.server-settings.history');
    Route::post('admin/server-settings/operations', [ServerSettingsController::class, 'store'])->middleware('throttle:5,1')->name('admin.server-settings.store');
    Route::get('admin/setup-progress/server-operation/{operation}', [ServerSettingsController::class, 'progress'])->whereNumber('operation')->name('admin.setup-progress.server-operation');
});
