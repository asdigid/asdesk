<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class MonitoringWorkspaceController extends Controller
{
    public function monitoring(Request $request): Response
    {
        return $this->show($request, 'monitoring');
    }

    public function logs(Request $request): Response
    {
        return $this->show($request, 'logs');
    }

    public function graph(Request $request): Response
    {
        return $this->show($request, 'graphs');
    }

    public function show(Request $request, string $workspace): Response
    {
        $tabs = config('monitoring-logs');
        $tab = $request->query('tab', match ($workspace) {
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

            return response($request->header('X-ASDIG-Monitoring') === 'snapshot' ? $view->fragment('snapshot') : $view)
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
}
