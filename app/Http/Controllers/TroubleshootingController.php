<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class TroubleshootingController extends Controller
{
    public function client(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->is_admin && $user->clientAccounts()->exists(), 403);

        return $this->show($request, DB::table('hosting_accounts')->whereIn('id', $user->clientAccounts()->select('id')), false);
    }

    public function admin(Request $request): Response
    {
        return $this->show($request, DB::table('hosting_accounts'), true);
    }

    private function show(Request $request, Builder $accounts, bool $admin): Response
    {
        $primary = (clone $accounts)->selectRaw("id, 'account' as source, username as owner, primary_domain as name, document_root, ssl_status");
        $additional = DB::table('hosting_domains as d')->join('hosting_accounts as a', 'a.id', '=', 'd.hosting_account_id')
            ->whereIn('a.id', $accounts->select('id'))
            ->selectRaw("d.id, 'site' as source, a.username as owner, d.name, d.document_root, d.ssl_status");
        $sites = $primary->unionAll($additional)->orderBy('name')->get()->keyBy(fn ($site) => $site->source.'-'.$site->id);
        $selection = $request->query('site');
        abort_unless($selection === null || (is_string($selection) && $sites->has($selection)), 404);

        if ($selection !== null && ! $admin) {
            $allowed = RateLimiter::attempt('client-website-checks:'.$request->user()->id, 20, static fn () => true, 60);
            abort_unless($allowed, 429, 'Too many website checks. Try again in a minute.');
        }

        $facts = ($admin || $selection !== null)
            ? json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true)
            : [];
        $site = $selection === null ? null : $sites->get($selection);
        $certificate = $site === null ? null : collect($facts['ssl_workspace']['rows'] ?? [])->first(
            fn ($row) => ($row['id'] ?? null) === $selection && ($row['hostname'] ?? null) === $site->name && ($row['owner'] ?? null) === $site->owner
        );
        $inventory = $facts['startup_services'] ?? $facts['service_monitor'] ?? [];

        return response()->view($admin ? 'admin-troubleshooting' : 'client-troubleshooting', [
            'admin' => $admin,
            'sites' => $sites,
            'selection' => $selection,
            'site' => $site,
            'addresses' => $site === null ? null : $this->resolve($site->name),
            'rootReadable' => $site === null ? false : $this->readableRoot($site),
            'expires' => $certificate ? strtotime($certificate['notAfter'] ?? '') : false,
            'certificateCheckedAt' => $facts['ssl_workspace']['checked_at'] ?? null,
            'serviceCheckedAt' => $inventory['checked_at'] ?? null,
            'services' => $admin ? collect($inventory['services'] ?? [])->filter(fn ($service) => ! empty($service['installed'])) : [],
            'failures' => $admin ? DB::table('account_operations')->where('status', 'failed')
                ->orderByDesc('updated_at')->limit(10)->get(['id', 'action', 'updated_at']) : [],
            'canOpenReseller' => ! $admin && $request->user()->canAccessWorkspace('reseller'),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function resolve(string $hostname): ?array
    {
        if (! filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! str_contains($hostname, '.')) {
            return null;
        }

        $records = @dns_get_record(rtrim($hostname, '.').'.', DNS_A | DNS_AAAA);

        return $records === false ? null : array_values(array_unique(array_filter(array_map(
            fn ($record) => $record['ip'] ?? $record['ipv6'] ?? null,
            $records
        ))));
    }

    private function readableRoot(object $site): bool
    {
        if (! preg_match('/\A[a-z_][a-z0-9_-]*\z/i', $site->owner) || ! is_string($site->document_root)) {
            return false;
        }

        $home = '/home/'.$site->owner;
        $root = str_starts_with($site->document_root, $home.'/') ? realpath($site->document_root) : false;

        return $root !== false && str_starts_with($root, $home.'/') && is_dir($root) && is_readable($root) && is_executable($root);
    }
}
