<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PanelMaintenanceController extends Controller
{
    public function index(): View
    {
        return view('panel-maintenance', ['settings' => DB::table('panel_maintenance_settings')->find(1)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);
        $enabled = $request->boolean('enabled');

        DB::table('panel_maintenance_settings')->upsert([[
            'id' => 1,
            'enabled' => $enabled,
            'message' => $input['message'] ?? null,
            'saved_by' => $request->user()->id,
            'updated_at' => now(),
        ]], ['id']);

        return to_route('admin.maintenance-mode.index')->with('maintenance_status',
            $enabled ? 'Maintenance mode is enabled.' : 'Maintenance mode is disabled.');
    }
}
