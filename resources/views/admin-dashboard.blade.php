@extends(request()->boolean('dashboard_cards') ? 'dashboard-fragment' : 'admin-layout')
@section('title', 'Overview')
@section('content')
<div data-dashboard-overview class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Overview</h1>
            <p class="mt-1 text-sm text-slate-600">Welcome back, {{ auth()->user()->name }}. Administrator access is ready.</p>
            <p data-dashboard-update="overview-time" class="mt-1 text-xs text-slate-500">Updated {{ $checkedAt->copy()->setTimezone('Asia/Jakarta')->format('d M, H:i:s') }} WIB</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.first-run.show', absolute: false) }}" class="rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm text-blue-700">Server Setup</a>
            <span data-dashboard-refresh-status role="status" class="self-center text-xs text-slate-600"></span>
            <a data-dashboard-refresh href="{{ route('admin.dashboard') }}" class="rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm text-blue-700">Refresh Overview</a>
        </div>
    </div>

@php
    $overviewTime = static fn (string $value): string => \Illuminate\Support\Carbon::parse($value, 'UTC')
        ->setTimezone('Asia/Jakarta')->format('d M, H:i').' WIB';
    $healthMaintenanceController = \App\Http\Controllers\ServiceHealthMaintenanceController::class;
    $healthWindows = array_filter($healthMaintenanceController::windows(), fn (array $window): bool => $window['ends'] > time());
    $healthLabels = $healthMaintenanceController::CHECKS;
    $healthTimezone = new \DateTimeZone('Asia/Jakarta');
    $healthTime = fn (int $epoch): string => (new \DateTimeImmutable('@'.$epoch))->setTimezone($healthTimezone)->format('d M H:i');
    $healthPath = '/var/lib/asdesk-health/snapshot.json';
    $healthJson = is_readable($healthPath) ? @file_get_contents($healthPath, length: 65536) : false;
    $health = is_string($healthJson) ? json_decode($healthJson, true, 16) : null;
    $healthReady = is_int($health['checked_at_epoch'] ?? null) && is_array($health['checks'] ?? null);
    $healthStale = $healthReady && $health['checked_at_epoch'] < time() - 240;
    $healthChecks = collect($healthReady ? $health['checks'] : [])
        ->reject(fn (array $check): bool => ($check['status'] ?? null) === 'Disabled');
    [$healthyChecks, $problemChecks] = $healthChecks->partition(fn (array $check): bool => ($check['status'] ?? null) === 'Healthy');
    $recentFailures = collect($queues)->sum('failed');
    $olderFailures = max(0, collect($queues)->sum('needsReview') - $recentFailures);
@endphp
    <div data-dashboard-update="attention">
    @if ($healthStale || $problemChecks->isNotEmpty() || $recentFailures || $olderFailures)
        <aside class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" aria-label="Needs attention">
            <strong>Needs attention</strong>
            @if ($healthStale)
                <a class="underline" href="#service-health-heading">Health data is stale</a>
            @endif
            @foreach ($problemChecks as $check)
                <a class="underline" href="#service-health-heading">{{ $check['label'] }} · {{ $check['status'] }}{{ $healthStale ? ' (last check)' : '' }}</a>
            @endforeach
            @if ($recentFailures)
                <a class="underline" href="{{ route('admin.operation-review.index', ['module' => 'all', 'period' => '24h']) }}">{{ number_format($recentFailures) }} unresolved in the last 24 hours</a>
            @endif
            @if ($olderFailures)
                <a class="underline" href="{{ route('admin.operation-review.index', ['module' => 'all']) }}">{{ number_format($olderFailures) }} older unresolved · Review all</a>
            @endif
        </aside>
    @endif
    </div>
    <div data-dashboard-top class="grid gap-4 xl:grid-cols-2">
        @include('service-health')
        @include('dashboard-resources')
    </div>

    <style>
        [data-dashboard-update="attention"]:not(:has(aside)) { display: none; }
        #main-content [data-dashboard-overview] :is(a, button, summary).text-blue-700 { color: var(--color-text); }
        #main-content [data-dashboard-overview] :is(a, button).text-blue-700.border-blue-200 { border-color: var(--color-border); }
        #main-content [data-dashboard-overview] :is(a, button).text-blue-700.border-blue-200:hover { background-color: var(--color-active-bg); }
        #main-content .dashboard-icon-heading { display: flex; align-items: center; gap: .5rem; }
        #main-content .dashboard-icon-heading > svg { width: 1rem; height: 1rem; flex: none; color: var(--color-text); }
        #main-content .dashboard-usage-bar {
            appearance: none;
            display: block;
            width: 100%;
            height: .625rem;
            margin-top: .25rem;
            overflow: hidden;
            border: 0;
            border-radius: 999px;
            background: var(--color-active-bg);
            color: var(--color-text);
        }
        #main-content .dashboard-usage-bar::-webkit-progress-bar { background: var(--color-active-bg); }
        #main-content .dashboard-usage-bar::-webkit-progress-value { background: var(--color-surface-subtle); border-radius: 999px; }
        #main-content .dashboard-usage-bar::-moz-progress-bar { background: var(--color-surface-subtle); border-radius: 999px; }
        #main-content [data-maintenance-dialog] .maintenance-checks { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        #main-content :is([data-dashboard-top] > section) { display: flex; flex-direction: column; }
        #main-content .dashboard-top-scroll { overflow: auto; max-height: 24rem; min-height: 0; }
        @media (min-width: 1280px) {
            #main-content :is([data-dashboard-top] > section) { height: 25rem; }
            #main-content .dashboard-top-scroll { flex: 1 1 auto; max-height: none; }
        }
        #main-content [data-dashboard-hosting][aria-label="Hosting summary"] { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        @media (min-width: 640px) {
            #main-content [data-dashboard-hosting][aria-label="Hosting summary"] { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        }
        #main-content [data-dashboard-hosting] { gap: .5rem; background: transparent; border: 0; overflow: visible; }
        #main-content [data-dashboard-hosting] > a { border: 1px solid var(--color-border); border-radius: .5rem; background: var(--color-surface-subtle); }
        #main-content [data-dashboard-hosting] > a:hover { border-color: var(--color-blue-300); background: var(--asdig-accent-soft); }
        #main-content [data-dashboard-health="Healthy"] { background: var(--color-surface-subtle); }
        #main-content [data-dashboard-health="Degraded"] { background: var(--color-warning-bg); }
        #main-content [data-dashboard-health="Down"] { background: var(--color-danger-bg); }
        #main-content [data-dashboard-operations] #service-monitor-workspace { display: flex; flex-direction: column; }
        #main-content [data-dashboard-service-scroll] { overflow: auto; max-height: 24rem; }
        #main-content [data-dashboard-service-scroll] :is(th, td):nth-child(4) { width: 1%; text-align: right; }
        #main-content #service-monitor-workspace [data-dashboard-service-scroll] .service-actions {
            display: inline-flex;
            flex-wrap: nowrap;
            min-width: max-content;
            white-space: nowrap;
        }
        #main-content [data-dashboard-operations] { min-width: 0; grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 1280px) { #main-content [data-dashboard-operations] { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        #main-content [data-dashboard-service-scroll] thead { position: sticky; top: 0; z-index: 1; }
        @media (min-width: 1280px) {
            #main-content [data-dashboard-service-scroll] { flex: 1 1 0; min-height: 0; max-height: none; contain: size; }
        }
        #main-content .maintenance-checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(9rem, 100%), 1fr)); gap: .5rem; }
        #main-content .maintenance-check { position: relative; display: block; padding: .75rem 2rem .75rem .75rem; border: 1px solid var(--color-border); border-radius: .5rem; cursor: pointer; }
        #main-content .maintenance-check input { position: absolute; opacity: 0; }
        #main-content .maintenance-check:has(input:focus-visible) { outline: 2px solid var(--asdig-accent); outline-offset: 2px; }
        #main-content .maintenance-check:has(input:checked) { background: var(--asdig-accent-soft); border-color: var(--color-blue-300); color: var(--asdig-accent-hover); }
        #main-content .maintenance-mark { position: absolute; inset: .5rem .6rem auto auto; visibility: hidden; }
        #main-content .maintenance-check input:checked ~ .maintenance-mark { visibility: visible; }
        #main-content .maintenance-fields { display: grid; gap: .75rem; }
        #main-content .maintenance-field-row { display: grid; gap: .75rem; }
        @media (min-width: 640px) {
            #main-content .maintenance-field-row--dates { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            #main-content .maintenance-field-row--submit { grid-template-columns: minmax(0, 1fr) auto; align-items: end; }
        }
        #main-content .maintenance-fields label, #main-content .maintenance-fields input, #main-content .maintenance-fields button { display: block; width: 100%; min-width: 0; }
        #main-content [data-maintenance-dialog] { position: fixed; inset: 0; margin: auto; width: min(34rem, calc(100% - 2rem)); max-height: 85dvh; overflow: auto; }
        #main-content [data-maintenance-dialog]::backdrop { background: color-mix(in srgb, var(--color-overlay) 40%, transparent); }
        #main-content [data-maintenance-notice]:empty { display: none; }
        /* Maintenance dialog text sizes */
        #main-content [data-maintenance-dialog],
        #main-content [data-maintenance-dialog] :is(h3, legend, label, input:not([type="checkbox"]), button) {
            font-size: .875rem;
            line-height: 1.4;
        }
        #main-content [data-maintenance-dialog] :is(legend, .maintenance-fields label) {
            font-size: .75rem;
        }
    </style>
    <div class="grid items-start gap-4 xl:grid-cols-2">
        <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="dashboard-backup-status">
            <h2 id="dashboard-backup-status" class="font-semibold">Backup Status</h2>
            <div data-dashboard-update="backups" data-refresh-seconds="30">
            @include('dashboard-checked', ['at' => $checkedAt])
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex flex-wrap justify-between gap-x-4">
                    <dt class="text-slate-600">Last successful account backup</dt>
                    <dd>{{ $backupStatus['lastSuccess'] ? $overviewTime($backupStatus['lastSuccess']) : 'No success recorded' }}</dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4">
                    <dt class="text-slate-600">Latest scheduled backup request</dt>
                    <dd @class(['font-semibold text-red-800' => $backupStatus['latestScheduled']?->status === 'failed'])>
                        @if ($backupStatus['latestScheduled'])
                            {{ ucfirst($backupStatus['latestScheduled']->status) }} · {{ $overviewTime($backupStatus['latestScheduled']->created_at) }}
                        @else
                            No request recorded
                        @endif
                    </dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4">
                    <dt class="text-slate-600">Next scheduled run</dt>
                    <dd>{{ $backupStatus['nextRun'] ? $overviewTime($backupStatus['nextRun']) : ($backupStatus['scheduleEnabled'] ? 'Not recorded' : 'No enabled schedule') }}</dd>
                </div>
            </dl>
            </div>
            <div class="mt-3 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                <a class="text-blue-700 hover:underline" href="{{ route('admin.account-backups.index') }}">Account backups</a>
                <a class="text-blue-700 hover:underline" href="{{ route('admin.scheduled-backups.index') }}">Backup schedule</a>
            </div>
        </section>
        @include('dashboard-maintenance-windows')
        <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4">
            <h2 class="dashboard-icon-heading mb-3 font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 4h18v6H3zm0 10h18v6H3zm4-7h.01M7 17h.01"/></svg><span>Hosting summary</span></h2>
            <div data-dashboard-update="hosting">
            @include('dashboard-checked', ['at' => $checkedAt])
            <section data-dashboard-hosting aria-label="Hosting summary" class="grid grid-cols-2 gap-3 xl:grid-cols-4">
                @foreach ($cards as $card)
                    <a href="{{ route($card['route']) }}" class="rounded-xl border border-slate-200 bg-white p-4 hover:border-blue-300">
                        <p class="text-sm text-slate-500">{{ $card['label'] }}</p>
                        <p class="mt-1 text-2xl font-semibold">{{ number_format($card['value']) }}</p>
                    </a>
                @endforeach
            </section>
            </div>
        </section>
    </div>

    <div data-dashboard-operations class="grid gap-4 xl:grid-cols-2">
        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="p-4">
                <h2 id="dashboard-operation-queues" class="dashboard-icon-heading font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m3 6 1 1 2-2m-3 7 1 1 2-2m-3 7 1 1 2-2M9 6h12M9 12h12M9 18h12"/></svg><span>Operation queues</span></h2>
                <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                    <p class="text-slate-500">Both counts show unresolved failures. Needs review includes older failures.</p>
                    <a href="{{ route('admin.operation-review.index', ['module' => 'server', 'status' => 'resolved']) }}" class="text-blue-700 hover:underline">Resolution history</a>
                </div>
            </div>
            <div data-dashboard-update="queues">
            @include('dashboard-checked', ['at' => $checkedAt])
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600"><tr><th scope="col" class="p-3">Module</th><th scope="col" class="p-3 text-center">Queued</th><th scope="col" class="p-3 text-center">Running</th><th scope="col" class="p-3 text-center">Failed · 24h</th><th scope="col" class="p-3 text-center">Needs review</th></tr></thead>
                    <tbody>
                        @foreach ($queues as $queue)
                            <tr class="border-t border-slate-100">
                                <td class="p-3"><a href="{{ route($queue['route']) }}" class="text-blue-700">{{ $queue['label'] }}</a></td>
                                <td class="p-3 text-center tabular-nums">{{ number_format($queue['queued']) }}</td>
                                <td class="p-3 text-center tabular-nums">{{ number_format($queue['running']) }}</td>
                                <td class="p-3 text-center tabular-nums">
                                    @if ($queue['failed'])
                                        <a href="{{ route('admin.operation-review.index', ['module' => $queue['reviewModule'], 'period' => '24h']) }}" class="inline-block px-2 py-1 font-semibold text-red-800 underline" aria-label="{{ number_format($queue['failed']) }} unresolved failures in the last 24 hours for {{ $queue['label'] }}">{{ number_format($queue['failed']) }}</a>
                                    @else
                                        0
                                    @endif
                                </td>
                                <td class="p-3 text-center tabular-nums">
                                    @if ($queue['needsReview'])
                                        <a href="{{ route('admin.operation-review.index', $queue['reviewModule']) }}" class="inline-block px-2 py-1 text-blue-700 underline" aria-label="Review failures for {{ $queue['label'] }}">{{ number_format($queue['needsReview']) }}</a>
                                    @else
                                        0
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            </div>
        </section>

        <section id="service-monitor-workspace" data-startup="true" data-compact="true"
            data-status-url="{{ route('admin.service-monitor.status', ['dashboard' => 1], absolute: false) }}"
            data-store-url="{{ route('admin.service-monitor.store', absolute: false) }}"
            data-csrf="{{ csrf_token() }}" class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="dashboard-icon-heading font-semibold">@include('admin-menu-icon', ['iconLabel' => 'Settings'])<span>Services</span></h2>
                    <div class="flex flex-wrap items-center gap-3 text-xs">
                        <button id="services-refresh" type="button" class="rounded-lg border border-slate-200 px-3 py-1 text-blue-700">Refresh Status</button>
                        <a href="{{ route('admin.service-monitor.index') }}" class="text-blue-700">Service Manager</a>
                    </div>
                </div>
                @php($serviceCheckEpoch = $serviceCheckedAt ? \Illuminate\Support\Carbon::parse($serviceCheckedAt)->getTimestamp() : null)
                <p id="services-status" data-dashboard-checked="{{ $serviceCheckEpoch }}" data-max-age="60" role="status" class="mt-2 text-xs text-slate-500">
                    {{ $serviceCheckedAt ? 'Last server check: '.$overviewTime($serviceCheckedAt) : 'No service inventory yet. Click Refresh Status.' }}
                    <span class="font-semibold text-amber-800" data-dashboard-stale @unless ($serviceCheckEpoch && $serviceCheckEpoch < time() - 60) hidden @endunless> · Stale</span>
                </p>
                <p id="services-error" role="alert" class="mt-2 text-sm text-red-800" @if (! $serviceError) hidden @endif>{{ $serviceError }}</p>
            </div>
            <div data-dashboard-service-scroll role="region" aria-label="Service list" tabindex="0">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr><th scope="col" class="p-3">Service</th><th scope="col" class="p-3">State</th><th scope="col" class="p-3">Startup</th><th scope="col" class="p-3">Runtime controls</th></tr>
                    </thead>
                    <tbody id="services-rows">
                        @forelse ($services as $service)
                            <tr class="border-t border-slate-100">
                                <td class="p-3 font-medium">{{ $service['name'] ?? $service['id'] }}</td>
                                <td class="p-3 {{ ($service['state'] ?? '') === 'failed' ? 'text-red-800' : '' }}">{{ $service['state'] ?? 'unknown' }}</td>
                                <td class="p-3">{{ $service['startup'] ?? 'unknown' }}</td>
                                <td class="p-3 text-slate-500">—</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="p-3 text-slate-500">No installed-service inventory is available yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('service-runtime-controls')
            <dialog id="startup-dialog" style="margin:auto" class="w-full max-w-xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800 backdrop:bg-slate-900/40" aria-labelledby="startup-dialog-title">
                <form id="startup-confirm" class="space-y-4">
                    <h2 id="startup-dialog-title" class="font-semibold">Confirm service action</h2>
                    <p id="startup-summary" class="text-sm"></p>
                    <p id="startup-impact" class="text-sm text-slate-600"></p>
                    <label id="startup-runtime-label" hidden class="block text-sm">
                        <span id="startup-runtime-action"></span>
                        <input id="startup-runtime-confirmation" autocomplete="off" class="mt-1 block rounded-lg border border-slate-200 p-2">
                    </label>
                    <label class="flex items-start gap-2 text-sm">
                        <input id="startup-acknowledge" type="checkbox" required>
                        I authorize this service change.
                    </label>
                    <div class="flex justify-end gap-3">
                        <button id="startup-cancel" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
                        <button id="startup-apply" type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Apply Change</button>
                    </div>
                </form>
            </dialog>
        </section>
    </div>

    @include('dashboard-information')

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div class="p-4">
            <h2 id="dashboard-recent-activity" class="dashboard-icon-heading font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM12 6v6l4 2"/></svg><span>Recent operations</span></h2>
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                <p class="text-slate-500">Latest three requests across operation queues.</p>
                <a class="text-blue-700 hover:underline" href="{{ route('admin.operation-review.index', ['module' => 'all']) }}">Review operation failures</a>
            </div>
        </div>
        <div data-dashboard-update="recent">
        @include('dashboard-checked', ['at' => $checkedAt])
        <div role="region" aria-labelledby="dashboard-recent-activity" tabindex="0" class="overflow-auto" style="max-height: min(24rem, 65dvh)">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-600" style="position: sticky; top: 0; z-index: 1"><tr><th scope="col" class="p-3">Module</th><th scope="col" class="p-3">Request</th><th scope="col" class="p-3">Action</th><th scope="col" class="p-3">Status</th><th scope="col" class="p-3">Updated (WIB)</th></tr></thead>
                <tbody>
                    @forelse ($recent as $operation)
                        <tr class="border-t border-slate-100">
                            <td class="p-3"><a href="{{ route($operation['route']) }}" class="text-blue-700">{{ $operation['module'] }}</a></td>
                            <td class="p-3">#{{ $operation['id'] }}</td>
                            <td class="p-3">{{ ucfirst(str_replace('_', ' ', $operation['action'])) }}</td>
                            <td class="p-3 {{ $operation['status'] === 'failed' ? 'font-semibold text-red-800' : '' }}">{{ ucfirst($operation['status']) }}</td>
                            <td class="whitespace-nowrap p-3">{{ $overviewTime($operation['updated_at']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="p-4 text-slate-500">No operations recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        </div>
    </section>
</div>
<script src="{{ asset('asdesk-service-monitor.js') }}?v=overview-live-1" defer></script>
<script src="{{ asset('asdesk-dashboard-maintenance.js') }}?v=4" defer></script>
<script src="{{ asset('asdesk-dashboard-live.js') }}?v=2" defer></script>
@endsection
