<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceMonitorController extends Controller
{
    public function index(): View
    {
        return view('service-monitor', ['startup' => true]);
    }

    public function tools(Request $request): View
    {
        return view('service-tools', [
            'tool' => $request->route()->getName(),
        ]);
    }

    public function status(): JsonResponse
    {
        return app(StartupServicesController::class)->status();
    }

    public function store(Request $request): JsonResponse
    {
        return app(StartupServicesController::class)->store($request);
    }
}
