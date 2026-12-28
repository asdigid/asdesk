@extends('admin-layout')

@section('title', 'ASDesk Migration')

@section('content')
    <div class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-2xl font-semibold">ASDesk Migration</h1>
            <p class="text-sm text-slate-600">Move hosting accounts from a source server to this server.</p>
        </header>

        <p data-migration-current-step role="status" class="text-sm font-medium text-slate-600">Step 1 of 6 · Connect source</p>

        <div class="space-y-3">
            <details data-migration-step data-step-number="1" data-step-label="Connect source" open class="rounded-xl border border-blue-300 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-blue-100 text-sm text-blue-800">1</span>Connect source server
                    <span class="ml-2 text-xs font-normal text-slate-500">Verify source access and load its account inventory.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <p class="text-sm text-slate-600">Connect to an ASDesk source with SSH and fetch its Linux hosting accounts.</p>
                    </div>
                    <div role="tablist" aria-label="Source connection method" class="mt-4 inline-flex rounded-lg border border-slate-200 bg-slate-50 p-1">
                        <button id="migration-api-tab" type="button" role="tab" aria-controls="migration-api-panel" aria-selected="false" tabindex="-1" data-connection-tab="api" class="rounded-md px-4 py-2 text-sm font-semibold text-slate-600">Panel API</button>
                        <button id="migration-ssh-tab" type="button" role="tab" aria-controls="migration-ssh-panel" aria-selected="true" tabindex="0" data-connection-tab="ssh" class="rounded-md bg-white px-4 py-2 text-sm font-semibold text-blue-800 shadow-sm">SSH</button>
                    </div>

                    <section id="migration-api-panel" role="tabpanel" aria-labelledby="migration-api-tab" data-connection-panel="api" hidden class="mt-4 rounded-lg border border-slate-200 p-4">
                        <p class="mb-3 text-xs leading-5 text-slate-600">Panel API connection will be added after SSH inventory is available.</p>
                        <div class="grid gap-3 lg:grid-cols-2">
                            <label class="block text-sm">Panel URL
                                <input type="url" placeholder="https://source.example.com:2087" disabled class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                            </label>
                            <label class="block text-sm">Migration API token
                                <input type="password" placeholder="Token with migration read access" disabled autocomplete="off" class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm disabled:cursor-not-allowed">
                            </label>
                        </div>
                    </section>

                    <section id="migration-ssh-panel" role="tabpanel" aria-labelledby="migration-ssh-tab" data-connection-panel="ssh" class="mt-4 rounded-lg border border-slate-200 p-4">
                        <p class="mb-3 text-xs leading-5 text-slate-600">Use a dedicated key-based SSH identity. The private key stays on this server and must be root-owned with mode 0600 under <code>/etc/asdesk-migration/ssh-keys/</code>.</p>
                        <form id="migration-ssh-connect-form" method="post" action="{{ route('admin.asdig-server-migration.connect', absolute: false) }}" class="space-y-3">
                            @csrf
                        <fieldset class="mb-3">
                            <legend class="mb-2 text-sm font-medium">SSH authentication</legend>
                            <div class="flex flex-wrap gap-4 text-sm">
                                <label class="flex items-center gap-2"><input type="radio" name="auth_method" value="key" checked data-ssh-auth>Public key</label>
                                <label class="flex items-center gap-2"><input type="radio" name="auth_method" value="password" data-ssh-auth>Password</label>
                            </div>
                        </fieldset>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="block text-sm sm:col-span-2">Source host
                                <input name="host" type="text" required maxlength="253" placeholder="source.example.com" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label class="block text-sm">SSH port
                                <input name="port" type="number" min="1" max="65535" value="22" required class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label class="block text-sm">SSH user
                                <input name="username" type="text" value="root" required maxlength="32" pattern="[a-z_][a-z0-9_-]{0,31}" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label data-ssh-auth-panel="key" class="block text-sm">SSH private key filename
                                <input name="identity" type="text" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{0,63}" placeholder="source-migration" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label data-ssh-auth-panel="password" hidden class="block text-sm">SSH password
                                <span class="relative mt-1 block">
                                    <input id="migration-ssh-password" name="password" type="password" disabled autocomplete="current-password" maxlength="256" class="block w-full rounded-lg border border-slate-300 bg-white py-2 pl-3 pr-11 text-sm">
                                    <button id="migration-toggle-password" type="button" aria-label="Show password" aria-pressed="false" class="absolute inset-y-0 right-0 inline-flex items-center px-3 text-slate-500 hover:text-slate-800 focus-visible:outline-2 focus-visible:outline-blue-600">
                                        <svg data-password-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
                                        <svg data-password-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="hidden h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="m3 3 18 18M10.6 6.2A10 10 0 0 1 12 6c6.1 0 9.5 6 9.5 6a16 16 0 0 1-3.1 3.6M6.2 6.2C3.8 7.8 2.5 12 2.5 12s3.4 6 9.5 6c1.3 0 2.5-.3 3.5-.8"/><path stroke-linecap="round" stroke-linejoin="round" d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                                    </button>
                                </span>
                            </label>
                            <label class="block text-sm">Expected SSH host-key fingerprint
                                <input name="fingerprint" type="text" required maxlength="50" pattern="SHA256:[A-Za-z0-9+/]{43}" placeholder="SHA256:..." class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-mono">
                                <span class="mt-2 block text-xs leading-5 text-slate-500">Verify the fingerprint on the source server with <code>ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code>. Public keys must already be authorized for the selected user. A password is requested again when migration starts, held in a private temporary file while the job runs, then removed.</span>
                            </label>
                        </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <button id="migration-ssh-connect" type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Connect and fetch accounts</button>
                                <span id="migration-ssh-status" role="status" class="text-sm text-slate-600"></span>
                            </div>
                        </form>
                    </section>
                </div>
            </details>

            <details data-migration-step data-step-number="2" data-step-label="Fetch accounts" class="rounded-xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">2</span>Fetch source accounts
                    <span class="ml-2 text-xs font-normal text-slate-500">Load the available inventory.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p class="text-sm text-slate-600">Load active, SSL-pending, and suspended accounts with their domains, status, and package. Data size will be measured during preflight.</p>
                    <p id="migration-inventory-status" role="status" class="mt-3 text-xs text-slate-500">Connect over SSH to fetch source accounts.</p>
                </div>
            </details>

            <details data-migration-step data-step-number="3" data-step-label="Select accounts" class="rounded-xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">3</span>Select accounts
                    <span class="ml-2 text-xs font-normal text-slate-500">Choose individual accounts or all eligible accounts.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-slate-600">Select eligible accounts individually or select all after reviewing the inventory.</p>
                        <button id="migration-select-all" type="button" disabled class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-500 disabled:cursor-not-allowed">Select all fetched</button>
                    </div>
                    <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                        <table class="w-full min-w-[720px] text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600">
                                <tr>
                                    <th class="w-12 p-3"><span class="sr-only">Select account</span><input id="migration-select-all-checkbox" type="checkbox" disabled aria-label="Select all fetched accounts"></th>
                                    <th class="p-3">Account / domain</th><th class="p-3">Status</th><th class="p-3">Source package</th><th class="p-3">Estimated size</th><th class="p-3">Eligibility</th>
                                </tr>
                            </thead>
                            <tbody id="migration-inventory-rows"><tr><td colspan="6" class="p-8 text-center">
                                <p class="font-medium text-slate-700">No source inventory loaded</p>
                                <p class="mt-1 text-xs text-slate-500">Fetch accounts to see eligibility and migration warnings.</p>
                            </td></tr></tbody>
                        </table>
                    </div>
                    <p id="migration-selection-count" class="mt-3 text-xs text-slate-500">0 accounts selected · Destination conflict checks are available in the next step.</p>
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <button id="migration-continue-preflight" type="button" disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Continue to preflight</button>
                        <span id="migration-continue-hint" class="text-xs text-slate-500">Select at least one account to continue.</span>
                    </div>
                </div>
            </details>

            <details data-migration-step data-step-number="4" data-step-label="Run preflight" class="rounded-xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">4</span>Run preflight
                    <span class="ml-2 text-xs font-normal text-slate-500">Check readiness before changing destination accounts.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p id="migration-preflight-message" role="status" class="mb-4 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900">Run checks against the selected source accounts. Checks that need data not yet fetched will be marked as not checked.</p>
                    <ul id="migration-preflight-checks" class="grid gap-2 text-sm text-slate-700 sm:grid-cols-2">
                        @foreach (['Destination account conflicts', 'Disk and account capacity', 'Package and quota mapping', 'PHP and service compatibility', 'Database and mail readiness', 'Transfer and checksum readiness'] as $check)
                            <li class="rounded-lg bg-slate-50 px-3 py-2"><span class="mr-2 text-slate-400" aria-hidden="true">○</span>{{ $check }}<span class="mt-1 block text-xs text-slate-500">Not run</span></li>
                        @endforeach
                    </ul>
                    <div id="migration-preflight-results" hidden class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                        <table class="w-full min-w-[640px] text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600"><tr><th class="p-3">Account / domain</th><th class="p-3">Source package</th><th class="p-3">Destination conflict</th><th class="p-3">Package mapping</th></tr></thead>
                            <tbody id="migration-preflight-account-rows"></tbody>
                        </table>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <button id="migration-back-to-selection" type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Back to account selection</button>
                        <button id="migration-run-preflight" type="button" disabled data-endpoint="{{ route('admin.asdig-server-migration.preflight-accounts', absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Run preflight</button>
                        <span id="migration-preflight-status" role="status" class="text-sm text-slate-600"></span>
                    </div>
                </div>
            </details>

            <details data-migration-step data-step-number="5" data-step-label="Review and migrate" class="rounded-xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">5</span>Review and migrate
                    <span class="ml-2 text-xs font-normal text-slate-500">Confirm the plan and track migration jobs.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p class="mb-3 text-sm text-slate-600">Choose the destination package for each source account. Exact package-name matches are preselected; `Unassigned` accounts need an explicit choice.</p>
                    <div id="migration-package-mapping-empty" class="rounded-lg bg-slate-50 p-3 text-sm text-slate-600">Run preflight to review package choices.</div>
                    <div id="migration-package-mapping-panel" hidden>
                        <div class="overflow-x-auto rounded-lg border border-slate-200">
                            <table class="w-full min-w-[620px] text-left text-sm">
                                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600"><tr><th class="p-3">Source account / package</th><th class="p-3">Destination package</th></tr></thead>
                                <tbody id="migration-package-mapping-rows"></tbody>
                            </table>
                        </div>
                    </div>
                    <dl class="grid grid-cols-2 gap-3 text-sm">
                        <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Selected accounts</dt><dd id="migration-review-selected-count" class="mt-1 font-semibold">0</dd></div>
                        <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Packages mapped</dt><dd id="migration-review-mapped-count" class="mt-1 font-semibold">0</dd></div>
                    </dl>
                    <label class="mt-4 flex items-start gap-2 text-sm text-slate-700">
                        <input id="migration-start-confirmation" type="checkbox" class="mt-1">
                        <span>Create a fresh full backup for each selected source account and stage it on this server. I will review and apply each restore.</span>
                    </label>
                    <label id="migration-start-password-panel" hidden class="mt-3 block max-w-xl text-sm text-slate-700">Source SSH password
                        <input id="migration-start-password" type="password" disabled autocomplete="current-password" maxlength="256" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <span class="mt-1 block text-xs text-slate-500">Enter it again to authorize the fresh backups. It is removed when the migration job finishes.</span>
                    </label>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <button id="migration-start" type="button" disabled data-endpoint="{{ route('admin.asdig-server-migration.start', absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Start migration</button>
                        <span id="migration-start-status" role="status" class="text-sm text-slate-600"></span>
                    </div>
                    <p id="migration-start-hint" class="mt-2 text-sm text-slate-600" aria-live="polite"></p>
                    <button id="migration-progress-open" type="button" hidden class="text-sm font-semibold text-blue-700 underline underline-offset-2">View migration progress</button>
                    <dialog id="migration-progress-dialog" aria-labelledby="migration-progress-title" aria-describedby="migration-progress-description" class="m-auto w-[min(92vw,36rem)] rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50">
                        <div class="p-5 sm:p-6">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    <h2 id="migration-progress-title" class="text-lg font-semibold">Migration in progress</h2>
                                    <p id="migration-progress-description" class="mt-1 text-sm text-slate-600">You can close this window while the migration continues.</p>
                                </div>
                                <button id="migration-progress-close" type="button" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">Continue in background</button>
                            </div>
                            <div id="migration-progress-track" class="mt-5 h-2 w-full overflow-hidden rounded-full bg-slate-200" role="progressbar" aria-label="Migration workflow progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                <div id="migration-progress-bar" class="h-full w-0 rounded-full bg-blue-600 transition-[width] duration-500"></div>
                            </div>
                            <div class="mt-2 flex items-center justify-between gap-3 text-xs text-slate-500">
                                <span id="migration-progress-count">Preparing migration…</span>
                                <span id="migration-progress-percent">0%</span>
                            </div>
                            <p class="mt-1 text-xs text-slate-500">Progress follows account workflow stages; transfer size is not measured.</p>
                            <div id="migration-job-progress" class="mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-700" role="status" aria-live="polite"></div>
                            <button id="migration-details-toggle" type="button" aria-expanded="false" aria-controls="migration-details-panel" class="mt-3 text-sm font-semibold text-blue-700 underline underline-offset-2">View details</button>
                            <section id="migration-details-panel" hidden aria-label="Recent migration activity" class="mt-3 rounded-lg border border-slate-200 bg-white p-3">
                                <h3 class="text-sm font-semibold text-slate-800">Recent activity</h3>
                                <ol id="migration-details-events" role="log" aria-live="polite" class="mt-2 max-h-56 space-y-2 overflow-y-auto text-xs text-slate-600">
                                    <li>No updates yet.</li>
                                </ol>
                            </section>
                        </div>
                    </dialog>
                    <dialog id="migration-restore-dialog" aria-labelledby="migration-restore-title" class="m-auto h-[min(92vh,60rem)] w-[min(96vw,90rem)] overflow-hidden rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/60">
                        <div class="flex h-full min-h-0 flex-col">
                            <header class="flex shrink-0 items-center justify-between gap-4 border-b border-slate-200 px-4 py-3 sm:px-6">
                                <h2 id="migration-restore-title" class="text-lg font-semibold">Review and restore staged backup</h2>
                                <button id="migration-restore-close" type="button" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">Back to migration</button>
                            </header>
                            <iframe id="migration-restore-frame" title="Staged account backup restore review" class="min-h-0 w-full flex-1 border-0 bg-white"></iframe>
                        </div>
                    </dialog>
                    <p class="mt-3 text-xs text-slate-500">Each complete backup is checksum-verified and staged. Review it in Restore before applying it to the destination account.</p>
                </div>
            </details>

            <details data-migration-step data-step-number="6" data-step-label="Review and restore" class="rounded-xl border border-slate-200 bg-white p-5" @if (($status['state'] ?? null) === 'complete' && ($status['phase'] ?? null) === 'stage') open @endif>
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">6</span>Review and restore
                    <span class="ml-2 text-xs font-normal text-slate-500">Review verified backups and apply the selected components to each destination account.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p class="mb-3 text-sm leading-6 text-slate-600">A backup appears here after migration finishes transferring and checksum-verifying it. Open its restore review in a modal to inspect the backup and choose which website, database, and mailbox components to apply. DNS changes are reviewed separately.</p>
                    <p class="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm leading-6 text-amber-800">Review each account before restoring. Applying website files can replace current live files, and database or mailbox restores can replace selected destination data. This step does not change public DNS.</p>
                    @php($availableStagedImports = $imports->getCollection()->filter(fn ($import) => $import->status === 'succeeded' && $import->hosting_account_id && ! data_get($import->payload, 'backup_deletion.local_deleted') && ! data_get($import->payload, 'backup_deletion.pending_operation_id')))
                    @if ($availableStagedImports->isEmpty())
                        <div class="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">
                            <p class="font-medium text-slate-800">No completed migration backups are ready for review yet.</p>
                            <p class="mt-1">When a backup is staged, refresh this page and it will appear here.</p>
                            <a href="{{ route('admin.asdig-server-migration.index', $job ? ['job' => $job] : [], absolute: false) }}" class="mt-3 inline-block font-semibold text-blue-700 underline underline-offset-2">Refresh staged backups</a>
                        </div>
                    @else
                        <div class="overflow-x-auto rounded-lg border border-slate-200">
                            <table class="w-full min-w-[680px] text-left text-sm">
                                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600">
                                    <tr><th class="p-3">Destination account</th><th class="p-3">Source backup</th><th class="p-3">Staged backup</th><th class="p-3">Action</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($availableStagedImports as $stagedImport)
                                        @php($destinationAccount = $accounts->firstWhere('id', $stagedImport->hosting_account_id))
                                        <tr class="border-t border-slate-100">
                                            <td class="p-3">
                                                <span class="font-medium">{{ $stagedImport->account_username }}</span>
                                                <span class="mt-1 block text-xs text-slate-500">{{ $destinationAccount?->primary_domain ?? 'Destination account unavailable' }}</span>
                                            </td>
                                            <td class="p-3">#{{ data_get($stagedImport->payload, 'asdig_migration.source_operation_id') }}</td>
                                            <td class="p-3">#{{ $stagedImport->id }} · Ready for review</td>
                                            <td class="p-3">
                                                @if ($destinationAccount)
                                                    <button type="button" data-migration-restore-url="{{ route('admin.backup-restore.index', ['account' => $stagedImport->hosting_account_id, 'type' => 'manual', 'backup' => $stagedImport->id], absolute: false) }}" class="inline-flex rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white hover:bg-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Review &amp; restore</button>
                                                @else
                                                    <span class="text-amber-800">Destination account unavailable</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    <p class="mt-3 text-xs text-slate-500">Review &amp; restore opens this account’s backup in a modal. Restore each account separately so you can verify its destination and choose its components.</p>
                    @endif
                    @if ($imports->hasPages())
                        <div class="mt-4">{{ $imports->links() }}</div>
                    @endif
                </div>
            </details>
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
                        <button type="button" data-migration-restore-url="{{ route('admin.backup-restore.index', ['account' => $stagedBackup->hosting_account_id, 'type' => 'manual', 'backup' => $stagedBackup->id], absolute: false) }}" class="mt-3 inline-flex rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700">Open restore review</button>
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

@push('scripts')
    <script>
        document.querySelectorAll('[data-migration-step]').forEach((step) => {
            step.addEventListener('toggle', () => {
                if (!step.open) {
                    return;
                }

                document.querySelectorAll('[data-migration-step]').forEach((otherStep) => {
                    if (otherStep !== step) {
                        otherStep.open = false;
                        otherStep.classList.remove('border-blue-300');
                        otherStep.classList.add('border-slate-200');
                    }
                });

                step.classList.remove('border-slate-200');
                step.classList.add('border-blue-300');
                document.querySelector('[data-migration-current-step]').textContent = `Step ${step.dataset.stepNumber} of 6 · ${step.dataset.stepLabel}`;
            });
        });

        const connectionTabs = Array.from(document.querySelectorAll('[data-connection-tab]'));

        const activateConnectionTab = (activeTab, moveFocus = false) => {
            connectionTabs.forEach((tab) => {
                const isActive = tab === activeTab;
                tab.setAttribute('aria-selected', String(isActive));
                tab.tabIndex = isActive ? 0 : -1;
                tab.classList.toggle('bg-white', isActive);
                tab.classList.toggle('text-blue-800', isActive);
                tab.classList.toggle('shadow-sm', isActive);
                tab.classList.toggle('text-slate-600', !isActive);
                document.querySelector(`[data-connection-panel="${tab.dataset.connectionTab}"]`).hidden = !isActive;
            });

            if (moveFocus) {
                activeTab.focus();
            }
        };

        connectionTabs.forEach((tab, index) => {
            tab.addEventListener('click', () => activateConnectionTab(tab));
            tab.addEventListener('keydown', (event) => {
                const nextIndex = event.key === 'ArrowRight'
                    ? (index + 1) % connectionTabs.length
                    : event.key === 'ArrowLeft'
                        ? (index - 1 + connectionTabs.length) % connectionTabs.length
                        : event.key === 'Home'
                            ? 0
                            : event.key === 'End'
                                ? connectionTabs.length - 1
                                : null;

                if (nextIndex !== null) {
                    event.preventDefault();
                    activateConnectionTab(connectionTabs[nextIndex], true);
                }
            });
        });

        const sshTab = document.querySelector('[data-connection-tab="ssh"]');
        activateConnectionTab(sshTab);

        const connectForm = document.querySelector('#migration-ssh-connect-form');
        const connectButton = document.querySelector('#migration-ssh-connect');
        const connectionStatus = document.querySelector('#migration-ssh-status');
        const inventoryStatus = document.querySelector('#migration-inventory-status');
        const inventoryRows = document.querySelector('#migration-inventory-rows');
        const selectionCount = document.querySelector('#migration-selection-count');
        const selectAllButton = document.querySelector('#migration-select-all');
        const selectAllCheckbox = document.querySelector('#migration-select-all-checkbox');
        const continueToPreflight = document.querySelector('#migration-continue-preflight');
        const continueHint = document.querySelector('#migration-continue-hint');
        const runPreflightButton = document.querySelector('#migration-run-preflight');
        const preflightStatus = document.querySelector('#migration-preflight-status');
        const preflightMessage = document.querySelector('#migration-preflight-message');
        const preflightChecks = document.querySelector('#migration-preflight-checks');
        const preflightResults = document.querySelector('#migration-preflight-results');
        const preflightAccountRows = document.querySelector('#migration-preflight-account-rows');
        const packageMappingPanel = document.querySelector('#migration-package-mapping-panel');
        const packageMappingEmpty = document.querySelector('#migration-package-mapping-empty');
        const packageMappingRows = document.querySelector('#migration-package-mapping-rows');
        const reviewSelectedCount = document.querySelector('#migration-review-selected-count');
        const reviewMappedCount = document.querySelector('#migration-review-mapped-count');
        const startMigrationButton = document.querySelector('#migration-start');
        const startConfirmation = document.querySelector('#migration-start-confirmation');
        const startPasswordPanel = document.querySelector('#migration-start-password-panel');
        const startPassword = document.querySelector('#migration-start-password');
        const startStatus = document.querySelector('#migration-start-status');
        const startHint = document.querySelector('#migration-start-hint');
        const jobProgress = document.querySelector('#migration-job-progress');
        const progressDialog = document.querySelector('#migration-progress-dialog');
        const restoreDialog = document.querySelector('#migration-restore-dialog');
        const restoreFrame = document.querySelector('#migration-restore-frame');
        const restoreCloseButton = document.querySelector('#migration-restore-close');
        const progressOpenButton = document.querySelector('#migration-progress-open');
        const progressCloseButton = document.querySelector('#migration-progress-close');
        const progressTitle = document.querySelector('#migration-progress-title');
        const progressDescription = document.querySelector('#migration-progress-description');
        const progressBar = document.querySelector('#migration-progress-bar');
        const progressTrack = document.querySelector('#migration-progress-track');
        const progressCount = document.querySelector('#migration-progress-count');
        const progressPercent = document.querySelector('#migration-progress-percent');
        const detailsToggle = document.querySelector('#migration-details-toggle');
        const detailsPanel = document.querySelector('#migration-details-panel');
        const detailsEvents = document.querySelector('#migration-details-events');
        const migrationPackageOptions = @js($migrationPackages->map(fn ($package) => ['id' => $package->id, 'name' => $package->name])->values());
        let preflightAllowsStart = false;

        document.querySelectorAll('[data-ssh-auth]').forEach((method) => {
            method.addEventListener('change', () => {
                document.querySelectorAll('[data-ssh-auth-panel]').forEach((panel) => {
                    const active = panel.dataset.sshAuthPanel === method.value;
                    panel.hidden = !active;
                    const input = panel.querySelector('input');
                    input.disabled = !active;
                    input.required = active;
                    if (!active && panel.dataset.sshAuthPanel === 'password') {
                        input.type = 'password';
                        togglePasswordButton.setAttribute('aria-label', 'Show password');
                        togglePasswordButton.setAttribute('aria-pressed', 'false');
                        document.querySelector('[data-password-eye="show"]').classList.remove('hidden');
                        document.querySelector('[data-password-eye="hide"]').classList.add('hidden');
                    }
                });
            });
        });

        const sshPassword = document.querySelector('#migration-ssh-password');
        const togglePasswordButton = document.querySelector('#migration-toggle-password');

        const updateStartPasswordVisibility = () => {
            const requiresPassword = connectForm.querySelector('[data-ssh-auth]:checked')?.value === 'password';
            startPasswordPanel.hidden = !requiresPassword;
            startPassword.disabled = !requiresPassword;
            startPassword.required = requiresPassword;
            updatePackageMappingCount();
        };

        document.querySelectorAll('[data-ssh-auth]').forEach((method) => {
            method.addEventListener('change', updateStartPasswordVisibility);
        });
        updateStartPasswordVisibility();

        togglePasswordButton.addEventListener('click', () => {
            const isVisible = sshPassword.type === 'text';
            sshPassword.type = isVisible ? 'password' : 'text';
            togglePasswordButton.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
            togglePasswordButton.setAttribute('aria-pressed', String(!isVisible));
            document.querySelector('[data-password-eye="show"]').classList.toggle('hidden', !isVisible);
            document.querySelector('[data-password-eye="hide"]').classList.toggle('hidden', isVisible);
        });

        const updateSelectionCount = () => {
            const selected = inventoryRows.querySelectorAll('input[data-migration-account]:checked').length;
            const total = inventoryRows.querySelectorAll('input[data-migration-account]').length;
            selectionCount.textContent = `${selected} of ${total} accounts selected.`;
            selectAllButton.disabled = total === 0;
            selectAllCheckbox.disabled = total === 0;
            selectAllCheckbox.checked = total > 0 && selected === total;
            continueToPreflight.disabled = selected === 0;
            runPreflightButton.disabled = selected === 0;
            preflightResults.hidden = true;
            preflightAllowsStart = false;
            startMigrationButton.disabled = true;
            packageMappingPanel.hidden = true;
            packageMappingEmpty.hidden = false;
            reviewSelectedCount.textContent = String(selected);
            reviewMappedCount.textContent = '0';
            preflightMessage.textContent = 'Run checks against the selected source accounts. Checks that need data not yet fetched will be marked as not checked.';
            preflightMessage.className = 'mb-4 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900';
            continueHint.textContent = selected === 0
                ? 'Select at least one account to continue.'
                : 'Continue to review the preflight checks.';
        };

        connectForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            connectButton.disabled = true;
            connectButton.classList.add('opacity-60');
            connectionStatus.textContent = 'Connecting and fetching account inventory…';
            connectionStatus.className = 'text-sm text-slate-600';
            inventoryStatus.textContent = 'Waiting for the source server…';

            try {
                const response = await fetch(connectForm.action, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new FormData(connectForm),
                    credentials: 'same-origin',
                });
                const result = await response.json();
                if (!response.ok) {
                    const message = Object.values(result.errors || {}).flat()[0] || result.message || 'SSH connection failed.';
                    throw new Error(message);
                }

                const accounts = result.accounts || [];
                inventoryRows.replaceChildren();
                if (accounts.length === 0) {
                    const row = document.createElement('tr');
                    const cell = document.createElement('td');
                    cell.colSpan = 6;
                    cell.className = 'p-8 text-center text-slate-600';
                                    cell.textContent = 'SSH connected, but no eligible ASDesk hosting accounts were found.';
                    row.append(cell);
                    inventoryRows.append(row);
                } else {
                    for (const account of accounts) {
                        const row = document.createElement('tr');
                        row.className = 'border-t border-slate-100';
                        const checkboxCell = document.createElement('td');
                        checkboxCell.className = 'p-3';
                        const checkbox = document.createElement('input');
                        checkbox.type = 'checkbox';
                        checkbox.dataset.migrationAccount = account.username;
                        checkbox.setAttribute('aria-label', `Select ${account.username}`);
                        checkbox.addEventListener('change', updateSelectionCount);
                        checkboxCell.append(checkbox);
                        row.append(checkboxCell);
                        for (const value of [`${account.username} · ${account.domain}`, account.status, account.package || 'Unassigned', 'Not measured', 'Review in preflight']) {
                            const cell = document.createElement('td');
                            cell.className = 'p-3';
                            cell.textContent = value;
                            row.append(cell);
                        }
                        inventoryRows.append(row);
                    }
                }
                updateSelectionCount();
                selectAllButton.disabled = accounts.length === 0;
                selectAllCheckbox.disabled = accounts.length === 0;
                connectionStatus.textContent = result.message;
                connectionStatus.className = 'text-sm font-medium text-emerald-700';
                inventoryStatus.textContent = `${accounts.length} source account${accounts.length === 1 ? '' : 's'} fetched. Select accounts to continue.`;
                const fetchStep = document.querySelector('[data-step-number="3"]');
                fetchStep.open = true;
                fetchStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } catch (error) {
                connectionStatus.textContent = error.message;
                connectionStatus.className = 'text-sm font-medium text-red-700';
                inventoryStatus.textContent = 'Account inventory was not fetched.';
            } finally {
                connectButton.disabled = false;
                connectButton.classList.remove('opacity-60');
            }
        });

        const setAllSelected = (selected) => {
            inventoryRows.querySelectorAll('input[data-migration-account]').forEach((checkbox) => {
                checkbox.checked = selected;
            });
            updateSelectionCount();
        };

        selectAllButton.addEventListener('click', () => setAllSelected(true));
        selectAllCheckbox.addEventListener('change', () => setAllSelected(selectAllCheckbox.checked));

        continueToPreflight.addEventListener('click', () => {
            const preflightStep = document.querySelector('[data-step-number="4"]');
            preflightStep.open = true;
            preflightStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });

        document.querySelector('#migration-back-to-selection').addEventListener('click', () => {
            const selectionStep = document.querySelector('[data-step-number="3"]');
            selectionStep.open = true;
            selectionStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });

        runPreflightButton.addEventListener('click', async () => {
            const usernames = Array.from(inventoryRows.querySelectorAll('input[data-migration-account]:checked'))
                .map((checkbox) => checkbox.dataset.migrationAccount);
            if (usernames.length === 0) {
                return;
            }

            runPreflightButton.disabled = true;
            preflightStatus.textContent = 'Checking destination conflicts and package mapping…';
            preflightStatus.className = 'text-sm text-slate-600';
            preflightMessage.textContent = 'Preflight is running for the selected source accounts.';

            try {
                const response = await fetch(runPreflightButton.dataset.endpoint, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': connectForm.querySelector('input[name="_token"]').value,
                    },
                    body: JSON.stringify({ accounts: usernames }),
                    credentials: 'same-origin',
                });
                const result = await response.json();
                if (!response.ok) {
                    const message = Object.values(result.errors || {}).flat()[0] || result.message || 'Preflight failed.';
                    throw new Error(message);
                }

                const statusStyles = {
                    passed: ['✓', 'text-emerald-700'],
                    blocked: ['!', 'text-red-700'],
                    needs_review: ['!', 'text-amber-700'],
                    not_checked: ['○', 'text-slate-500'],
                };
                preflightChecks.replaceChildren();
                for (const check of result.checks || []) {
                    const item = document.createElement('li');
                    item.className = 'rounded-lg bg-slate-50 px-3 py-2';
                    const [icon, color] = statusStyles[check.status] || statusStyles.not_checked;
                    const label = document.createElement('span');
                    label.className = `mr-2 font-semibold ${color}`;
                    label.setAttribute('aria-hidden', 'true');
                    label.textContent = icon;
                    const title = document.createElement('span');
                    title.textContent = check.label;
                    const detail = document.createElement('span');
                    detail.className = 'mt-1 block text-xs text-slate-500';
                    detail.textContent = `${check.status.replaceAll('_', ' ')} · ${check.detail}`;
                    item.append(label, title, detail);
                    preflightChecks.append(item);
                }

                preflightAccountRows.replaceChildren();
                for (const account of result.accounts || []) {
                    const row = document.createElement('tr');
                    row.className = 'border-t border-slate-100';
                    const values = [
                        `${account.username} · ${account.domain}`,
                        account.source_package,
                        account.destination_conflict ? `Conflict: ${account.conflict_detail}` : 'No conflict',
                        account.package_mapped ? 'Matched' : 'Needs mapping',
                    ];
                    values.forEach((value, index) => {
                        const cell = document.createElement('td');
                        cell.className = 'p-3';
                        cell.textContent = value;
                        if ((index === 2 && account.destination_conflict) || (index === 3 && !account.package_mapped)) {
                            cell.classList.add('font-medium', 'text-amber-800');
                        }
                        row.append(cell);
                    });
                    preflightAccountRows.append(row);
                }

                packageMappingRows.replaceChildren();
                for (const account of result.accounts || []) {
                    const row = document.createElement('tr');
                    row.className = 'border-t border-slate-100';
                    const sourceCell = document.createElement('td');
                    sourceCell.className = 'p-3';
                    const accountName = document.createElement('div');
                    accountName.className = 'font-medium';
                    accountName.textContent = `${account.username} · ${account.domain}`;
                    const sourcePackage = document.createElement('div');
                    sourcePackage.className = 'mt-1 text-xs text-slate-500';
                    sourcePackage.textContent = `Source package: ${account.source_package}`;
                    sourceCell.append(accountName, sourcePackage);

                    const destinationCell = document.createElement('td');
                    destinationCell.className = 'p-3';
                    const packageSelect = document.createElement('select');
                    packageSelect.dataset.packageMappingUsername = account.username;
                    packageSelect.setAttribute('aria-label', `Destination package for ${account.username}`);
                    packageSelect.className = 'block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm';
                    const emptyOption = document.createElement('option');
                    emptyOption.value = '';
                    emptyOption.textContent = 'Select a destination package';
                    packageSelect.append(emptyOption);
                    for (const packageOption of migrationPackageOptions) {
                        const option = document.createElement('option');
                        option.value = String(packageOption.id);
                        option.textContent = packageOption.name;
                        packageSelect.append(option);
                    }
                    if (account.suggested_package_id) {
                        packageSelect.value = String(account.suggested_package_id);
                    }
                    packageSelect.addEventListener('change', updatePackageMappingCount);
                    destinationCell.append(packageSelect);
                    row.append(sourceCell, destinationCell);
                    packageMappingRows.append(row);
                }
                packageMappingPanel.hidden = false;
                packageMappingEmpty.hidden = true;
                reviewSelectedCount.textContent = String(result.accounts.length);
                updatePackageMappingCount();

                preflightResults.hidden = false;
                preflightMessage.textContent = result.message;
                preflightMessage.className = 'mb-4 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900';
                preflightStatus.textContent = `${result.summary.selected} account(s) checked · ${result.summary.conflicts} conflict(s) · ${result.summary.unmapped_packages} package mapping issue(s).`;
                const hasConflicts = result.summary.conflicts > 0;
                preflightStatus.className = hasConflicts
                    ? 'text-sm font-medium text-red-700'
                    : result.summary.unmapped_packages > 0
                        ? 'text-sm font-medium text-amber-800'
                        : 'text-sm font-medium text-emerald-700';
                preflightAllowsStart = !hasConflicts;
                updatePackageMappingCount();
                const preflightStep = document.querySelector('[data-step-number="4"]');
                const reviewStep = document.querySelector('[data-step-number="5"]');
                preflightStep.open = true;
                reviewStep.open = !hasConflicts;
                if (hasConflicts) {
                    preflightMessage.textContent = `Preflight found ${result.summary.conflicts} destination conflict(s). Resolve them before reviewing the migration.`;
                    preflightMessage.className = 'mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800';
                    preflightStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                } else {
                    reviewStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            } catch (error) {
                preflightAllowsStart = false;
                updatePackageMappingCount();
                startHint.textContent = 'Resolve the preflight error in Step 4 before starting.';
                preflightMessage.textContent = error.message;
                preflightMessage.className = 'mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800';
                preflightStatus.textContent = 'Preflight did not complete.';
                preflightStatus.className = 'text-sm font-medium text-red-700';
                const preflightStep = document.querySelector('[data-step-number="4"]');
                const reviewStep = document.querySelector('[data-step-number="5"]');
                preflightStep.open = true;
                reviewStep.open = false;
                preflightStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } finally {
                runPreflightButton.disabled = usernames.length === 0;
            }
        });

        function updatePackageMappingCount() {
            const packageSelects = Array.from(packageMappingRows.querySelectorAll('[data-package-mapping-username]'));
            const mappedCount = packageSelects.filter((select) => select.value !== '').length;
            reviewMappedCount.textContent = String(mappedCount);
            const needsPassword = connectForm?.querySelector('[data-ssh-auth]:checked')?.value === 'password';
            const blocker = !preflightAllowsStart ? 'Run preflight in Step 4 before starting.'
                : packageSelects.length === 0 || mappedCount !== packageSelects.length ? 'Choose a destination package for each selected account.'
                    : !startConfirmation.checked ? 'Confirm the restore review step to continue.'
                        : needsPassword && startPassword.value.trim() === '' ? 'Enter the source SSH password again.'
                            : '';
            startMigrationButton.disabled = blocker !== '';
            startHint.textContent = blocker;
        }

        startConfirmation.addEventListener('change', updatePackageMappingCount);
        startPassword.addEventListener('input', updatePackageMappingCount);
        progressOpenButton.addEventListener('click', () => progressDialog.showModal());
        progressCloseButton.addEventListener('click', () => progressDialog.close());
        restoreCloseButton.addEventListener('click', () => {
            restoreDialog.close();
            restoreFrame.src = 'about:blank';
        });
        restoreDialog.addEventListener('close', () => {
            restoreFrame.src = 'about:blank';
        });
        document.addEventListener('click', (event) => {
            const button = event.target.closest('[data-migration-restore-url]');
            if (!button) {
                return;
            }
            restoreFrame.src = button.dataset.migrationRestoreUrl;
            restoreDialog.showModal();
        });
        detailsToggle.addEventListener('click', () => {
            const expanded = detailsToggle.getAttribute('aria-expanded') !== 'true';
            detailsToggle.setAttribute('aria-expanded', String(expanded));
            detailsPanel.hidden = !expanded;
            detailsToggle.textContent = expanded ? 'Hide details' : 'View details';
        });

        startMigrationButton.addEventListener('click', async () => {
            const packageSelects = Array.from(packageMappingRows.querySelectorAll('[data-package-mapping-username]'));
            const usernames = packageSelects.map((select) => select.dataset.packageMappingUsername);
            const packageMappings = Object.fromEntries(packageSelects.map((select) => [select.dataset.packageMappingUsername, Number(select.value)]));
            const authMethod = connectForm.querySelector('[data-ssh-auth]:checked')?.value;
            const payload = { accounts: usernames, package_mappings: packageMappings, confirmation: true, auth_method: authMethod };
            if (authMethod === 'password') {
                payload.password = startPassword.value;
            }

            startMigrationButton.disabled = true;
            let jobAccepted = false;
            startStatus.textContent = 'Queueing fresh backups and destination setup…';
            startStatus.className = 'text-sm text-slate-600';
            jobProgress.replaceChildren();
            jobProgress.className = 'mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-700';
            jobProgress.setAttribute('role', 'status');
            progressTitle.textContent = 'Starting migration';
            progressTitle.className = 'text-lg font-semibold';
            progressDescription.textContent = 'You can close this window while the migration continues.';
            progressBar.className = 'h-full w-0 rounded-full bg-blue-600 transition-[width] duration-500';
            progressTrack.setAttribute('aria-valuenow', '0');
            progressBar.style.width = '0%';
            progressCount.textContent = `0 of ${usernames.length} accounts staged`;
            progressPercent.textContent = '0%';
            try {
                const response = await fetch(startMigrationButton.dataset.endpoint, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': connectForm.querySelector('input[name="_token"]').value,
                    },
                    body: JSON.stringify(payload),
                    credentials: 'same-origin',
                });
                const result = await response.json();
                if (!response.ok) {
                    const message = Object.values(result.errors || {}).flat()[0] || result.message || 'Migration could not be started.';
                    throw new Error(message);
                }
                jobAccepted = true;
                startPassword.value = '';
                startStatus.textContent = result.message;
                startStatus.className = 'text-sm font-medium text-emerald-700';
                progressOpenButton.hidden = false;
                progressDialog.showModal();
                const finalState = await pollMigrationJob(result.job, usernames);
                if (finalState === 'failed') {
                    updatePackageMappingCount();
                }
            } catch (error) {
                const message = jobAccepted
                    ? `${error.message} The migration may still be running; check progress again shortly.`
                    : error.message;
                startStatus.textContent = message;
                startStatus.className = 'rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm font-medium text-red-800';
                if (jobAccepted) {
                    progressOpenButton.hidden = false;
                    progressTitle.textContent = 'Migration status temporarily unavailable';
                    progressTitle.className = 'text-lg font-semibold text-red-800';
                    progressDescription.textContent = 'The job may still be running. Check the connection and refresh its status.';
                    jobProgress.className = 'mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800';
                    jobProgress.setAttribute('role', 'alert');
                    jobProgress.textContent = message;
                    progressDialog.showModal();
                }
                if (!jobAccepted) {
                    updatePackageMappingCount();
                }
            }
        });

        function renderMigrationEvents(events) {
            const wasAtBottom = detailsEvents.scrollHeight - detailsEvents.scrollTop - detailsEvents.clientHeight < 24;
            detailsEvents.replaceChildren();
            if (!Array.isArray(events) || events.length === 0) {
                const empty = document.createElement('li');
                empty.textContent = 'No updates yet.';
                detailsEvents.append(empty);
                return;
            }

            for (const event of events.slice(-40)) {
                const item = document.createElement('li');
                item.className = 'border-l-2 border-slate-200 pl-2';
                const timestamp = document.createElement('time');
                const date = new Date(Number(event.timestamp) * 1000);
                timestamp.textContent = Number.isNaN(date.getTime()) ? '' : date.toLocaleTimeString();
                item.append(timestamp);
                const detail = document.createElement('p');
                const account = event.account ? `${event.account} · ` : '';
                const phase = String(event.phase || event.state || 'update').replaceAll('_', ' ');
                detail.textContent = `${account}${phase}: ${event.message || 'Status updated.'}`;
                item.append(detail);
                detailsEvents.append(item);
            }
            if (wasAtBottom) {
                detailsEvents.scrollTop = detailsEvents.scrollHeight;
            }
        }

        async function pollMigrationJob(job, accountNames) {
            const endpoint = `{{ route('admin.asdig-server-migration.jobs.status', ['job' => '__JOB__'], false) }}`.replace('__JOB__', encodeURIComponent(job));
            while (true) {
                const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.message || 'Migration status is unavailable.');
                }
                const data = result.data;
                const completed = Array.isArray(data.accounts) ? data.accounts.filter((account) => account.state === 'staged') : [];
                const phaseProgress = { destination_provisioning: 0.05, source_backup: 0.35, transferring: 0.72, staged: 0.95 };
                const currentProgress = data.state === 'complete'
                    ? 1
                    : data.state === 'failed'
                        ? 0
                        : (data.current_account ? (phaseProgress[data.phase] || 0) : 0);
                const percent = data.state === 'complete'
                    ? 100
                    : Math.min(99, Math.floor(((completed.length + currentProgress) / accountNames.length) * 100));
                progressBar.style.width = `${percent}%`;
                progressTrack.setAttribute('aria-valuenow', String(percent));
                progressPercent.textContent = `${percent}%`;
                const accountIndex = accountNames.indexOf(data.current_account);
                progressCount.textContent = accountIndex >= 0
                    ? `Account ${accountIndex + 1} of ${accountNames.length} · ${completed.length} staged`
                    : `${completed.length} of ${accountNames.length} accounts staged`;
                progressBar.className = data.state === 'failed'
                    ? 'h-full rounded-full bg-red-600 transition-[width] duration-500'
                    : data.state === 'complete'
                        ? 'h-full rounded-full bg-emerald-600 transition-[width] duration-500'
                        : 'h-full rounded-full bg-blue-600 transition-[width] duration-500';
                const recentEvents = Array.isArray(data.events) && data.events.length > 0
                    ? data.events
                    : [{
                        timestamp: data.updated_at,
                        state: data.state,
                        phase: data.phase,
                        account: data.current_account,
                        message: data.message,
                    }];
                renderMigrationEvents(recentEvents);
                jobProgress.replaceChildren();
                const message = document.createElement('p');
                message.textContent = data.message || `Migration ${data.state}.`;
                jobProgress.append(message);
                const failed = data.state === 'failed';
                jobProgress.className = failed
                    ? 'mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800'
                    : 'mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-700';
                jobProgress.setAttribute('role', failed ? 'alert' : 'status');
                if (data.current_account) {
                    const current = document.createElement('p');
                    current.className = 'mt-1 text-xs text-slate-500';
                    current.textContent = `Current account: ${data.current_account} · ${String(data.phase || '').replaceAll('_', ' ')}`;
                    jobProgress.append(current);
                }
                for (const account of completed) {
                    const row = document.createElement('div');
                    row.className = 'mt-2 flex flex-wrap items-center justify-between gap-3';
                    const label = document.createElement('span');
                    label.textContent = `${account.username}: ${account.state === 'staged' ? 'backup staged' : account.state}`;
                    row.append(label);
                    if (account.state === 'staged' && account.destination_backup_id) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'shrink-0 rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700';
                        button.dataset.migrationRestoreUrl = `{{ route('admin.backup-restore.index', absolute: false) }}?account=${encodeURIComponent(account.destination_account_id)}&type=manual&backup=${encodeURIComponent(account.destination_backup_id)}`;
                        button.textContent = 'Review restore';
                        row.append(button);
                    }
                    jobProgress.append(row);
                }
                if (data.state === 'complete' || data.state === 'failed') {
                    progressTitle.textContent = data.state === 'complete' ? 'Migration backups are ready' : 'Migration stopped';
                    progressTitle.className = data.state === 'complete' ? 'text-lg font-semibold text-emerald-800' : 'text-lg font-semibold text-red-800';
                    progressDescription.textContent = data.state === 'complete'
                        ? 'Review each staged backup before applying it to the destination account.'
                        : 'Review the error below, correct the source issue, and then retry.';
                    startStatus.textContent = data.state === 'complete' ? 'Migration backups are ready for restore review.' : 'Migration stopped. Review the red status above.';
                    startStatus.className = data.state === 'complete'
                        ? 'text-sm font-medium text-emerald-700'
                        : 'rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm font-medium text-red-800';
                    return data.state;
                }
                await new Promise((resolve) => window.setTimeout(resolve, 5000));
            }
        }

    </script>
@endpush
