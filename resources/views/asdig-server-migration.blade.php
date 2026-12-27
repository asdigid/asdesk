@extends('admin-layout')

@section('title', 'ASDesk Migration')

@section('content')
    <div class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-2xl font-semibold">ASDesk Migration</h1>
            <p class="text-sm text-slate-600">Move hosting accounts from a source server to this server.</p>
        </header>

        <ol aria-label="Migration steps" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            @foreach ([['Connect source', 'Set up access to the current server.'], ['Fetch accounts', 'Load the source account inventory.'], ['Select accounts', 'Choose individual accounts or all eligible accounts.'], ['Run preflight', 'Check conflicts, capacity, and package mapping.'], ['Review and migrate', 'Confirm the plan and track migration jobs.']] as $step)
                <li class="rounded-xl border {{ $loop->first ? 'border-blue-300 bg-blue-50' : 'border-slate-200 bg-white' }} p-4">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Step {{ $loop->iteration }}</span>
                    <h2 class="mt-1 text-sm font-semibold">{{ $step[0] }}</h2>
                    <p class="mt-1 text-xs leading-5 text-slate-600">{{ $step[1] }}</p>
                </li>
            @endforeach
        </ol>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold">1. Connect source server</h2>
                    <p class="mt-1 text-sm text-slate-600">Use the source panel API for account details, with SSH available for direct data transfer.</p>
                </div>
                <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800">Connection UI preview</span>
            </div>

            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <fieldset class="rounded-lg border border-slate-200 p-4">
                    <legend class="px-1 text-sm font-semibold">Panel API connection</legend>
                    <p class="mb-3 text-xs leading-5 text-slate-600">Recommended for ASDesk sources. CWP and cPanel can use their supported APIs.</p>
                    <div class="space-y-3">
                        <label class="block text-sm">Panel URL
                            <input type="url" placeholder="https://source.example.com:2087" disabled class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                        </label>
                        <label class="block text-sm">Migration API token
                            <input type="password" placeholder="Token with migration read access" disabled autocomplete="off" class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                        </label>
                    </div>
                </fieldset>

                <fieldset class="rounded-lg border border-slate-200 p-4">
                    <legend class="px-1 text-sm font-semibold">SSH connection</legend>
                    <p class="mb-3 text-xs leading-5 text-slate-600">Use SSH for direct, resumable transfer of account files and database dumps.</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm sm:col-span-2">Source host
                            <input type="text" placeholder="source.example.com" disabled class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                        </label>
                        <label class="block text-sm">SSH port
                            <input type="number" value="22" disabled class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                        </label>
                        <label class="block text-sm">SSH user
                            <input type="text" placeholder="Restricted migration user" disabled class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                        </label>
                    </div>
                </fieldset>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button type="button" disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white opacity-50">Test connection and fetch accounts</button>
                <p class="text-xs text-slate-500">The connector backend is not wired yet; these controls do not store credentials or connect to a server.</p>
            </div>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold">2–3. Fetch and select accounts</h2>
                    <p class="mt-1 text-sm text-slate-600">Select eligible accounts individually or select all after reviewing the source inventory.</p>
                </div>
                <button type="button" disabled class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-500">Select all eligible</button>
            </div>
            <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                <table class="w-full min-w-[720px] text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600">
                        <tr>
                            <th class="w-12 p-3"><span class="sr-only">Select account</span><input type="checkbox" disabled aria-label="Select all eligible accounts"></th>
                            <th class="p-3">Account / domain</th>
                            <th class="p-3">Status</th>
                            <th class="p-3">Source package</th>
                            <th class="p-3">Estimated size</th>
                            <th class="p-3">Eligibility</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td colspan="6" class="p-8 text-center">
                            <p class="font-medium text-slate-700">Connect to a source server to load accounts</p>
                            <p class="mt-1 text-xs text-slate-500">The inventory will show account status, package, size, and any migration warnings here.</p>
                        </td></tr>
                    </tbody>
                </table>
            </div>
            <p class="mt-3 text-xs text-slate-500">0 accounts selected · Unsupported or conflicting accounts will be listed with a reason.</p>
        </section>

        <section class="grid gap-5 xl:grid-cols-2">
            <div class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">4. Preflight checks</h2>
                <p class="mt-1 text-sm text-slate-600">Checks run before any destination account is changed.</p>
                <ul class="mt-4 grid gap-2 text-sm text-slate-700 sm:grid-cols-2">
                    @foreach (['Destination account conflicts', 'Disk and account capacity', 'Package and quota mapping', 'PHP and service compatibility', 'Database and mail readiness', 'Transfer and checksum readiness'] as $check)
                        <li class="flex items-center gap-2 rounded-lg bg-slate-50 px-3 py-2"><span aria-hidden="true" class="text-slate-400">○</span>{{ $check }}</li>
                    @endforeach
                </ul>
                <button type="button" disabled class="mt-4 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white opacity-50">Run preflight</button>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">5. Review and migrate</h2>
                <p class="mt-1 text-sm text-slate-600">Review the account plan, transfer progress, and final cutover checks.</p>
                <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Selected accounts</dt><dd class="mt-1 font-semibold">0</dd></div>
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Ready to migrate</dt><dd class="mt-1 font-semibold">0</dd></div>
                </dl>
                <button type="button" disabled class="mt-4 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white opacity-50">Start migration</button>
                <p class="mt-3 text-xs text-slate-500">The source stays untouched until destination verification and cutover are complete.</p>
            </div>
        </section>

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

        <details class="rounded-xl border border-slate-200 bg-white p-5" @if ($job || $errors->any()) open @endif>
            <summary class="cursor-pointer text-lg font-semibold">Manual backup import <span class="ml-2 text-sm font-normal text-slate-500">Available now</span></summary>
            <p class="mt-3 text-sm text-slate-600">Use the existing backup-based path when you already transferred an account archive to this server.</p>
            <section class="mt-4 rounded-lg border border-slate-200 p-4">
                <h2 class="mb-3 text-base font-semibold">Check a transferred backup</h2>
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
                <section class="mt-4 rounded-lg border border-slate-200 p-4">
                    <h2 class="mb-3 text-base font-semibold">Backup import status</h2>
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

            <section class="mt-4">
                <h2 class="mb-3 text-base font-semibold">Imported backups</h2>
                <div class="overflow-x-auto rounded-lg border border-slate-200">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50"><tr class="border-b border-slate-200 text-slate-600">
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
        </details>
    </div>
@endsection
