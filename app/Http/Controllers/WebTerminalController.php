<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PanelSecondFactor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class WebTerminalController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if (PanelSecondFactor::policy()->web_terminal
            && ! PanelSecondFactor::verified($request, $request->user(), recent: true, key: 'terminal_mfa')) {
            return to_route('admin.mfa.challenge', ['terminal' => 1]);
        }

        return view('web-terminal', ['host' => gethostname() ?: 'Local server']);
    }

    public function authorizeProxy(Request $request): Response
    {
        $user = $request->user();
        $allowed = $user?->can('accessAdmin', User::class) ?? false;
        if ($allowed) {
            $policy = PanelSecondFactor::policy();
            $allowed = (! $policy->admin_login || PanelSecondFactor::verified($request, $user))
                && (! $policy->web_terminal || PanelSecondFactor::verified($request, $user, recent: true, key: 'terminal_mfa'));
        }

        return response('', $allowed ? 204 : 403)
            ->header('Cache-Control', 'no-store');
    }
}
