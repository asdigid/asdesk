@extends('admin-layout')
@section('title', 'Reseller Center')
@section('content')
<div class="mb-6 flex flex-wrap items-end justify-between gap-4">
    <div><h1 class="text-2xl font-semibold">Reseller Center</h1><p class="mt-2 text-sm text-slate-500">Manage reseller ownership and review assigned hosting accounts.</p></div>
    <a data-account-choice-create="reseller" data-reseller-list-create data-create-url="{{ route('admin.resellers.create', absolute: false) }}" href="{{ route('admin.resellers.create', absolute: false) }}" class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">Add Reseller</a>
</div>
@if ($errors->any())<p role="alert" class="mb-4 text-sm text-red-700">{{ $errors->first() }}</p>@endif
@if (session('status'))<p role="status" class="mb-4 text-sm text-green-700">{{ session('status') }}</p>@endif
<p data-reseller-list-status role="status" class="mb-4 text-sm text-slate-700" hidden></p>
<form data-reseller-filters method="GET" action="{{ route('admin.resellers.index', absolute: false) }}" class="mb-4 flex flex-wrap items-end gap-3">
    <label class="text-sm">Search resellers
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Name or email" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
    </label>
    <label class="text-sm">Status
        <select name="status" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
            <option value="">All statuses</option>
            <option value="active" @selected(($filters['status'] ?? '') === 'active')>Active</option>
            <option value="inactive" @selected(($filters['status'] ?? '') === 'inactive')>Inactive</option>
            <option value="archived" @selected(($filters['status'] ?? '') === 'archived')>Archived</option>
        </select>
    </label>
    <input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}">
    <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
    <noscript><button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Filter</button></noscript>
</form>
<section data-reseller-list class="rounded-2xl border border-slate-200 bg-white p-5">
    <form data-reseller-bulk method="POST" action="{{ route('admin.resellers.bulk', absolute: false) }}">
        @csrf
        <div class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <label>Bulk action
                <select name="action" required class="rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Choose action</option><option value="activate">Activate selected</option><option value="deactivate">Deactivate selected</option>
                </select>
            </label>
            <button type="submit" class="rounded-lg border border-slate-300 px-3 py-2">Apply</button>
            <div class="ml-auto flex flex-wrap items-center justify-end gap-3">
                <details data-reseller-column-picker class="relative" hidden>
                    <summary class="cursor-pointer whitespace-nowrap rounded-lg border border-slate-300 bg-white px-3 py-2">Visible columns</summary>
                    <div class="absolute right-0 top-full z-20 mt-1 w-56 space-y-1 rounded-lg border border-slate-300 bg-white p-3 shadow-lg">
                        @foreach ($columns as $key => $label)
                            @if ($key !== 'name')<label class="flex items-center gap-2"><input type="checkbox" data-reseller-column-choice="{{ $key }}" checked> {{ $label }}</label>@endif
                        @endforeach
                    </div>
                </details>
                <div data-reseller-export-controls hidden>
                    <label class="sr-only" for="reseller-export-format">Export format</label>
                    <select id="reseller-export-format" data-reseller-export-format class="rounded-lg border border-slate-300 bg-white px-3 py-2">
                        <option value="csv">CSV</option>
                        <option value="excel">Excel</option>
                    </select>
                    <button type="button" data-reseller-export-button class="ml-2 rounded-lg border border-slate-300 bg-white px-3 py-2">Export</button>
                </div>
                <div data-reseller-export-links>
                    @foreach (['csv' => 'CSV', 'excel' => 'Excel'] as $format => $label)
                        <a data-reseller-export="{{ $format }}" href="{{ route('admin.resellers.export', [...$filters, 'format' => $format], absolute: false) }}" class="mr-2 text-blue-700 underline">Export {{ $label }}</a>
                    @endforeach
                </div>
            </div>
        </div>
        <p class="mb-4 text-sm text-slate-600">{{ $resellers->total() }} reseller(s). Selection applies to this page.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs text-slate-600">
                    <tr>
                        <th scope="col" class="p-3"><input type="checkbox" data-reseller-select-all aria-label="Select all resellers on this page" hidden></th>
                        @foreach ($columns as $key => $label)
                            @php($sorted = ($filters['sort'] ?? 'name') === $key)
                            @php($direction = $filters['direction'] ?? 'asc')
                            <th scope="col" class="p-3" data-reseller-column="{{ $key }}" @if ($sorted) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                                <a data-reseller-list-link href="{{ route('admin.resellers.index', [...$filters, 'sort' => $key, 'direction' => $sorted && $direction === 'asc' ? 'desc' : 'asc'], absolute: false) }}" class="text-blue-700 hover:underline">{{ $label }}@if ($sorted)<span aria-hidden="true"> {{ $direction === 'asc' ? '↑' : '↓' }}</span>@endif</a>
                            </th>
                        @endforeach
                        <th scope="col" class="p-3">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($resellers as $reseller)
                        <tr data-reseller-row class="cursor-pointer hover:bg-slate-50">
                            <td class="p-3"><input type="checkbox" name="ids[]" value="{{ $reseller->id }}" aria-label="Select {{ $reseller->name }}"></td>
                            <td data-reseller-column="name" class="p-3 font-medium">
                                <a data-reseller-detail data-reseller-modal href="{{ route('admin.resellers.show', $reseller, absolute: false) }}" class="text-blue-700 hover:underline">{{ $reseller->name }}</a>
                            </td>
                            <td data-reseller-column="contact_email" class="p-3">{{ $reseller->contact_email }}</td>
                            <td data-reseller-column="accounts_count" class="p-3">{{ $reseller->accounts_count }}</td>
                            <td data-reseller-column="account_limit" class="p-3">{{ $reseller->account_limit ? number_format($reseller->account_limit) : 'Unlimited' }}</td>
                            <td data-reseller-column="disk_quota_mb" class="p-3" title="Recorded allowance. See usage policy for assignment checks.">{{ $reseller->disk_quota_mb ? number_format($reseller->disk_quota_mb) : 'Unlimited' }}<span class="sr-only">. Recorded allowance. See usage policy for assignment checks.</span></td>
                            <td data-reseller-column="bandwidth_limit_gb" class="p-3" title="Recorded allowance. See usage policy for assignment checks.">{{ $reseller->bandwidth_limit_gb ? number_format($reseller->bandwidth_limit_gb) : 'Unlimited' }}<span class="sr-only">. Recorded allowance. See usage policy for assignment checks.</span></td>
                            <td data-reseller-column="is_active" class="p-3">{{ $reseller->archived_at ? 'Archived' : ($reseller->is_active ? 'Active' : 'Inactive') }}</td>
                            <td class="p-3"><a data-reseller-modal href="{{ route('admin.resellers.edit', $reseller, absolute: false) }}" class="text-blue-700 underline">Edit</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="p-6 text-slate-500">No resellers match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </form>
    <div data-reseller-pagination class="mt-4">{{ $resellers->links() }}</div>
</section>
@endsection
