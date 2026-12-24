<div class="client-dns" data-client-domains data-workspace="dns" data-workspace-title="DNS" data-list-url="{{ route('client.domains.index',absolute:false) }}">
    <div class="client-domain-heading"><div><h1>DNS Records</h1><p>Click a record to edit it. Add, remove, or export records for your hosting domains.</p></div>
        <a data-domain-page href="{{ route('client.domains.index', ['workspace' => 'dns', 'tab' => 'zones'], absolute: false) }}">Back to DNS Zones</a>
    </div>
    <style>.client-dns button,[data-dns-edit-form] button{padding:7px 12px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:var(--color-link);font:inherit;font-size:13px;cursor:pointer}.client-dns [data-dns-add],[data-dns-edit-form] button[type=submit]{background:var(--color-primary);color:var(--color-on-primary);border-color:var(--color-border)}.client-dns tr[data-dns-record]:hover,.client-dns tr[data-dns-record]:focus{background:var(--color-row-hover);outline:2px solid var(--color-focus-ring);outline-offset:-2px}[data-dns-edit-form] button:disabled{opacity:.55;cursor:default}.client-domain-modal[data-busy="true"] [data-dns-edit-form] button:disabled{cursor:wait}[data-dns-edit-form][data-completed="true"] :disabled{cursor:default}.customer-content .client-dns .client-domain-filters{grid-template-columns:minmax(0,1.4fr) minmax(0,1.3fr) minmax(0,.8fr) minmax(0,.7fr) auto;align-items:end}.client-dns .client-domain-heading>a{display:inline-flex;padding:7px 12px;border:1px solid var(--customer-border);border-radius:6px;text-decoration:none;font-size:13px;white-space:nowrap}.client-dns table td:nth-child(5){max-width:500px;white-space:pre-wrap;overflow-wrap:anywhere}.client-dns td:last-child{white-space:nowrap}.client-dns input[type=checkbox]{width:auto}.client-domain-modal [data-dns-batch-rows] .dns-batch-line{display:grid;grid-template-columns:1fr 100px 100px 2fr auto;gap:8px;margin:8px 0}.client-domain-modal:has([data-dns-batch-rows]){width:min(960px,calc(100vw - 32px));max-height:85vh;overflow:auto}.client-domain-modal [hidden]{display:none!important}@media(max-width:700px){.customer-content .client-dns .client-domain-filters{grid-template-columns:repeat(2,minmax(0,1fr))}}</style>
    <style>
        .client-dns-zone-bar,.client-dns-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:12px}
        .client-dns-zone-bar{margin:16px 0}
        .client-dns-zone-status{flex:1 1 280px;min-width:0;overflow-wrap:anywhere}
        .client-dns-zone-status .client-domain-note{margin:0}
        .client-dns-zone-status .client-domain-note + .client-domain-note{margin-top:4px}
        .client-dns-toolbar{padding:12px;border:1px solid var(--customer-border);border-radius:8px;margin-bottom:8px}
        .client-dns-actions{display:flex;align-items:center;flex-wrap:wrap;gap:8px}
        .client-dns-actions-end{justify-content:flex-end;margin-inline-start:auto}
        .client-dns-actions :is(button,a){white-space:nowrap}
        .client-dns-toolbar a[download]{display:inline-flex;align-items:center;padding:7px 12px;border:1px solid var(--customer-border);border-radius:6px;text-decoration:none;font-size:13px}
    </style>
    <form data-client-domain-filter method="get" action="{{ route('client.domains.index',absolute:false) }}" class="client-domain-filters">
        <input type="hidden" name="workspace" value="dns"><input type="hidden" name="tab" value="dns"><input type="hidden" name="sort" value="name"><input type="hidden" name="direction" value="asc">
        <label>Search<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Record name or value"></label>
        <label>DNS zone<select name="zone"><option value="">Choose zone</option>@foreach($dnsZones as $item)<option value="{{ $item->id }}" @selected($zone?->id === $item->id)>{{ $item->name }}</option>@endforeach</select></label>
        <label>Record type<select name="record_type"><option value="">All types</option>@foreach(['A','AAAA','CNAME','MX','TXT','CAA','SRV','NS','SOA','PTR'] as $type)<option value="{{ $type }}" @selected(($filters['record_type'] ?? '') === $type)>{{ $type }}</option>@endforeach</select></label>
        <label>Entries per page<select name="per_page">@foreach([10,20,50] as $size)<option @selected((int)($filters['per_page'] ?? 20) === $size)>{{ $size }}</option>@endforeach</select></label>
        <a data-domain-page class="client-domain-filter-reset" data-dns-refresh href="{{ route('client.domains.index',['workspace'=>'dns','tab'=>'dns','zone'=>$zone?->id],absolute:false) }}">Reset</a>
    </form>
    @if($zone)
        <div class="client-dns-zone-bar">
            <div class="client-dns-zone-status">
                <p class="client-domain-note"><strong>{{ $zone->name }}</strong> · Last checked: {{ $zone->checked_at ? $zone->checked_at->utc()->format('Y-m-d H:i:s').' UTC' : 'Not recorded' }}</p>
                <p class="client-domain-note">These are the server’s recorded DNS records. Public DNS may differ.</p>
            </div>
            @if($dnsCanEdit)
                <div class="client-dns-actions client-dns-actions-end">
                    <button type="button" data-dns-add>Add Record</button>
                    <button type="button" data-dns-batch="multi_add">Add Multiple Records</button>
                </div>
            @endif
        </div>
        <div class="client-dns-toolbar">
            @if($dnsCanEdit)
                <div class="client-dns-actions">
                    <span data-dns-selected>0 selected (this page)</span>
                    <button type="button" data-dns-clear>Clear Selection</button>
                    <button type="button" data-dns-batch="bulk_delete" disabled style="color:var(--color-danger)">Delete Selected Records</button>
                </div>
            @endif
            <div class="client-dns-actions client-dns-actions-end">
                @if($dnsCanEdit)<button type="button" data-dns-batch="text_edit">Edit as Text</button>@endif
                <a download href="{{ route('client.domains.index',array_merge($filters,['workspace'=>'dns','tab'=>'dns','zone'=>$zone->id,'download'=>'csv','page'=>1]),absolute:false) }}" class="client-domain-filter-reset">Export Filtered List (CSV)</a>
            </div>
        </div>
        @if($dnsCanEdit)
        <textarea data-dns-zone-text hidden>{{ collect($zone->records ?? [])->filter(fn($r) => ($r['editable'] ?? false) && in_array($r['type'] ?? '', ['A','AAAA','CNAME','MX','TXT','CAA','SRV']))->map(fn($r) => $r['name'].' '.$r['ttl'].' IN '.$r['type'].' '.$r['value'])->implode("\n") }}</textarea>
        <template data-dns-batch-template><form data-dns-edit-form action="{{ route('client.dns-editor.store',$zone->id,absolute:false) }}">@csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}"><input type="hidden" name="action">
            <p data-dns-batch-help></p><div data-dns-batch-rows></div>
            <button type="button" data-dns-add-line>Add line</button>
            <label data-dns-text-label>Editable records<textarea name="zone_text" rows="15" maxlength="524288" style="width:100%;font-family:monospace"></textarea></label>
            <pre data-dns-selection-list style="white-space:pre-wrap;max-height:220px;overflow:auto"></pre>
            <label data-dns-delete-confirm>Type DELETE to confirm<input name="confirmation" autocomplete="off"></label>
            <label data-dns-ack><input type="checkbox" name="acknowledge" value="1"> I reviewed these changes, including any records removed.</label>
            <pre data-dns-review hidden style="white-space:pre-wrap;max-height:220px;overflow:auto"></pre>
            <progress data-dns-editor-progress hidden style="width:100%"></progress><div role="status" aria-live="polite" data-dns-editor-status></div>
            <div style="display:flex;gap:8px;margin-top:16px"><button type="submit">Review Changes</button><button type="button" data-dns-cancel>Cancel</button></div>
        </form></template>
        @endif
        <section class="client-domain-list"><div class="client-domain-table-scroll"><table><thead><tr><th>@if($dnsCanEdit)<input type="checkbox" data-dns-select-page aria-label="Select editable records on this page">@endif</th>@foreach(['Name','Type','TTL (seconds)','Value'] as $label)<th scope="col">{{ $label }}</th>@endforeach<th>Action</th></tr></thead><tbody>
        @forelse($records as $record)<tr @if($dnsCanEdit && $record['editable']) data-dns-record='@json($record)' tabindex="0" role="button" aria-label="Edit {{ $record['type'] }} record {{ $record['name'] }}" style="cursor:pointer" @endif><td>@if($dnsCanEdit && $record['editable'])<input type="checkbox" data-dns-select value="{{ $record['id'] }}" aria-label="Select {{ $record['name'] }}">@else — @endif</td><td>{{ $record['name'] }}</td><td>{{ $record['type'] }}</td><td>{{ $record['ttl'] }}</td><td>{{ $record['value'] }}@if(! $record['editable']) <small>Protected</small>@endif</td><td>@if($dnsCanEdit && $record['editable'])<button type="button" data-dns-row-edit>Details / Edit</button> <button type="button" data-dns-row-delete style="color:var(--color-danger)">Delete Record</button>@else Protected / Read-only @endif</td></tr>@empty<tr><td colspan="6">No DNS records match these filters.</td></tr>@endforelse
        </tbody></table></div></section>
        <footer class="client-domain-pagination"><span>Showing {{ $records->firstItem() ?? 0 }}–{{ $records->lastItem() ?? 0 }} of {{ $records->total() }}</span><div>
            @if($records->previousPageUrl())<a data-domain-page href="{{ $records->previousPageUrl() }}">Previous</a>@endif
            @if($records->nextPageUrl())<a data-domain-page href="{{ $records->nextPageUrl() }}">Next</a>@endif
        </div></footer>
        <p class="client-domain-note">{{ $dnsCanEdit ? 'SOA, NS and infrastructure records are protected.' : 'Editing is unavailable for this zone. Ask your administrator to review it.' }} Parent zones shared with other accounts are not included.</p>
        @if($dnsCanEdit)
        <template data-dns-editor-template>
        <form data-dns-edit-form data-server-ipv4="{{ $serverIpv4 }}" action="{{ route('client.dns-editor.store', $zone->id, absolute: false) }}">@csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}"><input type="hidden" name="record_id"><input type="hidden" name="action" value="edit">
            <div class="client-domain-form-grid">
                <label>Name<input name="name" required maxlength="254" placeholder="@ or www"></label>
                <label>Type<select name="type">@foreach (['A','AAAA','CNAME','MX','TXT','CAA','SRV'] as $type)<option>{{ $type }}</option>@endforeach</select></label>
                <label>TTL (seconds)<input type="number" name="ttl" value="300" min="60" max="604800" required></label>
            </div>
            <label class="mt-4 block">Value (DNS record data)<textarea name="value" required rows="3" maxlength="8192" class="mt-2 block w-full font-mono" aria-describedby="client-dns-record-example"></textarea></label>
            <p id="client-dns-record-example" data-dns-example aria-live="polite" class="mt-2 text-xs"></p>
            <p class="mt-2 text-xs">Use a trailing dot for external hostnames. Enclose TXT values in double quotes. TTL controls resolver cache duration.</p>
            <label data-dns-delete-confirm hidden>Type DELETE to remove this record<input name="confirmation" autocomplete="off"></label>
            <progress data-dns-editor-progress hidden style="width:100%"></progress><div role="status" aria-live="polite" data-dns-editor-status></div>
            <div class="mt-5 flex flex-wrap gap-3">
                <button type="submit">Queue Change</button>
                <button type="button" data-dns-delete hidden style="color:var(--color-danger)">Delete Record</button>
                <button type="button" data-dns-cancel>Cancel</button>
            </div>
        </form></template>
        @endif
    @else
        <section><p>No DNS zone is available for your active hosting domains. Ask your administrator to check or import the zone.</p></section>
    @endif
</div>
