<?php

namespace App\Http\Middleware;

use App\AdminAppearance;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpFoundation\Response;

class ApplyAdminAppearance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('admin', 'admin/*')) {
            return $next($request);
        }

        $user = $request->user();
        if ($user === null || ! Gate::forUser($user)->allows('accessAdmin', User::class)) {
            return $next($request);
        }

        $locale = in_array($user->admin_language, AdminAppearance::LANGUAGES, true) ? $user->admin_language : 'en';
        $theme = in_array($user->admin_theme, AdminAppearance::THEMES, true) ? $user->admin_theme : 'light';
        $request->attributes->set('asdig_admin_theme', $theme);

        $previousLocale = app()->getLocale();
        Lang::addNamespace('asdig-admin', resource_path('lang'));
        app()->setLocale($locale);
        try {
            return $next($request);
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
