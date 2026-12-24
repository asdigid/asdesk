@extends('admin-layout')
@section('title', 'Service Manager')
@section('content')
@php($startup = $startup ?? false)
<div id="service-monitor-workspace" data-startup="{{ $startup ? 'true' : 'false' }}" data-status-url="{{ route('admin.service-monitor.status', absolute: false) }}" data-store-url="{{ route('admin.service-monitor.store', absolute: false) }}" data-csrf="{{ csrf_token() }}">
<div class="mb-6 flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-bold">Service Manager</h1><p class="mt-2 text-sm text-slate-500">Monitor service state, control supported services, and configure automatic startup in one place.</p></div><button id="services-refresh" type="button" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Refresh Status</button></div>
<p id="services-status" role="status" aria-live="polite" class="mb-2 text-sm text-slate-600">Loading service status…</p><p id="services-error" role="alert" class="mb-4 rounded-lg bg-red-50 p-4 text-sm text-red-800" hidden></p>
<dl class="service-summary mb-4" aria-label="Service status totals">
    @foreach(['running' => 'Running', 'stopped' => 'Inactive', 'failed' => 'Failed', 'unavailable' => 'Not installed'] as $key => $label)
        <div><dt>{{ $label }}</dt><dd id="services-count-{{ $key }}">—</dd></div>
    @endforeach
</dl>
<section class="overflow-hidden rounded-xl border border-slate-200 bg-white"><form id="services-filters" class="grid items-end gap-3 overflow-x-auto border-b border-slate-200 p-4">
    <label class="text-sm">
        Search
        <input id="services-search" type="search" placeholder="Service name or unit" class="mt-1 block w-full rounded-lg border border-slate-200 p-2">
    </label>
    <label class="text-sm">
        Group
        <select id="services-group" class="mt-1 block w-full rounded-lg border border-slate-200 p-2">
            <option value="">All groups</option>
            @foreach (['Web', 'Database', 'PHP', 'Mail', 'DNS', 'System'] as $group)
                <option>{{ $group }}</option>
            @endforeach
        </select>
    </label>
    <label class="text-sm">
        Status
        <select id="services-state" class="mt-1 block w-full rounded-lg border border-slate-200 p-2">
            <option value="">All statuses</option>
            <option value="running">Running</option>
            <option value="stopped">Inactive</option>
            <option value="failed">Failed</option>
            <option value="unavailable">Not installed</option>
            <option value="other">Other states</option>
        </select>
    </label>
    <button type="reset" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Reset</button>
</form>
<div class="overflow-auto" style="max-height:480px" tabindex="0" role="region" aria-label="Service inventory"><table class="w-full text-left text-sm"><thead class="sticky top-0 border-b border-slate-200 bg-slate-50 text-slate-500"><tr>@foreach(['name' => 'Service', 'group' => 'Group', 'state' => 'State', 'memory_bytes' => 'Memory'] as $key => $label)<th scope="col" class="px-3 py-2" aria-sort="{{ $key === 'name' ? 'ascending' : 'none' }}"><button type="button" data-service-sort="{{ $key }}">{{ $label }} <span data-sort-indicator aria-hidden="true">{{ $key === 'name' ? '↑' : '↕' }}</span></button></th>@endforeach<th scope="col" class="px-3 py-2">Startup</th><th scope="col" class="px-3 py-2">PID</th><th scope="col" class="px-3 py-2">Active since</th>@if($startup)<th scope="col" class="px-3 py-2">Runtime controls</th><th scope="col" class="px-3 py-2">Startup action</th><th scope="col" class="px-3 py-2">Notes</th>@endif</tr></thead><tbody id="services-rows"></tbody></table></div><p id="services-visible" class="border-t border-slate-200 p-4 text-xs text-slate-500"></p></section>
<p class="mt-3 text-xs text-slate-500">Runtime controls affect services now. Startup actions change boot settings only. Dependencies may still start a disabled service. Running reflects systemd state.</p>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-4"><h2 class="font-semibold">Recent service operations</h2><div id="services-history" class="mt-3 space-y-3 overflow-auto" style="max-height:320px"></div></section>
@if($startup)
@include('service-runtime-controls')
<dialog id="startup-dialog" style="margin:auto" class="w-full max-w-xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800 backdrop:bg-slate-900/40" aria-labelledby="startup-dialog-title"><form id="startup-confirm" class="space-y-4"><h2 id="startup-dialog-title" class="text-lg font-semibold">Review startup change</h2><p id="startup-summary" class="text-sm"></p><p id="startup-impact" class="text-sm text-slate-600">This changes automatic startup at boot. Dependencies may still start a disabled service. The running service is not stopped.</p><label id="startup-runtime-label" hidden class="block text-sm"><span id="startup-runtime-action"></span><input id="startup-runtime-confirmation" autocomplete="off" class="mt-1 block rounded-lg border border-slate-200 p-2"></label><label class="flex items-start gap-2 text-sm"><input id="startup-acknowledge" type="checkbox" required>I understand and authorize this service change.</label><div class="flex justify-end gap-3"><button id="startup-cancel" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Back to Services</button><button id="startup-apply" type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Apply Change</button></div></form></dialog>
@endif
<style>
    #services-filters { grid-template-columns: minmax(12rem, 2fr) repeat(2, minmax(8rem, 1fr)) max-content; }
    #service-monitor-workspace .service-summary { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; }
    #service-monitor-workspace .service-summary > div { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: 1.15rem .85rem; border: 1px solid var(--color-border); border-radius: .5rem; background: var(--color-surface); }
    #service-monitor-workspace .service-summary dt { color: var(--color-text-secondary); font-size: .8125rem; }
    #service-monitor-workspace .service-summary dd { font-size: 1.125rem; font-weight: 600; font-variant-numeric: tabular-nums; }
    #service-monitor-workspace .service-summary dd[data-muted] { color: var(--color-text-secondary); }
    #service-monitor-workspace .service-summary > div:has(#services-count-running:not([data-muted])) { background: var(--color-surface-subtle); color: var(--color-success); }
    #service-monitor-workspace .service-summary > div:has(#services-count-stopped) { background: var(--color-warning-bg); }
    #service-monitor-workspace .service-summary > div:has(#services-count-stopped:not([data-muted])) { background: var(--color-warning-bg); color: var(--color-warning); }
    #service-monitor-workspace .service-summary > div:has(#services-count-failed) { background: var(--color-surface-subtle); }
    #service-monitor-workspace .service-summary > div:has(#services-count-failed:not([data-muted])) { background: var(--color-surface-subtle); color: var(--color-danger); }
    #service-monitor-workspace .service-summary > div:has(#services-count-unavailable:not([data-muted])) { background: var(--color-surface-subtle); }
    #service-monitor-workspace .service-summary > div:has(dd:not([data-muted])) dt { color: inherit; }
    @media (min-width: 768px) {
        #service-monitor-workspace .service-summary { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    }
</style>
</div>
<script src="{{ asset('asdesk-live-inventory.js') }}" defer></script>
<script src="{{ asset('asdesk-service-monitor.js') }}?v=service-tools-1" defer></script>
@endsection
