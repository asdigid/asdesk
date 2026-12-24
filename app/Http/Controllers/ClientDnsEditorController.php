<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Models\DnsOperation;
use App\Models\DnsZone;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientDnsEditorController extends Controller
{
    private function accountIds(Request $request): Collection
    {
        return $request->user()->clientAccounts()->whereIn('status', ['active', 'ssl_pending'])->pluck('id');
    }

    public function ownedZone(Request $request, int $id): DnsZone
    {
        abort_unless($request->user()?->is_active && ! $request->user()->is_admin, 403);
        $ids = $this->accountIds($request);
        $names = HostingAccount::whereIn('id', $ids)->pluck('primary_domain')->merge(HostingDomain::whereIn('hosting_account_id', $ids)->whereIn('kind', ['addon', 'subdomain', 'alias'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])->pluck('name'));

        return DnsZone::whereIn('name', $names)->where('message', '<>', 'Zone deleted from this server.')->findOrFail($id);
    }

    public function canEdit(Request $request, DnsZone $zone): bool
    {
        if (! $zone->editable || ! preg_match('/\A[a-f0-9]{64}\z/', $zone->revision ?? '')) {
            return false;
        }

        return $this->zoneIsExclusive($request, $zone);
    }

    public function zoneIsExclusive(Request $request, DnsZone $zone): bool
    {
        $ids = $this->accountIds($request);
        if ($ids->isEmpty()) {
            return false;
        }
        $others = HostingAccount::whereNotIn('id', $ids)->pluck('primary_domain')->merge(HostingDomain::whereNotIn('hosting_account_id', $ids)->pluck('name'));
        foreach ($others as $name) {
            $name = strtolower(rtrim($name, '.'));
            if ($name === $zone->name || str_ends_with($name, '.'.$zone->name)) {
                return false;
            }
        }

        return true;
    }

    public function store(Request $request, int $zone, ?int $workspaceAccountId = null): JsonResponse
    {
        $this->ownedZone($request, $zone);
        $input = $request->validate([
            'action' => ['required', Rule::in(['add', 'edit', 'delete', 'multi_add', 'bulk_delete', 'text_edit'])],
            'revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'record_id' => ['required_if:action,edit,delete', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'name' => ['required_if:action,add,edit', 'nullable', 'string', 'max:254', 'not_regex:/[\x00-\x20\x7f]/'],
            'type' => ['required_if:action,add,edit', 'nullable', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'])],
            'ttl' => ['required_if:action,add,edit', 'nullable', 'integer', 'between:60,604800'],
            'value' => ['required_if:action,add,edit', 'nullable', 'string', 'max:8192', 'not_regex:/[\x00-\x08\x0a-\x1f\x7f]/'],
            'records_text' => ['required_if:action,multi_add', 'nullable', 'string', 'max:65536'],
            'zone_text' => ['required_if:action,text_edit', 'nullable', 'string', 'max:524288'],
            'ids' => ['required_if:action,bulk_delete', 'nullable', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string', 'distinct', 'regex:/\A[a-f0-9]{64}\z/'],
            'acknowledge' => ['accepted_if:action,bulk_delete,text_edit'],
            'confirmation' => ['required_if:action,delete,bulk_delete', 'nullable', Rule::in(['DELETE'])],
        ]);
        $operation = DB::transaction(function () use ($request, $zone, $input, $workspaceAccountId) {
            $this->ownedZone($request, $zone);
            $current = DnsZone::lockForUpdate()->findOrFail($zone);
            abort_unless($this->canEdit($request, $current), 403);
            if ($workspaceAccountId !== null) {
                abort_unless($this->accountIds($request)->contains(fn ($id): bool => (int) $id === $workspaceAccountId), 404);
                $accountOwnsZone = HostingAccount::query()->whereKey($workspaceAccountId)
                    ->whereRaw('LOWER(primary_domain) = ?', [$current->name])->exists()
                    || HostingDomain::query()->where('hosting_account_id', $workspaceAccountId)
                        ->whereIn('kind', ['addon', 'subdomain'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
                        ->whereRaw('LOWER(name) = ?', [$current->name])->exists();
                abort_unless($accountOwnsZone, 404);
            }
            if (! hash_equals($current->revision, $input['revision'])) {
                throw ValidationException::withMessages(['revision' => 'DNS records changed. Refresh and review again.']);
            }
            if (DnsOperation::where('dns_zone_id', $zone)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'A DNS change is pending. Wait for its result.']);
            }
            if (in_array($input['action'], ['edit', 'delete'], true)) {
                $old = collect($current->records ?? [])->firstWhere('id', $input['record_id']);
                if (! $old || ! ($old['editable'] ?? false) || ! in_array($old['type'] ?? '', ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'], true)) {
                    throw ValidationException::withMessages(['record_id' => 'This record changed or is protected. Refresh the zone.']);
                }
            }
            if ($input['action'] === 'bulk_delete') {
                foreach ($input['ids'] as $id) {
                    $selected = collect($current->records ?? [])->firstWhere('id', $id);
                    if (! $selected || ! ($selected['editable'] ?? false) || ! in_array($selected['type'] ?? '', ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'], true)) {
                        throw ValidationException::withMessages(['ids' => 'A selected record is protected or changed. Refresh the zone.']);
                    }
                }
            }
            $record = match ($input['action']) {
                'delete' => null,
                'multi_add' => ['text' => $input['records_text']],
                'text_edit' => ['text' => "; ASDIG EDITABLE RECORDS ONLY\n".$input['zone_text']],
                'bulk_delete' => ['ids' => $input['ids']],
                default => ['name' => $input['name'], 'type' => $input['type'], 'ttl' => (int) $input['ttl'], 'value' => $input['value']],
            };
            WorkerWake::afterCommit('dns');

            $payload = ['revision' => $current->revision, 'record_id' => in_array($input['action'], ['edit', 'delete'], true) ? $input['record_id'] : null, 'record' => $record];
            if ($workspaceAccountId !== null) {
                $payload['workspace_account_id'] = $workspaceAccountId;
            }
            $operation = DnsOperation::create(['dns_zone_id' => $zone, 'zone_name' => $current->name, 'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for DNS worker.', 'payload' => $payload]);

            return $operation;
        });

        return response()->json(['progress_url' => route('client.dns-editor.progress', $operation->id, absolute: false)], 202)->header('Cache-Control', 'no-store, private');
    }

    public function progress(Request $request, int $operation)
    {
        $row = DnsOperation::where('requested_by', $request->user()->id)->whereIn('action', ['add', 'edit', 'delete', 'multi_add', 'bulk_delete', 'text_edit'])->findOrFail($operation);
        $this->ownedZone($request, $row->dns_zone_id);

        return response()->json(['id' => $row->id, 'status' => $row->status, 'stage' => $row->stage, 'message' => match ($row->status) {
            'completed' => 'DNS change applied and verified. Public DNS caches may take time to update.','failed' => ($row->message ?: 'DNS change failed. Ask your administrator to review operation #'.$row->id.'.'),default => 'Applying DNS change…'
        }])->header('Cache-Control', 'no-store, private');
    }
}
