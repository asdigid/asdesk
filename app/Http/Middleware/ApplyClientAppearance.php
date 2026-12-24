<?php

namespace App\Http\Middleware;

use App\AdminAppearance;
use App\Contracts\CustomerWorkspaceSidebarExtension;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpFoundation\Response;

class ApplyClientAppearance
{
    public function handle(Request $request, Closure $next): Response
    {
        $customerPaths = ['client', 'client/*'];
        foreach (app()->tagged(CustomerWorkspaceSidebarExtension::class) as $extension) {
            $customerPaths[] = $extension->pathPrefix();
            $customerPaths[] = $extension->pathPrefix().'/*';
        }
        $user = $request->is(...$customerPaths) ? $request->user() : null;

        if (! $user || ! $user->is_active || $user->is_admin) {
            return $next($request);
        }

        $theme = in_array($user->client_theme, AdminAppearance::THEMES, true) ? $user->client_theme : 'light';
        $locale = in_array($user->client_language, AdminAppearance::LANGUAGES, true) ? $user->client_language : 'en';
        $request->attributes->set('asdig_client_theme', $theme);

        Lang::addNamespace('asdig-client', resource_path('lang'));
        Lang::addNamespace('asdig-admin', resource_path('lang'));
        $previousLocale = app()->getLocale();
        app()->setLocale($locale);

        try {
            return $next($request);
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
