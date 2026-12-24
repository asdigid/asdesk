<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class PhpMyAdminController extends Controller
{
    public function index(Request $request): View
    {
        Log::info('Administrator opened phpMyAdmin', ['user_id' => $request->user()->id]);

        return view('phpmyadmin');
    }

    public function authorizeGateway(Request $request): Response
    {
        if (! $request->user()) {
            return response('', 401)->header('Cache-Control', 'no-store, private');
        }
        if (! Gate::forUser($request->user())->allows('accessAdmin', User::class)) {
            return response('', 403)->header('Cache-Control', 'no-store, private');
        }

        return response('', 204)->header('Cache-Control', 'no-store, private')->header('X-Asdig-Pma-Admin', (string) $request->user()->id);
    }
}
