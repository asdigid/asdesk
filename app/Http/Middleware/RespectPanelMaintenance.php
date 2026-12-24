<?php

namespace App\Http\Middleware;

use App\Contracts\CustomerWorkspaceSidebarExtension;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RespectPanelMaintenance
{
    public function handle(Request $request, Closure $next): Response
    {
        $logoutRoutes = ['client.logout'];
        foreach (app()->tagged(CustomerWorkspaceSidebarExtension::class) as $extension) {
            $logoutRoutes[] = $extension->logoutRouteName();
        }
        if ($request->routeIs(...$logoutRoutes)) {
            return $next($request);
        }
        $settings = DB::table('panel_maintenance_settings')->find(1);
        if (! $settings?->enabled) {
            return $next($request);
        }

        $message = $settings->message ?: 'The panel is temporarily unavailable for maintenance. Please try again later.';
        $headers = ['Cache-Control' => 'no-store, private'];

        return $request->expectsJson()
            ? response()->json(['message' => $message], 503, $headers)
            : response()->view('panel-maintenance-unavailable', ['message' => $message], 503, $headers);
    }
}
