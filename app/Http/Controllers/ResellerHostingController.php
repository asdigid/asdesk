<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Models\AccountOperation;
use App\Models\DnsOperation;
use App\Models\DnsZone;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResellerHostingController extends Controller
{
    public function show(Request $request, int $account, ClientDnsEditorController $editor, DnsZoneController $dns): View
    {
        $reseller = Reseller::forLogin($request->user());
        $hosting = $reseller->accounts()->findOrFail($account);
        $canDns = $reseller->allows('dns_view') || $reseller->allows('dns_edit');
        $canSsl = $reseller->allows('ssl');
        $tab = $request->query('tab', 'dns');
        abort_unless(($tab === 'dns' && $canDns) || ($tab === 'ssl' && $canSsl), 403);

        $domains = HostingDomain::query()->where('hosting_account_id', $account)
            ->whereIn('kind', ['addon', 'subdomain'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
            ->orderBy('name')->get();
        $names = $domains->pluck('name')->prepend($hosting->primary_domain);
        if ($tab === 'dns' && $request->has('zone')) {
            $name = $request->query('zone');
            abort_unless($names->containsStrict($name), 404);
            $names = collect([$name]);
        }

        $zones = $tab === 'dns' ? DnsZone::query()->whereIn('name', $names)
            ->where('message', '<>', 'Zone deleted from this server.')->get()
            ->filter(fn (DnsZone $zone): bool => $editor->zoneIsExclusive($request, $zone))->keyBy('name') : collect();
        $dnsEditable = $zones->filter(fn (DnsZone $zone): bool => $reseller->allows('dns_edit') && $zone->editable && preg_match('/\A[a-f0-9]{64}\z/', $zone->revision ?? ''))->keys();
        $sslTargets = $domains->mapWithKeys(fn (HostingDomain $domain): array => ['site-'.$domain->id => $domain])
            ->prepend($hosting, 'account-'.$account);
        $facts = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
        $sharedIp = $facts['primary_ip'] ?? null;
        $certificates = collect($facts['ssl_workspace']['rows'] ?? [])->keyBy('id')->only($sslTargets->keys()->all());
        $recentDns = DnsOperation::query()->whereIn('dns_zone_id', $zones->pluck('id'))
            ->where('requested_by', $request->user()->id)->latest('id')->limit(10)->get();
        $recentSsl = $tab === 'ssl' ? DB::table('server_settings_operations')->where('action', 'ssl_website_renew')
            ->where('requested_by', $request->user()->id)->whereIn('payload->target', $sslTargets->keys())
            ->latest('id')->limit(10)->get(['id', 'status', 'message', 'created_at']) : collect();
        $recentIssuance = $tab === 'ssl' ? AccountOperation::query()->where('hosting_account_id', $account)
            ->where('requested_by', $request->user()->id)->whereIn('action', ['ssl', 'edit'])->latest('id')->limit(10)->get()
            ->concat(DomainOperation::query()->whereIn('hosting_domain_id', $domains->pluck('id'))
                ->where('requested_by', $request->user()->id)->where('action', 'ssl')->latest('id')->limit(10)->get()) : collect();

        $dnsListings = $zones->map(fn (DnsZone $zone): array => $dns->recordListing($request, $zone));

        return view('reseller-hosting', compact('reseller', 'hosting', 'tab', 'domains', 'zones', 'canDns', 'canSsl',
            'sslTargets', 'certificates', 'recentDns', 'recentSsl', 'recentIssuance', 'dnsEditable', 'sharedIp', 'names', 'dnsListings'));
    }

    public function dnsRecord(Request $request, int $account, int $zone, ClientDnsEditorController $editor): JsonResponse|RedirectResponse
    {
        return $editor->store($request, $zone);
    }

    public function exportDns(Request $request, int $account, int $zone, ClientDnsEditorController $editor, DnsZoneController $dns): StreamedResponse|JsonResponse
    {
        $visibleZone = $editor->ownedZone($request, $zone);
        abort_unless($editor->zoneIsExclusive($request, $visibleZone), 404);

        if ($request->has('operation')) {
            $input = $request->validate(['operation' => ['required', 'integer', 'min:1']]);
            $operation = DnsOperation::query()->where('dns_zone_id', $visibleZone->id)
                ->where('requested_by', $request->user()->id)
                ->where('payload->reseller_account', $account)
                ->findOrFail($input['operation']);

            return $dns->setupProgress($operation);
        }

        return $dns->export($request, $visibleZone);
    }

    public function ssl(Request $request, int $account, AccountOperationController $operations): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'target' => ['required', 'string', 'regex:/\A(?:account|site)-[1-9][0-9]{0,17}\z/'],
        ]);
        $actor = $request->user()->id;
        $tracking = DB::transaction(function () use ($request, $account, $operations, $data, $actor): array {
            $hosting = HostingAccount::query()->lockForUpdate()->findOrFail($account);
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($hosting->reseller_id === $reseller->id, 404);
            abort_unless($reseller->allows('ssl'), 403);
            abort_unless(in_array($hosting->status, ['active', 'ssl_pending'], true), 409);
            [$kind, $id] = explode('-', $data['target']);
            if ($kind === 'account') {
                abort_unless((int) $id === $account, 404);
                $target = $hosting;
            } else {
                $target = HostingDomain::query()->where('hosting_account_id', $account)
                    ->whereIn('kind', ['addon', 'subdomain'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
                    ->lockForUpdate()->findOrFail($id);
            }

            if (AccountOperation::query()->where('hosting_account_id', $account)->whereIn('status', ['queued', 'running'])->exists()
                || ($kind === 'site' && DomainOperation::query()->where('hosting_domain_id', $target->id)->whereIn('status', ['queued', 'running'])->exists())) {
                throw ValidationException::withMessages(['target' => 'An operation is already in progress for this account or domain.']);
            }

            if ($target->ssl_status === 'issued') {
                DB::table('server_settings_states')->insertOrIgnore(['id' => 1, 'facts' => '{}', 'checked_at' => now()->subMinutes(5)]);
                DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
                if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                    throw ValidationException::withMessages(['target' => 'A server operation is in progress. Try again after it finishes.']);
                }
                $operationId = DB::table('server_settings_operations')->insertGetId([
                    'requested_by' => $actor, 'action' => 'ssl_website_renew', 'status' => 'queued', 'stage' => 'queued',
                    'message' => 'Waiting for certificate renewal verification.',
                    'payload' => json_encode(['target' => $data['target'], 'reseller_account' => $account], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                WorkerWake::afterCommit('server-settings');
                $queue = 'server';
            } elseif ($kind === 'account') {
                $operationId = $operations->enqueueDelegatedSsl($hosting, $actor)->id;
                $queue = 'account';
            } else {
                $operationId = DomainOperation::query()->create([
                    'hosting_domain_id' => $target->id, 'domain_name' => $target->name, 'action' => 'ssl',
                    'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the certificate worker.', 'requested_by' => $actor,
                    'payload' => [
                        'before' => $target->only(['id', 'hosting_account_id', 'name', 'kind', 'document_root', 'php_version', 'ssl_requested', 'parent_domain']),
                        'changes' => ['reseller_account' => $account], 'confirmation' => '',
                    ],
                ])->id;
                WorkerWake::afterCommit('domains');
                $queue = 'domain';
            }
            $reseller->record($actor, 'SSL operation queued for '.$data['target'].' on '.$hosting->username);

            return ['queue' => $queue, 'operation' => $operationId, 'account' => $account];
        }, 3);

        if ($request->expectsJson()) {
            return response()->json(['progress_url' => route('reseller.workspace.show', ['section' => 'ssl', ...$tracking], absolute: false)], 202);
        }

        return to_route('reseller.hosting.show', ['account' => $account, 'tab' => 'ssl'])->with('status', 'SSL operation queued.');
    }

    public function backup(Request $request, int $account, AccountOperationController $operations): RedirectResponse|JsonResponse
    {
        $operation = DB::transaction(function () use ($request, $account, $operations): AccountOperation {
            $hosting = HostingAccount::query()->lockForUpdate()->findOrFail($account);
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($hosting->reseller_id === $reseller->id, 404);
            abort_unless($reseller->allows('backup') && $hosting->clientBackupEnabled(), 403);
            $operation = $operations->enqueueDelegatedBackup($hosting, $request->user()->id);
            $reseller->record($request->user()->id, 'Backup queued for '.$hosting->username.' (#'.$operation->id.')');

            return $operation;
        }, 3);

        if ($request->expectsJson()) {
            return $operations->resellerQueuedResponse($operation);
        }

        return to_route('reseller.workspace.show', 'backups')->with('status', 'Backup queued.');
    }

    public function nameservers(Request $request): RedirectResponse
    {
        $host = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i';
        $data = $request->validate([
            'ns1' => ['required_with:ns2', 'nullable', 'string', 'max:253', 'regex:'.$host],
            'ns2' => ['required_with:ns1', 'nullable', 'string', 'max:253', 'regex:'.$host],
        ]);
        $nameservers = isset($data['ns1']) ? [strtolower($data['ns1']), strtolower($data['ns2'])] : null;
        if ($nameservers && $nameservers[0] === $nameservers[1]) {
            throw ValidationException::withMessages(['ns2' => 'Use two distinct nameservers.']);
        }
        DB::transaction(function () use ($request, $nameservers): void {
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($reseller->allows('nameservers'), 403);
            $reseller->forceFill(['nameservers' => $nameservers])->save();
            $reseller->record($request->user()->id, 'Updated provisioning nameserver defaults');
        }, 3);

        return to_route('reseller.workspace.show', 'nameservers')->with('status', 'Nameserver defaults saved for new accounts.');
    }
}
