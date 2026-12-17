<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientSslInventoryController extends Controller
{
    private function authorizeClient(Request $r): void
    {
        abort_unless($r->user()?->is_active && ! $r->user()->is_admin && $r->user()->clientAccounts()->exists(), 403);
    }

    public function store(Request $r)
    {
        $this->authorizeClient($r);
        $id = DB::transaction(function () use ($r) {
            DB::table('server_settings_states')->insertOrIgnore(['id' => 1, 'facts' => '{}', 'checked_at' => now()->subMinutes(5)]);
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['refresh' => 'Another server operation is pending. Retry after it finishes.']);
            }
            WorkerWake::afterCommit('server-settings');

            return DB::table('server_settings_operations')->insertGetId(['action' => 'client_ssl_inventory', 'requested_by' => $r->user()->id, 'payload' => '{}', 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting to refresh certificate metadata.', 'created_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['progress_url' => route('client.ssl-inventory.progress', $id, absolute: false)], 202);
    }

    public function progress(Request $request, int $operation, bool $renewalOnly = false): JsonResponse
    {
        $this->authorizeClient($request);
        $row = DB::table('server_settings_operations')->where('id', $operation)
            ->where('requested_by', $request->user()->id)
            ->when($renewalOnly, fn ($query) => $query->where('action', 'ssl_website_renew'))
            ->where(function ($query) use ($request): void {
                $query->where('action', 'client_ssl_inventory')
                    ->orWhere(function ($query) use ($request): void {
                        $query->where('action', 'ssl_website_renew')
                            ->whereIn('payload->client_account', $request->user()->clientAccounts()->select('id'));
                    });
            })->first(['action', 'status', 'stage']);
        abort_unless($row, 404);

        $renewal = $row->action === 'ssl_website_renew';
        $message = match ($row->status) {
            'succeeded' => $renewal ? 'Website renewal checked and live TLS verified.' : 'Certificate inventory refreshed.',
            'failed' => $renewal ? 'Certificate renewal check failed. Ask your administrator to review the operation.' : 'Certificate refresh failed. Ask your administrator to review the operation.',
            'queued' => $renewal ? 'Waiting for the certificate worker.' : 'Waiting to refresh certificate metadata.',
            default => $renewal ? 'Checking certificate renewal and live TLS.' : 'Reading certificate metadata…',
        };

        return response()->json([
            'status' => $row->status,
            'stage' => $row->stage,
            'done' => in_array($row->status, ['succeeded', 'failed'], true),
            'failed' => $row->status === 'failed',
            'message' => $message,
        ])->header('Cache-Control', 'no-store, private');
    }
}
