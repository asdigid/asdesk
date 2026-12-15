@php
    $isResellerList = $isResellerList ?? false;
    $listRoute = $isResellerList ? 'reseller.accounts.index' : 'admin.hosting-accounts.index';
    $showBulk = ! $isResellerList || $reseller->allows('suspend') || $reseller->allows('ssl');
    $createRoute = $isResellerList ? 'reseller.accounts.create' : 'admin.hosting-accounts.create';
@endphp
@extends($isResellerList ? 'reseller-layout' : 'admin-layout')

@section('title', $isResellerList ? 'Hosting Accounts' : 'User Accounts')
@section('account-workspace-navigation', '1')

@section('content')
@php
    $accountTabQuery = request()->query();
    unset($accountTabQuery['account_tab']);
    $accountListUrl = route($listRoute, $accountTabQuery, absolute: false);
@endphp
<div class="mb-8 flex flex-wrap items-end justify-between gap-4">
    <div><h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ $isResellerList ? 'Hosting Accounts' : 'User Accounts' }}</h1><p class="mt-2 text-sm text-slate-500">Manage your hosting accounts and provisioning status.</p></div>
    @if (! $isResellerList || $canCreateAccount)
    <a data-account-list-create href="{{ route($createRoute, absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Create Account</a>
    @endif
</div>
@unless ($isResellerList)
<nav data-account-tabs aria-label="User Accounts sections" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4">
    <a data-workspace-tab data-account-tab="list" href="{{ $accountListUrl }}" aria-current="page" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-600">@include('admin-menu-icon', ['iconLabel' => 'List Accounts'])<span>List Accounts</span></a>
    <a data-workspace-tab href="{{ route($createRoute, absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-600">@include('admin-menu-icon', ['iconLabel' => 'Create Account'])<span>Create Account</span></a>
</nav>
<div data-account-tab-loader></div>
<p data-account-tab-status role="status" class="text-sm text-slate-500"></p>
@endunless
<div data-account-tab-panel="list">
<h2 class="mb-4 text-lg font-semibold">List Accounts</h2>
<div class="mb-6 grid gap-5 sm:grid-cols-2">
    <article class="rounded-2xl border border-slate-200 bg-white p-6"><p class="text-sm text-slate-500">Account requests</p><p class="mt-3 text-3xl font-semibold"><span data-account-count>{{ $accounts->total() }}</span></p></article>
    <article class="rounded-2xl border border-slate-200 bg-white p-6"><p class="text-sm text-slate-500">Pending provisioning</p><p class="mt-3 text-3xl font-semibold text-blue-600"><span data-account-pending>{{ $pendingCount }}</span></p></article>
</div>
<style id="asdig-account-filter-row">
#asdig-account-filters{width:100%;container-type:inline-size}
#asdig-account-filters>.grid{width:100%;align-items:end;gap:12px;grid-template-columns:repeat(2,minmax(0,1fr))}
#asdig-account-filters>.grid>div{min-width:0}
#asdig-account-filters>.grid>div:first-child{grid-column:1/-1}
#asdig-account-filters>.grid>div:last-child{grid-column:1/-1;justify-content:flex-end}
#asdig-account-filters [data-account-advanced-filters]>.grid{grid-template-columns:repeat(2,minmax(0,1fr))}
#asdig-account-filters label{white-space:nowrap}
#asdig-account-filters :is(input,select){box-sizing:border-box;min-width:0;width:100%;height:36px;margin-top:6px;padding:7px 10px;font-size:13px}
#asdig-account-filters [data-account-reset]{display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;height:36px;padding:7px 12px;white-space:nowrap;font-size:13px}
#asdig-account-filters>p{margin-top:12px;padding-top:12px}
@container (min-width:40rem){
    #asdig-account-filters>.grid{grid-template-columns:minmax(0,2fr) repeat(2,minmax(0,1fr)) auto}
    #asdig-account-filters>.grid>div:is(:first-child,:last-child){grid-column:auto}
    #asdig-account-filters [data-account-advanced-filters]>.grid{grid-template-columns:repeat(3,minmax(0,1fr))}
}
@container (min-width:54rem){
    #asdig-account-filters [data-account-advanced-filters]>.grid{grid-template-columns:repeat(5,minmax(0,1fr))}
}
</style>
<form id="asdig-account-filters" method="GET" action="{{ route($listRoute, absolute: false) }}" data-account-filters class="mb-6 rounded-2xl border border-slate-200 bg-white p-5">
<input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'id' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'desc' }}">
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"><div><label for="filter-q" class="block text-xs font-medium text-slate-600">Search accounts</label><input id="filter-q" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Username, domain, name or email" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></div>
@foreach(['status' => ['Account status', ['pending' => 'Pending', 'provisioning' => 'Provisioning', 'active' => 'Active', 'ssl_pending' => 'SSL pending', 'suspended' => 'Suspended', 'failed' => 'Failed']]] as $key => [$label, $options])
<div><label for="filter-{{ $key }}" class="block text-xs font-medium text-slate-600">{{ $label }}</label><select id="filter-{{ $key }}" name="{{ $key }}" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option value="">All</option>@foreach($options as $value => $text)<option value="{{ $value }}" @selected((string) ($filters[$key] ?? '') === (string) $value)>{{ $text }}</option>@endforeach</select></div>
@endforeach
<div><label for="filter-per-page" class="block text-xs font-medium text-slate-600">Entries per page</label><select id="filter-per-page" name="per_page" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm">
@foreach([10, 20, 25, 50] as $size)<option value="{{ $size }}" @selected($accounts->perPage() === $size)>{{ $size }}</option>@endforeach
</select></div>
<div class="flex flex-wrap items-end gap-2"><noscript><button class="rounded-lg border border-slate-200 px-4 py-2.5 text-sm">Apply filters</button></noscript><a href="{{ route($listRoute, absolute: false) }}" data-account-reset class="rounded-lg border border-slate-200 px-4 py-2.5 text-sm">Reset</a></div>
</div>
@php($advancedCount = count(array_filter(array_intersect_key($filters, array_flip(['php', 'ssh', 'ssl', 'package', 'reseller'])), fn ($value) => $value !== '' && $value !== null)))
<details class="mt-3" data-account-advanced-filters>
    <summary class="w-fit cursor-pointer rounded-lg border border-slate-200 px-3 py-2 text-sm">More filters <span data-account-advanced-count @if(!$advancedCount) hidden @endif>({{ $advancedCount }})</span></summary>
    <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
@foreach(['php' => ['PHP version', ['8.3' => '8.3', '8.4' => '8.4', '8.5' => '8.5']], 'ssh' => ['SSH setting', ['enabled' => 'Enabled', 'disabled' => 'Disabled']], 'ssl' => ['SSL status', ['issued' => 'Issued', 'pending' => 'Pending', 'not_requested' => 'Not requested']]] as $key => [$label, $options])
<div><label for="filter-{{ $key }}" class="block text-xs font-medium text-slate-600">{{ $label }}</label><select id="filter-{{ $key }}" name="{{ $key }}" data-account-advanced-filter class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option value="">All</option>@foreach($options as $value => $text)<option value="{{ $value }}" @selected((string) ($filters[$key] ?? '') === (string) $value)>{{ $text }}</option>@endforeach</select></div>
@endforeach
@foreach((['package' => ['Package', $packages]] + ($isResellerList ? [] : ['reseller' => ['Reseller', $resellers]])) as $key => [$label, $records])<div><label for="filter-{{ $key }}" class="block text-xs font-medium text-slate-600">{{ $label }}</label><select id="filter-{{ $key }}" name="{{ $key }}" data-account-advanced-filter class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option value="">All</option><option value="none" @selected(($filters[$key] ?? '') === 'none')>{{ $key === 'package' ? 'Server defaults' : 'Administrator — no reseller' }}</option>@foreach($records as $record)<option value="{{ $record->id }}" @selected((string) ($filters[$key] ?? '') === (string) $record->id)>{{ $record->name }}</option>@endforeach</select></div>@endforeach
    </div>
</details>
<p class="mt-4 border-t border-slate-100 pt-4 text-xs text-slate-500"><span data-account-count>{{ $accounts->total() }}</span> matching accounts. Filters update automatically. SSH is blocked while suspended.</p>
</form>
@if ($showBulk)
<div data-bulk-toolbar data-preview-url="{{ route($isResellerList ? 'reseller.accounts.bulk-preview' : 'admin.hosting-accounts.bulk-preview', absolute: false) }}" data-apply-url="{{ route($isResellerList ? 'reseller.accounts.bulk' : 'admin.hosting-accounts.bulk', absolute: false) }}" class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-4">
@csrf<span data-selected-count class="text-sm font-medium">0 selected</span><select data-bulk-action aria-label="Bulk action" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">@if (! $isResellerList || $reseller->allows('suspend'))<option value="suspend">Suspend accounts</option><option value="resume">Reactivate accounts</option>@endif @if (! $isResellerList || $reseller->allows('ssl'))<option value="ssl">Generate / retry SSL</option>@endif @unless ($isResellerList)<option value="php-default">Change PHP version</option><option value="delete">Delete accounts</option>@endunless</select><button type="button" data-bulk-review disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Review action</button><button type="button" data-selection-clear class="text-sm text-slate-500">Clear selection</button><span class="text-xs text-slate-400">Select all applies to this page only.</span>
@endif
<div class="{{ $showBulk ? 'ml-auto' : 'mb-4 justify-end' }} flex flex-wrap items-center gap-3" data-account-table-tools>
<details class="relative" data-account-columns><summary class="cursor-pointer rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700">Columns</summary><div class="absolute right-0 z-20 mt-2 w-60 space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-lg"><p class="text-xs text-slate-500">Choose visible columns</p><label class="flex items-center gap-2 text-sm text-slate-400"><input type="checkbox" checked disabled>Account (always visible)</label>@foreach(['domain' => 'Domain', 'package' => 'Package', 'php' => 'PHP', 'ssh' => 'SSH', 'ssl' => 'SSL', 'status' => 'Status'] as $key => $label)<label class="flex items-center gap-2 text-sm"><input type="checkbox" data-column-toggle="{{ $key }}" checked class="rounded border-slate-300 text-blue-600">{{ $label }}</label>@endforeach<button type="button" data-columns-reset class="text-sm font-medium text-blue-600">Reset columns</button></div></details>
@unless ($isResellerList)
<button type="submit" form="asdig-account-filters" formaction="{{ route('admin.hosting-accounts.export', absolute: false) }}" title="Export all matching accounts and their standard columns" class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-medium text-blue-700">Export CSV</button>
@endunless
</div>
@if ($showBulk)</div>@endif
<p data-account-list-message role="status" aria-live="polite" class="mb-3 text-sm text-slate-500"></p>
<div id="asdig-account-results" data-total="{{ $accounts->total() }}" data-pending="{{ $pendingCount }}">
<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
    <div role="region" aria-label="Hosting accounts table" tabindex="0" style="max-height: 65vh; overflow: auto;" >
        <table class="w-full text-left text-sm">
            <caption class="sr-only">Hosting accounts in the selected sort order</caption>
            <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-500"><tr>@if ($showBulk)<th class="px-4 py-4"><input type="checkbox" data-select-page aria-label="Select all accounts on this page" class="rounded border-slate-300 text-blue-600"></th>@endif @foreach(['username' => 'Account', 'domain' => 'Domain', 'package' => 'Package', 'php' => 'PHP', 'ssh' => 'SSH', 'ssl' => 'SSL', 'status' => 'Status'] as $key => $heading)
@php($activeSort = ($filters['sort'] ?? 'id') === $key)
@php($nextDirection = $activeSort && ($filters['direction'] ?? 'asc') === 'asc' ? 'desc' : 'asc')
<th data-account-column="{{ $key }}" scope="col" aria-sort="{{ $activeSort ? (($filters['direction'] ?? 'asc') === 'asc' ? 'ascending' : 'descending') : 'none' }}" class="px-4 py-4"><a data-account-sort href="{{ route($listRoute, array_merge($filters, ['sort' => $key, 'direction' => $nextDirection, 'page' => 1]), absolute: false) }}" class="inline-flex items-center gap-2 hover:text-blue-700">{{ $heading }}<span aria-hidden="true">{{ $activeSort ? (($filters['direction'] ?? 'asc') === 'asc' ? '↑' : '↓') : '↕' }}</span></a></th>
@endforeach</tr></thead>
            <tbody class="asdig-row-dividers">
                @forelse ($accounts as $account)
                    @if ($isResellerList)
                    <tr data-reseller-account-row tabindex="0" aria-label="View account {{ $account->username }}" class="cursor-pointer hover:bg-blue-50/50 focus-visible:outline-2 focus-visible:outline-blue-600">
@if ($showBulk)<td class="px-4 py-5"><input type="checkbox" data-select-account value="{{ $account->id }}" aria-label="Select {{ $account->username }}" class="rounded border-slate-300 text-blue-600"></td>@endif
<td data-account-column="username" class="px-4 py-5 font-semibold"><a data-reseller-account-details aria-haspopup="dialog" href="{{ route('reseller.accounts.show', $account, absolute: false) }}">{{ $account->username }}</a></td>
                    @else
                    <tr data-account-row="{{ $account->id }}" data-dialog-url="{{ route('admin.account-dialog.show', $account, absolute: false) }}" tabindex="0" aria-label="View account {{ $account->username }}" class="cursor-pointer hover:bg-blue-50/50 focus-visible:outline-2 focus-visible:outline-blue-600">
<td class="px-4 py-5"><input type="checkbox" data-select-account value="{{ $account->id }}" aria-label="Select {{ $account->username }}" class="rounded border-slate-300 text-blue-600"></td>
<td data-account-column="username" class="px-4 py-5 font-semibold"><button type="button" data-open-account="{{ $account->id }}" aria-haspopup="dialog" aria-label="View details for {{ $account->username }}" class="cursor-pointer">{{ $account->username }}</button></td>
@endif
<td data-account-column="domain" class="px-4 py-5 text-slate-600">{{ $account->primary_domain }}</td><td data-account-column="package" class="px-4 py-5 text-slate-600">{{ $account->package_snapshot['name'] ?? 'Server defaults' }}</td><td data-account-column="php" class="px-4 py-5">{{ $account->php_version }}</td>
<td data-account-column="ssh" class="px-4 py-5"><span class="asdig-status" data-tone="{{ $account->status === 'suspended' ? 'warning' : ($account->ssh_enabled ? 'info' : 'neutral') }}">{{ $account->status === 'suspended' ? 'Blocked' : ($account->ssh_enabled ? 'Enabled' : 'Disabled') }}</span></td>
<td data-account-column="ssl" class="px-4 py-5"><span class="asdig-status" data-tone="{{ !$account->ssl_requested ? 'neutral' : ($account->ssl_status === 'issued' ? 'success' : 'warning') }}">{{ ! $account->ssl_requested ? 'Not requested' : ($account->ssl_status === 'issued' ? 'Issued' : 'Pending') }}</span></td>
<td data-account-column="status" data-account-row-status class="px-4 py-5"><span class="asdig-status" data-account-state="{{ $account->status }}">{{ $account->statusLabel() }}</span></td>
</tr>
                @empty
                    <tr><td colspan="{{ $showBulk ? 8 : 7 }}" class="px-6 py-16 text-center"><p class="font-semibold text-slate-800">{{ $isResellerList ? 'No matching accounts' : 'No account requests yet' }}</p>@unless ($isResellerList)<p class="mt-2 text-slate-500">Create your first request to get started.</p>@endunless</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-account-pagination class="border-t border-slate-100 px-6 py-4">
        @if ($accounts->hasPages())
            {{ $accounts->links() }}
        @elseif ($accounts->count())
            <p class="text-sm text-slate-500">Showing {{ $accounts->firstItem() }}–{{ $accounts->lastItem() }} of {{ $accounts->total() }} matching {{ Str::plural('account', $accounts->total()) }}.</p>
        @endif
    </div>
</section>
</div>
</div>
@unless ($isResellerList)
<script src="/asdesk-account-workspace-navigation.js?v=account-more-filters-1" defer></script>
<script src="{{ asset('asdesk-account-columns.js') }}?v=2" defer></script>
@endunless
@if ($showBulk)
<dialog id="asdig-bulk-dialog" closedby="none" aria-labelledby="bulk-title" class="asdig-modal asdig-modal--bulk">
<header class="flex items-center justify-between gap-4 border-b border-slate-200 p-5"><h2 id="bulk-title" data-bulk-title class="text-lg font-semibold">Review bulk action</h2><button type="button" data-bulk-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></header><div class="space-y-5 p-5"><p data-bulk-message role="status" aria-live="polite" class="text-sm text-blue-700"></p><label data-bulk-php-field hidden class="text-sm">Target PHP version <select data-bulk-php class="rounded-lg border border-slate-300 px-3 py-2"></select></label><ul data-bulk-results class="max-h-72 space-y-3 overflow-y-auto text-sm"></ul><div data-bulk-delete hidden class="rounded-xl border border-red-200 bg-red-50 p-4"><p class="text-sm leading-6 text-red-800">Deletion removes these accounts, website files, hosted domains, owned databases, SQL users, mailboxes and aliases after creating verified private recovery backups. Shared resources are preserved. Protected or unverified resources can block deletion.</p><label class="mt-4 flex items-start gap-3 text-sm"><input type="checkbox" data-bulk-ack class="mt-1">I reviewed the selected usernames and understand the deletion.</label><label class="mt-4 block text-sm">Type DELETE to confirm<input data-bulk-confirm autocomplete="off" class="mt-2 block rounded-lg border border-red-300 px-3 py-2"></label></div><button type="button" data-bulk-apply disabled class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white disabled:opacity-40">Confirm and queue action</button></div></dialog>
@endif
@unless ($isResellerList)
<script src="{{ asset('asdesk-account-bulk.js') }}?v={{ hash_file('sha256', public_path('asdesk-account-bulk.js')) }}" defer></script>
<dialog id="asdig-account-dialog" closedby="none" aria-labelledby="asdig-dialog-title" class="asdig-modal">
<header class="sticky top-0 z-10 flex items-center justify-between gap-4 border-b border-slate-200 bg-white px-5 py-4 sm:px-7"><h2 id="asdig-dialog-title" class="text-lg font-semibold">Account details</h2><button type="button" data-dialog-close aria-label="Close account details" class="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50">Close</button></header>
<div data-dialog-message role="status" aria-live="polite" class="px-5 pt-4 text-sm text-blue-700 sm:px-7"></div>
<div data-dialog-body class="p-5 sm:p-7"></div>
</dialog>
<script src="{{ asset('asdesk-password-fields.js') }}?v=1" defer></script>
<script src="{{ asset('asdesk-account-dialog.js') }}?v=details-footer-1" defer></script>
@endunless
@endsection

@if ($isResellerList)
    @push('head')
        <style>
#customer-content [data-account-column] .asdig-status {
    display: inline-flex;
    align-items: center;
    gap: .3125rem;
    white-space: nowrap;
    border-radius: .3125rem;
    padding: .125rem .4375rem;
    background: var(--color-surface-subtle);
    color: var(--color-text);
    font-size: .75rem;
    font-weight: 600;
    line-height: 1.25;
}
#customer-content [data-account-column] .asdig-status::before {
    content: "";
    width: .3125rem;
    height: .3125rem;
    flex-shrink: 0;
    border-radius: 50%;
    background: currentColor;
}
#customer-content [data-account-column] .asdig-status:is([data-tone="success"], [data-account-state="active"]) { background: var(--color-success-bg); color: var(--color-success); }
#customer-content [data-account-column] .asdig-status:is([data-tone="warning"], [data-account-state="pending"], [data-account-state="ssl_pending"]) { background: var(--color-warning-bg); color: var(--color-warning); }
#customer-content [data-account-column] .asdig-status:is([data-tone="info"], [data-account-state="provisioning"]) { background: var(--asdig-accent-soft); color: var(--asdig-accent); }
#customer-content [data-account-column] .asdig-status:is([data-tone="danger"], [data-account-state="failed"], [data-account-state="suspended"]) { background: var(--color-danger-bg); color: var(--color-danger); }
        </style>
    @endpush
    @push('scripts')
        <script>
            {!! file_get_contents(public_path('asdesk-account-workspace-navigation.js')) !!}
            {!! file_get_contents(public_path('asdesk-account-columns.js')) !!}
            @if ($showBulk)
                {!! file_get_contents(public_path('asdesk-account-bulk.js')) !!}
            @endif
        </script>
    @endpush
@endif
