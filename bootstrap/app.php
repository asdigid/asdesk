<?php

use App\Http\Middleware\ApplyAdminAppearance;
use App\Http\Middleware\ApplyClientAppearance;
use App\Http\Middleware\IsolateWorkspaceSession;
use App\Http\Middleware\RequireClientSecondFactor;
use App\Http\Middleware\RequirePanelSecondFactor;
use App\Http\Middleware\WorkspaceRequestForgery;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/asdesk-api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->prepend(IsolateWorkspaceSession::class);
        $middleware->web(replace: [
            PreventRequestForgery::class => WorkspaceRequestForgery::class,
        ]);
        $middleware->web(append: [ApplyAdminAppearance::class, ApplyClientAppearance::class]);
        $middleware->web(append: [RequireClientSecondFactor::class, RequirePanelSecondFactor::class]);
        $middleware->trimStrings(except: ['crontab']);
        $middleware->redirectGuestsTo(fn (Request $request): string => route(match (true) {
            $request->is('reseller', 'reseller/*') => 'reseller.login',
            $request->is('client', 'client/*') => 'client.login',
            default => 'login',
        }));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['crontab', 'code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
