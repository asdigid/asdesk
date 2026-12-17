<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Http\Requests\StoreDnsRecordRequest;
use App\Models\AccountOperation;
use App\Models\DnsOperation;
use App\Models\DnsZone;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DnsZoneController extends Controller
{
    private function filters(Request $request, array $sorts): array
    {
        return $request->validate(['q' => ['nullable', 'string', 'max:253'], 'type' => ['nullable', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV', 'NS', 'SOA'])], 'state' => ['nullable', Rule::in(['editable', 'review'])], 'sort' => ['nullable', Rule::in($sorts)], 'direction' => ['nullable', Rule::in(['asc', 'desc'])], 'page' => ['nullable', 'integer', 'min:1', 'max:100000'], 'cleanup' => ['nullable', 'boolean'], 'cleanup_scope' => ['nullable', Rule::in(['candidates', 'unmanaged', 'all'])], 'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50])]]);
    }

    public function index(Request $request): View|Response
    {
        $filters = $this->filters($request, ['name', 'checked_at']);
        $zoneOperations = DnsOperation::query()->selectRaw('1')->whereColumn('dns_zone_id', 'dns_zones.id')->limit(1);
        $query = DnsZone::query()->where('message', '<>', 'Zone deleted from this server.')
            ->addSelect([
                'created_by_panel' => (clone $zoneOperations)->where('action', 'create_zone')->where('status', 'completed'),
                'has_pending_operation' => (clone $zoneOperations)->whereIn('status', ['queued', 'running']),
            ]);
        if ($request->filled('q')) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
        }
        if ($request->filled('state')) {
            $query->where('editable', $filters['state'] === 'editable');
        }
        $query->orderBy($filters['sort'] ?? 'name', $filters['direction'] ?? 'asc')->orderBy('id');

        $view = view('dns-zones-index', ['zones' => $query->paginate((int) ($filters['per_page'] ?? 25))->withQueryString(), 'filters' => $filters, 'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists()]);

        if ($request->header('X-ASDIG-DNS-Results') === 'zones') {
            return response($view->fragment('dns-zone-results'))->header('Cache-Control', 'no-store, private');
        }

        return $view;
    }

    public function providers(): View
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_providers')
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')->first(['result', 'finished_at']);

        return view('dns-providers', [
            'result' => $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null,
            'checkedAt' => $latest?->finished_at,
            'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists(),
            'zoneNames' => DnsZone::query()->where('editable', true)->orderBy('name')->limit(200)->pluck('name'),
        ]);
    }

    private function replicationReport(): array
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_advanced')
            ->where('status', 'succeeded')->whereNotNull('result')
            ->whereIn('payload->dns_mode', ['replication', 'replication_disable', 'replication_status', 'replication_notify'])
            ->latest('id')->first(['result', 'finished_at']);

        return [
            'replication' => $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null,
            'replicationCheckedAt' => $latest?->finished_at,
            'replicationZoneNames' => DnsZone::query()->where('message', '<>', 'Zone deleted from this server.')
                ->orderBy('name')->limit(200)->pluck('name'),
        ];
    }

    public function cluster(): View
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_cluster')
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')->first(['result', 'finished_at']);

        return view('dns-cluster', $this->replicationReport() + [
            'result' => $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null,
            'checkedAt' => $latest?->finished_at,
            'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists(),
            'zoneNames' => DnsZone::query()->where('editable', true)->orderBy('name')->limit(200)->pluck('name'),
        ]);
    }

    public function secondary(): View
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_secondary')
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')->first(['result', 'finished_at']);

        return view('dns-secondary', $this->replicationReport() + [
            'result' => $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null,
            'checkedAt' => $latest?->finished_at,
            'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists(),
            'zoneNames' => DnsZone::query()->where('editable', true)->orderBy('name')->limit(200)->pluck('name'),
        ]);
    }

    public function advanced(): View
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_advanced')
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')->first(['result', 'finished_at']);

        return view('dns-advanced', [
            'result' => $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null,
            'checkedAt' => $latest?->finished_at,
            'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists(),
            'zoneNames' => DnsZone::query()->where('message', '<>', 'Zone deleted from this server.')->orderBy('name')->limit(200)->pluck('name'),
        ]);
    }

    public function nameservers(): View
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_nameservers')
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')->first(['id', 'result', 'finished_at']);

        $saved = DB::table('server_settings_operations')->where('action', 'dns_nameserver_setup')
            ->where('status', 'succeeded')->latest('id')->first(['id', 'result']);
        $report = $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null;
        $pair = $saved ? (json_decode($saved->result, true, 512, JSON_THROW_ON_ERROR)['nameserver_pair'] ?? []) : [];
        if ($pair === []) {
            $pair = array_map(static fn (array $entry): array => ['name' => $entry['name'], 'ipv4' => $entry['a']['values'][0] ?? ''], $report['nameservers'] ?? []);
        }
        $currentReport = $latest && (! $saved || $latest->id > $saved->id);

        return view('dns-nameservers', [
            'result' => $currentReport ? $report : null,
            'nameserverPair' => $pair,
            'checkedAt' => $latest?->finished_at,
            'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists(),
            'zoneNames' => DnsZone::query()->where('editable', true)->orderBy('name')->limit(200)->pluck('name'),
        ]);
    }

    public function configuration(): View
    {
        $latest = DB::table('server_settings_operations')->where('action', 'dns_health')
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')->first(['result', 'finished_at']);

        return view('dns-configuration', [
            'result' => $latest ? json_decode($latest->result, true, 512, JSON_THROW_ON_ERROR) : null,
            'checkedAt' => $latest?->finished_at,
            'workerReady' => DB::table('server_settings_states')->where('id', 1)->exists(),
        ]);
    }

    public function create(): View
    {
        return view('dns-zone-create');
    }

    public function storeZone(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->input('name');
        if (is_string($input)) {
            $request->merge(['name' => strtolower(trim($input))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/'],
        ]);
        $operation = $this->queueZone($data['name'], $request->user()->id);

        if ($request->expectsJson()) {
            return response()->json(['url' => route('admin.dns.operations.show', $operation, absolute: false)], 202);
        }

        return redirect()->route('admin.dns.operations.show', $operation);
    }

    public function queueZone(string $name, int $actor): DnsOperation
    {
        return DB::transaction(function () use ($name, $actor): DnsOperation {
            DnsZone::query()->insertOrIgnore([
                'name' => $name, 'editable' => false, 'message' => 'Waiting for zone creation.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $zone = DnsZone::query()->where('name', $name)->lockForUpdate()->firstOrFail();
            if ($zone->editable || $zone->revision !== null) {
                throw ValidationException::withMessages(['name' => 'This zone already exists. Open it from DNS Zones.']);
            }
            if (DnsOperation::query()->where('dns_zone_id', $zone->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['name' => 'A DNS operation for this name is already pending.']);
            }

            WorkerWake::afterCommit('dns');

            return DnsOperation::query()->create([
                'dns_zone_id' => $zone->id, 'zone_name' => $name, 'action' => 'create_zone',
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the root DNS worker.',
                'requested_by' => $actor, 'payload' => [],
            ]);
        });
    }

    public function show(Request $request, DnsZone $dnsZone): View
    {
        ['filters' => $filters, 'records' => $records] = $this->recordListing($request, $dnsZone);

        $accountReviewId = $request->validate(['account_review' => ['sometimes', 'integer', 'min:1']])['account_review'] ?? null;
        $accountReview = $accountReviewId ? $this->accountBackupReview((int) $accountReviewId, $dnsZone) : null;

        $state = DB::table('server_settings_states')->find(1);
        $facts = json_decode($state->facts ?? '{}', true);
        $serverIpv4 = filter_var($facts['primary_ip'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ?: filter_var(parse_url(config('app.url'), PHP_URL_HOST), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);

        return view('dns-zone-show', ['workerReady' => $state !== null, 'serverIpv4' => $serverIpv4, 'accountReview' => $accountReview, 'zone' => $dnsZone, 'records' => $records, 'filters' => $filters, 'canDeleteZone' => $this->createdByPanel($dnsZone), 'operations' => DnsOperation::query()->where('dns_zone_id', $dnsZone->id)->latest('id')->limit(50)->get(['id', 'action', 'status', 'stage', 'message', 'created_at', 'started_at', 'finished_at']), 'busy' => DnsOperation::query()->where('dns_zone_id', $dnsZone->id)->whereIn('status', ['queued', 'running'])->exists()]);
    }

    public function recordListing(Request $request, DnsZone $dnsZone): array
    {
        $filters = $this->filters($request, ['name', 'type', 'ttl', 'cleanup_status']);
        $records = $this->filteredRecords($dnsZone, $filters);
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 25);

        return ['filters' => $filters, 'records' => new LengthAwarePaginator($records->forPage($page, $perPage), $records->count(), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()])];
    }

    private function filteredRecords(DnsZone $dnsZone, array $filters): Collection
    {
        $records = (! empty($filters['cleanup']) || ($filters['sort'] ?? '') === 'cleanup_status') ? $this->cleanupRecords($dnsZone) : collect($dnsZone->records ?? []);

        return $records->filter(function ($record) use ($filters): bool {
            return (empty($filters['cleanup']) || ($filters['cleanup_scope'] ?? 'candidates') === 'all' || (($filters['cleanup_scope'] ?? 'candidates') === 'unmanaged' ? ($record['cleanup_status'] ?? '') === 'Unmanaged' : ($record['cleanup_eligible'] ?? false))) && (empty($filters['q']) || str_contains(strtolower($record['name'].' '.$record['value']), strtolower($filters['q']))) && (empty($filters['type']) || $record['type'] === $filters['type']);
        })->sortBy('name')->sortBy($filters['sort'] ?? 'name', SORT_REGULAR, ($filters['direction'] ?? 'asc') === 'desc')->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function cleanupRecords(DnsZone $zone): Collection
    {
        $normalize = static fn (string $name): string => strtolower(rtrim($name, '.'));
        $current = HostingAccount::query()->pluck('primary_domain')->merge(HostingDomain::query()->pluck('name'))->map($normalize);
        $inUse = $current->merge($current->map(static fn (string $name): string => 'www.'.$name))->flip();
        $deleted = DomainOperation::query()->where('action', 'delete')->where('status', 'succeeded')->pluck('domain_name');
        foreach (AccountOperation::query()->where('action', 'delete')->where('status', 'succeeded')->get(['payload']) as $operation) {
            $name = $operation->payload['before']['primary_domain'] ?? null;
            if (is_string($name)) {
                $deleted->push($name);
            }
        }
        $deleted = $deleted->map($normalize);
        $deleted = $deleted->merge($deleted->map(static fn (string $name): string => 'www.'.$name))->flip();
        $dependencies = [];
        foreach (MailResource::query()->where('present', true)->pluck('name') as $resourceName) {
            $parts = explode('@', $resourceName);
            $dependencies[$normalize(end($parts))] = true;
        }
        foreach (DnsZone::query()->get(['records']) as $inventory) {
            foreach ($inventory->records ?? [] as $record) {
                if (in_array($record['type'], ['MX', 'SRV', 'NS', 'CNAME'], true)) {
                    $parts = preg_split('/\s+/', trim($record['value']));
                    $dependencies[$normalize(end($parts))] = true;
                }
                if (in_array($record['type'], ['MX', 'TXT'], true)) {
                    $dependencies[$normalize($record['name'])] = true;
                }
            }
        }

        return collect($zone->records ?? [])->map(function (array $record) use ($normalize, $inUse, $deleted, $dependencies): array {
            $name = $normalize($record['name']);
            $protected = ! ($record['editable'] ?? false) || ! in_array($record['type'], ['A', 'AAAA', 'CNAME'], true)
                || isset($dependencies[$name]) || preg_match('/\A(?:mail|smtp|imap|pop|pop3|webmail|autodiscover|autoconfig|ns[0-9]*|localhost)(?:\.|$)/', $name);
            $record['cleanup_status'] = isset($inUse[$name]) ? 'In use' : ($protected ? 'Protected / service' : (isset($deleted[$name]) ? 'Possible leftover' : 'Unmanaged'));
            $record['cleanup_eligible'] = $record['cleanup_status'] === 'Possible leftover';

            return $record;
        });
    }

    public function export(Request $request, DnsZone $dnsZone): StreamedResponse
    {
        $data = $request->validate(['format' => ['required', Rule::in(['csv', 'txt'])]]);
        $format = $data['format'];
        $filters = $this->filters($request, ['name', 'type', 'ttl', 'cleanup_status']);
        $records = $format === 'csv' ? $this->filteredRecords($dnsZone, $filters) : collect($dnsZone->records ?? []);
        $filename = preg_replace('/[^a-zA-Z0-9.-]/', '_', $dnsZone->name).'.'.$format;

        return response()->streamDownload(function () use ($records, $format): void {
            $stream = fopen('php://output', 'w');
            if ($format === 'csv') {
                fputcsv($stream, ['Name', 'Type', 'TTL (seconds)', 'Value'], ',', '"', '');
            }
            foreach ($records as $record) {
                if ($format === 'txt') {
                    fwrite($stream, $record['name']."\t".$record['ttl']."\tIN\t".$record['type']."\t".$record['value']."\n");
                } else {
                    $cells = array_map(static function (mixed $value): string {
                        $text = (string) $value;

                        return preg_match('/\A\s*[=+\-@]/u', $text) ? "'".$text : $text;
                    }, [$record['name'], $record['type'], $record['ttl'], $record['value']]);
                    fputcsv($stream, $cells, ',', '"', '');
                }
            }
            fclose($stream);
        }, $filename, ['Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function createdByPanel(DnsZone $zone): bool
    {
        return DnsOperation::query()->where('dns_zone_id', $zone->id)
            ->where('action', 'create_zone')->where('status', 'completed')->exists();
    }

    private const RESTORABLE_ACTIONS = ['add', 'edit', 'delete', 'multi_add', 'bulk_delete', 'text_edit', 'restore_zone'];

    public function restorePreview(Request $request, DnsOperation $dnsOperation): JsonResponse
    {
        abort_unless($dnsOperation->action === 'restore_preview' && $dnsOperation->status === 'completed'
            && $dnsOperation->requested_by === $request->user()->id, 404);

        return response()->json(['diff' => $dnsOperation->payload['diff'], 'revision' => $dnsOperation->payload['revision']])
            ->header('Cache-Control', 'no-store, private');
    }

    private function accountBackupReview(int $id, DnsZone $zone): ?AccountOperation
    {
        $review = AccountOperation::query()->where('action', 'restore_review')->where('status', 'succeeded')->find($id);
        $account = $review?->account;
        if (! $account || ! in_array($account->status, ['active', 'ssl_pending', 'suspended'], true)) {
            return null;
        }
        if ($account->primary_domain !== $zone->name && ! HostingDomain::query()
            ->where('hosting_account_id', $account->id)->where('name', $zone->name)->exists()) {
            return null;
        }
        $report = $review->payload['restore_review'] ?? [];

        return collect($report['components'] ?? [])->contains('name', 'dns-'.$zone->name.'.zone') ? $review : null;
    }

    public function store(StoreDnsRecordRequest $request, DnsZone $dnsZone): JsonResponse
    {
        $data = $request->validated();
        $operation = DB::transaction(function () use ($dnsZone, $data, $request): DnsOperation {
            $zone = DnsZone::query()->lockForUpdate()->findOrFail($dnsZone->id);
            if (! $zone->editable || $zone->revision !== $data['revision']) {
                throw ValidationException::withMessages(['revision' => 'Zone changed or editing is unavailable. Refresh the zone before continuing.']);
            }
            if (DnsOperation::query()->where('dns_zone_id', $zone->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another DNS change is pending for this zone. Wait for its result.']);
            }
            if (! empty($data['cleanup'])) {
                $eligible = $this->cleanupRecords($zone)->where('cleanup_eligible', true)->pluck('id')->all();
                if ($data['action'] !== 'bulk_delete' || array_diff($data['ids'] ?? [], $eligible)) {
                    throw ValidationException::withMessages(['ids' => 'Cleanup eligibility changed. Review the zone again before deleting records.']);
                }
            }
            $old = collect($zone->records ?? [])->firstWhere('id', $data['record_id'] ?? null);
            if (in_array($data['action'], ['edit', 'delete'], true) && (! $old || ! ($old['editable'] ?? false))) {
                throw ValidationException::withMessages(['record_id' => 'This record changed or is protected.']);
            }
            if (in_array($data['action'], ['delete', 'bulk_delete', 'delete_zone'], true) && ($data['confirmation'] ?? '') !== 'DELETE') {
                throw ValidationException::withMessages(['confirmation' => 'Type DELETE to confirm deletion.']);
            }
            if ($data['action'] === 'bulk_delete') {
                $records = collect($zone->records ?? [])->keyBy('id');
                foreach ($data['ids'] as $id) {
                    if (! isset($records[$id]) || ! ($records[$id]['editable'] ?? false)) {
                        throw ValidationException::withMessages(['ids' => 'A selected record changed or is protected. Refresh the zone.']);
                    }
                }
            }
            if ($data['action'] === 'delete_zone' && ! $this->createdByPanel($zone)) {
                throw ValidationException::withMessages(['action' => 'Only zones created with Add Zone can be deleted here.']);
            }
            if ($data['action'] === 'restore_preview' && isset($data['source']) && ! DnsOperation::query()->where('dns_zone_id', $zone->id)
                ->where('status', 'completed')->whereIn('action', self::RESTORABLE_ACTIONS)->whereKey($data['source'])->exists()) {
                throw ValidationException::withMessages(['source' => 'Choose a completed record change from this zone.']);
            }
            if ($data['action'] === 'restore_preview' && isset($data['account_review'])
                && ! $this->accountBackupReview((int) $data['account_review'], $zone)) {
                throw ValidationException::withMessages(['account_review' => 'Choose a verified account backup for this zone.']);
            }
            if ($data['action'] === 'restore_zone') {
                if ($data['confirmation'] !== 'RESTORE') {
                    throw ValidationException::withMessages(['confirmation' => 'Type RESTORE to confirm recovery.']);
                }
                $preview = DnsOperation::query()->where('dns_zone_id', $zone->id)->where('requested_by', $request->user()->id)
                    ->where('action', 'restore_preview')->where('status', 'completed')->find($data['review']);
                if (! $preview || ($preview->payload['revision'] ?? null) !== $zone->revision || empty($preview->payload['candidate_sha256'])) {
                    throw ValidationException::withMessages(['review' => 'Review the backup against the current zone before restoring.']);
                }
            }

            $record = match ($data['action']) {
                'delete', 'delete_zone' => null,
                'restore_preview' => isset($data['account_review']) ? ['account_review' => (int) $data['account_review']] : ['source' => (int) $data['source']],
                'restore_zone' => ['review' => (int) $data['review']],
                'multi_add' => ['text' => $data['records_text']],
                'text_edit' => ['text' => $data['zone_text']],
                'bulk_delete' => ['ids' => $data['ids']],
                default => ['name' => $data['name'], 'type' => $data['type'], 'ttl' => (int) $data['ttl'], 'value' => $data['value']],
            };

            WorkerWake::afterCommit('dns');

            return DnsOperation::query()->create(['dns_zone_id' => $zone->id, 'zone_name' => $zone->name, 'action' => $data['action'], 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the root DNS worker.', 'requested_by' => $request->user()->id, 'payload' => ['revision' => $zone->revision, 'record_id' => in_array($data['action'], ['edit', 'delete'], true) ? $data['record_id'] : null, 'record' => $record]]);
        });

        return response()->json(['url' => route('admin.dns.operations.show', $operation, absolute: false)], 202);
    }

    public function operation(DnsOperation $dnsOperation): View
    {
        return view('dns-operation', ['operation' => $dnsOperation]);
    }

    public function progress(DnsOperation $dnsOperation): JsonResponse
    {
        return response()->json($dnsOperation->only(['id', 'status', 'stage', 'message', 'zone_name', 'created_at', 'started_at', 'finished_at']))->header('Cache-Control', 'no-store, private');
    }

    public function setupProgress(DnsOperation $dnsOperation): JsonResponse
    {
        $steps = ['queued' => 'Queued', 'validation' => 'Validate all records', 'backup' => 'Back up zone', 'reload' => 'Apply and verify BIND', 'complete' => 'Complete'];
        if ($dnsOperation->action === 'restore_preview') {
            $steps = ['queued' => 'Queued', 'validation' => 'Validate recovery copy', 'complete' => 'Preview ready'];
        }
        $complete = $dnsOperation->status === 'completed';
        $busy = in_array($dnsOperation->status, ['queued', 'running'], true);
        $index = $complete ? count($steps) - 1 : (array_key_exists($dnsOperation->stage, $steps) ? array_search($dnsOperation->stage, array_keys($steps), true) : null);
        $rows = [];
        foreach ($steps as $key => $label) {
            $position = count($rows);
            $rows[] = ['key' => $key, 'label' => $label, 'state' => $complete || ($index !== null && $position < $index) ? 'done' : ($position === $index ? ($busy ? 'running' : 'failed') : 'waiting'), 'seconds' => null, 'started' => null];
        }

        return response()->json([
            'kind' => 'dns-operation', 'id' => $dnsOperation->id, 'name' => $dnsOperation->zone_name,
            'heading' => $dnsOperation->action === 'restore_preview' ? 'DNS restore preview' : ($busy ? 'Applying DNS changes' : ($complete ? 'DNS changes completed' : 'DNS changes stopped')),
            'status' => $complete ? 'completed' : ($busy ? $dnsOperation->status : 'failed'),
            'steps' => $rows, 'stage' => $dnsOperation->stage, 'index' => $index,
            'busy' => $busy, 'completed' => $complete, 'failed' => ! $busy && ! $complete, 'attention' => false,
            'message' => $dnsOperation->message, 'created' => $dnsOperation->created_at?->getTimestamp(),
            'finished' => $dnsOperation->finished_at?->getTimestamp(), 'server_now' => now()->getTimestamp(),
            'detail_url' => route('admin.dns.zones.show', $dnsOperation->dns_zone_id, absolute: false),
        ])->header('Cache-Control', 'no-store, private');
    }
}
