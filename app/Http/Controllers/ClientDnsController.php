<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterClientDomainsRequest;
use App\Models\DnsOperation;
use App\Models\DnsZone;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientDnsController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->is_active && ! $request->user()->is_admin, 403);
        $ids = $request->user()->clientAccounts()->whereIn('status', ['active', 'ssl_pending'])->pluck('id');
        $name = strtolower($request->validate(['name' => ['required', 'string', 'max:253']])['name']);
        $owned = HostingAccount::query()->whereIn('id', $ids)->where('primary_domain', $name)->exists()
            || HostingDomain::query()->whereIn('hosting_account_id', $ids)->where('name', $name)
                ->whereIn('kind', ['addon', 'alias'])->whereIn('status', ['active', 'dns_pending', 'ssl_pending'])->exists();
        abort_unless($owned, 404);

        app(DnsZoneController::class)->queueZone($name, $request->user()->id);

        return redirect()->route('client.domains.index', ['workspace' => 'dns', 'tab' => 'zones'])
            ->with('dns_zone_status', 'DNS zone creation queued. Refresh this page to check its status.');
    }

    public function index(FilterClientDomainsRequest $request): Response|JsonResponse|StreamedResponse
    {
        abort_unless($request->user()?->is_active && ! $request->user()->is_admin, 403);
        $filters = $request->validated();
        $filters['workspace'] = 'dns';
        $filters['tab'] = ($filters['tab'] ?? '') === 'zones' ? 'zones' : 'dns';
        $accounts = $request->user()->clientAccounts()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get();
        $accountIds = $accounts->pluck('id');
        if (! empty($filters['account'])) {
            abort_unless($accountIds->contains((int) $filters['account']), 404);
            $accountIds = collect([(int) $filters['account']]);
        }
        $names = $accounts->whereIn('id', $accountIds)->pluck('primary_domain')->merge(
            HostingDomain::query()->whereIn('hosting_account_id', $accountIds)->whereIn('kind', ['addon', 'subdomain', 'alias'])
                ->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])->pluck('name')
        )->unique()->values();
        $dnsZones = DnsZone::query()->whereIn('name', $names)->where('message', '<>', 'Zone deleted from this server.')
            ->orderBy('name')->get(['id', 'name', 'checked_at']);
        if ($filters['tab'] === 'zones') {
            $zoneDomains = $accounts->whereIn('id', $accountIds)->mapWithKeys(fn ($account): array => [$account->primary_domain => 'Primary domain']);
            foreach (HostingDomain::query()->whereIn('hosting_account_id', $accountIds)->whereIn('kind', ['addon', 'alias'])
                ->whereIn('status', ['active', 'dns_pending', 'ssl_pending'])->orderBy('name')->get(['name', 'kind']) as $domain) {
                $zoneDomains[$domain->name] = $domain->kind === 'alias' ? 'Domain alias' : 'Addon domain';
            }
            $zoneStates = DnsZone::query()->whereIn('name', $zoneDomains->keys())->get(['id', 'name', 'editable', 'revision', 'message'])->keyBy('name');
            $operations = DnsOperation::query()->whereIn('zone_name', $zoneDomains->keys())->where('action', 'create_zone')
                ->where('requested_by', $request->user()->id)->orderBy('id')->get(['zone_name', 'status'])->keyBy('zone_name');
            $availability = $filters['availability'] ?? '';
            $search = mb_strtolower($filters['q'] ?? '');
            $rows = $zoneDomains->map(function (string $type, string $name) use ($zoneStates, $operations): array {
                $zone = $zoneStates->get($name);
                $operation = $operations->get($name)?->status;
                $status = match (true) {
                    $zone?->editable || $zone?->revision !== null => 'available',
                    in_array($operation, ['queued', 'running'], true) => 'creating',
                    $operation === 'failed' => 'failed',
                    default => 'missing',
                };

                return compact('name', 'type', 'zone', 'status');
            })->filter(fn (array $row): bool => str_contains(mb_strtolower($row['name']), $search)
                && ($availability === '' || $row['status'] === $availability))
                ->sortKeys(descending: ($filters['direction'] ?? 'asc') === 'desc')->values();
            $perPage = (int) ($filters['per_page'] ?? 20);
            $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($rows->count() / $perPage)));
            $zones = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, [
                'path' => $request->url(), 'query' => $request->except('page'),
            ]);
            $data = compact('filters', 'zones') + ['canOpenReseller' => $request->user()->canAccessWorkspace('reseller')];

            if ($request->expectsJson()) {
                return response()->json(['html' => view('client-domains-content', $data)->render()])->header('Cache-Control', 'no-store, private');
            }

            return response()->view('client-domains', $data)->header('Cache-Control', 'no-store, private');
        }
        $zoneId = isset($filters['zone']) ? (int) $filters['zone'] : $dnsZones->first()?->id;
        if ($zoneId !== null) {
            abort_unless($dnsZones->contains('id', $zoneId), 404);
        }
        $zone = $zoneId === null ? null : DnsZone::query()->whereKey($zoneId)->whereIn('name', $names)->firstOrFail();
        $search = mb_strtolower($filters['q'] ?? '');
        $recordType = $filters['record_type'] ?? '';
        $filtered = collect($zone?->records ?? [])->filter(fn ($row): bool => is_array($row))
            ->map(function (array $row): array {
                $result = [];
                foreach (['name', 'type', 'ttl', 'value', 'id'] as $key) {
                    $result[$key] = is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
                }

                $result['editable'] = (bool) ($row['editable'] ?? false) && in_array($result['type'], ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'], true);

                return $result;
            })->filter(fn (array $row): bool => ($recordType === '' || $row['type'] === $recordType)
                && ($search === '' || str_contains(mb_strtolower($row['name'].' '.$row['value']), $search)))->values();
        if (($filters['download'] ?? '') === 'csv') {
            abort_if($zone === null, 404);

            return response()->streamDownload(function () use ($filtered, $zone): void {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Zone', 'Name', 'Type', 'TTL', 'Value'], escape: '');
                foreach ($filtered as $row) {
                    $values = [$zone->name, $row['name'], $row['type'], $row['ttl'], $row['value']];
                    fputcsv($output, array_map(fn (string $value): string => preg_match('/\A\s*[=+@\-\t\r]/u', $value) ? "'".$value : $value, $values), escape: '');
                }
                fclose($output);
            }, 'asdig-client-dns.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
        }
        $perPage = (int) ($filters['per_page'] ?? 20);
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($filtered->count() / $perPage)));
        $records = new LengthAwarePaginator($filtered->slice(($page - 1) * $perPage, $perPage)->values(), $filtered->count(), $perPage, $page, ['path' => $request->url(), 'query' => $request->except(['page', 'download'])]);
        $dnsCanEdit = $zone && app(ClientDnsEditorController::class)->canEdit($request, $zone);
        $facts = $dnsCanEdit ? json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true) : [];
        $serverIpv4 = filter_var($facts['primary_ip'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ?: filter_var(parse_url(config('app.url'), PHP_URL_HOST), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        $data = compact('dnsCanEdit', 'filters', 'accounts', 'dnsZones', 'zone', 'records', 'serverIpv4') + ['canOpenReseller' => $request->user()->canAccessWorkspace('reseller')];
        if ($request->expectsJson()) {
            return response()->json(['html' => view('client-domains-content', $data)->render()])->header('Cache-Control', 'no-store, private');
        }

        return response()->view('client-domains', $data)->header('Cache-Control', 'no-store, private');
    }
}
