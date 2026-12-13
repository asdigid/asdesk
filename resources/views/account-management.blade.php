@extends('admin-layout')
@section('title', $deleting ? 'Delete Account' : ($showHistory ? 'Operation history' : 'Manage Account'))
@if ($deleting)
    @section('account-workspace-navigation', '1')
@endif
@section('content')
<div class="mb-8"><a data-account-management-back href="{{ route('admin.hosting-accounts.show', $account, absolute: false) }}" class="text-sm font-medium text-blue-600 hover:underline">← Account details</a><h1 class="mt-4 text-2xl font-semibold">{{ $deleting ? 'Delete Account' : ($showHistory ? 'Operation history' : 'Manage Account') }}</h1><p data-account-management-summary class="mt-2 text-sm text-slate-500">{{ $account->username }} · {{ $account->primary_domain }} · {{ $account->statusLabel() }}</p></div>
@if ($deleting)<div data-account-delete-content>@endif
@if ($errors->any())<div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-800"><ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@unless ($showHistory)
@if(in_array($account->status, ['active', 'ssl_pending', 'suspended'], true))
<div class="grid gap-6">
@if (! $deleting)
<section data-account-manage-settings class="rounded-2xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Settings and service access</h2><p class="mt-2 text-sm leading-6 text-slate-500">Changes run through the account agent. Files and databases are preserved during suspension.</p><div data-account-manage-actions class="mt-5 flex flex-wrap gap-3">
<a href="{{ route('admin.hosting-accounts.edit', $account, absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white">Edit Account</a>
<form method="POST" action="{{ route('admin.account-operations.store', $account, absolute: false) }}">@csrf<input type="hidden" name="action" value="{{ $account->status === 'suspended' ? 'resume' : 'suspend' }}"><button class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700">{{ $account->status === 'suspended' ? 'Reactivate Account' : 'Suspend Account' }}</button></form>
@if($account->status !== 'suspended' && $account->ssl_requested)<form method="POST" action="{{ route('admin.account-operations.store', $account, absolute: false) }}">@csrf<input type="hidden" name="action" value="ssl"><button class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700">Check / Retry SSL</button></form>@endif
</div></section>
@endif
@if ($deleting)
<section class="rounded-2xl border border-red-200 bg-white p-6"><h2 class="font-semibold">What will be removed</h2><p class="mt-2 text-sm leading-6 text-slate-600">The account is suspended and a verified private recovery backup is created before removing its website files, hosted domains, owned databases, SQL users, mailboxes, aliases, Linux user and panel account.</p><p class="mt-3 text-sm leading-6 text-slate-600">Only DNS and certificates with verified exclusive ownership are removed. Shared resources are preserved; untracked resources require separate review. Unverified websites, protected hostnames, active processes, mounts, and scheduled jobs can block deletion.</p>
<form method="POST" action="{{ route('admin.account-operations.store', $account, absolute: false) }}" class="mt-5 space-y-4">@csrf<input type="hidden" name="action" value="delete"><input type="hidden" name="delete_scope" value="account_owned_resources_v1"><label class="block text-sm font-medium text-slate-700" for="confirmation">Type <strong>DELETE</strong> to confirm</label><input id="confirmation" name="confirmation" autocomplete="off" required pattern="DELETE" class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><label class="flex items-start gap-3 text-sm leading-6 text-slate-600"><input type="checkbox" name="acknowledge" value="1" required class="mt-1 rounded border-slate-300 text-red-600">I understand the account will be removed, a private recovery backup will be kept on the server, owned databases and mail will be deleted, and shared resources will be preserved.</label><button class="rounded-lg bg-red-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-red-700">Delete Account</button><a href="{{ route('admin.hosting-accounts.show', $account, absolute: false) }}" class="ml-3 inline-block rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700">Cancel</a></form>
</section>
@endif
</div>
@else
<p class="rounded-xl border border-blue-100 bg-blue-50 p-5 text-sm text-blue-800">Management actions become available after provisioning completes. Failed provisioning requires administrator recovery.</p>
@endif
@endunless
@if ($deleting)</div>@endif
@if (! $deleting)
<section data-account-recent-operations class="overflow-hidden rounded-xl border border-slate-200 bg-white {{ $showHistory ? '' : 'mt-4' }}">
    <div class="flex flex-wrap items-center justify-between border-b border-slate-200">
        <h2 class="px-4 py-3 text-sm font-semibold">{{ $showHistory ? 'All operations' : 'Recent operations' }}</h2>
        <div class="flex flex-wrap items-center">
            <a data-account-history-refresh class="px-4 py-2 text-sm font-medium text-blue-700 hover:underline"
                href="{{ $showHistory ? $operations->url($operations->currentPage()) : route('admin.account-operations.create', $account, absolute: false) }}">Refresh</a>
            @if ($showHistory)
                <a class="px-4 py-2 text-sm font-medium text-blue-700 hover:underline" href="{{ route('admin.account-operations.create', $account, absolute: false) }}">Back to recent operations</a>
            @elseif ($operations->isNotEmpty())
                <a class="px-4 py-2 text-sm font-medium text-blue-700 hover:underline" href="{{ route('admin.account-operations.create', [$account, 'history' => 1], absolute: false) }}">View all operations</a>
            @endif
        </div>
    </div>
    @if ($showHistory)
        <nav aria-label="Filter operations by status" class="flex flex-wrap gap-1 border-b border-slate-200 px-4 py-2 text-sm">
            @foreach (['' => 'All statuses'] + $statuses as $value => $label)
                @php
                    $selected = ($status ?? '') === $value;
                    $params = [$account, 'history' => 1];
                    if ($value !== '') {
                        $params['status'] = $value;
                    }
                @endphp
                <a href="{{ route('admin.account-operations.create', $params, absolute: false) }}"
                    @if ($selected) aria-current="true" @endif
                    class="rounded-md px-3 py-2 {{ $selected ? 'bg-blue-50 font-semibold text-blue-700' : 'text-slate-700 hover:bg-slate-100' }}">{{ $label }}</a>
            @endforeach
        </nav>
    @endif
    <ul>
        @forelse ($operations as $operation)
            @php
                $badge = match ($operation->status) {
                    'succeeded' => 'bg-emerald-50 text-emerald-800',
                    'failed' => 'bg-red-50 text-red-800',
                    'running' => 'bg-blue-50 text-blue-800',
                    default => 'bg-slate-100 text-slate-700',
                };
            @endphp
            <li class="border-t border-slate-200 px-4 py-2 first:border-t-0">
                <a class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded text-sm text-slate-800 hover:text-blue-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-600" href="{{ route('admin.account-operations.show', $operation, absolute: false) }}">
                    <span>
                        <span class="block font-medium">{{ $operation->actionLabel() }}</span>
                        <time class="block text-xs text-slate-500" datetime="{{ $operation->created_at->toIso8601String() }}">{{ $operation->created_at->utc()->format('Y-m-d H:i') }} UTC</time>
                    </span>
                    <span class="rounded px-2 py-0.5 text-xs font-medium {{ $badge }}">{{ ucfirst($operation->status) }}</span>
                </a>
            </li>
        @empty
            <li class="px-4 py-3 text-sm text-slate-500">{{ $status === null ? 'No management operations yet.' : 'No operations match this status.' }}</li>
        @endforelse
    </ul>
    @if ($showHistory && $operations->hasPages())
        <div class="border-t border-slate-200 px-4 py-3">{{ $operations->links() }}</div>
    @endif
</section>
@endif
@endsection
