@foreach ($errors->all() as $error)
    <p role="alert" class="mb-3 text-sm text-red-800">{{ $error }}</p>
@endforeach
<section class="mb-4 space-y-3 rounded-xl border border-slate-200 bg-white p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-semibold">Import CWP Backup</h2>
        <div class="flex flex-wrap items-center gap-3 text-xs">
            <a href="{{ route('admin.cwp-migration.index', $operation ? ['operation' => $operation->id] : []) }}" class="text-blue-700">Refresh backup list</a>
            <a href="{{ route('admin.hosting-accounts.create') }}" class="text-blue-700">Create destination account</a>
        </div>
    </div>
    <form method="post" action="{{ route('admin.cwp-migration.store') }}" class="flex flex-wrap items-end gap-3">
        @csrf
        <input type="hidden" name="operation" value="plan">
        <label class="block min-w-0 max-w-full text-sm">Backup on Medina
            <select name="archive" required @disabled(empty($backups)) class="mt-2 block max-w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="">Choose backup</option>
                @foreach ($backups ?? [] as $backup)
                    <option value="/root/cwp-migration/{{ $backup }}" @selected(old('archive') === '/root/cwp-migration/'.$backup)>{{ $backup }}</option>
                @endforeach
            </select>
        </label>
        <label class="block min-w-0 max-w-full text-sm">Destination account
            <select name="account" required class="mt-1 block max-w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="">Choose account</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account->id }}" @selected((string) old('account') === (string) $account->id)>{{ $account->username }} · {{ $account->primary_domain }}</option>
                @endforeach
            </select>
        </label>
        <button @disabled(empty($backups)) class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50">Review Backup</button>
    </form>
    @if ($backups === null)
        <p class="text-sm text-slate-600">The backup list is unavailable. Try refreshing the list shortly.</p>
    @elseif ($backups === [])
        <p class="text-sm text-slate-600">No eligible .tar.gz, .tgz, or .tar backups found.</p>
    @endif
    <p class="text-xs text-slate-600">Backup folder <code>/root/cwp-migration/</code> · root-owned, mode <code>0600</code> · latest 200 eligible files</p>
</section>

@if ($operation)
    <section class="mb-4 space-y-1 rounded-xl border border-slate-200 bg-white p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold">Migration request #{{ $operation->id }} · <span data-cwp-status>{{ ucfirst($operation->status) }}</span></h2>
            <a href="{{ route('admin.cwp-migration.index', ['operation' => $operation->id]) }}" class="text-sm text-blue-700">Refresh progress</a>
        </div>
        <p role="status" data-cwp-progress class="text-sm">{{ $operation->message }}</p>
        @if (in_array($operation->status, ['queued', 'running'], true))
            <span data-cwp-poll data-url="{{ route('admin.cwp-migration.index', ['operation' => $operation->id], absolute: false) }}" hidden></span>
            @push('scripts')
                <script src="{{ asset('asdesk-cwp-restore-progress.js') }}" defer></script>
            @endpush
        @endif
    </section>
@endif

@if (isset($migrationResult['plan_id']))
    <?php
        $plan = $migrationResult['report'];
    ?>
    <section class="mb-4 space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold">Choose migration components</h2>
            <p class="break-all text-xs text-slate-600">{{ $plan['target']['username'] }} · {{ $plan['target']['domain'] }}</p>
        </div>
        <form method="post" action="{{ route('admin.cwp-migration.store') }}" class="space-y-3">
            @csrf
            <input type="hidden" name="operation" value="initialize">
            <input type="hidden" name="plan" value="{{ $migrationResult['plan_id'] }}">
            <label class="block text-sm">Website directory
                <select name="website_prefix" required class="mt-2 block max-w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Choose website</option>
                    @foreach ($plan['website_candidates'] as $site)
                        <option value="{{ $site['path'] }}" @selected(($plan['selected_website_prefix'] ?? '') === $site['path'])>{{ $site['path'] }} · {{ $site['files'] }} files</option>
                    @endforeach
                </select>
            </label>
            <p class="text-sm text-slate-600">Enter destinations for the components you want to import. Mailboxes and editable DNS zones must already exist.</p>
            @foreach ([
                ['database', 'database_candidates', 'Databases', 'suffix', 'New database suffix'],
                ['mail', 'maildir_candidates', 'Mailboxes', 'mailbox', 'Existing destination mailbox'],
                ['dns', 'dns_candidates', 'DNS zones', 'zone', 'Existing destination zone'],
            ] as [$kind, $candidateKey, $title, $destinationKey, $destinationLabel])
                <fieldset class="space-y-1">
                    <legend class="font-semibold">{{ $title }}</legend>
                    @forelse ($plan[$candidateKey] as $index => $candidate)
                        <div class="flex flex-wrap items-end gap-3 border-t border-slate-100 py-2">
                            <span class="break-all text-sm">{{ $candidate['path'] }}</span>
                            <input type="hidden" name="{{ $kind }}[{{ $index }}][path]" value="{{ $candidate['path'] }}">
                            <label class="block text-sm">{{ $destinationLabel }}
                                <input name="{{ $kind }}[{{ $index }}][{{ $destinationKey }}]" maxlength="{{ $kind === 'database' ? 32 : 253 }}" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                            </label>
                            @if ($kind === 'database')
                                <label class="block text-sm">Original database name (if present in dump header)
                                    <input name="database[{{ $index }}][source_database]" maxlength="64" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                                </label>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-slate-600">No supported components detected.</p>
                    @endforelse
                </fieldset>
            @endforeach
            <details class="text-xs text-slate-600">
                <summary class="cursor-pointer">Backup checksum and import scope</summary>
                <p class="mt-2 break-all">SHA-256 {{ $migrationResult['sha256'] }}</p>
                <p class="mt-1">Review additional domains, aliases, scheduled tasks and application credentials separately.</p>
            </details>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Create Migration Workflow</button>
        </form>
    </section>
@endif

@if (isset($migrationResult['state']))
    <?php
        $state = $migrationResult['state'];
        $runName = basename($migrationResult['run']);
        $restoreStatus = $state['automatic_restore']['status'] ?? '';
        $signedOff = ($state['steps']['finish']['status'] ?? '') === 'complete';
        $rolledBack = ($state['steps']['rollback']['status'] ?? '') === 'complete';
        $canRestore = ! $signedOff && ! $rolledBack && $restoreStatus !== 'complete';
        $retryRestore = in_array($restoreStatus, ['failed', 'running'], true);
        $actions = [];
        foreach (['database' => 'Database', 'mail' => 'Mailbox', 'dns' => 'DNS zone'] as $kind => $title) {
            foreach ($state['mapping'][$kind] as $index => $item) {
                $number = $index + 1;
                $actions["stage-{$kind}:{$number}"] = ["Stage {$title} #{$number}", ''];
                if ($kind === 'dns') {
                    $actions["dns-preview:{$number}"] = ["Queue DNS preview #{$number}", ''];
                    $actions["dns-result:{$number}"] = ["Read DNS preview #{$number}", ''];
                    $actions["dns-apply:{$number}"] = ["Apply DNS #{$number}", 'RESTORE'];
                } else {
                    $actions["{$kind}:{$number}"] = ["Import {$title} #{$number}", 'IMPORT'];
                }
            }
        }
        $actions += [
            'publish' => ['Publish Website', 'PUBLISH'],
            'before' => ['Check Before Cutover', ''],
            'after' => ['Check After Cutover', ''],
            'finish' => ['Sign Off Migration', 'VERIFIED'],
            'rollback' => ['Roll Back Website', 'ROLLBACK'],
        ];
    ?>
    <section class="mb-4 space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
                <h2 class="font-semibold">{{ $state['target']['domain'] }}</h2>
                <p class="break-all text-xs text-slate-600">{{ $runName }}</p>
            </div>
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-700">
                {{ $rolledBack ? 'Website rolled back' : ($signedOff ? 'Signed off' : ($restoreStatus === 'complete' ? 'Restore complete' : 'Migration open')) }}
            </span>
        </div>
        @if (! empty($migrationResult['restore_error']) && ! $retryRestore)
            <p role="alert" class="text-sm text-red-800">{{ $migrationResult['restore_error'] }}</p>
        @endif
        @if ($retryRestore)
            <p role="status" class="text-sm text-amber-800">Restore stopped at {{ $state['automatic_restore']['step'] }}. {{ $state['automatic_restore']['error'] ?? 'Review the interrupted request before retrying.' }}</p>
        @elseif ($restoreStatus === 'complete')
            <p role="status" class="text-sm text-green-800">Local website check {{ str_replace('_', ' ', $state['automatic_restore']['local_web'] ?? '') }}.</p>
        @endif
        @if ($canRestore)
            <form method="post" action="{{ route('admin.cwp-migration.store') }}" class="flex flex-wrap items-center gap-3 rounded-lg border border-blue-200 p-3">
                @csrf
                <input type="hidden" name="operation" value="step">
                <input type="hidden" name="run" value="{{ $runName }}">
                <input type="hidden" name="step" value="restore">
                <input type="hidden" name="confirmation" value="RESTORE">
                <input type="hidden" name="retry" value="{{ $retryRestore ? '1' : '0' }}">
                <label class="flex min-w-0 flex-1 items-start gap-2 text-sm">
                    <input type="checkbox" required>
                    <span>Replace the website and restore mapped databases, mailboxes and DNS records. The previous website is kept for rollback. Public DNS cutover and sign-off follow separately.</span>
                </label>
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">{{ $retryRestore ? 'Retry Restore' : 'Start Restore' }}</button>
            </form>
        @endif
        <details class="rounded-lg border border-slate-200 p-3">
            <summary class="cursor-pointer text-sm font-semibold">Migration steps and manual controls</summary>
            <p class="mt-2 text-xs text-slate-600">Manual publishing requires a suspended destination with an empty document root. Configure application credentials and resume the account before checking readiness. Change public DNS before the after-cutover check. Verify application data and mail delivery before sign-off.</p>
            <dl class="mt-2 text-sm">
                @foreach ($actions as $key => [$label, $token])
                    <div class="flex flex-wrap justify-between gap-2 border-t border-slate-100 py-1">
                        <dt>{{ $label }}</dt>
                        <dd>{{ ucfirst($state['steps'][$key]['status'] ?? ($key === 'rollback' ? 'optional' : 'pending')) }}</dd>
                    </div>
                @endforeach
            </dl>
            <form method="post" action="{{ route('admin.cwp-migration.store') }}" class="mt-2 flex flex-wrap items-end gap-3">
                @csrf
                <input type="hidden" name="operation" value="step">
                <input type="hidden" name="run" value="{{ $runName }}">
                <label class="block text-sm">Step
                    <select name="step" required class="mt-2 block max-w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="status">Refresh workflow status</option>
                        @foreach ($actions as $key => [$label, $token])
                            <option value="{{ $key }}">{{ $label }}{{ $token ? ' · type '.$token : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">Confirmation
                    <input name="confirmation" maxlength="16" autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
                </label>
                <label class="flex items-center gap-2 py-2 text-sm"><input type="checkbox" name="retry" value="1">Retry after reviewing the previous attempt</label>
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Run Selected Step</button>
            </form>
            <p class="mt-2 text-xs text-slate-600">Check the queued DNS operation result before proceeding. Website rollback swaps back the previous website directory.</p>
        </details>
        @if (isset($migrationResult['output']))
            <details class="text-sm">
                <summary class="cursor-pointer text-sm font-semibold">Step result and DNS preview</summary>
                <pre class="mt-3 max-h-96 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">{{ json_encode($migrationResult['output'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            </details>
        @endif
    </section>
@endif

<details class="mb-4 rounded-xl border border-slate-200 bg-white p-4">
    <summary class="cursor-pointer font-semibold">Open workflow or view request history</summary>
    <form method="post" action="{{ route('admin.cwp-migration.store') }}" class="mt-3 flex flex-wrap items-end gap-3">
        @csrf
        <input type="hidden" name="operation" value="step">
        <input type="hidden" name="step" value="status">
        <label class="block text-sm">Workflow ID
            <input name="run" required pattern="cwp-run-[a-z0-9_]+" maxlength="40" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Open Workflow</button>
    </form>
    <ul class="mt-3 space-y-2 text-sm">
        @foreach ($history as $entry)
            <li><a class="text-blue-700" href="{{ route('admin.cwp-migration.index', ['operation' => $entry->id]) }}">Request #{{ $entry->id }} · {{ $entry->status }}</a> · {{ $entry->message }}</li>
        @endforeach
    </ul>
</details>
