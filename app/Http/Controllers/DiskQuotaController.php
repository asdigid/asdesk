<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DiskQuotaController extends Controller
{
    public function index(): Response
    {
        $inventory = $this->inventory();

        return response()->view('disk-quota', [
            'inventory' => $inventory,
            'targets' => $this->targets($inventory),
            'saved' => DB::table('disk_quota_revisions')->latest('id')->first(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $targets = $this->targets($this->inventory());
        $input = $request->validate([
            'mount_point' => ['required', 'string', 'max:512', Rule::in(array_keys($targets))],
        ], ['mount_point.in' => 'Choose an eligible mount from the latest disk inventory.']);

        $mount = $targets[$input['mount_point']];
        DB::table('disk_quota_revisions')->insert([
            'mount_point' => $mount['mount_point'],
            'device' => $mount['device'],
            'filesystem' => $mount['filesystem'],
            'saved_by' => $request->user()->id,
            'created_at' => now(),
        ]);

        return redirect()->route('admin.disk-quota.index')->with('status', 'Quota target saved.');
    }

    private function inventory(): array
    {
        $state = DB::table('server_settings_states')->find(1);

        return $state ? (json_decode($state->facts, true)['disk_usage'] ?? []) : [];
    }

    private function targets(array $inventory): array
    {
        return collect($inventory['filesystems'] ?? [])
            ->filter(fn (array $mount): bool => isset($mount['quota_mount_flags'])
                && ! $mount['read_only']
                && in_array($mount['filesystem'], ['xfs', 'ext4'], true)
                && array_intersect($mount['paths'], ['/home', '/srv/www', '/var/www']) !== []
                && strlen($mount['mount_point']) <= 512
                && strlen($mount['device']) <= 512)
            ->keyBy('mount_point')->all();
    }
}
