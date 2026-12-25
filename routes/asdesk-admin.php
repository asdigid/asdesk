<?php

use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminSessionController;
use App\Http\Controllers\CpanelMigrationController;
use App\Http\Controllers\CwpMigrationController;
use App\Http\Controllers\DocumentationGuideController;
use App\Http\Controllers\FirstRunSetupController;
use App\Http\Controllers\LoginLandingController;
use App\Http\Controllers\OperationReviewController;
use App\Http\Controllers\OutboundMailController;
use App\Http\Controllers\PanelFeatureSettingsController;
use App\Http\Controllers\ScheduledBackupController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\TroubleshootingController;
use App\Http\Controllers\WebSiteDiagnosticsController;
use App\Http\Middleware\OfferFirstRunSetup;
use App\Http\Middleware\RespectPanelMaintenance;
use App\Models\User;
use App\PanelFeatureSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('/admin/first-run', [FirstRunSetupController::class, 'show'])->name('admin.first-run.show');
    Route::post('/admin/first-run', [FirstRunSetupController::class, 'update'])->middleware('throttle:20,1')->name('admin.first-run.update');

    Route::prefix('admin/support-inbox')->name('admin.support-inbox.')->group(function (): void {
        Route::get('/', [SupportTicketController::class, 'index'])->name('index');
        Route::get('/{ticket}', [SupportTicketController::class, 'index'])->whereNumber('ticket')->name('show');
        Route::post('/{ticket}', [SupportTicketController::class, 'update'])->whereNumber('ticket')->middleware('throttle:30,1')->name('update');
    });
    Route::get('/admin/help/troubleshooting', [TroubleshootingController::class, 'admin'])->middleware('throttle:20,1')->name('admin.troubleshooting.index');
    Route::view('/admin/help/about', 'admin-about')->name('admin.about.index');
    Route::redirect('/admin/help/support', '/admin/help/troubleshooting')->name('admin.support.index');
    Route::get('/admin/help/documentation', [DocumentationGuideController::class, 'index'])->name('admin.documentation.index');
    Route::get('/admin/help/documentation/manage', [DocumentationGuideController::class, 'index'])->name('admin.documentation.manage');
    Route::post('/admin/help/documentation/{audience}', [DocumentationGuideController::class, 'update'])
        ->where('audience', 'admin|client')->name('admin.documentation.store');
    Route::post('/admin/help/documentation/{audience}/{guide}', [DocumentationGuideController::class, 'update'])
        ->where(['audience' => 'admin|client', 'guide' => '[a-f0-9]{64}'])->name('admin.documentation.update');
    Route::view('/admin/help/api-documentation', 'admin-api-documentation')->name('admin.api-documentation.index');

    Route::get('/admin/operations/review/{module}', [OperationReviewController::class, 'index'])
        ->name('admin.operation-review.index');
    Route::get('/admin/operations/review/server/{operation}', [OperationReviewController::class, 'serverDetail'])
        ->whereNumber('operation')->name('admin.operation-review.server-detail');
    Route::get('/admin/operations/review/{module}/{operation}/detail', [OperationReviewController::class, 'detail'])
        ->whereNumber('operation')->name('admin.operation-review.detail');
    Route::post('/admin/operations/review/{module}/bulk', [OperationReviewController::class, 'bulk'])
        ->name('admin.operation-review.bulk');
    Route::post('/admin/operations/review/{module}/{operation}/resolve', [OperationReviewController::class, 'resolve'])
        ->whereNumber('operation')->name('admin.operation-review.resolve');
    Route::post('/admin/operations/review/{module}/{operation}/reopen', [OperationReviewController::class, 'reopen'])
        ->whereNumber('operation')->name('admin.operation-review.reopen');
});

Route::get('/login', LoginLandingController::class)->middleware(RespectPanelMaintenance::class)->name('panel.login');
Route::post('/login', [AdminSessionController::class, 'store'])->middleware(RespectPanelMaintenance::class)->name('panel.login.store');
Route::get('/client/login', [AdminSessionController::class, 'create'])->middleware(RespectPanelMaintenance::class)->name('client.login');
Route::post('/client/login', [AdminSessionController::class, 'store'])->middleware(RespectPanelMaintenance::class)->name('client.login.store');
Route::get('/admin/login', [AdminSessionController::class, 'create'])->name('login');
Route::post('/admin/login', [AdminSessionController::class, 'store'])->name('admin.login.store');
Route::post('/admin/logout', [AdminSessionController::class, 'destroy'])
    ->middleware('auth')->name('admin.logout');
Route::get('/admin', AdminDashboardController::class)
    ->middleware(['auth', 'can:accessAdmin,'.User::class, OfferFirstRunSetup::class])->name('admin.dashboard');
Route::post('/admin/resources/drop-cache', [AdminDashboardController::class, 'dropCache'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:2,1'])->name('admin.dashboard.drop-cache');

Route::post('/admin/settings/general', [PanelFeatureSettingsController::class, 'storeGeneral'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.asdig-settings.general.save');

Route::post('/admin/settings/features', [PanelFeatureSettingsController::class, 'store'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.asdig-settings.features.save');

Route::post('/admin/settings/outbound-mail', [OutboundMailController::class, 'save'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.asdig-settings.outbound-mail.save');
Route::post('/admin/settings/outbound-mail/test', [OutboundMailController::class, 'test'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:3,1'])->name('admin.asdig-settings.outbound-mail.test');

Route::get('/admin/backups/scheduled', [ScheduledBackupController::class, 'index'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.scheduled-backups.index');
Route::post('/admin/backups/scheduled', [ScheduledBackupController::class, 'store'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.scheduled-backups.store');

Route::get('/admin/backups/scheduled/users', [ScheduledBackupController::class, 'users'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.scheduled-backups.users');
Route::post('/admin/backups/scheduled/users/{hosting_account}', [ScheduledBackupController::class, 'updateUser'])
    ->whereNumber('hosting_account')->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:60,1'])
    ->name('admin.scheduled-backups.users.update');

// Keep old scheduled-backup links and form submissions compatible.
Route::get('/admin/workspaces/scheduled-tasks', function (Request $request) {
    return redirect()->route('admin.scheduled-backups.index', $request->query());
})->middleware(['auth', 'can:accessAdmin,'.User::class]);
Route::post('/admin/workspaces/scheduled-tasks', [ScheduledBackupController::class, 'store'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class]);
Route::get('/admin/workspaces/scheduled-tasks/users', function (Request $request) {
    return redirect()->route('admin.scheduled-backups.users', $request->query());
})->middleware(['auth', 'can:accessAdmin,'.User::class]);
Route::post('/admin/workspaces/scheduled-tasks/users/{hosting_account}', [ScheduledBackupController::class, 'updateUser'])
    ->whereNumber('hosting_account')->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:60,1']);

Route::get('/admin/cwp-migration', [CwpMigrationController::class, 'index'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.cwp-migration.index');

Route::post('/admin/cwp-migration', [CwpMigrationController::class, 'store'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:6,1'])->name('admin.cwp-migration.store');

Route::get('/admin/migration/cpanel', CpanelMigrationController::class)
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.migration.cpanel');

Route::post('/admin/migration/cpanel/provision', [CpanelMigrationController::class, 'provision'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:5,1,cpanel-provision:'])
    ->name('admin.migration.cpanel.provision');

Route::get('/admin/migration/cpanel/jobs/{job}', [CpanelMigrationController::class, 'status'])
    ->where('job', '[a-f0-9]{32}')
    ->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:60,1,cpanel-status:'])
    ->name('admin.migration.cpanel.status');

Route::post('/admin/migration/cpanel/{operation}', [CpanelMigrationController::class, 'store'])
    ->whereIn('operation', ['plan', 'initialize', 'step'])
    ->middleware(['auth', 'can:accessAdmin,'.User::class, 'throttle:10,1,cpanel-migration:'])
    ->name('admin.migration.cpanel.store');

require __DIR__.'/asdesk-hosting.php';

Route::get('/admin/workspaces/{workspace}', function (string $workspace) {
    if ($workspace === 'help') {
        return redirect()->route('admin.troubleshooting.index');
    }

    if ($workspace === 'developer') {
        return redirect()->route('admin.asdig-settings.index');
    }

    $group = PanelFeatureSettings::adminGroups()[$workspace] ?? null;
    abort_unless(is_array($group) && ! isset($group['route']), 404);

    if (in_array($workspace, ['monitoring', 'logs', 'graphs'], true)) {
        $tabs = config('monitoring-logs');
        $tab = request()->query('tab', match ($workspace) {
            'logs' => 'website-logs',
            'graphs' => 'graphs',
            default => 'live-monitor',
        });
        abort_unless(is_string($tab), 404);
        $liveTabs = config('live-monitor');
        if ($workspace === 'monitoring' && isset($liveTabs[$tab])) {
            $facts = DB::table('server_settings_states')->where('id', 1)->value('facts');
            $view = view('live-monitor', [
                'logTab' => $tab,
                'heading' => $liveTabs[$tab],
                'snapshot' => $facts ? (json_decode($facts, true, flags: JSON_THROW_ON_ERROR)['live_monitor'] ?? null) : null,
            ]);

            return response(request()->header('X-ASDIG-Monitoring') === 'snapshot' ? $view->fragment('snapshot') : $view)
                ->header('Cache-Control', 'no-store, private')->header('Vary', 'X-ASDIG-Monitoring');
        }

        $reports = ['sar-history' => 'Performance History', 'graphs' => 'Performance Graphs', 'netdata' => 'Netdata Agent'];
        if ($workspace === 'graphs' && isset($reports[$tab])) {
            return response()->view('monitoring-reports', ['logTab' => $tab, 'heading' => $reports[$tab]])
                ->header('Cache-Control', 'no-store, private');
        }

        abort_unless($workspace !== 'graphs' && isset($tabs[$tab]), 404);

        return response()->view('monitoring-logs', [
            'logTab' => $tab,
            'logSection' => $tabs[$tab],
            'diagnosticSites' => $tab === 'website-logs' ? WebSiteDiagnosticsController::siteNames() : [],
        ])->header('Cache-Control', 'no-store, private');
    }

    return view('admin-planned-workspace', ['workspaceTitle' => $group['label']]);
})->where('workspace', '[a-z]+(?:-[a-z]+)*')
    ->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.planned-workspace');
