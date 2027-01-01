@extends('admin-layout')
@section('title', 'Restore Backup')
@section('content')
<div id="restore-workspace" data-url="{{ route('admin.backup-restore.index', absolute: false) }}">
<p id="restore-error" role="alert" class="mb-4 text-sm text-red-800" hidden></p>
<h1 class="text-2xl font-bold">Restore Backup</h1>
<p class="mt-2 text-sm text-slate-500">Review an ASDesk account backup before planning recovery.</p>
<a class="mt-2 inline-block text-sm text-blue-700 underline" href="{{ route('admin.native-recovery.index', absolute: false) }}">Recover a Deleted Account</a>
<p class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-800">Review backup integrity and coverage before restoring website files to an existing account. Active accounts are automatically suspended during restoration and reactivated after verification; accounts already suspended stay suspended. Select website files, database dumps, and mailbox messages from the verified backup. Review DNS changes separately before applying them. Destination accounts and mailboxes must already exist.</p>
@if ($errors->any())<p role="alert" class="mt-4 rounded-lg bg-red-50 p-4 text-sm text-red-800">{{ $errors->first() }}</p>@endif
<section data-restore-picker class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="font-semibold">Choose a backup</h2>
    <form data-restore-filters method="GET" action="{{ route('admin.backup-restore.index', absolute: false) }}" class="mt-4 grid gap-4 {{ $accounts->count() > 10 ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }}">
        @if ($accounts->count() > 10)
            <label class="block text-sm">Find an account
                <input data-restore-account-search type="search" maxlength="253" placeholder="Username or domain" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
        @endif
        <label class="block text-sm">1. User account
            <select name="account" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="">Select a user account</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account->id }}" data-username="{{ $account->username }}" data-domain="{{ $account->primary_domain }}" @selected($selectedAccount?->id === $account->id)>{{ $account->username }} · {{ $account->primary_domain }}</option>
                @endforeach
            </select>
        </label>
        <label class="block text-sm">2. Backup type
            <select name="type" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="">Select a backup type</option>
                @foreach ($types as $key => $label)
                    <option value="{{ $key }}" @selected($selectedType === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <noscript><button class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Show backups</button></noscript>
    </form>
    <div data-restore-choices class="mt-5">
        <h3 class="text-sm font-semibold">3. Available backups</h3>
        @if ($backups === null)
            <p class="mt-2 text-sm text-slate-500">Choose a user account and backup type to see matching backups.</p>
        @else
            <p class="mt-2 text-xs text-slate-500">Times are in UTC. The restore review verifies the archive checksum and coverage.</p>
            @forelse ($backups as $backup)
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                    <div>
                        <p class="font-medium">Backup #{{ $backup->id }} · {{ $backup->created_at?->format('Y-m-d H:i:s') }} UTC</p>
                        <p class="mt-1 text-xs text-slate-500">{{ $backupTags->get($backup->id, collect())->pluck('frequency')->map(fn ($tag) => $types[$tag])->implode(', ') ?: $types['manual'] }}
                            @if ($archiveSizes[$backup->id] !== null)
                                · {{ number_format($archiveSizes[$backup->id] / 1048576, 2) }} MiB · Local archive
                            @endif
                        </p>
                    </div>
                    @if ($archiveSizes[$backup->id] !== null)
                        <form data-restore-action="review" method="POST" action="{{ route('admin.backup-restore.review', $backup, absolute: false) }}">
                            @csrf
                            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Review Restore</button>
                        </form>
                    @else
                        <span class="text-sm text-amber-800">Local archive unavailable</span>
                    @endif
                </div>
            @empty
                <p class="mt-3 text-sm text-slate-500">No completed backups match this account and type.</p>
            @endforelse
            <div data-restore-pagination class="mt-4">{{ $backups->links() }}</div>
        @endif
    </div>
</section>
@if ($report)
<section data-restore-report class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">{{ $migrationMode ? 'Migration check' : 'Restore review' }} #{{ $review->id }}</h2><p class="mt-2 text-sm font-medium text-blue-700">{{ $migrationMode ? 'Backup verified. Choose what to copy to this server below.' : 'Review complete. No files have been restored yet. Confirm Restore Website Files below to perform restoration.' }}</p><p class="mt-2 text-sm font-medium">Source: Backup #{{ $report['source_backup_id'] }} · Created {{ $sourceBackup?->created_at?->format('Y-m-d H:i:s') ?? 'Unknown' }} UTC</p><p class="mt-2 text-sm text-slate-600">Target: {{ $report['target_username'] }} · {{ $report['target_domain'] }}</p><p class="mt-2 text-sm text-slate-600">Website directory: {{ $report['target_document_root'] ?? 'Run a new review' }}</p><p class="mt-2 text-xs text-slate-500">{{ $report['consistency'] }}</p>
<div class="mt-4 overflow-x-auto"><table class="w-full text-left text-sm"><thead class="border-b border-slate-200 text-slate-500"><tr><th class="p-3">Component</th><th class="p-3">Archive bytes</th><th class="p-3">Files</th><th class="p-3">Links to review</th><th class="p-3">Checksum</th></tr></thead><tbody>
@foreach ($report['components'] as $component)<tr class="border-b border-slate-100"><td class="p-3">{{ $component['name'] }}</td><td class="p-3">{{ number_format($component['bytes']) }}</td><td class="p-3">{{ $component['files'] ?? '—' }}</td><td class="p-3">{{ $component['links'] ?? '—' }}</td><td class="p-3">{{ $component['checksum'] }}</td></tr>@endforeach
</tbody></table></div>
<div class="mt-6 border-t border-slate-200 pt-5">
@if ($migrationMode && $restoreDomains->isNotEmpty())
@include('backup-restore-migration-domains')
@else
@include('backup-restore-components')
@endif
@unless ($migrationMode)
<h3 class="font-semibold">{{ $migrationMode ? 'Copy primary website files' : 'Restore website files only' }}</h3>
<p class="mt-2 text-sm leading-6 text-slate-600">{{ $migrationMode ? 'Copies the primary website directory from the backup. Current files absent from the backup are removed from the live directory. The previous directory and a private recovery archive are retained. Links, special files, external document roots, and accounts with additional domains require manual recovery. Stop account jobs and close its SSH sessions before copying website files. The worker pauses website writes automatically and refuses the copy while account processes remain active.' : 'Replaces the primary website directory with its backed-up contents. Extra current files are removed from the live directory. The previous directory and a private recovery archive are retained. Links, special files, external document roots, and accounts with additional domains require manual recovery. Stop account jobs and close its SSH sessions before restoring. The worker pauses website writes automatically and refuses restoration while account processes remain active.' }}</p>
@if ($pendingOperation)
<p class="mt-3 text-sm font-medium text-amber-800">Operation #{{ $pendingOperation->id }} is already queued or running for this account. No second operation can be submitted.</p>
<a data-restore-progress data-restore-review="{{ $pendingOperation->action === 'restore_review' ? 'true' : 'false' }}" class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.account-operations.show', $pendingOperation, absolute: false) }}">View Existing Progress</a>
@elseif (!isset($report['target_document_root']))
<p class="mt-3 text-sm font-medium text-amber-800">{{ $migrationMode ? 'Run a new backup check before copying website files.' : 'Run a new restore review before restoring website files.' }}</p>
@elseif (in_array($review->account?->status, ['active', 'ssl_pending', 'suspended'], true))
<form data-restore-action="files" method="POST" action="{{ route('admin.backup-restore.files', $review, absolute: false) }}" class="mt-4 space-y-3">
@csrf
@if ($migrationMode)<input type="hidden" name="migration" value="1">@endif
<p class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">This replaces all files in {{ $report['target_document_root'] }} with Backup #{{ $report['source_backup_id'] }}. Current files absent from that backup will be removed from the live website. The previous directory is retained for recovery.</p>
<p class="text-sm font-medium">After successful restoration: {{ $review->account->status === 'suspended' ? 'Account stays suspended until you reactivate it.' : 'Account automatically returns to its current active state after PHP verification.' }}</p>
<label class="block text-sm font-medium" for="restore-confirmation">Type {{ $migrationMode ? 'COPY' : 'RESTORE' }} to confirm replacing website files</label>
<input id="restore-confirmation" name="confirmation" required autocomplete="off" pattern="{{ $migrationMode ? 'COPY' : 'RESTORE' }}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
<label class="flex items-start gap-2 text-sm text-slate-600"><input type="checkbox" name="acknowledge" value="1" required class="mt-1">I understand that only website files are restored. Active accounts will be temporarily suspended and reactivated after verification. Already suspended accounts stay suspended. A safe cancellation before file replacement reactivates a previously active account. An uncertain failure stays suspended for review.</label>
<button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ $migrationMode ? 'Copy website files to this server' : 'Restore Website Files' }}</button>
</form>
@else
<p class="mt-3 text-sm font-medium text-amber-800">This account is not in a state that permits restoration. Review its status before retrying.</p><a class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.hosting-accounts.show', $review->account, absolute: false) }}">Manage {{ $review->account_username }} account</a>
@endif
@endunless
</div>
<h3 class="mt-5 text-sm font-semibold">{{ $migrationMode ? 'Migration notes' : 'Recovery limitations' }}</h3><ul class="mt-2 list-disc space-y-2 pl-5 text-sm text-slate-600">@foreach ($report['limitations'] as $limitation)<li>{{ $limitation }}</li>@endforeach</ul><p class="mt-4 text-sm text-amber-800">{{ $report['next'] }}</p></section>
@endif
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Recent restore operations</h2><div class="overflow-auto" style="max-height:360px" role="region" aria-label="Recent restore operations" tabindex="0">
@forelse ($reviews as $item)<div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm"><div><p>#{{ $item->id }} · {{ $item->account_username }} @if (data_get($item->payload, 'changes.restore_domain')) · {{ data_get($item->payload, 'changes.restore_domain') }} @endif · {{ $item->actionLabel() }} · {{ $item->status === 'succeeded' ? ($item->action === 'restore_review' ? 'Backup checked — files not restored by this check' : ($item->action === 'restore_files' ? 'Files restored' : 'Selected components restored')) : ($item->status === 'failed' ? ($item->action === 'restore_review' ? 'Backup check stopped' : (str_starts_with((string) $item->message, 'Restore cancelled before file replacement.') ? 'Restore cancelled — account reactivated' : 'Restoration stopped')) : ucfirst($item->status)) }}</p>@if ($item->message)<p class="mt-1 text-xs text-slate-600">{{ $item->message }}</p>@endif<p class="mt-1 text-xs text-slate-500">Created: {{ $item->created_at?->format('Y-m-d H:i:s') }} UTC @if($item->finished_at) · Finished: {{ $item->finished_at->format('Y-m-d H:i:s') }} UTC @endif</p></div><div><a data-restore-progress data-restore-review="{{ $item->action === 'restore_review' ? 'true' : 'false' }}" class="text-blue-700 underline" href="{{ route('admin.account-operations.show', $item, absolute: false) }}">View Progress</a>@if ($item->action === 'restore_review' && $item->status === 'succeeded')<a data-restore-open class="ml-4 text-blue-700 underline" href="{{ route('admin.backup-restore.index', ['review' => $item->id], absolute: false) }}">View Report</a>@endif</div></div>@empty<p class="mt-3 text-sm text-slate-500">No restore operations yet.</p>@endforelse
</div></section>
</div>
<dialog id="restore-dialog" aria-labelledby="restore-dialog-title" class="w-full max-w-4xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800" style="margin:auto">
<div class="flex items-center justify-between gap-3"><h2 id="restore-dialog-title" class="text-lg font-semibold">Review and restore backup</h2><button type="button" id="restore-close" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Close</button></div>
<p id="restore-dialog-error" role="alert" class="mt-3 text-sm text-red-800" hidden></p>
<div id="restore-dialog-content" class="overflow-auto" style="max-height:65vh"></div>
</dialog>
<script src="{{ asset('asdesk-backup-restore.js') }}?v=component-restore-3" defer></script>
@endsection
