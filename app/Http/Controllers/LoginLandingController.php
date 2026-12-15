<?php

namespace App\Http\Controllers;

use App\PanelFeatureSettings;
use App\Support\PanelLoginHost;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LoginLandingController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $host = PanelLoginHost::resolve($request);
        abort_if($host === null, 503);

        return response()->view('login-landing', [
            'clientLoginUrl' => 'https://'.$host.':2083'.route('client.login', absolute: false),
            'resellerLoginUrl' => PanelFeatureSettings::current()['resellers_enabled']
                ? 'https://'.$host.':2083'.route('reseller.login', absolute: false)
                : null,
            'adminLoginUrl' => 'https://'.$host.':2087'.route('login', absolute: false),
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
