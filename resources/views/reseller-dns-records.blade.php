@php
    $types = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'];
    $url = route('reseller.hosting.show', ['account' => $hosting, 'tab' => 'dns', 'zone' => $zone->name], absolute: false);
    $endpoint = route('reseller.hosting.dns.store', ['account' => $hosting, 'zone' => $zone], absolute: false);
    $cleanup = ! empty($filters['cleanup']);
    $editable = $canEdit && ! $cleanup;
    $bulkId = 'dns-bulk-'.$zone->id;
@endphp
<p class="mb-3 text-sm">Last checked {{ $zone->checked_at ? $zone->checked_at->utc()->format('Y-m-d H:i:s').' UTC' : '—' }}</p>
<p class="mb-4 rounded-lg p-3" style="background:var(--color-surface-subtle)">{{ $zone->message }}</p>
<form method="GET" action="{{ $url }}" class="my-4 flex flex-wrap items-end gap-3">
    <input type="hidden" name="tab" value="dns"><input type="hidden" name="zone" value="{{ $zone->name }}">
    <input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}">
    <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
    <label class="min-w-40 flex-1">Search <input class="block w-full" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="253" placeholder="Name or value"></label>
    <label>Type <select class="block" name="type"><option value="">All types</option>
        @foreach ([...$types, 'NS', 'SOA'] as $type)<option @selected(($filters['type'] ?? '') === $type)>{{ $type }}</option>@endforeach
    </select></label>
    <label>Per page <select class="block" name="per_page">
        @foreach ([10, 25, 50] as $size)<option @selected($records->perPage() === $size)>{{ $size }}</option>@endforeach
    </select></label>
    <label>View <select class="block" name="cleanup"><option value="0">All records</option><option value="1" @selected($cleanup)>Cleanup review</option></select></label>
    <label>Results <select class="block" name="cleanup_scope">
        @foreach (['candidates' => 'Leftovers', 'all' => 'All results', 'unmanaged' => 'No hosted domain'] as $key => $label)
            <option value="{{ $key }}" @selected(($filters['cleanup_scope'] ?? 'candidates') === $key)>{{ $label }}</option>
        @endforeach
    </select></label>
    <button>Filter</button><a href="{{ $url }}">Reset</a>
</form>
@if ($editable)
    <div class="my-4 space-y-3">
        <details><summary>Add DNS record</summary>
            <form method="POST" action="{{ $endpoint }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <input type="hidden" name="revision" value="{{ $zone->revision }}">
                <label>Name <input class="block" required name="name" placeholder="{{ $name }}"></label>
                <label>Type <select class="block" name="type">@foreach ($types as $type)<option>{{ $type }}</option>@endforeach</select></label>
                <label>TTL <input class="block" required name="ttl" type="number" min="60" max="604800" value="3600"></label>
                <label>Value <input class="block" required name="value"></label>
                <button name="action" value="add">Add Record</button>
            </form>
        </details>
        <details><summary>Add Multiple Records</summary>
            <form method="POST" action="{{ $endpoint }}" class="space-y-2">
                @csrf
                <input type="hidden" name="revision" value="{{ $zone->revision }}">
                <label>One record per line in name TTL IN type value format
                    <textarea class="block w-full font-mono" name="records_text" required maxlength="65536" rows="6" placeholder="www 3600 IN A 192.0.2.10"></textarea>
                </label>
                <button name="action" value="multi_add">Add Records</button>
            </form>
        </details>
        <details><summary>Edit as Text</summary>
            <form method="POST" action="{{ $endpoint }}" class="space-y-2">
                @csrf
                <input type="hidden" name="revision" value="{{ $zone->revision }}">
                <label>Editable records
                    <textarea class="block w-full font-mono" name="zone_text" required maxlength="524288" rows="12">{{ collect($zone->records ?? [])->filter(fn ($row) => ($row['editable'] ?? false) && in_array($row['type'], $types, true))->map(fn ($row) => $row['name'].' '.$row['ttl'].' IN '.$row['type'].' '.$row['value'])->implode("\n") }}</textarea>
                </label>
                <label><input type="checkbox" name="acknowledge" value="1" required> Replace the editable records with this text. Removed lines will be deleted.</label>
                <button name="action" value="text_edit">Save Text Changes</button>
            </form>
        </details>
        <details><summary>Delete Selected Records</summary>
            <form id="{{ $bulkId }}" method="POST" action="{{ $endpoint }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <input type="hidden" name="revision" value="{{ $zone->revision }}">
                <label>Type DELETE <input class="block" name="confirmation" pattern="DELETE" required></label>
                <label><input type="checkbox" name="acknowledge" value="1" required> Delete the selected records on this page</label>
                <button name="action" value="bulk_delete">Confirm Selected Deletion</button>
            </form>
        </details>
    </div>
@elseif (! $canEdit)
    <p class="my-3 text-sm">This DNS zone is read-only.</p>
@else
    <p class="my-3 text-sm">Switch to All records to make changes.</p>
@endif
<div class="overflow-x-auto">
    <table>
        <thead><tr>
            @if ($editable)<th scope="col">Select</th>@endif
            @foreach (['name' => 'Name', 'type' => 'Type', 'ttl' => 'TTL (seconds)'] as $key => $label)
                @php($descending = ($filters['sort'] ?? 'name') === $key && ($filters['direction'] ?? 'asc') === 'asc')
                <th scope="col"><a href="{{ request()->fullUrlWithQuery(['tab' => 'dns', 'zone' => $zone->name, 'page' => 1, 'sort' => $key, 'direction' => $descending ? 'desc' : 'asc']) }}">{{ $label }} ↕</a></th>
            @endforeach
            <th scope="col">Value</th>
            @if ($cleanup)<th scope="col">Review status</th>@endif
            @if ($editable)<th scope="col">Actions</th>@endif
        </tr></thead>
        <tbody>
            @forelse ($records as $record)
                @php($recordEditable = ($record['editable'] ?? false) && in_array($record['type'], $types, true))
                <tr>
                    @if ($editable)<td>@if ($recordEditable)<input type="checkbox" form="{{ $bulkId }}" name="ids[]" value="{{ $record['id'] }}" aria-label="Select {{ $record['name'] }} {{ $record['type'] }}">@endif</td>@endif
                    <td>{{ $record['name'] }}</td><td>{{ $record['type'] }}</td><td>{{ $record['ttl'] }}</td><td class="break-all font-mono">{{ $record['value'] }}</td>
                    @if ($cleanup)<td>{{ $record['cleanup_status'] }}</td>@endif
                    @if ($editable)
                        <td>
                            @if ($recordEditable)
                                <details>
                                    <summary>Details / Edit</summary>
                                    <form method="POST" action="{{ $endpoint }}" class="space-y-2">
                                        @csrf
                                        <input type="hidden" name="revision" value="{{ $zone->revision }}">
                                        <input type="hidden" name="record_id" value="{{ $record['id'] }}">
                                        <label>Name <input required name="name" value="{{ $record['name'] }}"></label>
                                        <label>Type <select name="type">@foreach ($types as $type)<option @selected($record['type'] === $type)>{{ $type }}</option>@endforeach</select></label>
                                        <label>TTL <input required name="ttl" type="number" min="60" max="604800" value="{{ $record['ttl'] }}"></label>
                                        <label>Value <input required name="value" value="{{ $record['value'] }}"></label>
                                        <button name="action" value="edit">Save record</button>
                                    </form>
                                </details>
                                <details>
                                    <summary>Delete record</summary>
                                    <form method="POST" action="{{ $endpoint }}">
                                        @csrf
                                        <input type="hidden" name="revision" value="{{ $zone->revision }}">
                                        <input type="hidden" name="record_id" value="{{ $record['id'] }}">
                                        <label>Type DELETE <input required name="confirmation" pattern="DELETE"></label>
                                        <button name="action" value="delete">Confirm Deletion</button>
                                    </form>
                                </details>
                            @else
                                Protected / Read-only
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ 4 + ($cleanup ? 1 : 0) + ($editable ? 2 : 0) }}">No matching records.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $records->appends(['tab' => 'dns', 'zone' => $zone->name])->links() }}
