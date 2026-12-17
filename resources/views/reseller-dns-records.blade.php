@php
    $types = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'];
    $url = route('reseller.hosting.show', ['account' => $hosting, 'tab' => 'dns', 'zone' => $zone->name], absolute: false);
    $endpoint = route('reseller.hosting.dns.store', ['account' => $hosting, 'zone' => $zone], absolute: false);
    $cleanup = ! empty($filters['cleanup']);
    $editable = $canEdit && ! $cleanup;
    $bulkId = 'dns-bulk-'.$zone->id;
    $recordDialogId = 'reseller-dns-record-'.$zone->id;
    $serverIpv4 = filter_var($sharedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ?: filter_var(parse_url(config('app.url'), PHP_URL_HOST), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    $deleteDialogId = 'reseller-dns-delete-'.$zone->id;
    $fieldClass = 'mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2';
    $dialogStyle = 'position:fixed;inset:0;margin:auto;width:min(94vw,680px);max-height:90vh;overflow:auto;border:1px solid var(--color-border);border-radius:12px;padding:24px;background:var(--color-surface);color:var(--color-text)';
    $recordButtonClass = 'inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-lg border px-3 py-2 text-sm font-semibold';
    $exportRoute = ['account' => $hosting, 'zone' => $zone];
    $exportFilters = collect($filters)->except(['page', 'per_page'])->all();
    $deleteStyle = 'color:var(--color-danger)';
@endphp
<p data-dns-checked class="mb-2 text-sm">Last checked {{ $zone->checked_at ? $zone->checked_at->utc()->format('Y-m-d H:i:s').' UTC' : '—' }}</p>
<p class="mb-2 rounded-lg px-3 py-2 text-sm" style="background:var(--color-surface-subtle)">{{ $zone->message }}</p>
<style>
    .reseller-dns-filters { display: grid; grid-template-columns: minmax(180px,2fr) repeat(4,minmax(100px,1fr)) auto; gap: 12px; align-items: end; }
    .reseller-dns-filters > label { min-width: 0; }
    .reseller-dns-filters :is(input,select) { width: 100%; min-width: 0; box-sizing: border-box; }
    @media (max-width:1100px) { .reseller-dns-filters { grid-template-columns: repeat(3,minmax(0,1fr)); } }
    @media (max-width:650px) {
        .reseller-dns-filters { grid-template-columns: repeat(2,minmax(0,1fr)); }
        .reseller-dns-filters > label:first-of-type { grid-column: 1/-1; }
    }
</style>
<form method="GET" action="{{ $url }}" class="reseller-dns-filters my-3 rounded-xl border border-slate-200 p-3">
    <input type="hidden" name="tab" value="dns"><input type="hidden" name="zone" value="{{ $zone->name }}">
    <input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}">
    <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
    <label class="text-sm">Search <input class="{{ $fieldClass }}" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="253" placeholder="Name or value"></label>
    <label class="text-sm">Type <select class="{{ $fieldClass }}" name="type"><option value="">All types</option>
        @foreach ([...$types, 'NS', 'SOA'] as $type)<option @selected(($filters['type'] ?? '') === $type)>{{ $type }}</option>@endforeach
    </select></label>
    <label class="text-sm">Per page <select class="{{ $fieldClass }}" name="per_page">
        @foreach ([10, 25, 50] as $size)<option @selected($records->perPage() === $size)>{{ $size }}</option>@endforeach
    </select></label>
    <label class="text-sm">View <select class="{{ $fieldClass }}" name="cleanup"><option value="0">All records</option><option value="1" @selected($cleanup)>Cleanup review</option></select></label>
    <label class="text-sm">Results <select class="{{ $fieldClass }}" name="cleanup_scope">
        @foreach (['candidates' => 'Leftovers', 'all' => 'All results', 'unmanaged' => 'No hosted domain'] as $key => $label)
            <option value="{{ $key }}" @selected(($filters['cleanup_scope'] ?? 'candidates') === $key)>{{ $label }}</option>
        @endforeach
    </select></label>
    <div class="flex flex-wrap items-center gap-2">
        <button type="submit" class="{{ $recordButtonClass }}">Filter</button>
        <a class="{{ $recordButtonClass }}" href="{{ $url }}">Reset</a>
    </div>
</form>
@if ($editable)
    <dialog id="{{ $recordDialogId }}-multiple" aria-labelledby="{{ $recordDialogId }}-multiple-title" class="asdig-modal reseller-dns-dialog">
        <form method="POST" action="{{ $endpoint }}" class="p-6">
            @csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}">
            <input type="hidden" name="action" value="multi_add">
            <input type="hidden" name="records_text">
            <header class="flex items-center justify-between gap-4">
                <h2 id="{{ $recordDialogId }}-multiple-title" class="text-lg font-semibold">Add Multiple DNS Records</h2>
                <button type="button" data-dns-close class="{{ $recordButtonClass }}">Close</button>
            </header>
            <p class="mt-4 text-sm leading-6">Fill one record per row. Use <code>@</code> for the zone apex or a relative name such as <code>www</code>. Enclose TXT values in double quotes.</p>
            <div class="mt-5 overflow-x-auto">
                <table style="min-width:880px" class="w-full text-left text-sm">
                    <thead><tr>
                        <th scope="col" style="width:25%">Name</th>
                        <th scope="col" style="width:12%">Type</th>
                        <th scope="col" style="width:13%">TTL (seconds)</th>
                        <th scope="col" style="width:40%">Value</th>
                        <th scope="col">Action</th>
                    </tr></thead>
                    <tbody data-dns-batch-rows></tbody>
                </table>
            </div>
            <template data-dns-batch-template>
                <tr>
                    <td class="p-2"><input data-row-name maxlength="254" placeholder="@ or www" aria-label="Record name" class="{{ $fieldClass }}"></td>
                    <td class="p-2"><select data-row-type aria-label="Record type" class="{{ $fieldClass }}">
                        @foreach ($types as $type)<option>{{ $type }}</option>@endforeach
                    </select></td>
                    <td class="p-2"><input data-row-ttl type="number" min="60" max="604800" value="300" aria-label="TTL in seconds" class="{{ $fieldClass }}"></td>
                    <td class="p-2"><input data-row-value maxlength="8192" placeholder="IP address or record value" aria-label="Record value" class="{{ $fieldClass }}"></td>
                    <td class="p-2"><button type="button" data-dns-remove-row class="{{ $recordButtonClass }}" style="{{ $deleteStyle }}">Remove</button></td>
                </tr>
            </template>
            <div class="mt-4 flex items-center justify-between gap-3">
                <span data-dns-row-count class="text-xs" aria-live="polite"></span>
                <button type="button" data-dns-add-row class="{{ $recordButtonClass }}">Add Row</button>
            </div>
            <p data-dns-batch-error hidden role="alert" class="mt-4 text-sm" style="{{ $deleteStyle }}"></p>
            <div data-dns-batch-review hidden class="mt-5 rounded-lg border border-slate-200 p-4">
                <p class="text-sm font-semibold">Review the records before applying</p>
                <pre class="mt-3 max-h-64 overflow-auto whitespace-pre-wrap break-all text-xs"></pre>
            </div>
            <div class="mt-6 flex flex-wrap gap-3">
                <button type="submit" data-dns-batch-save class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white">Review Changes</button>
                <button type="button" data-dns-close class="{{ $recordButtonClass }}">Cancel</button>
            </div>
        </form>
    </dialog>
    <dialog id="{{ $recordDialogId }}-text" aria-labelledby="{{ $recordDialogId }}-text-title" class="asdig-modal reseller-dns-dialog">
        <form method="POST" action="{{ $endpoint }}" class="p-6">
            @csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}">
            <header class="flex items-center justify-between gap-4">
                <h2 id="{{ $recordDialogId }}-text-title" class="text-lg font-semibold">Edit DNS Records as Text</h2>
                <button type="button" data-dns-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button>
            </header>
            <p class="mt-4 text-sm leading-6">Use <code>absolute-name. TTL IN TYPE VALUE</code> for each record. Removing a line deletes that editable record. The server preserves protected records and updates the SOA serial automatically.</p>
            <label class="mt-5 block text-sm font-medium">DNS record text
                <textarea class="mt-2 block w-full rounded-lg border border-slate-300 p-3 font-mono text-sm" name="zone_text" required autofocus maxlength="524288" rows="15">{{ collect($zone->records ?? [])->filter(fn ($row) => ($row['editable'] ?? false) && in_array($row['type'], $types, true))->map(fn ($row) => $row['name'].' '.$row['ttl'].' IN '.$row['type'].' '.$row['value'])->implode("\n") }}</textarea>
            </label>
            <label class="mt-4 flex items-center gap-3 text-sm"><input type="checkbox" name="acknowledge" value="1" required> I reviewed the changes to the editable records.</label>
            <div class="mt-6 flex flex-wrap gap-3">
                <button name="action" value="text_edit" class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white">Save Text Changes</button>
                <button type="button" data-dns-close class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm">Cancel</button>
            </div>
        </form>
    </dialog>
    <dialog id="{{ $bulkId }}-dialog" aria-labelledby="{{ $bulkId }}-title" class="asdig-modal reseller-dns-dialog">
        <form id="{{ $bulkId }}" method="POST" action="{{ $endpoint }}" class="p-6">
            @csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}">
            <input type="hidden" name="action" value="bulk_delete">
            <header class="flex items-center justify-between gap-4">
                <h2 id="{{ $bulkId }}-title" class="text-lg font-semibold">Delete Selected DNS Records</h2>
                <button type="button" data-dns-close class="{{ $recordButtonClass }}">Close</button>
            </header>
            <p class="mt-4 text-sm">Review the exact records selected for deletion.</p>
            <ul data-dns-bulk-list class="mt-4 max-h-64 space-y-2 overflow-auto break-all text-sm"></ul>
            <label class="mt-5 block text-sm">Type DELETE to confirm
                <input name="confirmation" pattern="DELETE" autocomplete="off" required class="{{ $fieldClass }}">
            </label>
            <label class="mt-4 flex items-center gap-3 text-sm">
                <input type="checkbox" name="acknowledge" value="1" required> I reviewed the selected records and understand that deletion affects DNS.
            </label>
            <p data-dns-bulk-review hidden class="mt-4 text-sm font-semibold" role="status"></p>
            <div class="mt-6 flex flex-wrap gap-3">
                <button type="submit" data-dns-bulk-submit class="{{ $recordButtonClass }}" style="{{ $deleteStyle }}">Review Changes</button>
                <button type="button" data-dns-close class="{{ $recordButtonClass }}">Cancel</button>
            </div>
        </form>
    </dialog>
@elseif (! $canEdit)
    <p class="my-3 text-sm">This DNS zone is read-only.</p>
@else
    <p class="my-3 text-sm">Switch to All records to make changes.</p>
@endif
@if ($editable)
    <div class="reseller-dns-add-actions my-2 flex flex-wrap justify-end gap-2">
        <button type="button" class="{{ $recordButtonClass }}" data-reseller-dns-add aria-haspopup="dialog">Add Record</button>
        <button type="button" class="{{ $recordButtonClass }}" data-dns-open="{{ $recordDialogId }}-multiple" aria-haspopup="dialog">Add Multiple Records</button>
    </div>
@endif
<div class="reseller-dns-toolbar my-2 flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 px-3 py-2">
    @if ($editable)
        <div class="flex flex-wrap items-center gap-2">
            <span data-dns-selection-count aria-live="polite" class="whitespace-nowrap text-sm">0 selected (this page)</span>
            <button type="button" data-dns-clear-selection class="{{ $recordButtonClass }}" disabled>Clear Selection</button>
            <button type="button" data-dns-bulk-delete class="{{ $recordButtonClass }}" aria-haspopup="dialog" disabled>Delete Selected Records</button>
        </div>
    @endif
    <div class="flex flex-wrap items-center gap-2" style="margin-inline-start:auto">
        @if ($editable)
            <button type="button" class="{{ $recordButtonClass }}" data-dns-open="{{ $recordDialogId }}-text" aria-haspopup="dialog">Edit as Text</button>
        @endif
        <details class="relative">
            <summary class="{{ $recordButtonClass }} cursor-pointer">
                Export <span aria-hidden="true" class="ml-2">⌄</span>
            </summary>
            <div class="absolute right-0 z-20 mt-2 w-60 rounded-lg border border-slate-200 p-2 text-sm shadow-lg" style="background:var(--color-surface)">
                <a class="block rounded-lg px-3 py-2" href="{{ route('reseller.hosting.dns.export', array_merge($exportRoute, $exportFilters, ['format' => 'csv']), absolute: false) }}">Export CSV (filtered)</a>
                <a class="block rounded-lg px-3 py-2" href="{{ route('reseller.hosting.dns.export', $exportRoute + ['format' => 'txt'], absolute: false) }}">Export Zone Text</a>
            </div>
        </details>
    </div>
</div>
<div data-dns-results role="region" aria-label="DNS records" tabindex="0" style="max-height:60vh;overflow:auto" class="rounded-xl border border-slate-200">
    <table class="reseller-dns-table w-full text-left text-sm">
        <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
            @if ($editable)<th class="p-4" scope="col"><input type="checkbox" data-dns-select-page aria-label="Select editable records on this page" disabled></th>@endif
            @foreach (['name' => 'Name', 'type' => 'Type', 'ttl' => 'TTL (seconds)'] as $key => $label)
                @php($descending = ($filters['sort'] ?? 'name') === $key && ($filters['direction'] ?? 'asc') === 'asc')
                <th class="p-4" scope="col"><a href="{{ request()->fullUrlWithQuery(['tab' => 'dns', 'zone' => $zone->name, 'page' => 1, 'sort' => $key, 'direction' => $descending ? 'desc' : 'asc']) }}">{{ $label }} ↕</a></th>
            @endforeach
            <th class="p-4" scope="col">Value</th>
            @if ($cleanup)<th class="p-4" scope="col">Review status</th>@endif
            @if ($editable)<th class="p-4" scope="col">Action</th>@endif
        </tr></thead>
        <tbody>
            @forelse ($records as $record)
                @php($recordEditable = ($record['editable'] ?? false) && in_array($record['type'], $types, true))
                <tr class="border-t border-slate-100" @if ($editable && $recordEditable) style="cursor:pointer" @endif>
                    @if ($editable)<td class="p-4">@if ($recordEditable)<input type="checkbox" form="{{ $bulkId }}" data-dns-select-record name="ids[]" value="{{ $record['id'] }}" aria-label="Select {{ $record['name'] }} {{ $record['type'] }}">@else<span class="text-xs">—</span>@endif</td>@endif
                    <td class="p-4 font-medium">{{ $record['name'] }}</td><td class="p-4">{{ $record['type'] }}</td><td class="p-4">{{ $record['ttl'] }}</td><td class="max-w-xl break-all p-4 font-mono text-xs">{{ $record['value'] }}</td>
                    @if ($cleanup)<td class="p-4 text-xs">{{ $record['cleanup_status'] }}</td>@endif
                    @if ($editable)
                        <td class="p-4">
                            @if ($recordEditable)
                                <div class="inline-flex items-center gap-2" data-reseller-dns-record="{{ collect($record)->only(['id', 'name', 'type', 'ttl', 'value'])->toJson() }}">
                                    <button type="button" data-reseller-dns-edit aria-haspopup="dialog" class="{{ $recordButtonClass }}">Details / Edit</button>
                                    <button type="button" data-reseller-dns-delete aria-haspopup="dialog" class="{{ $recordButtonClass }}" style="{{ $deleteStyle }}">Delete Record</button>
                                </div>
                            @else
                                <span class="text-xs">Protected / Read-only</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr class="border-t border-slate-100"><td class="p-6" colspan="{{ 4 + ($cleanup ? 1 : 0) + ($editable ? 2 : 0) }}">No matching records.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div data-dns-pagination>{{ $records->appends(['tab' => 'dns', 'zone' => $zone->name])->links() }}</div>
<p data-dns-refresh-status role="status" class="mt-2 text-sm" hidden></p>

@if ($editable)
    <dialog id="{{ $recordDialogId }}" aria-labelledby="{{ $recordDialogId }}-title" data-server-ipv4="{{ $serverIpv4 }}" class="reseller-dns-dialog reseller-dns-editor" style="{{ $dialogStyle }}">
        <form method="POST" action="{{ $endpoint }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}">
            <input type="hidden" name="record_id">
            <input type="hidden" name="action" value="add">
            <div class="flex items-center justify-between gap-4">
                <h2 id="{{ $recordDialogId }}-title" class="text-lg font-semibold">Add DNS Record</h2>
                <button type="button" data-dns-close aria-label="Close DNS editor" class="asdig-dialog-close">&times;</button>
            </div>
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <label class="text-sm">Name
                    <input name="name" required maxlength="254" placeholder="@ or www" autofocus class="{{ $fieldClass }}">
                </label>
                <label class="text-sm">Type
                    <select name="type" class="{{ $fieldClass }}">
                        @foreach ($types as $type)<option>{{ $type }}</option>@endforeach
                    </select>
                </label>
                <label class="text-sm">TTL (seconds)
                    <input name="ttl" required type="number" min="60" max="604800" value="300" class="{{ $fieldClass }}">
                </label>
            </div>
            <label class="mt-4 block text-sm">Value (DNS record data)
                <textarea name="value" required maxlength="8192" rows="3" aria-describedby="{{ $recordDialogId }}-example" class="{{ $fieldClass }} font-mono"></textarea>
            </label>
            <p id="{{ $recordDialogId }}-example" data-dns-example aria-live="polite" class="mt-2 break-all text-xs">{{ $serverIpv4 ? 'Example: '.$serverIpv4 : 'Example: 192.0.2.10' }}</p>
            <p class="mt-2 text-xs">Use a trailing dot for external hostnames. Enclose TXT values in double quotes. Long TXT values can use multiple quoted chunks. TTL controls resolver cache duration.</p>
            <div class="mt-5 flex flex-wrap gap-3">
                <button type="submit" data-dns-save>Queue Change</button>
                <button type="button" data-dns-delete-current hidden style="{{ $deleteStyle }}">Delete Record</button>
                <button type="button" data-dns-close>Cancel</button>
            </div>
            <p class="mt-3 text-xs">The DNS worker validates and applies the change. If the zone changes while you edit, refresh and review the record before trying again.</p>
        </form>
    </dialog>
    <dialog id="{{ $deleteDialogId }}" aria-labelledby="{{ $deleteDialogId }}-title" class="reseller-dns-dialog" style="{{ $dialogStyle }}">
        <form method="POST" action="{{ $endpoint }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $zone->revision }}">
            <input type="hidden" name="record_id">
            <input type="hidden" name="action" value="delete">
            <h2 id="{{ $deleteDialogId }}-title" class="text-lg font-semibold">Delete DNS Record</h2>
            <p data-dns-delete-label class="mt-4 break-all text-sm"></p>
            <label class="mt-4 block text-sm">Type DELETE to confirm
                <input name="confirmation" pattern="DELETE" required autofocus class="{{ $fieldClass }}">
            </label>
            <div class="mt-5 flex flex-wrap gap-3">
                <button type="submit" style="{{ $deleteStyle }}">Confirm Deletion</button>
                <button type="button" data-dns-close>Cancel</button>
            </div>
        </form>
    </dialog>
    <style>
        .reseller-dns-dialog::backdrop { background: color-mix(in srgb, var(--color-overlay) 45%, transparent); }
        .reseller-dns-dialog [hidden] { display: none !important; }
        #customer-content .reseller-dns-editor { padding: 1rem !important; }
        #customer-content .reseller-dns-editor form > .grid { margin-top: .75rem; gap: .625rem; }
        #customer-content .reseller-dns-editor .asdig-dialog-close { min-width: 2rem; min-height: 2rem; border: 0; padding: 0 .375rem; font-size: 1.125rem; }
    </style>
    @once
        <script>
            {!! file_get_contents(public_path('asdesk-dns-advanced.js')) !!}
        </script>
    @endonce
    <script>
        (() => {
            const editor = document.getElementById(@json($recordDialogId));
            const deletion = document.getElementById(@json($deleteDialogId));
            const zoneSection = editor.closest('[data-reseller-zone]');
            const fields = editor.querySelector('form').elements;
            const deleteCurrent = editor.querySelector('[data-dns-delete-current]');
            const examples = {
                A: editor.dataset.serverIpv4 || '192.0.2.10',
                AAAA: '2001:db8::1',
                CNAME: 'target.example.com.',
                MX: '10 mail.example.com.',
                TXT: '"example verification text"',
                CAA: '0 issue "letsencrypt.org"',
                SRV: '10 5 443 service.example.com.',
            };
            function updateExample() {
                editor.querySelector('[data-dns-example]').textContent = 'Example: ' + examples[fields.type.value];
            }
            fields.type.addEventListener('change', updateExample);
            let currentRecord = null;

            function openEditor(record) {
                currentRecord = record;
                fields.action.value = record ? 'edit' : 'add';
                fields.record_id.value = record?.id ?? '';
                fields.name.value = record?.name ?? '';
                fields.type.value = record?.type ?? 'A';
                fields.ttl.value = record?.ttl ?? 300;
                fields.value.value = record?.value ?? '';
                editor.querySelector('h2').textContent = record ? 'Edit DNS Record' : 'Add DNS Record';
                updateExample();
                deleteCurrent.hidden = !record;
                editor.showModal();
            }

            function openDeletion(record) {
                const deleteFields = deletion.querySelector('form').elements;
                deleteFields.record_id.value = record.id;
                deleteFields.confirmation.value = '';
                deletion.querySelector('[data-dns-delete-label]').textContent = record.type + ' ' + record.name;
                deletion.showModal();
            }

            zoneSection.querySelector('[data-reseller-dns-add]').addEventListener('click', () => openEditor(null));
            zoneSection.addEventListener('click', event => {
                const actions = event.target.closest('tr')?.querySelector('[data-reseller-dns-record]');
                if (!actions) return;
                const record = JSON.parse(actions.dataset.resellerDnsRecord);
                if (event.target.closest('[data-reseller-dns-delete]')) openDeletion(record);
                else if (event.target.closest('[data-reseller-dns-edit]') ||
                    (!event.target.closest('button, a, input, label') && !window.getSelection()?.toString())) openEditor(record);
            });
            deleteCurrent.addEventListener('click', () => openDeletion(currentRecord));
            const batch = document.getElementById(editor.id + '-multiple');
            const batchForm = batch.querySelector('form');
            const rows = batch.querySelector('[data-dns-batch-rows]');
            const template = batch.querySelector('[data-dns-batch-template]');
            const add = batch.querySelector('[data-dns-add-row]');
            const review = batch.querySelector('[data-dns-batch-review]');
            const error = batch.querySelector('[data-dns-batch-error]');
            const save = batch.querySelector('[data-dns-batch-save]');

            function updateRows() {
                const count = rows.children.length;
                add.disabled = count >= 50;
                rows.querySelectorAll('[data-dns-remove-row]').forEach(button => button.disabled = count <= 1);
                batch.querySelector('[data-dns-row-count]').textContent = count + ' rows · Blank rows are ignored · Maximum 50';
            }

            function resetReview() {
                batchForm.elements.records_text.value = '';
                review.hidden = true;
                error.hidden = true;
                save.textContent = 'Review Changes';
            }

            add.addEventListener('click', () => {
                rows.append(template.content.cloneNode(true));
                updateRows();
                resetReview();
                rows.lastElementChild.querySelector('[data-row-name]').focus();
            });
            rows.addEventListener('click', event => {
                const remove = event.target.closest('[data-dns-remove-row]');
                if (!remove || rows.children.length <= 1) return;
                const row = remove.closest('tr');
                const adjacent = row.nextElementSibling ?? row.previousElementSibling;
                row.remove();
                updateRows();
                resetReview();
                adjacent.querySelector('[data-row-name]').focus();
            });
            rows.addEventListener('input', resetReview);
            rows.addEventListener('change', resetReview);

            batchForm.addEventListener('submit', event => {
                try {
                    const records = window.asdigSerializeDnsRows([...rows.children].map(row => ({
                        name: row.querySelector('[data-row-name]').value,
                        type: row.querySelector('[data-row-type]').value,
                        ttl: row.querySelector('[data-row-ttl]').value,
                        value: row.querySelector('[data-row-value]').value,
                    })));
                    if (!review.hidden && batchForm.elements.records_text.value === records) return;
                    event.preventDefault();
                    batchForm.elements.records_text.value = records;
                    review.querySelector('pre').textContent = records.split('\n').map(line => '+ ' + line).join('\n');
                    review.hidden = false;
                    save.textContent = 'Apply DNS Changes';
                    error.hidden = true;
                } catch (failure) {
                    event.preventDefault();
                    error.textContent = failure.message;
                    error.hidden = false;
                }
            });

            for (let index = 0; index < 10; index++) rows.append(template.content.cloneNode(true));
            updateRows();

            const bulk = document.getElementById(@json($bulkId) + '-dialog');
            const bulkForm = bulk.querySelector('form');
            const selectPage = () => zoneSection.querySelector('[data-dns-select-page]');
            const clearSelection = zoneSection.querySelector('[data-dns-clear-selection]');
            const deleteSelected = zoneSection.querySelector('[data-dns-bulk-delete]');
            const selectionCount = zoneSection.querySelector('[data-dns-selection-count]');
            const recordBoxes = () => [...zoneSection.querySelectorAll('[data-dns-select-record]')];
            const selectedBoxes = () => recordBoxes().filter(box => box.checked);
            const bulkReview = bulk.querySelector('[data-dns-bulk-review]');
            const bulkSubmit = bulk.querySelector('[data-dns-bulk-submit]');

            function updateSelection() {
                const count = selectedBoxes().length;
                selectPage().disabled = !recordBoxes().length;
                selectPage().checked = count > 0 && count === recordBoxes().length;
                selectPage().indeterminate = count > 0 && count < recordBoxes().length;
                clearSelection.disabled = deleteSelected.disabled = !count;
                selectionCount.textContent = count + ' selected (this page)';
            }

            function resetBulkReview() {
                bulkReview.hidden = true;
                bulkSubmit.textContent = 'Review Changes';
            }

            zoneSection.addEventListener('change', event => {
                if (event.target === selectPage()) recordBoxes().forEach(box => box.checked = selectPage().checked);
                if (event.target.matches('[data-dns-select-page], [data-dns-select-record]')) updateSelection();
            });
            clearSelection.addEventListener('click', () => {
                recordBoxes().forEach(box => box.checked = false);
                updateSelection();
            });
            updateSelection();

            deleteSelected.addEventListener('click', () => {
                const selected = selectedBoxes();
                if (!selected.length) return;
                const list = bulk.querySelector('[data-dns-bulk-list]');
                list.replaceChildren(...selected.map(box => {
                    const record = JSON.parse(box.closest('tr').querySelector('[data-reseller-dns-record]').dataset.resellerDnsRecord);
                    const item = document.createElement('li');
                    item.textContent = [record.name, record.type, record.value].join(' ');
                    return item;
                }));
                bulkForm.elements.confirmation.value = '';
                bulkForm.elements.acknowledge.checked = false;
                resetBulkReview();
                bulk.showModal();
            });
            bulkForm.addEventListener('input', resetBulkReview);
            bulkForm.addEventListener('submit', event => {
                const count = selectedBoxes().length;
                if (count && !bulkReview.hidden) return;
                event.preventDefault();
                if (!count) return;
                bulkReview.textContent = 'Confirm deletion of the ' + count + ' selected record(s) listed above.';
                bulkReview.hidden = false;
                bulkSubmit.textContent = 'Apply Deletion';
            });

            let submitting = false;
            let pendingOperation = null;
            const refreshStatus = zoneSection.querySelector('[data-dns-refresh-status]');

            document.addEventListener('asdig-dns-list-refresh', async event => {
                if (pendingOperation === null || event.detail?.id !== pendingOperation) return;
                pendingOperation = null;
                try {
                    const response = await fetch(location.href, {cache: 'no-store', redirect: 'error'});
                    if (!response.ok) throw Error();
                    const updated = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const next = [...updated.querySelectorAll('[data-reseller-zone]')]
                        .find(section => section.dataset.resellerZone === zoneSection.dataset.resellerZone);
                    const history = updated.querySelector('[data-reseller-dns-history]');
                    if (history) document.querySelector('[data-reseller-dns-history]').replaceChildren(...history.childNodes);
                    const revision = next?.querySelector('input[name="revision"]')?.value;
                    if (!revision || !next.querySelector('[data-dns-results]')) throw Error();
                    for (const selector of ['[data-dns-results]', '[data-dns-pagination]', '[data-dns-checked]']) {
                        zoneSection.querySelector(selector).replaceChildren(...next.querySelector(selector).childNodes);
                    }
                    for (const field of zoneSection.querySelectorAll('input[name="revision"]')) {
                        if (event.detail.completed || !field.closest('dialog[open]')) field.value = revision;
                    }
                    const zoneText = zoneSection.querySelector('[name="zone_text"]');
                    if (event.detail.completed || !zoneText.closest('dialog[open]')) {
                        zoneText.value = next.querySelector('[name="zone_text"]').value;
                    }
                    updateSelection();
                    refreshStatus.hidden = true;
                    document.dispatchEvent(new CustomEvent('asdig-creation-list-refreshed', {detail: {kind: 'dns-operation'}}));
                } catch {
                    refreshStatus.textContent = 'The operation finished. Refresh the page to see the latest DNS records.';
                    refreshStatus.hidden = false;
                }
            });

            zoneSection.addEventListener('submit', async event => {
                if (!event.target.closest('.reseller-dns-dialog') || event.defaultPrevented || !window.asdigCreationProgress) return;
                event.preventDefault();
                if (submitting || pendingOperation !== null) return;
                const form = event.target;
                const data = new FormData(form, event.submitter);
                const status = form.querySelector('[data-dns-submit-status]') ?? document.createElement('p');
                status.dataset.dnsSubmitStatus = '';
                status.setAttribute('role', 'status');
                status.textContent = 'Submitting DNS change…';
                form.append(status);
                submitting = true;
                try {
                    const response = await fetch(form.getAttribute('action'), {method: 'POST', body: data, redirect: 'error', headers: {Accept: 'application/json'}});
                    const result = await response.json();
                    if (!response.ok) throw Error(Object.values(result.errors ?? {}).flat().join(' ') || result.message || 'DNS submission failed.');
                    const progress = new URL(result.progress_url, location.href);
                    const operation = Number(progress.searchParams.get('operation'));
                    if (!Number.isSafeInteger(operation) || operation < 1) throw Error('Refresh the page before retrying. The DNS operation may have queued.');
                    pendingOperation = operation;
                    window.asdigCreationProgress(progress.href);
                    status.textContent = '';
                } catch (error) {
                    pendingOperation = null;
                    status.textContent = error.message || 'Could not confirm submission. Refresh the page before retrying.';
                } finally {
                    submitting = false;
                }
            });

            zoneSection.querySelectorAll('[data-dns-open]').forEach(button => {
                button.addEventListener('click', () => {
                    const dialog = document.getElementById(button.dataset.dnsOpen);
                    dialog.showModal();
                    if (dialog === batch) rows.querySelector('[data-row-name]').focus();
                });
            });
            zoneSection.querySelectorAll('.reseller-dns-dialog').forEach(dialog => {
                dialog.querySelectorAll('[data-dns-close]').forEach(button => {
                    button.addEventListener('click', () => dialog.close());
                });
            });
        })();
    </script>
@endif
