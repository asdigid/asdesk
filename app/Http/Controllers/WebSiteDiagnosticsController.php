<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class WebSiteDiagnosticsController extends Controller
{
    public const HOST = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/';

    private static function primarySites(): Builder
    {
        return DB::table('hosting_accounts')->whereIn('status', ['active', 'ssl_pending']);
    }

    private static function additionalSites(): Builder
    {
        return DB::table('hosting_domains as domain')->join('hosting_accounts as account', 'account.id', '=', 'domain.hosting_account_id')
            ->whereIn('account.status', ['active', 'ssl_pending'])
            ->whereIn('domain.status', ['active', 'ssl_pending'])->whereIn('domain.kind', ['addon', 'subdomain']);
    }

    public static function viewData(): array
    {
        $check = DB::table('server_settings_operations')->where('action', 'web_scan')->whereNotNull('payload->site_kind')
            ->latest('id')->first(['id', 'status', 'message', 'payload', 'result']);

        return [
            'siteCheck' => $check,
            'siteCheckDomain' => $check ? json_decode($check->payload, true, flags: JSON_THROW_ON_ERROR)['site_domain'] ?? null : null,
            'siteCheckResult' => $check?->result ? (json_decode($check->result, true, flags: JSON_THROW_ON_ERROR)['site_diagnostics'] ?? null) : null,
            'diagnosticSites' => self::siteNames(),
        ];
    }

    public static function siteNames(): Collection
    {
        return self::primarySites()->orderBy('primary_domain')->limit(150)->pluck('primary_domain')
            ->merge(self::additionalSites()->orderBy('domain.name')->limit(150)->pluck('domain.name'))->unique()->sort();
    }

    public static function resolveSite(string $name): array
    {
        $primary = self::primarySites()->where('primary_domain', $name)->limit(2)->pluck('id');
        $additional = self::additionalSites()->where('domain.name', $name)->limit(2)->pluck('domain.id');
        if ($primary->count() + $additional->count() !== 1) {
            throw ValidationException::withMessages(['website' => 'Choose one active ASDesk website.']);
        }

        return [
            'site_kind' => $primary->isNotEmpty() ? 'account' : 'domain',
            'site_id' => (int) ($primary->first() ?? $additional->first()),
            'site_domain' => $name,
        ];
    }

    public function __invoke(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'website' => ['required', 'string', 'max:253', 'regex:'.self::HOST],
            'path' => ['prohibited'], 'url' => ['prohibited'], 'command' => ['prohibited'], 'payload' => ['prohibited'],
        ]);

        $id = DB::transaction(function () use ($request, $input): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if ($state === null || DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['website' => 'Wait until the server settings worker is ready and has finished its current operation.']);
            }

            $site = self::resolveSite($input['website']);

            $rateKey = 'web-site-diagnostics:'.$request->user()->getAuthIdentifier();
            if (RateLimiter::tooManyAttempts($rateKey, 5)) {
                $seconds = RateLimiter::availableIn($rateKey);
                throw ValidationException::withMessages(['website' => "You can run five website checks per minute. Try again in {$seconds} seconds."])
                    ->redirectTo(route('admin.web-server.index', ['tab' => 'domains']))->status(429);
            }

            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id,
                'action' => 'web_scan',
                'status' => 'queued',
                'stage' => 'queued',
                'message' => 'Waiting to check the selected website.',
                'payload' => json_encode($site, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            RateLimiter::hit($rateKey, 60);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'progress_url' => route('admin.setup-progress.server-operation', $id, absolute: false),
            ], 202);
        }

        return to_route('admin.web-server.index', ['tab' => 'domains']);
    }
}
