@extends('admin-layout')
@section('title', 'Usage & Offboarding')
@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-semibold">Usage &amp; Offboarding</h1>
    <p class="mt-2 text-sm text-slate-600">Choose a reseller to review measured usage, configure warnings and assignment checks, or start offboarding.</p>
</div>
<form data-reseller-lifecycle-filter method="GET" action="{{ route('admin.resellers.lifecycle.index', absolute: false) }}" class="mb-4 flex flex-wrap items-end gap-3">
    <label class="text-sm">Search resellers
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Reseller name" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
    </label>
    <label class="text-sm">Status
        <select name="status" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
            <option value="">All statuses</option>
            @foreach (['active' => 'Active', 'inactive' => 'Inactive', 'archived' => 'Archived'] as $value => $label)
                <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <input type="hidden" name="sort" value="{{ $sort }}">
    <input type="hidden" name="direction" value="{{ $direction }}">
    <noscript><button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Filter</button></noscript>
    <a aria-label="Reset filters" data-reseller-lifecycle-link href="{{ route('admin.resellers.lifecycle.index', absolute: false) }}" class="px-2 py-2 text-sm text-blue-700">Reset</a>
</form>
<div class="rounded-xl border border-slate-200 bg-white p-5">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs text-slate-600">
                <tr>
                    @foreach ($columns as $field => $label)
                        @php($sorted = $sort === $field)
                        <th scope="col" class="p-3" @if ($sorted) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                            <a data-reseller-lifecycle-link href="{{ route('admin.resellers.lifecycle.index', [...$filters, 'sort' => $field, 'direction' => $sorted && $direction === 'asc' ? 'desc' : 'asc'], absolute: false) }}" class="text-blue-700 hover:underline">{{ $label }} <span aria-hidden="true" @class(['text-slate-500' => !$sorted])>{{ $sorted ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span></a>
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($resellers as $reseller)
                    <tr data-reseller-modal-row class="cursor-pointer hover:bg-slate-50">
                        <td class="p-3"><a data-reseller-modal href="{{ route('admin.resellers.lifecycle', $reseller, absolute: false) }}" class="text-blue-700 underline">{{ $reseller->name }}</a></td>
                        <td class="p-3">{{ $reseller->accounts_count }}</td>
                        <td class="p-3">{{ $reseller->archived_at ? 'Archived' : ($reseller->is_active ? 'Active' : 'Inactive') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-3 text-slate-600">No resellers match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-reseller-lifecycle-pages class="mt-4">{{ $resellers->links() }}</div>
</div>
@endsection
