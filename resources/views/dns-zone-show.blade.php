@extends('admin-layout')
@section('title', 'DNS Records')
@section('content')
<div class="flex flex-wrap items-start justify-between gap-4"><div><h1 class="text-2xl font-semibold">{{ $zone->name }}</h1><p class="mt-2 text-sm text-slate-500">DNS records · Inventory updates automatically.</p></div><a class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm" href="{{ route('admin.dns.zones.index',absolute:false) }}">Back to DNS Zones</a></div>
<p class="mt-5 rounded-xl border border-blue-100 bg-blue-50 p-4 text-sm">{{ $zone->message }} Changes affect DNS only; they do not create websites, mailboxes or certificates.</p>
<style id="asdig-dns-filter-compact">[data-dns-filter]{display:grid!important;grid-template-columns:minmax(180px,2fr) repeat(4,minmax(100px,1fr)) auto;gap:12px!important;align-items:end}[data-dns-filter]>label{min-width:0}[data-dns-filter] :is(input,select){width:100%;min-width:0;box-sizing:border-box}@media(max-width:1100px){[data-dns-filter]{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:650px){[data-dns-filter]{grid-template-columns:repeat(2,minmax(0,1fr))}[data-dns-filter]>label:first-of-type{grid-column:1/-1}}</style>
<form data-dns-filter data-dns-zone-search data-dns-record-search action="{{ route('admin.dns.zones.show', $zone, absolute: false) }}" method="get" class="my-6 flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-5">
<label class="min-w-0 flex-1 text-sm">Search<input name="q" value="{{ $filters['q'] ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="Name or value"></label>
<label class="text-sm">Type<select name="type" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"><option value="">All types</option>@foreach(['A','AAAA','CNAME','MX','TXT','CAA','SRV','NS','SOA'] as $type)<option @selected(($filters['type'] ?? '')===$type)>{{ $type }}</option>@endforeach</select></label>
<label class="text-sm">Per page<select name="per_page" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">@foreach([10,25,50] as $size)<option value="{{ $size }}" @selected((int)($filters['per_page'] ?? 25)===$size)>{{ $size }}</option>@endforeach</select></label>
<label class="text-sm">View<select name="cleanup" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"><option value="0">All records</option><option value="1" @selected(!empty($filters['cleanup']))>Cleanup review</option></select></label>
<label class="text-sm">Results<select name="cleanup_scope" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"><option value="candidates">Leftovers</option><option value="all" @selected(($filters['cleanup_scope'] ?? '')==='all')>All results</option><option value="unmanaged" @selected(($filters['cleanup_scope'] ?? '')==='unmanaged')>No hosted domain</option></select></label>
<input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}"><a href="{{ route('admin.dns.zones.show',$zone,absolute:false) }}" data-dns-link class="inline-flex items-center justify-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-blue-600">Reset</a><noscript><button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Search</button></noscript>
</form>
@if(!empty($filters['cleanup']) && ($filters['cleanup_scope'] ?? '') === 'unmanaged')<p class="mb-4 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm">Review only: these records have no matching hosted domain or successful ASDesk deletion history. They may serve external services. Verify usage, then switch Review mode to All DNS records to delete through the normal confirmation.</p>@endif

<p data-dns-feedback role="status" aria-live="polite" class="mb-3 text-sm text-slate-500">{{ $busy ? 'A DNS change is pending for this zone.' : 'Edit or delete a record from its row, or select multiple records to delete them together.' }}</p>
<div data-dns-results>
@php $zoneSnapshotStale = ! $zone->checked_at || $zone->checked_at->lt(now('UTC')->subMinutes(3)); @endphp
<p data-dns-zone-freshness class="mb-3 text-xs {{ $zoneSnapshotStale ? 'text-amber-800' : 'text-slate-500' }}">Last checked {{ $zone->checked_at ? $zone->checked_at->utc()->format('Y-m-d H:i:s').' UTC' : 'not yet' }} · {{ $zoneSnapshotStale ? 'Snapshot stale' : 'Current' }}</p>
@php
    $buttonClass = 'inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-lg border px-3 py-2 text-sm font-semibold disabled:opacity-50';
    $neutralButtonClass = $buttonClass.' border-slate-200 bg-white text-slate-700 hover:bg-slate-50';
    $recordButtonClass = $buttonClass.' border-blue-200 bg-white text-blue-700 hover:bg-blue-50';
    $deleteButtonClass = $buttonClass.' border-red-200 bg-white text-red-700 hover:bg-slate-50';
@endphp
<div class="mb-4 flex flex-wrap items-center justify-end gap-2">
    <button data-dns-add type="button" @disabled(! $zone->editable || $busy) class="{{ $recordButtonClass }}">Add Record</button>
    <button data-dns-multi type="button" @disabled(! $zone->editable || $busy) class="{{ $recordButtonClass }}">Add Multiple Records</button>
    <a href="#dns-zone-history" class="{{ $neutralButtonClass }}">Restore History</a>
    @if($canDeleteZone && $zone->editable)
        <button type="button" data-dns-zone-delete-open @disabled($busy) class="{{ $deleteButtonClass }}">Delete Zone</button>
    @endif
</div>
@if(!empty($filters['cleanup']))<p class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm">Cleanup review: only possible leftovers can be selected. These names, or their www counterparts, have a successful deletion in ASDesk history and no current website. Record ownership is not proven: verify each value before deleting. Unmanaged, mail/service and protected records are retained. Nothing is selected automatically.</p>@endif
<div data-dns-source data-cleanup="{{ (int) !empty($filters['cleanup']) }}" data-revision="{{ $zone->revision }}" data-editable="{{ (int) $zone->editable }}" data-busy="{{ (int) $busy }}"></div>
<textarea data-dns-zone-text hidden>@foreach ($zone->records ?? [] as $entry)@continue(! ($entry['editable'] ?? false)){{ $entry['name']."\t".$entry['ttl']."\tIN\t".$entry['type']."\t".$entry['value']."\n" }}@endforeach</textarea>
<div class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-3">
    <div class="flex flex-wrap items-center gap-2">
        <span data-dns-selected class="whitespace-nowrap text-sm text-slate-500">0 selected</span>
        <button data-dns-selection-clear type="button" class="{{ $neutralButtonClass }}">Clear Selection</button>
        <button data-dns-bulk-delete type="button" disabled class="{{ $deleteButtonClass }}">Delete Selected Records</button>
    </div>
    <div class="ml-auto flex flex-wrap items-center gap-2">
        <button data-dns-text type="button" @disabled(! $zone->editable || $busy) class="{{ $neutralButtonClass }}">Edit as Text</button>
        <details class="relative">
            <summary class="{{ $neutralButtonClass }} cursor-pointer">
                Export
                <svg aria-hidden="true" class="ml-2 h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5">
                    <path d="m5 8 5 5 5-5" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
            </summary>
            <div class="absolute right-0 z-20 mt-2 w-60 rounded-lg border border-slate-200 bg-white p-2 text-sm shadow-lg">
                <a href="{{ route('admin.dns.zones.export', array_merge(['dns_zone'=>$zone->id], collect($filters)->except(['page','per_page'])->all(), ['format'=>'csv']), absolute:false) }}" class="block rounded-lg px-3 py-2 hover:bg-slate-50" title="All matching records across every page">Export CSV (filtered)</a>
                <a href="{{ route('admin.dns.zones.export', ['dns_zone'=>$zone->id,'format'=>'txt'], absolute:false) }}" class="block rounded-lg px-3 py-2 hover:bg-slate-50" title="Complete zone, including protected records">Export Zone Text</a>
            </div>
        </details>
    </div>
</div>
<div role="region" aria-label="DNS records" tabindex="0" style="max-height:60vh;overflow:auto" class="rounded-xl border border-slate-200 bg-white"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="p-4"><input data-dns-select-page type="checkbox" aria-label="Select editable records on this page" @disabled(! $zone->editable || $busy)></th>
@foreach(['name'=>'Name','type'=>'Type','ttl'=>'TTL (seconds)'] as $key=>$label)<th class="p-4" aria-sort="{{ ($filters['sort'] ?? 'name')===$key ? (($filters['direction'] ?? 'asc')==='asc'?'ascending':'descending'):'none' }}"><a data-dns-link href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>($filters['sort'] ?? 'name')===$key && ($filters['direction'] ?? 'asc')==='asc'?'desc':'asc','page'=>1]) }}">{{ $label }} ↕</a></th>@endforeach
<th class="p-4">Value</th>@if(!empty($filters['cleanup']))<th class="p-4" aria-sort="{{ ($filters['sort'] ?? 'name')==='cleanup_status' ? (($filters['direction'] ?? 'asc')==='asc'?'ascending':'descending'):'none' }}"><a data-dns-link href="{{ request()->fullUrlWithQuery(['sort'=>'cleanup_status','direction'=>($filters['sort'] ?? 'name')==='cleanup_status' && ($filters['direction'] ?? 'asc')==='asc'?'desc':'asc','page'=>1]) }}">Cleanup review ↕</a></th>@endif<th class="p-4">Action</th></tr></thead><tbody>
@forelse($records as $record)<tr @if($zone->editable && ! $busy && ($record['editable'] ?? false) && (empty($filters['cleanup']) || ($record['cleanup_eligible'] ?? false))) data-dns-record='@json($record)' @endif class="border-t border-slate-100 hover:bg-blue-50"><td class="p-4">@if($zone->editable && ! $busy && ($record['editable'] ?? false) && (empty($filters['cleanup']) || ($record['cleanup_eligible'] ?? false)))<input data-dns-select type="checkbox" value="{{ $record['id'] }}" aria-label="Select {{ $record['name'] }} {{ $record['type'] }}">@else<span class="text-xs text-slate-400">—</span>@endif</td><td class="p-4 font-medium">{{ $record['name'] }}</td><td class="p-4">{{ $record['type'] }}</td><td class="p-4">{{ $record['ttl'] }}</td><td class="max-w-xl break-all p-4 font-mono text-xs">{{ $record['value'] }}</td>@if(!empty($filters['cleanup']))<td class="p-4 text-xs">{{ $record['cleanup_status'] }}@if($record['cleanup_status'] === 'Unmanaged')<p class="mt-1 text-slate-500">No matching hosted domain or successful ASDesk deletion history. May be manually added or used externally.</p>@endif</td>@endif<td class="p-4">@if($zone->editable && ! $busy && ($record['editable'] ?? false) && (empty($filters['cleanup']) || ($record['cleanup_eligible'] ?? false)))<div class="inline-flex items-center gap-2">
        <button type="button" data-dns-edit class="{{ $recordButtonClass }}">Details / Edit</button>
        <button type="button" data-dns-delete-record class="{{ $deleteButtonClass }}">Delete Record</button>
    </div>@else<span class="text-xs text-slate-500">Protected / Read-only</span>@endif</td></tr>@empty<tr><td colspan="{{ !empty($filters['cleanup']) ? 7 : 6 }}" class="p-6 text-slate-500">{{ !empty($filters['cleanup']) ? 'No cleanup candidates match these filters. Existing website records and unknown records are retained.' : 'No matching records.' }}</td></tr>@endforelse
</tbody></table></div><div class="mt-4" data-dns-pagination>{{ $records->links() }}</div>
<section id="dns-zone-history" class="mt-6 rounded-xl border border-slate-200 bg-white p-5" aria-label="Recent DNS changes">
<div class="flex flex-wrap items-center justify-between gap-3"><h2 class="font-semibold">Recent DNS changes</h2><button type="button" data-dns-history-refresh class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Refresh Results</button></div>
<p class="mt-2 text-xs text-slate-500">Latest 50 operations for this zone. Times are UTC. Use Restore Previous Version beside a completed record change to review the backup made before that change.</p>
<div class="mt-4 overflow-auto" style="max-height:420px" tabindex="0" aria-label="DNS change history">
<table class="w-full text-left text-sm"><thead class="sticky top-0 bg-slate-50 text-slate-500"><tr><th class="p-3">Operation</th><th class="p-3">Created / Finished (UTC)</th><th class="p-3">Result</th><th class="p-3">Action</th></tr></thead><tbody>
@forelse($operations as $operation)
<tr class="border-t border-slate-100"><td class="p-3 whitespace-nowrap">#{{ $operation->id }} · {{ ['add'=>'Add record','edit'=>'Edit record','delete'=>'Delete record','multi_add'=>'Add multiple records','text_edit'=>'Edit zone text','bulk_delete'=>'Delete selected records','restore_preview'=>'Review zone restore','restore_zone'=>'Restore zone records','delete_zone'=>'Delete zone'][$operation->action] ?? 'DNS change' }}</td><td class="p-3 whitespace-nowrap text-xs">{{ $operation->created_at?->utc()->format('Y-m-d H:i:s') }}<br><span class="text-slate-500">{{ $operation->finished_at?->utc()->format('Y-m-d H:i:s') ?? 'Not finished' }}</span></td><td class="p-3"><strong class="{{ $operation->status === 'completed' ? 'text-green-700' : (in_array($operation->status, ['queued','running'], true) ? 'text-blue-700' : 'text-red-700') }}">{{ ['completed'=>'Completed','queued'=>'Queued','running'=>'Running','failed'=>'Stopped'][$operation->status] ?? ucfirst($operation->status) }}</strong><p class="mt-1 text-xs text-slate-500">{{ $operation->message }}</p></td><td class="p-3 whitespace-nowrap"><a data-dns-history-progress href="{{ route('admin.dns.operations.show',$operation,absolute:false) }}" class="text-blue-600 underline">View Progress</a>
@if($zone->editable && $operation->status === 'completed' && in_array($operation->action, ['add','edit','delete','multi_add','bulk_delete','text_edit','restore_zone'], true))
<button type="button" data-dns-restore-source="{{ $operation->id }}" @disabled($busy) class="ml-3 text-blue-600 underline disabled:opacity-50">Restore Previous Version</button>
@endif
</td></tr>
@empty<tr><td colspan="4" class="p-4 text-slate-500">No DNS changes recorded for this zone yet. There is no previous version to restore from this history.</td></tr>@endforelse
</tbody></table></div></section>
</div>
@if($canDeleteZone && $zone->editable)
<dialog data-dns-zone-delete-dialog aria-labelledby="dns-zone-delete-heading"
    data-index="{{ route('admin.dns.zones.index', absolute: false) }}"
    style="max-width: 36rem !important;" class="rounded-xl border border-red-200 bg-white p-5">
    <h2 id="dns-zone-delete-heading" class="text-lg font-semibold">Delete DNS zone {{ $zone->name }}</h2>
    <p class="mt-2 text-sm text-slate-600">This removes the zone and all its records from this server. ASDesk checks for hosted domains and mail resources, and saves a private recovery copy before deleting. Review any public nameserver delegation separately.</p>
    <form method="post" action="{{ route('admin.dns.zones.records', $zone, absolute: false) }}" class="mt-4">
        @csrf
        <label class="block text-sm">Type <strong>DELETE</strong> to confirm
            <input name="confirmation" required pattern="DELETE" autocomplete="off" class="mt-2 block w-full rounded-lg border px-3 py-2">
        </label>
        <p data-dns-zone-delete-status role="status" class="mt-2 text-sm text-red-700"></p>
        <div class="mt-3 flex gap-3">
            <button type="submit" class="{{ $deleteButtonClass }}" disabled>Delete Zone</button>
            <button type="button" data-dns-zone-delete-close class="{{ $neutralButtonClass }}">Cancel</button>
        </div>
    </form>
</dialog>
@endif
@if ($accountReview)
<section class="my-4 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm">
    <p>Verified account backup #{{ $accountReview->payload['restore_review']['source_backup_id'] }} contains records for this zone.</p>
    <button type="button" data-dns-account-restore="{{ $accountReview->id }}" @disabled($busy) class="mt-2 rounded-lg border border-blue-200 px-3 py-2 font-medium text-blue-700">Preview Account Backup DNS</button>
    <a class="ml-3 text-blue-700 underline" href="{{ route('admin.backup-restore.index', ['review' => $accountReview->id], absolute: false) }}">Back to Restore Review</a>
</section>
@endif
<dialog data-dns-restore-dialog aria-labelledby="dns-restore-heading"
    data-store="{{ route('admin.dns.zones.records', $zone, absolute: false) }}"
    data-result="{{ route('admin.dns.operations.restore-preview', ['dns_operation' => 0], absolute: false) }}"
    class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 id="dns-restore-heading" class="text-lg font-semibold">Review DNS zone restore</h2>
    <p data-dns-restore-description class="mt-2 text-sm text-slate-600">This restores the records saved before the selected operation. Review changes made since then. ASDesk saves the current records and advances the SOA serial before reloading BIND.</p>
    <pre data-dns-restore-diff tabindex="0" aria-label="DNS restore diff" class="my-4 overflow-auto rounded-lg bg-slate-50 p-4 text-sm" style="max-height:55vh"></pre>
    <form data-dns-restore-form class="mt-3">
        @csrf
        <label class="text-sm">Type RESTORE to confirm <input name="confirmation" required pattern="RESTORE" autocomplete="off" class="rounded-lg border px-3 py-2"></label>
        <div class="mt-3 flex gap-3">
            <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Restore Zone Records</button>
            <button type="button" data-dns-restore-close class="rounded-lg border px-4 py-2 text-sm">Cancel</button>
        </div>
    </form>
</dialog>
<dialog data-dns-dialog data-server-ipv4="{{ $serverIpv4 }}" closedby="none" style="position:fixed;inset:0;margin:auto;width:min(94vw,680px);max-height:90vh;overflow:auto;border:1px solid var(--color-border);border-radius:12px;padding:24px;" class="bg-white">
<form data-dns-record-form action="{{ route('admin.dns.zones.records',$zone,absolute:false) }}" method="post">
@csrf<input type="hidden" name="revision" value="{{ $zone->revision }}"><input type="hidden" name="record_id"><input type="hidden" name="action" value="add">
<div class="flex items-center justify-between gap-4"><h2 data-dns-dialog-title class="text-lg font-semibold">Add DNS Record</h2><button type="button" data-dns-close aria-label="Close DNS editor" class="asdig-dialog-close">&times;</button></div>
<div class="mt-5 grid gap-4 sm:grid-cols-2"><label class="text-sm">Name<input name="name" required maxlength="254" placeholder="@ or www" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm">Type<select name="type" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">@foreach(['A','AAAA','CNAME','MX','TXT','CAA','SRV'] as $type)<option>{{ $type }}</option>@endforeach</select></label><label class="text-sm">TTL (seconds)<input type="number" name="ttl" required min="60" max="604800" value="300" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label></div>
<label class="mt-4 block text-sm">Value (DNS record data)<textarea name="value" required maxlength="8192" rows="3" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2 font-mono"></textarea></label>
<p data-dns-example class="mt-2 break-all text-xs text-slate-500"></p><p class="mt-2 text-xs text-slate-500">Use a trailing dot for external hostnames. TXT values require double quotes; long values can use multiple quoted chunks. TTL controls resolver cache duration.</p>
<label data-dns-confirm-label hidden class="mt-4 block text-sm">Type DELETE to confirm deletion<input name="confirmation" pattern="DELETE" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<p data-dns-form-error role="alert" hidden class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900"></p>
<div class="mt-5 flex flex-wrap gap-3"><button data-dns-save data-delete-class="{{ $deleteButtonClass }}" class="{{ $recordButtonClass }}">Review and Queue Change</button><button type="button" data-dns-delete class="{{ $deleteButtonClass }}">Delete Record</button><button type="button" data-dns-close-cancel class="{{ $neutralButtonClass }}">Cancel</button></div>
<p class="mt-3 text-xs text-slate-500">The root worker validates the change, saves a backup and reloads BIND. Changes stop if the zone has changed since this page was loaded.</p>
</form></dialog>
<style>[data-dns-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)} [data-dns-dialog] [hidden]{display:none!important}</style>
<details id="dns-record-checker" class="mt-5"><summary class="cursor-pointer text-sm font-medium text-blue-700">Check Records</summary><aside class="min-w-0 rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="dns-checker-title" data-dns-checker>
    <h2 id="dns-checker-title" class="text-lg font-semibold">Domain Checker</h2>
    <p class="mt-2 text-sm text-slate-600">Look up public records for any domain. For approved zones and their subdomains, compare the results with authoritative answers from this server.</p>
    <form data-dns-check-form class="mt-4" method="post" action="{{ route('admin.server-settings.store', absolute: false) }}">
        @csrf
        <label class="block text-sm">Domain
            <input name="record_domain" value="{{ $zone->name }}" required maxlength="254" placeholder="example.com" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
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
</aside></details>
<script src="{{ asset('asdesk-dns-checker.js') }}?v=1" defer></script>
<script src="{{ asset('asdesk-dns-manager.js') }}?v={{ hash_file('sha256', public_path('asdesk-dns-manager.js')) }}" defer></script>
<script src="{{ asset('asdesk-dns-advanced.js') }}?v=editable-text-1" defer></script>
<script src="{{ asset('asdesk-dns-restore.js') }}?v={{ hash_file('sha256', public_path('asdesk-dns-restore.js')) }}" defer></script>
<script src="{{ asset('asdesk-dns-zone-delete.js') }}?v=list-action-1" defer></script>
@endsection
