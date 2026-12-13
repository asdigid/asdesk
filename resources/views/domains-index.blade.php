@extends('admin-layout')
@section('title', 'Domains')
@section('content')
<div class="asdesk-domains-page">
@php
    $cleanup = false;
    $redirects = request()->query('section') === 'redirects';
    $domainTabs = ['' => 'All domains', 'primary' => 'Primary domains', 'addon' => 'Addon domains', 'subdomain' => 'Subdomains', 'alias' => 'Domain Aliases', 'observed' => 'Existing sites'];
    $tabClass = 'rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm font-medium text-slate-600';
@endphp
<div class="mb-7 flex flex-wrap items-center justify-between gap-4">
    <div><h1 class="text-2xl font-semibold">Domains</h1><p class="mt-2 text-sm text-slate-500">All websites in one list. Click a row to view details and available actions.</p></div>
    <a data-domain-add @if($cleanup || $redirects) hidden @endif href="{{ route('admin.domains.create', ['kind' => in_array($filters['kind'] ?? '', ['subdomain', 'alias'], true) ? $filters['kind'] : 'addon'], absolute: false) }}" class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">{{ match ($filters['kind'] ?? '') { 'addon' => 'Add Addon Domain', 'subdomain' => 'Add Subdomain', 'alias' => 'Add Domain Alias', default => 'Add Domain' } }}</a>
</div>
<nav data-domain-type-tabs aria-label="Domains sections" class="mb-5 flex flex-wrap gap-2">
    @foreach($domainTabs as $key => $label)
        <a data-domain-type-tab data-domain-kind="{{ $key }}" href="{{ route('admin.domains.index', array_merge($filters, ['kind' => $key]), absolute: false) }}" @if(! $redirects && ! $cleanup && ($filters['kind'] ?? '') === $key) aria-current="page" @endif class="{{ $tabClass }}"><span>{{ $label }}</span></a>
    @endforeach
    <a data-domain-type-tab data-domain-redirects-tab href="{{ route('admin.domains.index', array_merge($filters, ['section' => 'redirects']), absolute: false) }}" @if($redirects) aria-current="page" @endif class="{{ $tabClass }}"><span>Domain redirects</span> </a>
</nav>
<div data-domains-tab-loader></div>
<p data-domain-list-note role="status" aria-live="polite" class="asdesk-domain-flash"></p>
@include('admin-domain-redirects')
<div data-domain-list @if($redirects || $cleanup) hidden @endif>

<form data-domain-filters method="GET" action="{{ route('admin.domains.index', absolute: false) }}" class="asdig-domain-live-filters mb-5 rounded-xl border border-slate-200 bg-white p-5"><input type="hidden" name="kind" value="{{ $filters['kind'] ?? '' }}"><input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}"><label class="text-xs font-medium text-slate-600">Search domain or owner<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Search…" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></label><label class="text-xs font-medium text-slate-600">Owner<select name="account" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option value="">All owners</option>@foreach($accounts as $account)<option value="{{ $account->id }}" @selected((string) ($filters['account'] ?? '') === (string) $account->id)>{{ $account->username }}</option>@endforeach</select></label>
@foreach(['status' => ['Status', ['pending' => 'Pending', 'queued' => 'Queued', 'provisioning' => 'Provisioning', 'active' => 'Active', 'ssl_pending' => 'SSL pending', 'dns_pending' => 'DNS pending', 'failed' => 'Failed', 'observed' => 'Existing inventory', 'suspended' => 'Suspended']], 'ssl' => ['SSL', ['issued' => 'Issued', 'pending' => 'Pending', 'not_requested' => 'Not requested', 'not_checked' => 'Not checked']]] as $key => [$label, $options])<label class="text-xs font-medium text-slate-600">{{ $label }}<select name="{{ $key }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option value="">All</option>@foreach($options as $value => $text)<option value="{{ $value }}" @selected(($filters[$key] ?? '') === $value)>{{ $text }}</option>@endforeach</select></label>@endforeach
<label class="text-xs font-medium text-slate-600">Entries per page<select name="per_page">@foreach([10, 20, 50, 100] as $pageSize)<option value="{{ $pageSize }}" @selected((int) ($filters['per_page'] ?? 20) === $pageSize)>{{ $pageSize }}</option>@endforeach</select></label>
<a data-domain-reset href="{{ route('admin.domains.index', absolute: false) }}" class="asdig-domain-filter-reset">Reset</a></form>
<p class="asdesk-domain-helper">Select managed domains on this page only.</p>
<span data-domain-selection-live class="sr-only" aria-live="polite" aria-atomic="true"></span>
<div data-domain-toolbar data-preview-url="{{ route('admin.domains.bulk-preview', absolute: false) }}" data-bulk-url="{{ route('admin.domains.bulk', absolute: false) }}" class="asdesk-domain-toolbar rounded-xl border border-slate-200 bg-white" hidden>
    @csrf
    <span data-domain-selection class="text-sm font-medium">0 selected</span>
    <select data-domain-bulk-action aria-label="Bulk action" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <option value="ssl">Retry SSL</option><option value="delete">Delete domains</option>
    </select>
    <button type="button" data-domain-bulk-review disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Review action</button>
    <button type="button" data-domain-clear class="text-sm text-slate-600">Clear selection</button>
</div>
<div id="asdig-domain-results" data-total="{{ $sites->total() }}">
    <section class="asdesk-domain-table rounded-xl border border-slate-200 bg-white">
        <div class="asdesk-domain-table-scroll" role="region" aria-label="Domains table" tabindex="0">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">Domains and subdomains</caption>
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th scope="col"><input type="checkbox" data-domain-select-page aria-label="Select eligible domains on this page"></th>
                        @foreach(['name' => 'Domain', 'owner' => 'Owner', 'kind' => 'Type', 'document_root' => 'Document root', 'php_version' => 'PHP', 'dns_status' => 'DNS', 'ssl_status' => 'SSL', 'status' => 'Status'] as $key => $heading)
                            @php
                                $active = ($filters['sort'] ?? 'name') === $key;
                                $direction = $active && ($filters['direction'] ?? 'asc') === 'asc' ? 'desc' : 'asc';
                            @endphp
                            <th scope="col" class="asdesk-domain-col-{{ $key }}" aria-sort="{{ $active ? (($filters['direction'] ?? 'asc') === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <a data-domain-sort href="{{ route('admin.domains.index', array_merge($filters, ['sort' => $key, 'direction' => $direction]), absolute: false) }}" class="inline-flex items-center gap-2 hover:text-blue-700">{{ $heading }}<span aria-hidden="true">{{ $active ? (($filters['direction'] ?? 'asc') === 'asc' ? '↑' : '↓') : '↕' }}</span></a>
                            </th>
                        @endforeach
                        <th scope="col"><span class="sr-only">Details</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($sites as $site)
                        @php
                            $eligible = in_array($site->kind, ['addon', 'subdomain'], true) && in_array($site->status, ['active', 'ssl_pending', 'dns_pending'], true);
                            $siteKey = $site->source.'-'.$site->id;
                            $documentRoot = $site->document_root ?? '';
                            $shortRoot = mb_strlen($documentRoot) > 36
                                ? mb_substr($documentRoot, 0, 16).'…'.mb_substr($documentRoot, -19)
                                : $documentRoot;
                        @endphp
                        <tr data-domain-row data-dialog-url="{{ route('admin.domains.dialog', ['kind' => $site->source, 'id' => $site->id], absolute: false) }}" data-domain-key="{{ $siteKey }}" tabindex="0" aria-label="View domain {{ $site->name }}">
                            <td>
                                @if ($site->kind === 'primary')
                                    <x-tooltip :id="'domain-select-tip-'.$siteKey" text="Primary domains are managed in User Accounts." data-domain-no-open>
                                        <input type="checkbox" data-domain-select value="{{ $site->id }}" disabled aria-label="Select {{ $site->name }}">
                                    </x-tooltip>
                                @else
                                    <input type="checkbox" data-domain-select value="{{ $site->id }}" @disabled(! $eligible) aria-label="Select {{ $site->name }}">
                                @endif
                            </td>
                            <td class="font-medium text-blue-700">
                                <a href="{{ $site->source === 'primary' ? route('admin.hosting-accounts.show', $site->id, absolute: false) : route('admin.domains.show', $site->id, absolute: false) }}">{{ $site->name }}</a>
                                <span class="asdesk-domain-meta">Parent: {{ $site->parent_domain ?? '—' }}</span>
                            </td>
                            <td>{{ $site->owner }}</td>
                            <td>{{ ['primary' => 'Primary domain', 'addon' => 'Addon domain', 'subdomain' => 'Subdomain', 'alias' => 'Domain alias', 'observed' => 'Existing — read-only'][$site->kind] ?? 'Other' }}</td>
                            <td class="asdesk-domain-col-document_root">
                                @if ($site->kind === 'alias')
                                    Shared with target
                                @elseif ($documentRoot !== '')
                                    <div class="asdesk-domain-root">
                                        <x-tooltip :id="'domain-path-tip-'.$siteKey" :text="$documentRoot" data-domain-no-open>
                                            <code>{{ $shortRoot }}</code>
                                        </x-tooltip>
                                        <button type="button" data-domain-copy="{{ $documentRoot }}" aria-label="Copy document root for {{ $site->name }}" title="Copy document root">
                                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/></svg>
                                        </button>
                                    </div>
                                @endif
                            </td>
                            <td>{{ $site->php_version }}</td>
                            <td>
                                @if ($site->kind === 'alias' && $site->dns_status === 'ready')
                                    <span class="asdesk-domain-meta">Public DNS ready</span>
                                @elseif ($site->dns_status === 'ready')
                                    <x-status-badge status="authoritative_ready" />
                                @elseif ($site->kind === 'primary')
                                    <x-tooltip :id="'domain-dns-tip-'.$siteKey" text="DNS is not hosted on this server or has not been verified." data-domain-no-open>
                                        <x-status-badge status="not_verified" />
                                    </x-tooltip>
                                @else
                                    <x-status-badge status="not_verified" />
                                @endif
                            </td>
                            <td><x-status-badge :status="$site->ssl_status ?? 'unknown'" /></td>
                            <td><x-status-badge :status="$site->status ?? 'unknown'" /></td>
                            <td>
                                <button type="button" data-domain-open aria-label="View details for {{ $site->name }}">
                                    <svg viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-slate-600">No matching domains.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('table-footer', [
            'paginator' => $sites,
            'itemLabel' => 'websites',
            'tableNote' => 'Primary domains use User Accounts; existing inventory remains read-only.',
        ])
    </section>
</div>
</div>
<dialog id="asdig-domain-create-dialog" closedby="none" aria-labelledby="domain-create-title" class="asdig-domain-modal">
    <header class="flex items-center justify-between gap-4 border-b border-slate-200 p-5">
        <h2 id="domain-create-title" class="text-lg font-semibold">Add domain</h2>
        <button type="button" data-domain-create-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button>
    </header>
    <div class="space-y-3 p-5">
        <p class="text-sm text-slate-500">Add an addon domain or subdomain to an existing hosting account.</p>
        <p data-domain-create-status role="status" class="text-sm text-slate-600"></p>
        <div data-domain-create-body></div>
    </div>
</dialog>
<dialog id="asdig-domain-dialog" closedby="none" aria-labelledby="domain-dialog-title" class="asdig-domain-modal"><header class="flex items-center justify-between gap-4 border-b border-slate-200 p-5"><h2 id="domain-dialog-title" class="text-lg font-semibold">Domain details</h2><button type="button" data-domain-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></header><p data-domain-dialog-note role="status" aria-live="polite" class="px-5 pt-4 text-sm text-blue-700"></p><div data-domain-dialog-body class="p-5"></div></dialog>
<dialog id="asdig-domain-bulk-dialog" closedby="none" aria-labelledby="domain-bulk-title" class="asdig-domain-modal"><header class="flex items-center justify-between gap-4 border-b border-slate-200 p-5"><h2 id="domain-bulk-title" class="text-lg font-semibold">Bulk domain action</h2><button type="button" data-domain-bulk-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></header><div class="space-y-4 p-5"><p data-domain-bulk-note role="status" aria-live="polite" class="text-sm text-blue-700"></p><ul data-domain-bulk-results class="max-h-72 space-y-2 overflow-y-auto text-sm"></ul><div data-domain-bulk-delete hidden class="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm"><label class="block">Website files<select data-domain-delete-scope class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="website_keep_files_v2">Keep website files (default)</option><option value="website_files_backup_v3">Remove website files with a private recovery backup</option></select></label><label class="block">If removing files, also type DELETE FILES<input data-domain-files-confirm autocomplete="off" placeholder="DELETE FILES" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label><p>Remove the selected domains and their managed DNS records. Website files are kept by default. If removing files, the website directory is moved into a private recovery backup. Shared directories and unsafe paths are refused. External DNS and certificates are retained. Remove child subdomains first.</p><label class="flex gap-2"><input type="checkbox" data-domain-bulk-ack>I understand this deletion scope.</label><label class="block">Type DELETE<input data-domain-bulk-confirm autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label></div><button type="button" data-domain-bulk-apply disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Confirm and queue action</button></div></dialog>
<style>.asdig-domain-modal { position:fixed;inset:0;margin:0;padding:0;border:0;background:var(--color-surface);color:var(--color-text);width:100vw;max-width:100vw;height:100dvh;max-height:100dvh;overflow-y:auto; } .asdig-domain-modal:not([open]),.asdig-domain-modal [hidden] { display:none!important; } .asdig-domain-modal::backdrop { background:color-mix(in srgb, var(--color-overlay) 45%, transparent); } @media(min-width:640px) { .asdig-domain-modal {inset:auto;top:50%;left:50%;transform:translate(-50%,-50%);width:min(850px,94vw);height:auto;max-height:90dvh;border-radius:1rem;box-shadow:0 24px 80px color-mix(in srgb, var(--color-shadow) 25%, transparent);} }</style>
</div>
<script src="{{ asset('asdesk-live-inventory.js') }}" defer></script>
<script src="{{ asset('asdesk-admin-domain-redirects.js') }}?v={{ hash_file('sha256', public_path('asdesk-admin-domain-redirects.js')) }}" defer></script>
<script src="{{ asset('asdesk-domain-workspace.js') }}?v={{ hash_file('sha256', public_path('asdesk-domain-workspace.js')) }}" defer></script>
<script src="{{ asset('asdesk-domain-create.js') }}?v=domain-alias-1" defer></script>
@endsection
