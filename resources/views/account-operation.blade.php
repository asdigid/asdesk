@extends('admin-layout')
@section('title', 'Account operation')
@section('content')
@php
    $state = match ($operation->status) { 'queued' => 'pending', 'running' => 'provisioning', 'succeeded' => 'active', default => 'failed' };
    $isRepair = in_array($operation->action, ['fix_permissions', 'ownership_review', 'repair_ownership'], true);
    $reassign = ($operation->payload['changes']['reassign_ownership'] ?? false) === true;
    $title = match (true) {
        $reassign && $operation->action === 'ownership_review' => 'Review website ownership reassignment',
        $reassign && $operation->action === 'repair_ownership' => 'Reassign website ownership',
        default => $operation->actionLabel(),
    };
    $message = $operation->message;
    $permissionMessage = null;
    if ($operation->action === 'repair_ownership' && $state === 'active' && $message !== null
        && ($operation->payload['changes']['fix_permissions_after'] ?? false) === true) {
        [$message, $permissionDetails] = array_pad(explode(' Website permissions checked.', $message, 2), 2, null);
        if ($permissionDetails !== null) {
            $permissionMessage = 'Website permissions checked.'.$permissionDetails;
        }
    }
    $labels = ['queued' => 'Waiting for the account agent', 'validating' => 'Validating account identity and ownership', 'backup' => 'Creating the private recovery archive', 'php' => 'Configuring PHP', 'website' => 'Updating website access', 'verification' => 'Verifying website and account processes', 'ssl' => 'Checking DNS and SSL issuance', 'retiring' => 'Removing the Linux account and retiring files', 'cleanup' => 'Cleaning up exclusively owned resources', 'suspending' => 'Suspending website writes for restoration', 'reactivating' => 'Reactivating and verifying the restored website', 'complete' => 'Operation completed'];
    if ($operation->action === 'backup') {
        $labels['backup'] = 'Capturing account files, managed databases and mail';
        $labels['verification'] = 'Verifying backup contents and checksums';
    }
@endphp
<div id="asdig-account-status" data-account-id="operation-{{ $operation->id }}" data-account-status="{{ $state }}">
<a href="{{ route('admin.hosting-accounts.index', absolute: false) }}" class="text-sm font-medium text-blue-600 hover:underline">← User Accounts</a>
<section class="mt-6 rounded-2xl border border-slate-200 bg-white p-6">
<div data-fix-account-summary>
<div class="flex items-start gap-4">@if(in_array($state, ['pending','provisioning'], true))<svg class="h-8 w-8 shrink-0 animate-spin text-blue-600 motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".2"/><path d="M12 3a9 9 0 0 1 9 9" stroke="currentColor" stroke-width="3"/></svg>@else<span aria-hidden="true" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $state === 'active' ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-800' }}">{{ $state === 'active' ? '✓' : '!' }}</span>@endif<div><h1 class="{{ $permissionMessage !== null ? 'text-lg' : 'text-2xl' }} font-semibold">{{ $permissionMessage !== null ? 'Repair website ownership and permissions' : $title }}</h1><p class="mt-2 text-sm text-slate-500">{{ $operation->account_username }} · Operation #{{ $operation->id }}</p></div></div>
@if ($permissionMessage !== null)
    <div class="mt-6 space-y-2 text-sm" role="status">
        <p class="rounded-xl bg-emerald-50 p-4 text-emerald-800">
            <strong>Ownership</strong> · {{ $message === 'Ownership repaired for 0 files.' ? 'No files needed ownership repair.' : $message }}
        </p>
        <p class="rounded-xl bg-emerald-50 p-4 text-emerald-800">
            <strong>Permissions</strong> · {{ $permissionMessage }}
        </p>
    </div>
@else
<p class="mt-6 rounded-xl p-4 text-sm {{ $state === 'failed' ? 'bg-red-50 text-red-800' : ($state === 'active' ? 'bg-emerald-50 text-emerald-800' : 'bg-blue-50 text-blue-800') }}" role="status">{{ $message ?? ($labels[$operation->stage] ?? 'Processing your request.') }}</p>
@endif
@if($operation->account && ! $isRepair)<div class="mt-5 flex flex-wrap gap-3"><a href="{{ route('admin.hosting-accounts.show', $operation->account, absolute: false) }}" class="rounded-lg border border-slate-200 px-4 py-2.5 text-sm font-medium text-blue-600">View Account</a><a href="{{ route('admin.account-operations.create', $operation->account, absolute: false) }}" class="rounded-lg border border-slate-200 px-4 py-2.5 text-sm font-medium text-slate-600">Manage Account</a></div>@endif
</div>
@if ($isRepair)
    <a href="{{ route('admin.account-tools.permissions', ['account' => $operation->hosting_account_id], absolute: false) }}" class="mt-5 inline-block text-sm text-blue-700 underline">Back to Fix Permissions</a>
@endif
@if ($operation->action === 'ownership_review' && $operation->status === 'succeeded')
    @php($paths = $operation->payload['ownership_review']['paths'] ?? [])
    @php($combined = ($operation->payload['changes']['fix_permissions_after'] ?? false) === true)
    @php($owners = $operation->payload['ownership_review']['owners'] ?? [])
    @if ($paths || $combined)
        <section data-fix-account-review class="mt-5 space-y-3 rounded-lg border border-slate-200 bg-white p-5 text-sm">
            @if ($paths)
            <h2 class="font-semibold">{{ $reassign ? 'Entries proposed for ownership reassignment' : 'Files proposed for ownership repair' }}</h2>
            <p>{{ $reassign ? 'Each listed entry' : 'Each listed file' }} will be assigned to {{ $operation->account_username }} and its primary group.</p>
            <ul class="max-h-72 overflow-auto rounded-lg border p-3 font-mono">
                @foreach ($paths as $index => $path)
                    <li class="break-all">{{ $path }}@if (isset($owners[$index])) <span class="text-slate-600">· UID {{ $owners[$index][0] }}, GID {{ $owners[$index][1] }}</span>@endif</li>
                @endforeach
            </ul>
                @if ($combined)<p>The permissions check runs after the ownership step completes.</p>@endif
            @endif
            @if ($operation->account && (int) $operation->requested_by === (int) auth()->id())
                <form data-fix-account-submit method="post" action="{{ route('admin.account-operations.store', $operation->account) }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="action" value="repair_ownership">
                    <input type="hidden" name="ownership_review_id" value="{{ $operation->id }}">
                    @if ($paths)
                    <label class="block"><input name="acknowledge" type="checkbox" value="1" required> {{ $combined ? 'Confirm the reviewed files and run the selected repairs.' : ($reassign ? 'Reassign ownership of the listed entries.' : 'Apply ownership repair to these files.') }}</label>
                    <button class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">{{ $combined ? 'Run selected repairs' : ($reassign ? 'Reassign ownership' : 'Apply ownership repair') }}</button>
                    @else
                        <button data-fix-account-continue name="acknowledge" value="1" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Run permissions check</button>
                    @endif
                </form>
            @endif
        </section>
    @endif
@endif
@if($operation->action === 'backup')<a href="{{ route('admin.account-backups.index', absolute: false) }}" class="mt-5 inline-block text-sm font-medium text-blue-700 underline">Back to Account Backups</a>@if($operation->status === 'succeeded')<a href="{{ route('admin.account-backups.download', $operation, absolute: false) }}" class="ml-4 text-sm font-medium text-blue-700 underline">Download Backup</a>@endif
@endif
@if($operation->action === 'restore_files')
<p class="mt-5 text-sm text-amber-800">Website files only. Previously active accounts reactivate after a successful restore; already suspended accounts stay suspended. Safe cancellations before file replacement reactivate previously active accounts. Uncertain failures stay suspended; inspect the account status and private recovery journal.</p>
<a class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.backup-restore.index', absolute: false) }}">Back to Restore Backup</a>
@endif
@if(in_array($operation->action, ['restore_database', 'restore_mailbox', 'restore_components'], true))
<a class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.backup-restore.index', ['review' => data_get($operation->payload, 'changes.review_id')], absolute: false) }}">Back to Restore Review</a>
@endif
@if($operation->action === 'restore_review')
<div class="mt-5"><a class="text-sm font-medium text-blue-700 underline" href="{{ route('admin.backup-restore.index', $operation->status === 'succeeded' ? ['review' => $operation->id] : [], absolute: false) }}">{{ $operation->status === 'succeeded' ? 'View Restore Review' : 'Back to Restore Backup' }}</a></div>
@endif
@if($operation->action === 'delete' && $operation->status === 'succeeded')<p class="mt-5 text-sm leading-6 text-slate-500">The account's private file archive and operation records are retained on the server. They are not publicly accessible.</p>@endif
@if($operation->status === 'failed')<p class="mt-4 text-sm text-slate-500">Do not repeatedly retry a failed operation. The administrator should inspect its journal first.</p>@endif
</section>
</div>
<p id="asdig-account-refresh-note" role="status" aria-live="polite" class="mt-4 text-xs text-slate-500"></p>
<script src="{{ asset('asdesk-account-status.js') }}?v=1" defer></script>
@endsection
