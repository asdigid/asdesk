<?php

namespace App\Http\Middleware;

use App\Contracts\CustomerWorkspaceSidebarExtension;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsolateWorkspaceSession
{
    public function handle(Request $request, Closure $next): Response
    {
        // Select by server-side URL path, not port or forwarded headers.
        if ($request->is('api', 'api/*')) {
            return $next($request);
        }
        $customerPaths = ['client', 'client/*', 'login'];
        foreach (app()->tagged(CustomerWorkspaceSidebarExtension::class) as $extension) {
            $customerPaths[] = $extension->pathPrefix();
            $customerPaths[] = $extension->pathPrefix().'/*';
        }
        $customer = $request->is(...$customerPaths);
        $config = app('config');
        $originalCookie = $config->get('session.cookie');
        $originalGuard = $config->get('auth.defaults.guard');
        $guard = $customer ? 'customer' : $originalGuard;
        $request->attributes->set('asdig_session_scope', $customer ? 'customer' : 'admin');
        try {
            $config->set('session.cookie', $customer ? $originalCookie.'_customer' : $originalCookie);
            // Reset cached drivers before either StartSession or authentication runs.
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
            app('auth')->forgetGuards();
            app('auth')->shouldUse($guard);

            return $next($request);
        } finally {
            $config->set('session.cookie', $originalCookie);
            app('auth')->forgetGuards();
            app('auth')->shouldUse($originalGuard);
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
        }
    }
}
