<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class OfferFirstRunSetup
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('asdesk.first_run_setup') && ! Cache::get('asdesk.first-run.completed')
            && ! $request->session()->has('asdesk.first-run.offered')) {
            $request->session()->put('asdesk.first-run.offered', true);

            return to_route('admin.first-run.show');
        }

        return $next($request);
    }
}
