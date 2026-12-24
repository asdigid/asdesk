@extends('admin-layout')
@section('title', 'Account Backups')
@section('content')
<div class="mb-6"><h1 class="text-2xl font-bold">Account Backups</h1><p class="mt-2 text-sm text-slate-500">Create manual backups and review manual and scheduled backup results.</p></div>
@if (session('status'))<p role="status" class="mb-4 rounded-xl bg-blue-50 p-4 text-sm text-blue-800">{{ session('status') }}</p>@endif
@if ($errors->any())<div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ $errors->first() }}</div>@endif
<div class="rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="font-semibold">Manual Backup</h2>
    <p class="mt-2 text-sm text-slate-600">Select accounts to back up on demand. For automatic runs, use <a href="{{ route('admin.scheduled-backups.index', absolute: false) }}" class="text-blue-700 underline">Scheduled Backups</a>.</p>
    <p class="mt-2 text-sm text-slate-600">Includes account home files, managed InnoDB databases, SQL users and grants, managed mailboxes and aliases, account metadata, and directly owned DNS zones. Downloads contain confidential data and password hashes.</p>
    <p class="mt-2 text-sm text-amber-800">Online captures are taken separately. Calendar/contact data, shared-mail permissions, DKIM keys, external resources, and custom service settings are not included. Website-file restore is available for existing suspended accounts. Full-account restore and cPanel/CWP import are pending.</p>
    <p id="backup-create-error" role="alert" class="mt-4 text-sm text-red-800" hidden></p>
    <form id="backup-create-form" method="POST" action="{{ route('admin.account-backups.store', absolute: false) }}" class="mt-5 space-y-3">
        @csrf
        <fieldset class="space-y-3">
            <legend id="manual-backup-account-label" class="text-sm font-medium">Select user accounts</legend>
            @if ($accounts->isNotEmpty())
                <label class="block text-sm">Find user accounts
                    <input data-manual-backup-search type="search" maxlength="253" placeholder="Username or domain" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
                <p data-manual-backup-search-status role="status" class="text-xs text-slate-500"></p>
            @endif
            <div role="region" aria-labelledby="manual-backup-account-label" tabindex="0" class="mt-2 overflow-y-auto rounded-lg border border-slate-200 p-3 focus-visible:outline-2 focus-visible:outline-blue-600" style="max-height:19.2rem">
                <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                    @forelse ($accounts as $account)
                        <div data-manual-backup-account data-username="{{ $account->username }}" data-domain="{{ $account->primary_domain }}">
                            <label class="flex min-w-0 items-start gap-3 rounded-lg border border-slate-200 px-3 py-2 text-sm">
                                <input type="checkbox" name="hosting_account_ids[]" value="{{ $account->id }}" @checked(in_array((string) $account->id, array_map('strval', old('hosting_account_ids', [])), true))>
                                <span class="min-w-0 break-words">
                                    <span class="block font-semibold">{{ $account->username }}</span>
                                    <span class="block text-xs text-slate-500">{{ $account->primary_domain }}</span>
                                </span>
                            </label>
                        </div>
                    @empty<p class="text-sm text-slate-500">No accounts are ready for backup.</p>@endforelse
                </div>
            </div>
        </fieldset>
        <p class="text-xs text-slate-500">Select one or more accounts. Each receives a separate backup, processed one at a time.</p>
        <div class="flex flex-wrap items-center gap-3">
        <button type="submit" @disabled($accounts->isEmpty()) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Create Manual Backups</button>
        <button type="button" id="backup-clear-selection" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-blue-700">Clear Selection</button>
        </div>
    </form>
</div>
<section class="mt-6 overflow-hidden rounded-xl border border-slate-200 bg-white">
<div class="border-b border-slate-200 px-4 py-3"><h2 class="text-sm font-semibold">Backup result history</h2></div>
<form id="backup-history-filters" class="flex flex-wrap items-end gap-3 border-b border-slate-200 p-4">
    <label class="text-sm">Account<select name="account" class="mt-1 block rounded-lg border border-slate-200 p-2"><option value="">All accounts</option>@foreach ($historyAccounts as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach</select></label>
    <label class="text-sm">Status<select name="status" class="mt-1 block rounded-lg border border-slate-200 p-2"><option value="">All statuses</option>@foreach (['queued', 'running', 'succeeded', 'failed'] as $status)<option value="{{ $status }}">{{ ucfirst($status) }}</option>@endforeach</select></label>
    <label class="text-sm">From (UTC)<input type="date" name="from" class="mt-1 block rounded-lg border border-slate-200 p-2"></label>
    <label class="text-sm">To (UTC)<input type="date" name="to" class="mt-1 block rounded-lg border border-slate-200 p-2"></label>
    <button type="reset" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Reset</button>
</form>
<div class="flex flex-wrap items-center gap-3 border-b border-slate-200 px-4 py-3"><label class="text-sm"><input type="checkbox" id="backup-select-visible"> Select visible backups</label><span id="backup-selected-count" class="text-xs text-slate-500">0 selected</span><button type="button" id="backup-delete-open" disabled class="rounded-lg border border-red-200 px-4 py-2 text-sm text-red-700 disabled:opacity-50">Delete Selected</button></div>
<div role="region" aria-label="Backup result history" data-history-scroll tabindex="0" style="max-height:480px;max-height:min(55vh,480px);overflow:auto;">
<table class="w-full text-left text-sm"><thead class="sticky top-0 border-b border-slate-200 bg-slate-50 text-slate-500"><tr><th class="p-4"><span class="sr-only">Select</span></th>@foreach (['account_username' => 'Account', 'created_at' => 'Created', 'status' => 'Status'] as $key => $label)<th class="p-4" aria-sort="none"><button type="button" data-backup-sort="{{ $key }}">{{ $label }} <span data-sort-indicator aria-hidden="true">↕</span></button></th>@endforeach<th class="p-4">Actions</th></tr></thead><tbody id="backup-history-rows">
@include('account-backup-rows', ['backups' => $backups])
</tbody></table>
</div>
<div class="flex items-center gap-3 border-t border-slate-200 px-4 py-3">
<button id="backup-history-more" type="button" data-url="{{ route('admin.account-backups.history', absolute: false) }}" data-before="{{ $backups->last()?->id }}" @if(!$hasMore) hidden @endif class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-blue-700">Load More</button>
<p id="backup-history-note" role="status" aria-live="polite" class="text-xs text-slate-500">{{ $hasMore ? 'Showing the 10 most recent backups.' : 'All backup results are shown.' }}</p>
</div>
</section>
<dialog id="backup-delete-dialog" style="margin:auto" class="w-full max-w-xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800 backdrop:bg-slate-900/40" aria-labelledby="backup-delete-title">
<form id="backup-delete-form" action="{{ route('admin.account-backups.delete', absolute: false) }}" method="POST" class="space-y-4">
@csrf
<h2 id="backup-delete-title" class="text-lg font-semibold">Delete selected backups</h2>
<p class="text-sm">Selected archives will be permanently deleted. Account files remain unchanged. Local deletion also removes captured staging data. History and private audit journals are retained.</p>
<ul id="backup-delete-selection" style="max-height:160px" class="overflow-auto text-sm"></ul>
<label class="block text-sm">Copies to delete<select name="scope" class="mt-1 block w-full rounded-lg border border-slate-200 p-2"><option value="local">Local copies</option><option value="remote">Remote copy</option><option value="both">Local and remote copies</option></select></label>
<label class="block text-sm">Type DELETE to confirm<input name="confirmation" required pattern="DELETE" autocomplete="off" class="mt-1 block w-full rounded-lg border border-slate-200 p-2"></label>
<p id="backup-delete-error" role="alert" class="text-sm text-red-700" hidden></p>
<div class="flex justify-end gap-3"><button type="button" id="backup-delete-cancel" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button><button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm text-white">Delete Backups</button></div>
</form></dialog>
<script src="{{ asset('asdesk-backup-history.js') }}?v=filtered-tables-1" defer></script>
<script src="{{ asset('asdesk-backup-delete.js') }}?v=workspace-tabs-1" defer></script>
<script src="{{ asset('asdesk-backup-create.js') }}?v=workspace-tabs-1" defer></script>
@endsection
