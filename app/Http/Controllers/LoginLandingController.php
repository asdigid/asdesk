<?php

namespace App\Http\Controllers;

use App\Contracts\WorkspaceLoginOption;
use App\Support\PanelLoginHost;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

class LoginLandingController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $host = PanelLoginHost::resolve($request);
        abort_if($host === null, 503);
        $workspaceLoginOptions = [];
        foreach (app()->tagged(WorkspaceLoginOption::class) as $option) {
            if (! $option->isAvailable() || ! Route::has($option->routeName())) {
                continue;
            }
            $workspaceLoginOptions[] = [
                'url' => 'https://'.$host.':2083'.route($option->routeName(), absolute: false),
                'label' => $option->label(),
                'description' => $option->description(),
            ];
        }

        return response()->view('login-landing', [
            'clientLoginUrl' => 'https://'.$host.':2083'.route('client.login', absolute: false),
            'workspaceLoginOptions' => $workspaceLoginOptions,
            'adminLoginUrl' => 'https://'.$host.':2087'.route('login', absolute: false),
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
