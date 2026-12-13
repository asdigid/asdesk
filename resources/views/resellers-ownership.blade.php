@extends('admin-layout')
@section('title', 'Change Ownership')
@section('content')
<div class="mb-6 space-y-2">
    <h1 class="text-2xl font-semibold">Change Ownership</h1>
    <p class="text-sm text-slate-600">Select one or more accounts on this page, then choose their new owner.</p>
</div>
@if ($errors->any())
    <ul role="alert" class="mb-4 list-inside list-disc rounded-lg bg-red-50 p-4 text-sm text-red-800">
        @foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach
    </ul>
@endif
@if (session('status'))
    <div role="status" class="mb-4 rounded-lg bg-emerald-50 p-4 text-sm text-emerald-800">
        {{ session('status') }}
        @foreach (session('resellerTransfers', []) as $transfer)
            <a href="{{ route('admin.account-operations.show', $transfer['id'], absolute: false) }}" class="mt-1 block underline">View {{ $transfer['username'] }} operation</a>
        @endforeach
    </div>
@endif
<form data-ownership-filters method="GET" action="{{ route('admin.resellers.ownership', absolute: false) }}" class="mb-4 flex flex-wrap items-end gap-3">
    <label class="text-sm">Search accounts
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Username or primary domain" maxlength="120" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
    </label>
    <label class="text-sm">Current owner
        <select name="owner" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
            <option value="">All owners</option>
            <option value="none" @selected($owner === 'none')>Administrator</option>
            @foreach ($resellers as $reseller)
                <option value="{{ $reseller->id }}" @selected($owner === (string) $reseller->id)>{{ $reseller->name }}</option>
            @endforeach
        </select>
    </label>
    <label class="text-sm">Status
        <select name="status" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
            <option value="">All statuses</option>
            @foreach ($statuses as $value => $label)
                <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'username' }}">
    <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
    <noscript><button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Filter</button></noscript>
    <a aria-label="Reset filters" data-ownership-link href="{{ route('admin.resellers.ownership', absolute: false) }}" class="px-2 py-2 text-sm text-blue-700">Reset</a>
</form>
<p data-ownership-feedback role="status" class="mb-3 text-sm text-slate-600" hidden></p>
<div data-ownership-operations></div>
<template data-ownership-operation-template>
<section class="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">
    <p data-ownership-operation-message role="status"></p>
    <ul data-ownership-operation-links class="mt-2 space-y-1"></ul>
</section>
</template>
<dialog data-ownership-dialog aria-labelledby="ownership-review-title" class="m-auto w-full max-w-4xl rounded-xl bg-white p-4 backdrop:bg-black/50">
    <p data-ownership-review-error role="alert" class="mb-3 text-sm text-red-800" hidden></p>
    <div data-ownership-review-content></div>
</dialog>
<section data-ownership-results>
<form data-ownership-bulk method="POST" action="{{ route('admin.resellers.preview', absolute: false) }}" class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
    @csrf
    <div class="flex flex-wrap items-end gap-3">
        <label class="text-sm">New owner
            <select name="reseller_id" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
                <option value="">Administrator</option>
                @foreach ($resellers->where('is_active', true) as $reseller)
                    <option value="{{ $reseller->id }}" @selected((string) old('reseller_id') === (string) $reseller->id)>{{ $reseller->name }}</option>
                @endforeach
            </select>
        </label>
        <button data-ownership-preview class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Preview Ownership Change</button>
        <button data-ownership-clear type="button" class="px-2 py-2 text-sm text-blue-700" hidden>Clear selection</button>
        <span data-ownership-count role="status" class="py-2 text-sm text-slate-600"></span>
    </div>
    <p class="text-sm text-slate-600">{{ $accounts->total() }} matching accounts. Select up to {{ $accounts->perPage() }} on this page to review together.</p>
    <div class="overflow-auto" style="max-height: 60vh">
        <table class="w-full text-left text-sm">
            <thead class="sticky top-0 bg-slate-50">
                <tr>
                    <th scope="col" class="p-3"><input data-ownership-all type="checkbox" aria-label="Select all eligible accounts on this page" hidden><span class="sr-only">Select</span></th>
                    @foreach (['username' => 'Account', 'primary_domain' => 'Primary domain', 'reseller' => 'Current owner', 'status' => 'Status'] as $column => $label)
                        @php($sorted = ($filters['sort'] ?? 'username') === $column)
                        @php($ascending = ($filters['direction'] ?? 'asc') === 'asc')
                        <th scope="col" class="p-3" @if($sorted) aria-sort="{{ $ascending ? 'ascending' : 'descending' }}" @endif>
                            <a data-ownership-link href="{{ route('admin.resellers.ownership', [...$filters, 'sort' => $column, 'direction' => $sorted && $ascending ? 'desc' : 'asc'], absolute: false) }}" class="text-blue-700 hover:underline">{{ $label }} <span aria-hidden="true" @class(['text-slate-500' => !$sorted])>{{ $sorted ? ($ascending ? '↑' : '↓') : '↕' }}</span></a>
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($accounts as $account)
                    @php($selection = $account->id.':'.($account->reseller_id ?? 0))
                    @php($eligible = !$account->pending_account_operation && in_array($account->status, ['active', 'ssl_pending', 'suspended'], true))
                    <tr @if($eligible) data-ownership-select-row class="cursor-pointer hover:bg-slate-50" @endif>
                        <td class="p-3"><input type="checkbox" name="accounts[]" value="{{ $selection }}" aria-label="Select {{ $account->username }}" @checked($eligible && in_array($selection, (array) old('accounts', []), true)) @disabled(!$eligible)></td>
                        <td class="p-3">{{ $account->username }}</td>
                        <td class="p-3">{{ $account->primary_domain }}</td>
                        <td class="p-3">{{ $account->reseller?->name ?? 'Administrator' }}</td>
                        <td class="p-3">{{ $account->statusLabel() }}
                            @if ($account->pending_account_operation)
                                <a href="{{ route('admin.account-operations.show', $account->pending_account_operation, absolute: false) }}" class="block text-blue-700 underline">Operation in progress</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-3 text-slate-500">No accounts match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</form>
<div data-ownership-pages class="mt-4">{{ $accounts->links() }}</div>
</section>
@endsection
