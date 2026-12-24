@extends('admin-layout')
@section('title', 'DNS Zones')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-2xl font-semibold">DNS Zones</h1>
    <a href="{{ route('admin.dns.zones.providers', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700">Check Public DNS</a>
</div>
<p class="mt-2 text-sm text-slate-500">Approved authoritative zones. Multiple hosted subdomains can share a parent zone. Click a zone to manage its records. Inventory refreshes about once a minute when the root worker is available.</p>
<form data-dns-filter data-dns-zone-search method="get" action="{{ route('admin.dns.zones.index', absolute: false) }}" class="my-6 flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-5">
<label class="min-w-0 flex-1 text-sm">Search zone<input type="search" name="q" autocomplete="off" value="{{ $filters['q'] ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="example.com"></label>
<label class="text-sm">Availability<select name="state" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"><option value="">All zones</option value="editable" @selected(($filters['state'] ?? '')==='editable')>Editable</option><option value="review" @selected(($filters['state'] ?? '')==='review')>Needs review</option></select></label>
<label class="text-sm">Entries per page<select name="per_page" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
@foreach([10, 25, 50] as $size)<option value="{{ $size }}" @selected($zones->perPage() === $size)>{{ $size }}</option>@endforeach
</select></label>
<input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}"><a aria-label="Reset filters" href="{{ route('admin.dns.zones.index',absolute:false) }}" data-dns-link class="inline-flex items-center justify-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-blue-600">Reset</a><noscript><button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Search</button></noscript>
</form>
<style>
    .asdig-zone-actions { display: flex; flex-wrap: wrap; gap: .375rem; align-items: center; }
    .asdig-zone-action { display: inline-flex; align-items: center; justify-content: center; padding: .5rem .75rem; border-radius: .375rem; font-size: .875rem; font-weight: 600; color: var(--color-on-primary); background: var(--color-surface-subtle); text-decoration: none; }
    .asdig-zone-action-danger { background: var(--color-danger); }
    .asdig-zone-action:disabled { opacity: .45; cursor: not-allowed; }
    .asdig-zone-action:focus-visible { outline: 3px solid var(--asdig-accent); outline-offset: 3px; }
</style>
<div class="grid items-start gap-5">
<section class="min-w-0" aria-label="Approved DNS zones">
<p data-dns-feedback role="status" aria-live="polite" class="mb-3 text-sm text-slate-500"></p>
@fragment('dns-zone-results')
<div data-dns-results>
@unless($zones->hasPages())<p class="mb-3 text-sm text-slate-500">{{ $zones->total() }} matching {{ Str::plural('zone', $zones->total()) }}.</p>@endunless
<h2 class="mb-3 text-lg font-semibold">DNS zones and records</h2>
<div role="region" aria-label="DNS Zones table" tabindex="0" style="max-height: 65vh; overflow: auto;" class="rounded-xl border border-slate-200 bg-white"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
@foreach(['name'=>'Zone'] as $key=>$label)<th class="p-4" aria-sort="{{ ($filters['sort'] ?? 'name')===$key ? (($filters['direction'] ?? 'asc')==='asc'?'ascending':'descending'):'none' }}"><a data-dns-link href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>($filters['sort'] ?? 'name')===$key && ($filters['direction'] ?? 'asc')==='asc'?'desc':'asc','page'=>1]) }}">{{ $label }} ↕</a></th>@endforeach
</tr></thead><tbody>
@forelse($zones as $zone)
@php $zoneSnapshotStale = ! $zone->checked_at || $zone->checked_at->lt(now('UTC')->subMinutes(3)); @endphp
<tr data-dns-row="{{ route('admin.dns.zones.show',$zone,absolute:false) }}" tabindex="0" aria-label="Manage DNS zone {{ $zone->name }}" class="cursor-pointer border-t border-slate-100 hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-blue-600">
<td class="px-4 py-3"><a data-dns-manage class="font-semibold text-blue-600 break-all" href="{{ route('admin.dns.zones.show',$zone,absolute:false) }}">{{ $zone->name }}</a><p class="mt-1 text-xs {{ $zoneSnapshotStale ? 'text-amber-800' : 'text-slate-500' }}">{{ $zone->editable ? 'Editable' : 'Needs administrator review' }} · {{ $zone->checked_at?->utc()->format('Y-m-d H:i:s').' UTC' }} · {{ $zoneSnapshotStale ? 'Snapshot stale' : 'Current' }}</p></td>
</tr>
@empty<tr><td class="p-6 text-slate-500">No matching zones. Existing zones must be approved in the root DNS configuration.</td></tr>@endforelse
</tbody></table></div><div class="mt-4" data-dns-pagination>{{ $zones->links() }}</div>
</div>
@endfragment
</section>
<aside class="min-w-0 rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="dns-checker-title" data-dns-checker>
    <h2 id="dns-checker-title" class="text-lg font-semibold">Domain Checker</h2>
    <p class="mt-2 text-sm text-slate-600">Look up public records for any domain. For approved zones and their subdomains, compare the results with authoritative answers from this server.</p>
    <form data-dns-check-form class="mt-4" method="post" action="{{ route('admin.server-settings.store', absolute: false) }}">
        @csrf
        <label class="block text-sm">Domain
            <input name="record_domain" required maxlength="254" placeholder="example.com" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <button type="submit" @disabled(! $workerReady) class="mt-3 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check Domain</button>
    </form>
    <p data-dns-check-status role="status" class="mt-3 text-sm text-slate-600">{{ $workerReady ? '' : 'Waiting for the server settings worker.' }}</p>
    <button type="button" data-dns-check-view hidden class="mt-2 text-sm text-blue-700 underline">View Last Report</button>
    <dialog data-dns-check-report aria-labelledby="dns-check-report-title" class="rounded-xl border border-slate-200 bg-white p-5">
        <h3 id="dns-check-report-title" class="text-lg font-semibold" data-dns-check-heading>DNS record report</h3>
        <p data-dns-check-description class="mt-2 text-sm text-slate-600"></p>
        <div class="mt-4 overflow-auto" style="max-height:55vh" tabindex="0" aria-label="DNS record results">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Type</th><th scope="col" class="p-3">Local BIND</th><th scope="col" class="p-3">Public DNS</th><th scope="col" class="p-3">Comparison</th></tr></thead>
                <tbody data-dns-check-rows></tbody>
            </table>
        </div>
        <form method="dialog" class="mt-4"><button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Close</button></form>
    </dialog>
</aside>
</div>
<script src="{{ asset('asdesk-dns-manager.js') }}?v={{ hash_file('sha256', public_path('asdesk-dns-manager.js')) }}" defer></script>
<dialog data-dns-zone-delete-dialog data-zone-list aria-labelledby="dns-list-delete-heading"
    class="rounded-xl border border-red-200 bg-white p-5">
    <h2 id="dns-list-delete-heading" data-dns-zone-delete-heading class="text-lg font-semibold">Delete DNS zone</h2>
    <p class="mt-2 text-sm text-slate-600">This removes the zone and all its records from this server. ASDesk checks dependencies and saves a private recovery copy before deleting.</p>
    <form method="post" class="mt-4">
        @csrf
        <label class="block text-sm">Type <strong>DELETE</strong> to confirm
            <input name="confirmation" required pattern="DELETE" autocomplete="off" class="mt-2 block w-full rounded-lg border px-3 py-2">
        </label>
        <p data-dns-zone-delete-status role="status" class="mt-2 text-sm text-red-700"></p>
        <div class="mt-3 flex gap-3">
            <button type="submit" class="rounded-lg border border-red-200 px-3 py-2 text-sm text-red-700 disabled:opacity-50" disabled>Delete Zone</button>
            <button type="button" data-dns-zone-delete-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Cancel</button>
        </div>
    </form>
</dialog>
<script src="{{ asset('asdesk-dns-zone-delete.js') }}?v=list-action-1" defer></script>
<script src="{{ asset('asdesk-dns-checker.js') }}?v=1" defer></script>
@endsection
