@extends('admin-layout')

@section('title', 'ASDesk Account Migration')

@section('content')
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-semibold">ASDesk Account Migration</h1>
            <a href="{{ route('admin.backup-restore.index', absolute: false) }}" class="text-sm font-medium text-blue-700">Restore Backup</a>
        </div>

        @php($control = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm')
        @php($state = $status['state'] ?? null)
        @php($phase = $status['phase'] ?? null)

        @if ($errors->any())
            <ul role="alert" class="space-y-1 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">1. Check a transferred backup</h2>
            <p class="mb-4 text-sm text-slate-600">On the source server, run <code>asdig-server-migration source BACKUP_ID</code> for a completed account backup. Transfer the archive over SSH into <code>/var/lib/asdesk-migration-inbox/</code> on this server. Set its owner to root and its mode to <code>0600</code>.</p>
            <form method="post" action="{{ route('admin.asdig-server-migration.preflight', absolute: false) }}" class="space-y-4">
                @csrf
                <div class="grid gap-3 lg:grid-cols-3">
                    <label class="block text-sm">Destination account
                        <select name="account" required class="{{ $control }}">
                            <option value="">Select an account</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" @selected((string) old('account') === (string) $account->id)>{{ $account->username }} · {{ $account->primary_domain }} · PHP {{ $account->php_version }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm">Archive filename
                        <input name="archive" required maxlength="255" value="{{ old('archive') }}" placeholder="123.tar.gz" class="{{ $control }}">
                    </label>
                    <label class="block text-sm">Source SHA-256
                        <input name="sha256" required minlength="64" maxlength="64" pattern="[a-fA-F0-9]{64}" value="{{ old('sha256') }}" autocomplete="off" spellcheck="false" class="{{ $control }} font-mono">
                    </label>
                </div>
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Run Preflight</button>
            </form>
        </section>

        @if ($job)
            <section class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="mb-3 text-lg font-semibold">2. Review and stage</h2>
                @if (in_array($state, ['queued', 'running'], true))
                    <p role="status" class="text-sm">{{ $phase === 'stage' ? 'Backup staging' : 'Preflight' }} {{ $state === 'queued' ? 'queued' : 'running' }}. Large archives can take time to verify.</p>
                    <a class="mt-3 inline-block text-sm font-medium text-blue-700" href="{{ route('admin.asdig-server-migration.index', ['job' => $job], absolute: false) }}">Refresh Status</a>
                @elseif ($state === 'complete' && $phase === 'preflight')
                    <p role="status" class="text-sm text-emerald-700">Checksum verified. The destination username, primary domain, and PHP version match.</p>
                    <p class="mt-2 text-sm font-medium">{{ $status['report']['account'] }} · {{ $status['report']['domain'] }} · PHP {{ $status['report']['php_version'] }} · Source backup #{{ $status['report']['source_backup_id'] }}</p>
                    <details class="mt-3 text-sm">
                        <summary class="cursor-pointer font-medium">Archive components ({{ count($status['report']['components']) }})</summary>
                        <ul class="mt-2 list-disc space-y-1 pl-5">
                            @foreach ($status['report']['components'] as $component)
                                <li class="break-all">{{ $component }}</li>
                            @endforeach
                        </ul>
                    </details>
                    <form method="post" action="{{ route('admin.asdig-server-migration.stage', absolute: false) }}" class="mt-4 space-y-3">
                        @csrf
                        <input type="hidden" name="preflight" value="{{ $job }}">
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="confirmation" value="1" required class="mt-1">
                            Register this archive as a local backup for the destination account.
                        </label>
                        <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Stage Backup</button>
                    </form>
                @elseif ($state === 'complete' && $stagedBackup)
                    <p role="status" class="text-sm text-emerald-700">Backup #{{ $stagedBackup->id }} is staged and ready for restore review.</p>
                    <a href="{{ route('admin.backup-restore.index', ['account' => $stagedBackup->hosting_account_id, 'type' => 'manual', 'backup' => $stagedBackup->id], absolute: false) }}" class="mt-3 inline-block text-sm font-semibold text-blue-700">Open restore review</a>
                    <p class="mt-2 text-sm text-slate-600">After restore, verify the destination website, databases, mail, and SSL before changing public DNS.</p>
                @elseif ($state === 'complete')
                    <p class="text-sm text-amber-800">The staged backup is no longer available for restore review.</p>
                @else
                    <p role="alert" class="text-sm text-red-700">{{ $status['message'] ?? 'Migration status is unavailable. Refresh this page to retry.' }}</p>
                @endif
            </section>
        @endif

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">Imported backups</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b border-slate-200 text-slate-600">
                        <th class="p-2">Account</th><th class="p-2">Source backup</th><th class="p-2">Destination backup</th><th class="p-2">Status</th><th class="p-2">Action</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($imports as $import)
                            <tr class="border-b border-slate-100">
                                <td class="p-2">{{ $import->account_username }}</td>
                                <td class="p-2">#{{ data_get($import->payload, 'asdig_migration.source_operation_id') }}</td>
                                <td class="p-2">#{{ $import->id }}</td>
                                <td class="p-2">{{ ucfirst($import->status) }}</td>
                                <td class="p-2">
                                    @if ($import->status === 'succeeded' && $import->hosting_account_id && ! data_get($import->payload, 'backup_deletion.local_deleted') && ! data_get($import->payload, 'backup_deletion.pending_operation_id'))
                                        <a href="{{ route('admin.backup-restore.index', ['account' => $import->hosting_account_id, 'type' => 'manual', 'backup' => $import->id], absolute: false) }}" class="font-medium text-blue-700">Open restore review</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-3 text-slate-600">No migration backups have been staged.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($imports->hasPages())
                <div class="mt-4">{{ $imports->links() }}</div>
            @endif
        </section>
    </div>
@endsection
