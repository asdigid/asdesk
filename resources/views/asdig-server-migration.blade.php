@extends('admin-layout')

@section('title', 'ASDesk Migration')

@section('content')
    <div class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-2xl font-semibold">ASDesk Migration</h1>
            <p class="text-sm text-slate-600">Move hosting accounts from a source server to this server.</p>
        </header>

        <p data-migration-current-step role="status" class="text-sm font-medium text-slate-600">{{ $migrationFullyCompleted ? 'Migration complete' : 'Step 1 of 4 · Connect source' }}</p>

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
                    <div class="mt-4 grid items-stretch gap-4 min-[1728px]:grid-cols-2">
                        <section id="migration-connection-panel" class="min-w-0 rounded-xl border border-slate-200 bg-white p-4">
                            <section class="mb-5 border-b border-slate-200 pb-4" aria-labelledby="migration-saved-connections-title">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h2 id="migration-saved-connections-title" class="text-base font-semibold">Saved connections</h2>
                                    <span class="text-xs text-slate-500">Select a source to view history or reuse its settings.</span>
                                </div>
                                <div class="mt-3 overflow-x-auto rounded-lg border border-slate-200">
                                    <table class="w-full min-w-[520px] text-left text-sm">
                                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600">
                                            <tr><th class="p-3">Source</th><th class="p-3">Last connected</th><th class="p-3">Actions</th></tr>
                                        </thead>
                                        <tbody id="migration-saved-connections" data-delete-url-template="{{ route('admin.asdig-server-migration.connections.destroy', ['connection' => '__CONNECTION__'], absolute: false) }}">
                                            @forelse ($savedConnections as $savedConnection)
                                                <tr data-saved-connection-row data-connection-id="{{ $savedConnection->id }}" class="border-t border-slate-100 {{ (int) $selectedConnection?->id === (int) $savedConnection->id ? 'bg-blue-50' : '' }}">
                                                    <td class="p-3">
                                                        <p class="font-medium">{{ $savedConnection->display_name }}</p>
                                                        <p class="mt-1 text-xs text-slate-500">{{ $savedConnection->host }} · SSH {{ $savedConnection->port }} · {{ $savedConnection->auth_method === 'key' ? 'Public key' : 'Password' }}</p>
                                                    </td>
                                                    <td class="p-3 text-xs text-slate-600">{{ $savedConnection->last_connected_at?->format('Y-m-d H:i') ?? '—' }}</td>
                                                    <td class="p-3">
                                                        <div class="flex flex-wrap gap-3 text-xs font-semibold">
                                                            <button type="button" data-use-connection data-host="{{ $savedConnection->host }}" data-port="{{ $savedConnection->port }}" data-username="{{ $savedConnection->username }}" data-auth-method="{{ $savedConnection->auth_method }}" data-identity="{{ $savedConnection->identity }}" data-fingerprint="{{ $savedConnection->fingerprint }}" class="text-blue-700 underline underline-offset-2">Use</button>
                                                            <button type="button" data-view-connection-history="{{ $savedConnection->id }}" class="text-blue-700 underline underline-offset-2">History</button>
                                                            <button type="button" data-delete-connection="{{ $savedConnection->id }}" class="text-red-700 underline underline-offset-2">Delete</button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr id="migration-saved-connections-empty"><td colspan="3" class="p-4 text-sm text-slate-500">No saved connections yet. A verified connection will appear here.</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                            <h2 class="text-base font-semibold">New source connection</h2>
                            <p class="mt-1 text-xs text-slate-500">Passwords are entered when connecting and are never saved.</p>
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
                                <label class="flex items-center gap-2"><input type="radio" name="auth_method" value="key" @checked(($selectedConnection?->auth_method ?? 'key') === 'key') data-ssh-auth>Public key</label>
                                <label class="flex items-center gap-2"><input type="radio" name="auth_method" value="password" @checked(($selectedConnection?->auth_method ?? null) === 'password') data-ssh-auth>Password</label>
                            </div>
                        </fieldset>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="block text-sm">Source host
                                <input name="host" type="text" required maxlength="253" value="{{ $selectedConnection?->host }}" placeholder="source.example.com" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label class="block text-sm">SSH port
                                <input name="port" type="number" min="1" max="65535" value="{{ $selectedConnection?->port ?? 22 }}" required class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label class="block text-sm">SSH user
                                <input name="username" type="text" value="{{ $selectedConnection?->username ?? 'root' }}" required maxlength="32" pattern="[a-z_][a-z0-9_-]{0,31}" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                            <label data-ssh-auth-panel="key" class="block text-sm">SSH private key filename
                                <input name="identity" type="text" value="{{ $selectedConnection?->identity }}" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{0,63}" placeholder="source-migration" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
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
                                <input name="fingerprint" type="text" value="{{ $selectedConnection?->fingerprint }}" required maxlength="50" pattern="SHA256:[A-Za-z0-9+/]{43}" placeholder="SHA256:..." class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-mono">
                                <span class="mt-2 block text-xs leading-5 text-slate-500">Verify the fingerprint on the source server with <code>ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code>. Public keys must already be authorized for the selected user. A password is requested again when migration starts, held in a private temporary file while the job runs, then removed.</span>
                            </label>
                        </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <button id="migration-ssh-connect" type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Connect and fetch accounts</button>
                                <span id="migration-ssh-status" role="status" class="text-sm text-slate-600"></span>
                            </div>
                        </form>
                    </section>
                        </section>
                        <dialog id="migration-delete-connection-dialog" aria-labelledby="migration-delete-connection-title" aria-describedby="migration-delete-connection-description" class="m-auto w-[min(94vw,60rem)] rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50">
                            <div class="p-5 sm:p-6">
                                <h2 id="migration-delete-connection-title" class="text-lg font-semibold">Delete saved connection?</h2>
                                <p id="migration-delete-connection-description" class="mt-2 text-sm text-slate-600">This removes the saved connection details. Its migration history will be kept.</p>
                                <p id="migration-delete-connection-error" role="alert" hidden class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700"></p>
                                <div class="mt-6 flex justify-end gap-3">
                                    <button id="migration-delete-connection-cancel" type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
                                    <button id="migration-delete-connection-confirm" type="button" class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800">Delete connection</button>
                                </div>
                            </div>
                        </dialog>
                        <details id="migration-history-panel" class="min-w-0 rounded-xl border border-slate-200 bg-white p-4 min-[1728px]:flex min-[1728px]:h-full min-[1728px]:min-h-0 min-[1728px]:flex-col min-[1728px]:overflow-hidden">
                            <summary tabindex="-1" class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600 min-[1728px]:shrink-0">
                                <span>Migration history</span>
                                <span class="flex items-center gap-3 text-xs font-normal text-slate-500">
                                    <span id="migration-history-source">{{ $selectedConnection?->display_name ?? 'Select or connect to a source to see its history.' }}</span>
                                    <span id="migration-history-status" role="status"></span>
                                </span>
                            </summary>
                            <div id="migration-history-content" class="mt-4 border-t border-slate-200 pt-4 min-[1728px]:block min-[1728px]:min-h-0 min-[1728px]:flex-1 min-[1728px]:overflow-hidden">
                                <div id="migration-history-controls" class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                                    <label class="flex-1 text-xs font-medium text-slate-600" for="migration-history-search">
                                        Filter runs
                                        <input id="migration-history-search" name="migration_run_search" type="search" autocomplete="off" autocapitalize="off" spellcheck="false" readonly placeholder="Search run, account, phase, or message" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal text-slate-900 placeholder:text-slate-400 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                                    </label>
                                    <div class="flex flex-wrap gap-3">
                                        <label class="text-xs font-medium text-slate-600" for="migration-history-state">
                                            Status
                                            <select id="migration-history-state" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                                                <option value="">All statuses</option>
                                                <option value="queued">Queued</option>
                                                <option value="running">Running</option>
                                                <option value="complete">Complete</option>
                                                <option value="failed">Failed</option>
                                            </select>
                                        </label>
                                        <label class="text-xs font-medium text-slate-600" for="migration-history-per-page">
                                            Entries per page
                                            <select id="migration-history-per-page" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                                                <option value="10">10</option>
                                                <option value="20">20</option>
                                                <option value="50">50</option>
                                                <option value="100">100</option>
                                            </select>
                                        </label>
                                    </div>
                                </div>
                                <div id="migration-history-table-scroll" class="mt-3 max-h-[26rem] overflow-auto rounded-lg border border-slate-200 min-[1728px]:min-h-0 min-[1728px]:flex-1 min-[1728px]:max-h-none">
                                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                                        <thead class="sticky top-0 z-10 bg-slate-50 text-xs uppercase tracking-wide text-slate-600">
                                            <tr>
                                                <th scope="col" class="px-3 py-2">Started</th>
                                                <th scope="col" class="px-3 py-2">Status / phase</th>
                                                <th scope="col" class="px-3 py-2">Accounts</th>
                                                <th scope="col" class="px-3 py-2">Staged</th>
                                                <th scope="col" class="px-3 py-2">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="migration-history-list" data-history-base="{{ route('admin.asdig-server-migration.index', absolute: false) }}" class="divide-y divide-slate-100 bg-white">
                                            <tr><td colspan="5" class="px-3 py-4 text-sm text-slate-500">{{ $selectedConnection ? 'Loading migration history…' : 'Choose a saved source or connect to a new server.' }}</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div id="migration-history-pagination" class="flex flex-wrap items-center justify-between gap-3 pt-3 text-sm">
                                    <p id="migration-history-page-status" class="text-slate-600" role="status">No runs loaded.</p>
                                    <div class="flex gap-2">
                                        <button id="migration-history-previous" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50" disabled>Previous</button>
                                        <button id="migration-history-next" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50" disabled>Next</button>
                                    </div>
                                </div>
                            </div>
                        </details>
                    </div>
                </div>
            </details>

            <details data-migration-step data-step-number="2" data-step-enabled="false" data-step-lock-hint="Connect and fetch source accounts first." data-step-label="Select and preflight accounts" class="rounded-xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">2</span>Select and preflight accounts
                    <span class="ml-2 text-xs font-normal text-slate-500">Load the source inventory, choose accounts, and check destination readiness.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p class="text-sm text-slate-600">Load active, SSL-pending, and suspended accounts with their domains, status, and package. Data size will be measured during preflight.</p>
                    <p id="migration-inventory-status" role="status" class="mt-3 text-xs text-slate-500">Connect over SSH to fetch source accounts.</p>
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-slate-600">Select eligible accounts individually or select all after reviewing the inventory.</p>
                        <button id="migration-select-all" type="button" disabled class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-500 disabled:cursor-not-allowed">Select all fetched</button>
                    </div>
                    <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                        <table class="w-full min-w-[720px] text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600">
                                <tr>
                                    <th class="w-12 p-3"><span class="sr-only">Select account</span><input id="migration-select-all-checkbox" type="checkbox" disabled aria-label="Select all fetched accounts"></th>
                                    <th class="p-3">Account / domain</th><th class="p-3">Status</th><th class="p-3">Source package</th><th class="p-3">Estimated size</th><th class="p-3">Migration state</th><th class="p-3">Eligibility</th>
                                </tr>
                            </thead>
                            <tbody id="migration-inventory-rows"><tr><td colspan="7" class="p-8 text-center">
                                <p class="font-medium text-slate-700">No source inventory loaded</p>
                                <p class="mt-1 text-xs text-slate-500">Fetch accounts to see eligibility and migration warnings.</p>
                            </td></tr></tbody>
                        </table>
                    </div>
                    <p id="migration-selection-count" class="mt-3 text-xs text-slate-500">0 accounts selected · Run preflight below to check migration state and destination readiness.</p>
                </div>

                <section id="migration-preflight-panel" aria-labelledby="migration-preflight-title" class="mt-5 border-t border-slate-200 pt-5">
                    <h3 id="migration-preflight-title" class="text-sm font-semibold text-slate-800">Preflight checks</h3>
                    <p class="mb-4 mt-1 text-sm text-slate-600">Check destination readiness for the selected accounts before migration.</p>
                    <p id="migration-preflight-message" role="status" class="mb-4 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900">Run checks against the selected source accounts. Checks that need data not yet fetched will be marked as not checked.</p>
                    <ul id="migration-preflight-checks" class="grid gap-2 text-sm text-slate-700 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach (['Destination account conflicts', 'Disk and account capacity', 'Package and quota mapping', 'PHP and service compatibility', 'Database and mail readiness', 'Transfer and checksum readiness'] as $check)
                            <li class="rounded-lg bg-slate-50 px-3 py-2"><span class="mr-2 text-slate-400" aria-hidden="true">○</span>{{ $check }}<span class="mt-1 block text-xs text-slate-500">Not run</span></li>
                        @endforeach
                    </ul>
                    <div id="migration-preflight-results" hidden class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                        <table class="w-full min-w-[640px] text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600"><tr><th class="p-3">Account / domain</th><th class="p-3">Migration state</th><th class="p-3">Source package</th><th class="p-3">Destination conflict</th><th class="p-3">Package mapping</th></tr></thead>
                            <tbody id="migration-preflight-account-rows"></tbody>
                        </table>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <button id="migration-run-preflight" type="button" disabled data-endpoint="{{ route('admin.asdig-server-migration.preflight-accounts', absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Run preflight</button>
                        <span id="migration-preflight-status" role="status" class="text-sm text-slate-600"></span>
                    </div>
                </section>
            </details>

            <details data-migration-step data-step-number="3" data-step-enabled="false" data-step-lock-hint="Run preflight with no destination conflicts first." data-step-label="Review and migrate" class="rounded-xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">3</span>Review and migrate
                    <span class="ml-2 text-xs font-normal text-slate-500">Confirm the plan and track migration jobs.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p class="mb-3 text-sm text-slate-600">Choose the destination package for each source account. Exact package-name matches are preselected; `Unassigned` accounts need an explicit choice.</p>
                    <div id="migration-package-mapping-empty" class="rounded-lg bg-slate-50 p-3 text-sm text-slate-600">Run preflight to review package choices.</div>
                    <div id="migration-package-mapping-panel" hidden>
                        <div id="migration-package-apply-all" hidden class="mb-3 flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                            <label class="min-w-56 flex-1 text-sm font-medium text-slate-700" for="migration-package-apply-all-select">
                                Select a package to apply it to all selected accounts
                                <select id="migration-package-apply-all-select" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal">
                                    <option value="">Choose a package</option>
                                    @foreach ($migrationPackages as $package)
                                        <option value="{{ $package->id }}">{{ $package->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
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
                        <span>Create a fresh full backup for each selected source account and stage it on this server. Then choose what to copy to this server for each account.</span>
                    </label>
                    <label id="migration-start-password-panel" hidden class="mt-3 block max-w-xl text-sm text-slate-700">Source SSH password
                        <span class="relative mt-1 block">
                            <input id="migration-start-password" type="password" disabled autocomplete="current-password" maxlength="256" class="block w-full rounded-lg border border-slate-300 bg-white py-2 pl-3 pr-11 text-sm">
                            <button id="migration-start-toggle-password" type="button" aria-label="Show password" aria-pressed="false" class="absolute inset-y-0 right-0 inline-flex items-center px-3 text-slate-500 hover:text-slate-800 focus-visible:outline-2 focus-visible:outline-blue-600">
                                <svg data-start-password-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
                                <svg data-start-password-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="hidden h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="m3 3 18 18M10.6 6.2A10 10 0 0 1 12 6c6.1 0 9.5 6 9.5 6a16 16 0 0 1-3.1 3.6M6.2 6.2C3.8 7.8 2.5 12 2.5 12s3.4 6 9.5 6c1.3 0 2.5-.3 3.5-.8"/><path stroke-linecap="round" stroke-linejoin="round" d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                            </button>
                        </span>
                        <span class="mt-1 block text-xs text-slate-500">Enter it again to authorize the fresh backups. It is removed when the migration job finishes.</span>
                    </label>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <button id="migration-start" type="button" disabled data-endpoint="{{ route('admin.asdig-server-migration.start', absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Start migration</button>
                        <span id="migration-start-status" role="status" class="text-sm text-slate-600"></span>
                    </div>
                    <p id="migration-start-hint" class="mt-2 text-sm text-slate-600" aria-live="polite"></p>
                    <button id="migration-progress-open" type="button" hidden class="text-sm font-semibold text-blue-700 underline underline-offset-2">View migration progress</button>
                <dialog id="migration-progress-dialog" aria-labelledby="migration-progress-title" aria-describedby="migration-progress-description" class="m-auto w-[min(94vw,60rem)] max-h-[90dvh] overflow-y-auto rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50">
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
                            <button id="migration-progress-continue" type="button" hidden class="mt-4 rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Continue to Step 4</button>
                        </div>
                    </dialog>
                    <p class="mt-3 text-xs text-slate-500">Each completed backup is checksum-verified and staged. Continue in Step 4 to choose what to copy to this server.</p>
                </div>
            </details>

            <details id="migration-step-5" data-migration-step data-step-number="4" data-step-enabled="{{ $completableMigrationImports->isNotEmpty() ? 'true' : 'false' }}" data-step-lock-hint="Stage at least one backup first." data-step-label="Complete migration" data-migration-account-total="{{ $completableMigrationImports->count() }}" class="rounded-xl border border-slate-200 bg-white p-5" @if ($completableMigrationImports->isNotEmpty() && ! $migrationFullyCompleted) open @endif>
                <summary class="cursor-pointer list-none text-base font-semibold focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600">
                    <span class="mr-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-slate-100 text-sm text-slate-600">4</span>Complete migration
                    <span class="ml-2 text-xs font-normal text-slate-500">Choose what to copy from each verified backup to this server.</span>
                </summary>
                <div class="mt-4 border-t border-slate-200 pt-4">
                    <p class="mb-3 text-sm leading-6 text-slate-600">Each verified account backup is listed here. Choose <strong>Complete migration</strong> to inspect its contents and copy selected website files, databases, mail, and account resources to this server.</p>
                    <p class="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm leading-6 text-amber-800">Copying website files can replace current live files. Database and mailbox selections can replace or add destination data. Review each account before applying; public DNS changes are handled separately.</p>
                    @if ($completableMigrationImports->isNotEmpty() && ! $migrationFullyCompleted)
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-blue-200 bg-blue-50 p-3">
                            <p class="text-sm text-blue-900">Copy every available option for each remaining account, in order, with one bulk confirmation.</p>
                            <button id="migration-bulk-start" type="button" class="rounded-lg border border-blue-300 bg-white px-3 py-2 text-sm font-semibold text-blue-800 hover:bg-blue-100">Bulk migrate remaining accounts</button>
                        </div>
                    @endif
                    @php($availableStagedImports = $restoreImports)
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
                                            <td class="p-3">#{{ $stagedImport->id }} · Ready to complete</td>
                                            <td class="p-3">
                                                @if ($destinationAccount && filled(data_get($stagedImport->payload, 'asdig_migration.completed_at')))
                                                    <span data-migration-account-completed data-account-name="{{ $stagedImport->account_username }}" class="inline-flex cursor-default rounded-lg bg-emerald-100 px-3 py-2 font-semibold text-emerald-800">Migration completed</span>
                                                @elseif ($destinationAccount)
                                                    <button type="button" data-migration-complete data-review-url="{{ route('admin.backup-restore.review', ['backup' => $stagedImport->id], absolute: false) }}" data-report-url="{{ route('admin.backup-restore.index', ['migration' => 1], absolute: false) }}" data-complete-url="{{ route('admin.asdig-server-migration.backups.complete-account', ['backup' => $stagedImport->id], absolute: false) }}" data-job="{{ $job }}" data-account-name="{{ $stagedImport->account_username }}" data-backup-id="{{ $stagedImport->id }}" data-csrf="{{ csrf_token() }}" class="inline-flex rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white hover:bg-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Complete migration</button>
                                                @else
                                                    <span class="text-amber-800">Destination account unavailable</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    <p class="mt-3 text-xs text-slate-500">Complete each account here. The staged backup is checked, then you choose which parts to copy to this server.</p>
                    @endif
                </div>
                <dialog id="migration-complete-dialog" aria-labelledby="migration-complete-title" class="m-auto w-[min(94vw,60rem)] max-h-[90dvh] overflow-hidden rounded-xl border border-slate-200 bg-white p-0 text-slate-800 shadow-2xl backdrop:bg-slate-900/50">
                    <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-5">
                        <div>
                            <h2 id="migration-complete-title" class="text-lg font-semibold">Complete migration</h2>
                            <p id="migration-complete-account" class="mt-1 text-sm text-slate-600"></p>
                        </div>
                        <button type="button" id="migration-complete-close" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button>
                    </div>
                    <p id="migration-complete-status" role="status" aria-live="polite" class="border-b border-slate-200 bg-slate-50 px-6 py-4 text-sm text-slate-600">Review the destination and staged backup before continuing.</p>
                    <div id="migration-complete-content" class="max-h-[70dvh] overflow-y-auto px-6 pb-6 pt-5">
                        <div class="space-y-5">
                            <p class="text-sm leading-6 text-slate-600">The backup will be checked and its contents shown here. You can then select what to copy to this server.</p>
                        <button type="button" id="migration-complete-review" class="mt-4 rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Check backup and continue</button>
                        </div>
                    </div>
                </dialog>
                <dialog id="migration-clear-result-dialog" aria-labelledby="migration-clear-result-title" class="m-auto w-[min(94vw,36rem)] rounded-xl border border-slate-200 bg-white p-0 text-slate-800 shadow-2xl backdrop:bg-slate-900/50">
                    <div class="border-b border-slate-200 px-6 py-5">
                        <h2 id="migration-clear-result-title" class="text-lg font-semibold">Run another migration?</h2>
                    </div>
                    <div class="px-6 py-5">
                        <p class="text-sm leading-6 text-slate-600">This clears the completed result from the current view. Your migration history and staged backups will be kept.</p>
                    </div>
                    <div class="flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                        <button type="button" id="migration-clear-result-cancel" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
                        <button type="button" id="migration-clear-result-confirm" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Clear result and run another migration</button>
                    </div>
                </dialog>
                <dialog id="migration-select-all-dialog" aria-labelledby="migration-select-all-title" style="width: min(28rem, calc(100vw - 2rem)); max-width: calc(100vw - 2rem);" class="m-auto rounded-xl border border-slate-200 bg-white p-0 text-slate-800 shadow-2xl backdrop:bg-slate-900/50">
                    <div class="border-b border-slate-200 px-6 py-5">
                        <h2 id="migration-select-all-title" class="text-lg font-semibold">Select all copy options?</h2>
                    </div>
                    <div class="px-6 py-5">
                        <p class="text-sm leading-6 text-slate-600">This selects every available website, domain, database, mailbox, access, and DNS option, plus replacing differing passwords and mail routing for this account. You will still review and confirm each copy step before it runs.</p>
                    </div>
                    <div class="flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                        <button type="button" id="migration-select-all-cancel" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
                        <button type="button" id="migration-select-all-confirm" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Select all copy options</button>
                    </div>
                </dialog>
                <dialog id="migration-bulk-dialog" aria-labelledby="migration-bulk-title" style="width: min(34rem, calc(100vw - 2rem)); max-width: calc(100vw - 2rem);" class="m-auto rounded-xl border border-slate-200 bg-white p-0 text-slate-800 shadow-2xl backdrop:bg-slate-900/50">
                    <div class="border-b border-slate-200 px-6 py-5">
                        <h2 id="migration-bulk-title" class="text-lg font-semibold">Bulk migrate remaining accounts?</h2>
                    </div>
                    <div class="space-y-3 px-6 py-5 text-sm leading-6 text-slate-600">
                        <p>This runs every available copy option for each remaining account and domain in sequence. The run continues automatically after each successful operation.</p>
                        <p class="text-amber-800">Website files may replace current files. Databases and mail may be copied, and reviewed passwords or mail routing may be replaced. Custom TXT records may be copied; public A, MX, CNAME, nameserver, and HTTPS settings are not changed.</p>
                        <p>If a step fails or needs attention, the bulk run stops so you can review the result before continuing.</p>
                    </div>
                    <div class="flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                        <button type="button" id="migration-bulk-cancel" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
                        <button type="button" id="migration-bulk-confirm" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Start bulk migration</button>
                    </div>
                </dialog>
            </details>
        </div>

        <section id="migration-results" @unless ($migrationFullyCompleted) hidden @endunless aria-labelledby="migration-results-title" class="space-y-3">
            <h2 id="migration-results-title" class="text-lg font-semibold">Completed migration accounts</h2>
            <div id="migration-account-result-cards" class="space-y-3">
                @if ($migrationFullyCompleted)
                    @foreach ($completedMigrationImports as $completedMigrationImport)
                        <article class="rounded-xl border border-emerald-200 bg-white p-4">
                            <h3 class="font-semibold text-emerald-800">{{ $completedMigrationImport->account_username }} · Complete</h3>
                            <p class="mt-1 text-sm text-slate-600">The selected account content was copied successfully.</p>
                        </article>
                    @endforeach
                @endif
            </div>
            <section id="migration-final-result" @unless ($migrationFullyCompleted) hidden @endunless aria-live="polite" class="rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-emerald-900">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 id="migration-final-result-title" class="text-lg font-semibold">Migration complete</h2>
                        <p id="migration-final-result-message" class="mt-1 text-sm leading-6 text-emerald-800">{{ $completedMigrationImports->count() }} of {{ $completableMigrationImports->count() }} accounts and their selected domains were copied successfully.</p>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <button id="migration-final-result-review" type="button" class="shrink-0 rounded-lg border border-emerald-300 bg-white px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">Review migration</button>
                        <button id="migration-final-result-action" type="button" data-result-action="another" class="shrink-0 rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Run another migration</button>
                    </div>
                </div>
            </section>
        </section>


    </div>
@endsection

@push('scripts')
    <script src="{{ asset('asdesk-migration-completion.js') }}?v={{ hash_file('sha256', public_path('asdesk-migration-completion.js')) }}" defer></script>
    <script>
        const clearMigrationMenuSearch = () => {
            document.querySelectorAll('[data-menu-search]').forEach((menuSearch) => {
                menuSearch.value = '';
                menuSearch.dispatchEvent(new Event('input', { bubbles: true }));
            });
        };

        clearMigrationMenuSearch();
        window.addEventListener('pageshow', clearMigrationMenuSearch);
        document.addEventListener('click', (event) => {
            if (event.target.closest('[data-use-connection]')) {
                clearMigrationMenuSearch();
            }
        }, true);

        const migrationSteps = Array.from(document.querySelectorAll('[data-migration-step]'));
        const setMigrationStepEnabled = (step, enabled) => {
            step.dataset.stepEnabled = String(enabled);
            const summary = step.querySelector('summary');
            summary.setAttribute('aria-disabled', String(!enabled));
            summary.title = enabled ? '' : (step.dataset.stepLockHint || 'Complete the previous step first.');
            summary.classList.toggle('cursor-not-allowed', !enabled);
            summary.classList.toggle('opacity-50', !enabled);
        };

        const activateMigrationStep = (activeStep) => {
            migrationSteps.forEach((otherStep) => {
                if (otherStep !== activeStep) {
                    otherStep.open = false;
                    otherStep.classList.remove('border-blue-300');
                    otherStep.classList.add('border-slate-200');
                }
            });

            activeStep.classList.remove('border-slate-200');
            activeStep.classList.add('border-blue-300');
            document.querySelector('[data-migration-current-step]').textContent = `Step ${activeStep.dataset.stepNumber} of 4 · ${activeStep.dataset.stepLabel}`;
        };

        migrationSteps.forEach((step) => {
            const summary = step.querySelector('summary');
            const enabled = step.dataset.stepNumber === '1' || step.dataset.stepEnabled === 'true';
            setMigrationStepEnabled(step, enabled);
            summary.addEventListener('click', (event) => {
                if (step.dataset.stepEnabled !== 'true') {
                    event.preventDefault();
                }
            });
            step.addEventListener('toggle', () => {
                if (!step.open) {
                    return;
                }

                activateMigrationStep(step);
            });
        });

        const initiallyOpenStep = [...migrationSteps].reverse().find((step) => step.open);
        if (initiallyOpenStep) {
            activateMigrationStep(initiallyOpenStep);
        }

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
        const savedConnectionTable = document.querySelector('#migration-saved-connections');
        const deleteConnectionDialog = document.querySelector('#migration-delete-connection-dialog');
        const deleteConnectionCancelButton = document.querySelector('#migration-delete-connection-cancel');
        const deleteConnectionConfirmButton = document.querySelector('#migration-delete-connection-confirm');
        const deleteConnectionError = document.querySelector('#migration-delete-connection-error');
        const historyList = document.querySelector('#migration-history-list');
        const historySource = document.querySelector('#migration-history-source');
        const historyStatus = document.querySelector('#migration-history-status');
        const historySearch = document.querySelector('#migration-history-search');
        const historyState = document.querySelector('#migration-history-state');
        const historyPerPage = document.querySelector('#migration-history-per-page');
        const historyPageStatus = document.querySelector('#migration-history-page-status');
        const historyPreviousButton = document.querySelector('#migration-history-previous');
        const historyNextButton = document.querySelector('#migration-history-next');
        const historyPanel = document.querySelector('#migration-history-panel');
        const historyPanelContent = document.querySelector('#migration-history-content');
        const historyPanelSummary = historyPanel.querySelector('summary');
        const historyControls = document.querySelector('#migration-history-controls');
        const historyTableScroll = document.querySelector('#migration-history-table-scroll');
        const historyPagination = document.querySelector('#migration-history-pagination');
        const connectionPanel = document.querySelector('#migration-connection-panel');
        let currentHistoryConnectionId = @js($selectedConnection?->id);
        let historyPage = 1;
        let historyRequestNumber = 0;
        let historySearchTimer = null;

        const historySideBySideQuery = window.matchMedia('(min-width: 1728px)');
        historyPanel.open = true;
        const syncHistoryPanelHeight = () => {
            if (historySideBySideQuery.matches && historyPanel.open) {
                historyPanel.style.height = `${connectionPanel.getBoundingClientRect().height}px`;
                historyPanel.style.display = 'flex';
                historyPanel.style.flexDirection = 'column';
                historyPanel.style.overflow = 'hidden';
                historyPanelContent.style.position = 'relative';
                historyPanelContent.style.display = 'block';
                const historyPanelStyles = window.getComputedStyle(historyPanel);
                const historyPanelContentStyles = window.getComputedStyle(historyPanelContent);
                const historyPanelVerticalPadding = Number.parseFloat(historyPanelStyles.paddingTop)
                    + Number.parseFloat(historyPanelStyles.paddingBottom);
                const historyPanelContentMarginTop = Number.parseFloat(historyPanelContentStyles.marginTop) || 0;
                const historyPanelContentHeight = historyPanel.clientHeight
                    - historyPanelVerticalPadding
                    - historyPanelSummary.getBoundingClientRect().height
                    - historyPanelContentMarginTop;
                historyPanelContent.style.flex = '0 0 auto';
                historyPanelContent.style.height = `${Math.max(0, historyPanelContentHeight)}px`;
                historyPanelContent.style.minHeight = '0';
                historyPanelContent.style.overflow = 'hidden';
                historyTableScroll.style.position = 'absolute';
                const contentPaddingTop = Number.parseFloat(window.getComputedStyle(historyPanelContent).paddingTop) || 0;
                historyTableScroll.style.top = `${contentPaddingTop + historyControls.getBoundingClientRect().height + 12}px`;
                historyTableScroll.style.right = '0';
                historyTableScroll.style.bottom = `${historyPagination.getBoundingClientRect().height + 12}px`;
                historyTableScroll.style.left = '0';
                historyTableScroll.style.minHeight = '0';
                historyTableScroll.style.overflow = 'auto';
                historyPagination.style.position = 'absolute';
                historyPagination.style.right = '0';
                historyPagination.style.bottom = '0';
                historyPagination.style.left = '0';
                return;
            }

            historyPanel.style.removeProperty('height');
            historyPanel.style.removeProperty('display');
            historyPanel.style.removeProperty('flex-direction');
            historyPanel.style.removeProperty('overflow');
            historyPanelContent.style.removeProperty('position');
            historyPanelContent.style.removeProperty('display');
            historyPanelContent.style.removeProperty('flex');
            historyPanelContent.style.removeProperty('height');
            historyPanelContent.style.removeProperty('min-height');
            historyPanelContent.style.removeProperty('overflow');
            historyTableScroll.style.removeProperty('position');
            historyTableScroll.style.removeProperty('top');
            historyTableScroll.style.removeProperty('right');
            historyTableScroll.style.removeProperty('bottom');
            historyTableScroll.style.removeProperty('left');
            historyTableScroll.style.removeProperty('min-height');
            historyTableScroll.style.removeProperty('overflow');
            historyPagination.style.removeProperty('position');
            historyPagination.style.removeProperty('right');
            historyPagination.style.removeProperty('bottom');
            historyPagination.style.removeProperty('left');
        };

        historyPanel.addEventListener('toggle', syncHistoryPanelHeight);
        historySideBySideQuery.addEventListener('change', () => {
            syncHistoryPanelHeight();
        });
        const historyLayoutObserver = new ResizeObserver(syncHistoryPanelHeight);
        historyLayoutObserver.observe(connectionPanel);
        historyLayoutObserver.observe(historyPanelSummary);
        historyLayoutObserver.observe(historyControls);
        historyLayoutObserver.observe(historyPagination);
        syncHistoryPanelHeight();
        const focusMigrationHistory = () => {
            historyPanel.open = true;
            historyPanel.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
            const latestRun = historyList.querySelector('tr[data-history-run]');
            if (latestRun) {
                latestRun.classList.add('bg-emerald-50', 'ring-1', 'ring-inset', 'ring-emerald-200');
                latestRun.focus({ preventScroll: true });
                latestRun.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
                return;
            }

            historyPanelSummary.focus({ preventScroll: true });
        };
        const inventoryStatus = document.querySelector('#migration-inventory-status');
        const inventoryRows = document.querySelector('#migration-inventory-rows');
        const selectionCount = document.querySelector('#migration-selection-count');
        const selectAllButton = document.querySelector('#migration-select-all');
        const selectAllCheckbox = document.querySelector('#migration-select-all-checkbox');
        const runPreflightButton = document.querySelector('#migration-run-preflight');
        const preflightStatus = document.querySelector('#migration-preflight-status');
        const preflightMessage = document.querySelector('#migration-preflight-message');
        const preflightChecks = document.querySelector('#migration-preflight-checks');
        const preflightResults = document.querySelector('#migration-preflight-results');
        const preflightAccountRows = document.querySelector('#migration-preflight-account-rows');
        let pendingConnectionDeleteButton = null;
        const packageMappingPanel = document.querySelector('#migration-package-mapping-panel');
        const packageMappingEmpty = document.querySelector('#migration-package-mapping-empty');
        const packageMappingRows = document.querySelector('#migration-package-mapping-rows');
        const packageApplyAllPanel = document.querySelector('#migration-package-apply-all');
        const packageApplyAllSelect = document.querySelector('#migration-package-apply-all-select');
        const reviewSelectedCount = document.querySelector('#migration-review-selected-count');
        const reviewMappedCount = document.querySelector('#migration-review-mapped-count');
        const startMigrationButton = document.querySelector('#migration-start');
        const startConfirmation = document.querySelector('#migration-start-confirmation');
        const startPasswordPanel = document.querySelector('#migration-start-password-panel');
        const startPassword = document.querySelector('#migration-start-password');
        const startTogglePasswordButton = document.querySelector('#migration-start-toggle-password');
        const startStatus = document.querySelector('#migration-start-status');
        const startHint = document.querySelector('#migration-start-hint');
        const jobProgress = document.querySelector('#migration-job-progress');
        const progressDialog = document.querySelector('#migration-progress-dialog');
        const progressOpenButton = document.querySelector('#migration-progress-open');
        const progressCloseButton = document.querySelector('#migration-progress-close');
        const progressContinueButton = document.querySelector('#migration-progress-continue');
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

        const renderSourceHistory = (history) => {
            historyList.replaceChildren();
            if (!history.runs?.length) {
                const empty = document.createElement('tr');
                const cell = document.createElement('td');
                cell.colSpan = 5;
                cell.className = 'px-3 py-4 text-sm text-slate-500';
                cell.textContent = 'No migration runs match these filters.';
                empty.append(cell);
                historyList.append(empty);
            }

            for (const run of history.runs) {
                const row = document.createElement('tr');
                row.dataset.historyRun = String(run.id || '');
                row.tabIndex = -1;
                const accountCount = Number(run.account_count || 0);
                const stagedCount = Number(run.staged_count || 0);
                const partial = stagedCount > 0 && stagedCount < accountCount;
                const failed = String(run.state || '').toLowerCase() === 'failed';
                const complete = String(run.state || '').toLowerCase() === 'complete' && accountCount > 0 && stagedCount >= accountCount;
                row.className = 'align-top';
                const started = document.createElement('td');
                started.className = 'whitespace-nowrap px-3 py-3 text-slate-700';
                started.textContent = run.started_at ? new Date(run.started_at).toLocaleString() : 'Time unavailable';
                const status = document.createElement('td');
                status.className = 'px-3 py-3';
                const statusLabel = document.createElement('span');
                statusLabel.className = partial
                    ? 'font-semibold text-amber-800'
                    : failed
                        ? 'font-semibold text-red-800'
                        : complete
                            ? 'font-semibold text-emerald-800'
                            : 'font-semibold text-slate-900';
                statusLabel.textContent = partial ? 'PARTIAL' : String(run.state || 'unknown').toUpperCase();
                const phase = document.createElement('p');
                phase.className = 'mt-1 text-xs text-slate-500';
                phase.textContent = String(run.phase || 'queued').replaceAll('_', ' ');
                status.append(statusLabel, phase);
                if (run.message) {
                    const message = document.createElement('p');
                    message.className = 'mt-1 max-w-sm text-xs text-slate-500';
                    message.textContent = run.message;
                    status.append(message);
                }
                const accounts = document.createElement('td');
                accounts.className = 'px-3 py-3 text-slate-700';
                accounts.textContent = String(run.account_count || 0);
                const staged = document.createElement('td');
                staged.className = 'px-3 py-3 text-slate-700';
                staged.textContent = String(run.staged_count || 0);
                const actions = document.createElement('td');
                actions.className = 'whitespace-nowrap px-3 py-3 text-sm font-semibold';
                const view = document.createElement('a');
                view.href = run.view_url;
                view.className = 'text-blue-700 underline underline-offset-2';
                view.textContent = 'View run';
                actions.append(view);
                if (Number(run.staged_count) > 0) {
                    const review = document.createElement('a');
                    review.href = run.review_url;
                    review.className = 'ml-3 text-blue-700 underline underline-offset-2';
                    review.textContent = 'Complete';
                    actions.append(review);
                }
                row.append(started, status, accounts, staged, actions);
                historyList.append(row);
            }

            const pagination = history.pagination || {};
            const total = Number(pagination.total || 0);
            historyPageStatus.textContent = total
                ? `Showing ${pagination.from}–${pagination.to} of ${total} runs · page ${pagination.current_page} of ${pagination.last_page}`
                : 'No runs to display.';
            historyPreviousButton.disabled = Number(pagination.current_page || 1) <= 1;
            historyNextButton.disabled = Number(pagination.current_page || 1) >= Number(pagination.last_page || 1);
        };

        const loadSourceHistory = async (connectionId) => {
            const requestNumber = ++historyRequestNumber;
            if (!connectionId) {
                currentHistoryConnectionId = null;
                historySource.textContent = 'Select or connect to a source to see its history.';
                historyStatus.textContent = '';
                historyList.replaceChildren();
                const empty = document.createElement('tr');
                const cell = document.createElement('td');
                cell.colSpan = 5;
                cell.className = 'px-3 py-4 text-sm text-slate-500';
                empty.textContent = 'Choose a saved source or connect to a new server.';
                empty.replaceChildren(cell);
                cell.textContent = 'Choose a saved source or connect to a new server.';
                historyList.append(empty);
                historyPageStatus.textContent = 'No runs loaded.';
                historyPreviousButton.disabled = true;
                historyNextButton.disabled = true;
                return;
            }

            currentHistoryConnectionId = String(connectionId);
            historyStatus.textContent = 'Loading…';
            try {
                const params = new URLSearchParams({
                    q: historySearch.value.trim(),
                    state: historyState.value,
                    per_page: historyPerPage.value,
                    page: String(historyPage),
                });
                const response = await fetch(`${historyList.dataset.historyBase}/connections/${encodeURIComponent(connectionId)}/history?${params}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const result = await response.json();
                if (requestNumber !== historyRequestNumber) {
                    return;
                }
                if (!response.ok) {
                    throw new Error(result.message || 'Could not load migration history.');
                }
                historySource.textContent = result.connection.display_name;
                renderSourceHistory(result);
                historyStatus.textContent = '';
            } catch (error) {
                if (requestNumber !== historyRequestNumber) {
                    return;
                }
                historyStatus.textContent = error.message;
            }
        };

        const refreshHistoryFromFirstPage = () => {
            historyPage = 1;
            loadSourceHistory(currentHistoryConnectionId);
        };

        historySearch.addEventListener('focus', () => historySearch.removeAttribute('readonly'), { once: true });
        historySearch.addEventListener('input', () => {
            window.clearTimeout(historySearchTimer);
            historySearchTimer = window.setTimeout(refreshHistoryFromFirstPage, 250);
        });
        historyState.addEventListener('change', refreshHistoryFromFirstPage);
        historyPerPage.addEventListener('change', refreshHistoryFromFirstPage);
        historyPreviousButton.addEventListener('click', () => {
            historyPage = Math.max(1, historyPage - 1);
            loadSourceHistory(currentHistoryConnectionId);
        });
        historyNextButton.addEventListener('click', () => {
            historyPage += 1;
            loadSourceHistory(currentHistoryConnectionId);
        });

        if (currentHistoryConnectionId) {
            loadSourceHistory(currentHistoryConnectionId);
        }

        const useSavedConnection = (source) => {
            clearMigrationMenuSearch();
            connectForm.elements.host.value = source.dataset.host;
            connectForm.elements.port.value = source.dataset.port;
            connectForm.elements.username.value = source.dataset.username;
            connectForm.elements.identity.value = source.dataset.identity || '';
            connectForm.elements.fingerprint.value = source.dataset.fingerprint;
            connectForm.elements.password.value = '';
            const authMethod = connectForm.querySelector(`[data-ssh-auth][value="${source.dataset.authMethod}"]`);
            authMethod.checked = true;
            authMethod.dispatchEvent(new Event('change'));
            inventoryRows.replaceChildren();
            const reconnectRow = document.createElement('tr');
            const reconnectCell = document.createElement('td');
            reconnectCell.colSpan = 6;
            reconnectCell.className = 'p-8 text-center text-sm text-slate-600';
            reconnectCell.textContent = 'Reconnect to this source to fetch a fresh account inventory.';
            reconnectRow.append(reconnectCell);
            inventoryRows.append(reconnectRow);
            inventoryStatus.textContent = 'Reconnect to fetch accounts from the selected saved source.';
            selectAllCheckbox.checked = false;
            updateSelectionCount();
        };

        const addSavedConnectionRow = (connection) => {
            let row = savedConnectionTable.querySelector(`[data-connection-id="${CSS.escape(String(connection.id))}"]`);
            if (!row) {
                savedConnectionTable.querySelector('#migration-saved-connections-empty')?.remove();
                row = document.createElement('tr');
                row.dataset.savedConnectionRow = '';
                row.dataset.connectionId = String(connection.id);
                row.className = 'border-t border-slate-100';
                const sourceCell = document.createElement('td');
                sourceCell.className = 'p-3';
                const sourceName = document.createElement('p');
                sourceName.className = 'font-medium';
                sourceName.textContent = `${connection.username}@${connection.host}:${connection.port}`;
                const sourceMeta = document.createElement('p');
                sourceMeta.className = 'mt-1 text-xs text-slate-500';
                sourceCell.append(sourceName, sourceMeta);
                const lastConnected = document.createElement('td');
                lastConnected.className = 'p-3 text-xs text-slate-600';
                lastConnected.textContent = new Date().toLocaleString();
                const actionsCell = document.createElement('td');
                actionsCell.className = 'p-3';
                const actions = document.createElement('div');
                actions.className = 'flex flex-wrap gap-3 text-xs font-semibold';
                const use = document.createElement('button');
                use.type = 'button';
                use.dataset.useConnection = '';
                use.className = 'text-blue-700 underline underline-offset-2';
                use.textContent = 'Use';
                const history = document.createElement('button');
                history.type = 'button';
                history.dataset.viewConnectionHistory = String(connection.id);
                history.className = 'text-blue-700 underline underline-offset-2';
                history.textContent = 'History';
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.dataset.deleteConnection = String(connection.id);
                remove.className = 'text-red-700 underline underline-offset-2';
                remove.textContent = 'Delete';
                actions.append(use, history, remove);
                actionsCell.append(actions);
                row.append(sourceCell, lastConnected, actionsCell);
                savedConnectionTable.append(row);
            }

            row.querySelector('[data-use-connection]').dataset.host = connection.host;
            row.querySelector('[data-use-connection]').dataset.port = String(connection.port);
            row.querySelector('[data-use-connection]').dataset.username = connection.username;
            row.querySelector('[data-use-connection]').dataset.authMethod = connection.authMethod;
            row.querySelector('[data-use-connection]').dataset.identity = connection.identity || '';
            row.querySelector('[data-use-connection]').dataset.fingerprint = connection.fingerprint;
            const sourceMeta = row.querySelector('td:first-child p + p');
            if (sourceMeta) {
                sourceMeta.textContent = `${connection.host} · SSH ${connection.port} · ${connection.authMethod === 'key' ? 'Public key' : 'Password'}`;
            }
            row.classList.add('bg-blue-50');
            savedConnectionTable.querySelectorAll('[data-saved-connection-row]').forEach((item) => {
                if (item !== row) {
                    item.classList.remove('bg-blue-50');
                }
            });
            return row;
        };

        savedConnectionTable.addEventListener('click', async (event) => {
            const useButton = event.target.closest('[data-use-connection]');
            if (useButton) {
                useSavedConnection(useButton);
                loadSourceHistory(useButton.closest('[data-saved-connection-row]').dataset.connectionId);
                return;
            }

            const historyButton = event.target.closest('[data-view-connection-history]');
            if (historyButton) {
                savedConnectionTable.querySelectorAll('[data-saved-connection-row]').forEach((row) => row.classList.remove('bg-blue-50'));
                historyButton.closest('[data-saved-connection-row]').classList.add('bg-blue-50');
                loadSourceHistory(historyButton.dataset.viewConnectionHistory);
                return;
            }

            const deleteButton = event.target.closest('[data-delete-connection]');
            if (!deleteButton) {
                return;
            }

            pendingConnectionDeleteButton = deleteButton;
            deleteConnectionError.hidden = true;
            deleteConnectionError.textContent = '';
            deleteConnectionConfirmButton.disabled = false;
            deleteConnectionDialog.showModal();
        });

        deleteConnectionCancelButton.addEventListener('click', () => {
            deleteConnectionDialog.close();
        });

        deleteConnectionDialog.addEventListener('close', () => {
            pendingConnectionDeleteButton = null;
            deleteConnectionConfirmButton.disabled = false;
            deleteConnectionConfirmButton.textContent = 'Delete connection';
            deleteConnectionError.hidden = true;
            deleteConnectionError.textContent = '';
        });

        deleteConnectionConfirmButton.addEventListener('click', async () => {
            const deleteButton = pendingConnectionDeleteButton;
            if (!deleteButton) {
                return;
            }

            deleteConnectionConfirmButton.disabled = true;
            deleteConnectionCancelButton.disabled = true;
            deleteConnectionConfirmButton.textContent = 'Deleting…';
            try {
                const endpoint = savedConnectionTable.dataset.deleteUrlTemplate.replace('__CONNECTION__', encodeURIComponent(deleteButton.dataset.deleteConnection));
                const response = await fetch(endpoint, {
                    method: 'DELETE',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': connectForm.querySelector('input[name="_token"]').value,
                    },
                    credentials: 'same-origin',
                });
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.message || 'Could not delete this saved connection.');
                }
                const row = deleteButton.closest('[data-saved-connection-row]');
                const deletedId = row.dataset.connectionId;
                row.remove();
                if (currentHistoryConnectionId === deletedId) {
                    loadSourceHistory(null);
                }
                if (!savedConnectionTable.querySelector('[data-saved-connection-row]')) {
                    const emptyRow = document.createElement('tr');
                    emptyRow.id = 'migration-saved-connections-empty';
                    emptyRow.innerHTML = '<td colspan="3" class="p-4 text-sm text-slate-500">No saved connections yet. A verified connection will appear here.</td>';
                    savedConnectionTable.append(emptyRow);
                }
                deleteConnectionDialog.close();
            } catch (error) {
                deleteConnectionError.textContent = error.message;
                deleteConnectionError.hidden = false;
                deleteConnectionConfirmButton.disabled = false;
                deleteConnectionCancelButton.disabled = false;
                deleteConnectionConfirmButton.textContent = 'Delete connection';
            }
        });

        const updateStartPasswordVisibility = () => {
            const requiresPassword = connectForm.querySelector('[data-ssh-auth]:checked')?.value === 'password';
            startPasswordPanel.hidden = !requiresPassword;
            startPassword.disabled = !requiresPassword;
            startPassword.required = requiresPassword;
            if (!requiresPassword) {
                startPassword.type = 'password';
                startTogglePasswordButton.setAttribute('aria-label', 'Show password');
                startTogglePasswordButton.setAttribute('aria-pressed', 'false');
                document.querySelector('[data-start-password-eye="show"]').classList.remove('hidden');
                document.querySelector('[data-start-password-eye="hide"]').classList.add('hidden');
            }
            updatePackageMappingCount();
        };

        document.querySelectorAll('[data-ssh-auth]').forEach((method) => {
            method.addEventListener('change', updateStartPasswordVisibility);
        });
        updateStartPasswordVisibility();

        startTogglePasswordButton.addEventListener('click', () => {
            const isVisible = startPassword.type === 'text';
            startPassword.type = isVisible ? 'password' : 'text';
            startTogglePasswordButton.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
            startTogglePasswordButton.setAttribute('aria-pressed', String(!isVisible));
            document.querySelector('[data-start-password-eye="show"]').classList.toggle('hidden', !isVisible);
            document.querySelector('[data-start-password-eye="hide"]').classList.toggle('hidden', isVisible);
        });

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
            const selectedRows = [...inventoryRows.querySelectorAll('tr[data-migration-row]')]
                .filter((row) => row.querySelector('input[data-migration-account]')?.checked);
            const staged = selectedRows.filter((row) => row.dataset.migrationState === 'staged').length;
            selectionCount.textContent = staged > 0
                ? `${selected} of ${total} accounts selected · ${staged} already staged · ${selected - staged} not migrated yet.`
                : `${selected} of ${total} accounts selected.`;
            selectAllButton.disabled = total === 0;
            selectAllCheckbox.disabled = total === 0;
            selectAllCheckbox.checked = total > 0 && selected === total;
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
            const reviewStep = document.querySelector('[data-step-number="3"]');
            setMigrationStepEnabled(reviewStep, false);
            reviewStep.open = false;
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

                addSavedConnectionRow({
                    id: result.connection_id,
                    host: connectForm.elements.host.value,
                    port: connectForm.elements.port.value,
                    username: connectForm.elements.username.value,
                    authMethod: connectForm.querySelector('[data-ssh-auth]:checked').value,
                    identity: connectForm.elements.identity.value,
                    fingerprint: connectForm.elements.fingerprint.value,
                });
                await loadSourceHistory(result.connection_id);

                const accounts = result.accounts || [];
                inventoryRows.replaceChildren();
                if (accounts.length === 0) {
                    const row = document.createElement('tr');
                    const cell = document.createElement('td');
                    cell.colSpan = 7;
                    cell.className = 'p-8 text-center text-slate-600';
                                    cell.textContent = 'SSH connected, but no eligible ASDesk hosting accounts were found.';
                    row.append(cell);
                    inventoryRows.append(row);
                } else {
                    for (const account of accounts) {
                        const row = document.createElement('tr');
                        row.className = 'border-t border-slate-100';
                        row.dataset.migrationRow = account.username;
                        const checkboxCell = document.createElement('td');
                        checkboxCell.className = 'p-3';
                        const checkbox = document.createElement('input');
                        checkbox.type = 'checkbox';
                        checkbox.dataset.migrationAccount = account.username;
                        checkbox.setAttribute('aria-label', `Select ${account.username}`);
                        checkbox.addEventListener('change', updateSelectionCount);
                        checkboxCell.append(checkbox);
                        row.append(checkboxCell);
                        for (const value of [`${account.username} · ${account.domain}`, account.status, account.package || 'Unassigned', 'Not measured', 'Run preflight', 'Review in preflight']) {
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
                const fetchStep = document.querySelector('[data-step-number="2"]');
                setMigrationStepEnabled(fetchStep, true);
                focusMigrationHistory();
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

        runPreflightButton.addEventListener('click', async () => {
            const usernames = Array.from(inventoryRows.querySelectorAll('input[data-migration-account]:checked'))
                .map((checkbox) => checkbox.dataset.migrationAccount);
            if (usernames.length === 0) {
                return;
            }

            runPreflightButton.disabled = true;
            const reviewStep = document.querySelector('[data-step-number="3"]');
            setMigrationStepEnabled(reviewStep, false);
            reviewStep.open = false;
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
                        account.migration_state === 'staged' ? 'Already migrated · staged to complete' : 'Not migrated yet',
                        account.source_package,
                        account.destination_conflict ? `Conflict: ${account.conflict_detail}` : 'No conflict',
                        account.package_mapped ? 'Matched' : 'Needs mapping',
                    ];
                    values.forEach((value, index) => {
                        const cell = document.createElement('td');
                        cell.className = 'p-3';
                        cell.textContent = value;
                        if ((index === 3 && account.destination_conflict) || (index === 4 && !account.package_mapped)) {
                            cell.classList.add('font-medium', 'text-amber-800');
                        }
                        row.append(cell);
                    });
                    preflightAccountRows.append(row);

                    const inventoryRow = [...inventoryRows.querySelectorAll('tr[data-migration-row]')]
                        .find((candidate) => candidate.dataset.migrationRow === account.username);
                    if (inventoryRow) {
                        inventoryRow.dataset.migrationState = account.migration_state || 'not_started';
                        const stateCell = inventoryRow.children[5];
                        stateCell.textContent = account.migration_state === 'staged' ? 'Already migrated · staged to complete' : 'Not migrated yet';
                        stateCell.className = account.migration_state === 'staged' ? 'p-3 font-medium text-emerald-700' : 'p-3 text-slate-600';
                    }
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
                packageApplyAllPanel.hidden = result.accounts.length < 2;
                packageApplyAllSelect.value = '';
                reviewSelectedCount.textContent = String(result.accounts.length);
                updatePackageMappingCount();

                preflightResults.hidden = false;
                const selectedInventoryRows = [...inventoryRows.querySelectorAll('tr[data-migration-row]')]
                    .filter((row) => row.querySelector('input[data-migration-account]')?.checked);
                const stagedSelectionCount = selectedInventoryRows.filter((row) => row.dataset.migrationState === 'staged').length;
                selectionCount.textContent = stagedSelectionCount > 0
                    ? `${selectedInventoryRows.length} of ${inventoryRows.querySelectorAll('input[data-migration-account]').length} accounts selected · ${stagedSelectionCount} already staged · ${selectedInventoryRows.length - stagedSelectionCount} not migrated yet.`
                    : `${selectedInventoryRows.length} of ${inventoryRows.querySelectorAll('input[data-migration-account]').length} accounts selected.`;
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
                const combinedStep = document.querySelector('[data-step-number="2"]');
                setMigrationStepEnabled(reviewStep, !hasConflicts);
                combinedStep.open = true;
                reviewStep.open = !hasConflicts;
                if (hasConflicts) {
                    preflightMessage.textContent = `Preflight found ${result.summary.conflicts} destination conflict(s). Resolve them before reviewing the migration.`;
                    preflightMessage.className = 'mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800';
                    document.querySelector('#migration-preflight-panel').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                } else {
                    reviewStep.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            } catch (error) {
                preflightAllowsStart = false;
                updatePackageMappingCount();
                startHint.textContent = 'Resolve the preflight error in Step 2 before starting.';
                preflightMessage.textContent = error.message;
                preflightMessage.className = 'mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800';
                preflightStatus.textContent = 'Preflight did not complete.';
                preflightStatus.className = 'text-sm font-medium text-red-700';
                const combinedStep = document.querySelector('[data-step-number="2"]');
                setMigrationStepEnabled(reviewStep, false);
                combinedStep.open = true;
                reviewStep.open = false;
                document.querySelector('#migration-preflight-panel').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } finally {
                runPreflightButton.disabled = usernames.length === 0;
            }
        });

        function updatePackageMappingCount() {
            const packageSelects = Array.from(packageMappingRows.querySelectorAll('[data-package-mapping-username]'));
            const mappedCount = packageSelects.filter((select) => select.value !== '').length;
            reviewMappedCount.textContent = String(mappedCount);
            const needsPassword = connectForm?.querySelector('[data-ssh-auth]:checked')?.value === 'password';
            const blocker = !preflightAllowsStart ? 'Run preflight in Step 2 before starting.'
                : packageSelects.length === 0 || mappedCount !== packageSelects.length ? 'Choose a destination package for each selected account.'
                    : !startConfirmation.checked ? 'Confirm the staged backup and Step 4 copy flow to continue.'
                        : needsPassword && startPassword.value.trim() === '' ? 'Enter the source SSH password again.'
                            : '';
            startMigrationButton.disabled = blocker !== '';
            startHint.textContent = blocker;
        }

        startConfirmation.addEventListener('change', updatePackageMappingCount);
        startPassword.addEventListener('input', updatePackageMappingCount);
        packageApplyAllSelect.addEventListener('change', () => {
            if (packageApplyAllSelect.value === '') {
                return;
            }
            packageMappingRows.querySelectorAll('[data-package-mapping-username]').forEach((select) => {
                select.value = packageApplyAllSelect.value;
            });
            updatePackageMappingCount();
        });
        progressOpenButton.addEventListener('click', () => progressDialog.showModal());
        progressCloseButton.addEventListener('click', () => progressDialog.close());
        progressContinueButton.addEventListener('click', () => {
            const migrationUrl = new URL(window.location.href);
            migrationUrl.searchParams.set('job', progressContinueButton.dataset.job);
            if (currentHistoryConnectionId) {
                migrationUrl.searchParams.set('connection', currentHistoryConnectionId);
            }
            migrationUrl.hash = 'migration-step-5';
            window.location.assign(migrationUrl.toString());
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
            progressContinueButton.hidden = true;
            delete progressContinueButton.dataset.job;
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
                if (finalState === 'complete') {
                    progressContinueButton.dataset.job = result.job;
                    progressContinueButton.hidden = false;
                } else if (finalState === 'failed') {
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
            let consecutiveStatusFailures = 0;
            while (true) {
                let result;
                try {
                    const response = await fetch(endpoint, {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        cache: 'no-store',
                    });
                    const contentType = response.headers.get('content-type') || '';
                    if (!contentType.includes('application/json')) {
                        throw new Error(response.redirected
                            ? 'Your session may have expired. Sign in again to check migration progress.'
                            : `The status endpoint returned a non-JSON response (HTTP ${response.status}).`);
                    }
                    result = await response.json();
                    if (!response.ok) {
                        throw new Error(result.message || `Migration status request failed (HTTP ${response.status}).`);
                    }
                    consecutiveStatusFailures = 0;
                } catch (error) {
                    consecutiveStatusFailures += 1;
                    if (consecutiveStatusFailures >= 3) {
                        throw new Error(`${error.message} Status could not be checked after three attempts; the migration job may still be running.`);
                    }
                    progressTitle.textContent = 'Reconnecting to migration status';
                    progressTitle.className = 'text-lg font-semibold text-amber-800';
                    progressDescription.textContent = 'The migration is still running. Retrying its status check automatically.';
                    jobProgress.className = 'mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800';
                    jobProgress.setAttribute('role', 'status');
                    jobProgress.textContent = `${error.message} Retrying (${consecutiveStatusFailures}/3)…`;
                    await new Promise((resolve) => window.setTimeout(resolve, 5000));
                    continue;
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
                message.textContent = data.state === 'complete'
                    ? 'Fresh backups are staged. Continue to Step 4 to review them.'
                    : data.message || `Migration ${data.state}.`;
                jobProgress.append(message);
                if (data.status_refresh_warning) {
                    const warning = document.createElement('p');
                    warning.className = 'mt-1 text-xs';
                    warning.textContent = data.status_refresh_warning;
                    jobProgress.append(warning);
                }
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
                    jobProgress.append(row);
                }
                if (data.state === 'complete' || data.state === 'failed') {
                    progressTitle.textContent = data.state === 'complete' ? 'Migration backups are ready' : 'Migration stopped';
                    progressTitle.className = data.state === 'complete' ? 'text-lg font-semibold text-emerald-800' : 'text-lg font-semibold text-red-800';
                    progressDescription.textContent = data.state === 'complete'
                        ? 'Staged backups are ready. Continue to Step 4 to review each account and choose what to copy.'
                        : 'Review the error below, correct the source issue, and then retry.';
                    progressCloseButton.textContent = data.state === 'complete' ? 'Close' : 'Continue in background';
                    startStatus.textContent = data.state === 'complete' ? 'Migration backups are ready to complete in Step 4.' : 'Migration stopped. Review the red status above.';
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
