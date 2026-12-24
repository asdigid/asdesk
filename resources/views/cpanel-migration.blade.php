@extends('admin-layout')
@section('title', 'cPanel Migration')
@section('content')
@include('migration-workspace-tabs', ['selectedMigration' => 'cpanel'])
@php
    $control = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm';
    $primary = 'rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white';
    $secondary = 'rounded-lg border border-blue-200 px-3 py-2 text-sm font-medium text-blue-700';
    $groups = [
        'database' => ['label' => 'Databases', 'candidates' => 'database_candidates', 'destination' => 'suffix', 'hint' => 'New database suffix'],
        'mail' => ['label' => 'Mailboxes', 'candidates' => 'maildir_candidates', 'destination' => 'mailbox', 'hint' => 'Existing ASDesk mailbox address'],
        'dns' => ['label' => 'DNS zones', 'candidates' => 'dns_candidates', 'destination' => 'zone', 'hint' => 'Existing editable zone with the same name'],
    ];
    $state = $status['state'] ?? null;
    $busy = in_array($state, ['queued', 'running'], true);
    $plan = $status['plan'] ?? null;
@endphp
<div class="space-y-5" data-cpanel-workspace data-cpanel-auto-state="{{ $status['automation']['state'] ?? '' }}">
    <header>
        <h1 class="text-2xl font-bold">cPanel Migration</h1>
        <p class="mt-1 text-sm text-slate-600">Import a full cPanel backup or cpmove archive into an existing ASDesk account.</p>
    </header>

    @if (session('status'))
        <p role="status" class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="list-inside list-disc rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    @if ($job)
        <section class="rounded-xl border border-slate-200 bg-white p-4">
            <h2 class="font-semibold">Latest action</h2>
            <p role="status" class="mt-2 text-sm">{{ ucfirst($status['phase'] ?? 'Migration') }} · {{ ucfirst($state ?? 'Unavailable') }}</p>
            @if ($state === 'failed' || ! $state)
                <p role="alert" class="mt-2 break-words text-sm text-red-700">{{ $status['message'] ?? 'The migration worker is unavailable.' }}</p>
            @endif
            <p role="status" aria-live="polite" data-cpanel-auto-message class="mt-2 text-sm text-slate-600">{{ $state === 'failed' ? '' : ($status['message'] ?? '') }}</p>
            @if ($busy)
                <div data-cpanel-job data-status-url="{{ route('admin.migration.cpanel.status', $job, absolute: false) }}"></div>
                <p class="mt-2 text-sm text-slate-600">Archive inspection and imports can take several minutes.</p>
                <a class="mt-3 inline-block {{ $secondary }}" href="{{ route('admin.migration.cpanel', ['job' => $job], absolute: false) }}">Refresh Status</a>
            @endif
        </section>
    @endif

    @if ($current)
        @php
            $steps = $current['steps'];
            $complete = fn ($step) => ($steps[$step]['status'] ?? null) === 'complete';
            $beforePassed = ($steps['before']['result']['web_status'] ?? null) === 'checks_passed';
            $afterPassed = ($steps['after']['result']['web_status'] ?? null) === 'checks_passed';
            $rolledBack = $complete('rollback');
            $cancelling = ! $rolledBack && ($current['automation']['state'] ?? null) === 'cancelled';
            $componentsReady = true;
            $actions = [];
            foreach (['database' => 'Database', 'mail' => 'Mailbox'] as $kind => $label) {
                foreach ($current['mapping'][$kind] as $index => $item) {
                    $number = $index + 1;
                    $destination = $item[$groups[$kind]['destination']];
                    $actions[] = ["stage-$kind:$number", "Stage $label · $destination", true, null];
                    $actions[] = ["$kind:$number", "Import $label · $destination", $complete("stage-$kind:$number"), 'IMPORT'];
                    $componentsReady = $componentsReady && $complete("$kind:$number");
                }
            }
            $actions[] = ['publish', 'Publish Website · preserve existing files', $componentsReady, 'PUBLISH'];
            $actions[] = ['before', 'Before-cutover verification · automatic', false, null];
            foreach ($current['mapping']['dns'] as $index => $item) {
                $number = $index + 1;
                $zone = $item['zone'];
                $actions[] = ["stage-dns:$number", "Stage DNS · $zone", true, null];
                $actions[] = ["dns-preview:$number", "Queue DNS Preview · $zone", $complete("stage-dns:$number"), null];
                $actions[] = ["dns-result:$number", "Read DNS Diff · $zone", $complete("dns-preview:$number"), null];
                $actions[] = ["dns-apply:$number", "Apply DNS · $zone", $beforePassed && ! $rolledBack && ($steps["dns-result:$number"]['result']['status'] ?? null) === 'completed', 'RESTORE'];
            }
            $actions[] = ['after', 'After-cutover verification · automatic', false, null];
        @endphp
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="font-semibold">Run {{ $current['id'] }}</h2>
                    <p class="text-sm text-slate-600">{{ $current['target']['username'] }} · {{ $current['target']['domain'] }}</p>
                </div>
                <a class="{{ $secondary }}" href="{{ route('admin.migration.cpanel', ['run' => $current['id']], absolute: false) }}">Open Run</a>
            </div>
            <p class="mt-3 text-sm text-slate-600">Publishing automatically suspends the account and preserves the existing website directory before replacing it with the migrated website. The preserved directory can be restored using Cancel migration. After publishing, verification runs automatically: the account is reactivated for HTTPS checks and suspended again if the before-cutover checks need review. Review and apply any selected DNS changes. Public DNS is checked automatically every 30 seconds for up to 30 minutes; pending DNS does not undo publishing. Sign-off leaves the website active. Before sign-off, verify application data and test mail delivery manually.</p>

            <p class="mt-3 text-sm font-semibold">Current account state: {{ ucfirst($current['account_status'] ?? 'Unknown') }}</p>
            @if ($rolledBack)
                <p role="status" class="mt-2 text-sm text-amber-700">Migration cancelled: website publishing was reversed. Database, mailbox and DNS imports are retained. Start a new run to publish again.</p>
            @elseif ($cancelling)
                <p role="status" class="mt-2 text-sm text-amber-700">Cancellation requested. Verification has stopped. Review or retry cancellation below.</p>
            @elseif ($complete('finish'))
                <div role="status" class="mt-3 rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800">
                    <p class="font-semibold">Migration complete · Done confirmed</p>
                    <p>{{ in_array($current['account_status'] ?? null, ['active', 'ssl_pending'], true) ? 'The account is active. No further migration steps are required.' : 'Sign-off is complete. Check the current account state above before using the website.' }}</p>
                </div>
            @endif
            @if (! $rolledBack && ! $complete('finish') && ($current['automation']['message'] ?? null))
                <p role="status" class="mt-3 text-sm text-blue-700">{{ $current['automation']['message'] }}</p>
            @endif
            @if ($complete('publish') && ! $rolledBack && ! $cancelling && ! $complete('finish') && ! $busy)
                <form method="post" action="{{ route('admin.migration.cpanel.store', 'step', absolute: false) }}" class="mt-3">
                    @csrf
                    <input type="hidden" name="run" value="{{ $current['id'] }}">
                    <input type="hidden" name="step" value="before">
                    <button class="{{ $secondary }}">Recheck Verification</button>
                </form>
            @endif
            <div class="mt-4 divide-y divide-slate-200">
                @foreach ($actions as [$step, $label, $ready, $confirmation])
                    @php
                        $entry = $steps[$step] ?? [];
                        $result = $entry['result'] ?? [];
                        $repeatable = in_array($step, ['before', 'after'], true) || str_starts_with($step, 'dns-result:');
                        $dnsRetry = $complete($step) && \Illuminate\Support\Str::startsWith($step, ['dns-preview:', 'dns-apply:']) && ($result['status'] ?? null) === 'failed';
                        $retry = in_array($entry['status'] ?? null, ['failed', 'running'], true) && $confirmation;
                    @endphp
                    <article class="py-3">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-semibold">{{ $label }}</h3>
                                <p class="mt-1 text-xs text-slate-600">{{ ucfirst($entry['status'] ?? 'pending') }}
                                    @if (isset($result['operation_id'])) · DNS operation #{{ $result['operation_id'] }} @endif
                                    @if (isset($result['status'])) · {{ ucfirst($result['status']) }} @endif
                                    @if (isset($result['web_status'])) · {{ str_replace('_', ' ', ucfirst($result['web_status'])) }} @endif
                                </p>
                            </div>
                            @if ($ready && ! $busy && (! $complete($step) || $repeatable || $dnsRetry))
                                <form method="post" action="{{ route('admin.migration.cpanel.store', 'step', absolute: false) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <input type="hidden" name="run" value="{{ $current['id'] }}">
                                    <input type="hidden" name="step" value="{{ $step }}">
                                    @if ($confirmation)
                                        <label class="text-xs">Type {{ $confirmation }}
                                            <input name="confirmation" required pattern="{{ $confirmation }}" autocomplete="off" class="{{ $control }}">
                                        </label>
                                    @endif
                                    @if ($retry || $dnsRetry)
                                        <label class="text-xs"><input type="checkbox" name="retry" value="1" required> Reviewed previous attempt</label>
                                    @endif
                                    <button class="{{ $secondary }}">{{ $label }}</button>
                                </form>
                            @endif
                        </div>
                        @if (str_starts_with($step, 'dns-result:') && ($result['status'] ?? null) === 'completed')
                            <a class="mt-2 inline-block text-sm text-blue-700 underline" href="{{ route('admin.migration.cpanel', ['run' => $current['id'], 'diff' => substr($step, 11)], absolute: false) }}#dns-diff">View DNS Changes</a>
                        @endif
                        @if (isset($result['diff']))
                            <details id="dns-diff" class="mt-2 text-sm" open>
                                <summary class="cursor-pointer font-medium">DNS changes to review</summary>
                                <pre class="mt-2 max-h-72 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">{{ $result['diff'] === '' ? 'No changes.' : $result['diff'] }}</pre>
                            </details>
                        @endif
                    </article>
                @endforeach
            </div>
            @if ($afterPassed && ! $rolledBack && ! $cancelling && ! $complete('finish'))
                <div class="mt-5 space-y-3 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-800">
                    <h3 class="font-semibold">Migration complete</h3>
                    <p>Automated verification passed. Test your application data and mail delivery, then confirm Done to finish. You can choose Cancel migration below if you want to undo the published website.</p>
                    @if (! $busy)
                        <form method="post" action="{{ route('admin.migration.cpanel.store', 'step', absolute: false) }}" class="space-y-3">
                            @csrf
                            <input type="hidden" name="run" value="{{ $current['id'] }}">
                            <input type="hidden" name="step" value="finish">
                            <label class="block">Type VERIFIED to confirm application and mail checks
                                <input name="confirmation" required pattern="VERIFIED" autocomplete="off" class="{{ $control }}">
                            </label>
                            @if (in_array($steps['finish']['status'] ?? null, ['failed', 'running'], true))
                                <label class="block"><input type="checkbox" name="retry" value="1" required> Reviewed previous attempt</label>
                            @endif
                            <button class="{{ $primary }}">Confirm Done</button>
                        </form>
                    @endif
                </div>
            @endif
            @if ($complete('publish') && ! $rolledBack)
                <div class="mt-5 border-t border-slate-200 pt-4">
                    <details>
                        <summary class="cursor-pointer text-sm text-slate-600">Cancel migration…</summary>
                        <div class="mt-3 space-y-3 rounded-lg border border-red-200 p-4">
                            <h3 class="text-sm font-semibold text-red-700">Undo the published website</h3>
                            <p class="text-sm text-slate-600">Continue here only if you want to cancel website publishing. This reverses the migrated website. Database, mailbox and DNS imports are retained. The account is suspended during rollback and reactivated after completion.</p>
                            @php
                                $rollbackEntry = $steps['rollback'] ?? [];
                                $rollbackRetry = in_array($rollbackEntry['status'] ?? null, ['failed', 'running'], true);
                            @endphp
                            @if ($rollbackRetry)
                                <p role="alert" class="text-sm text-red-700">The previous cancellation attempt {{ ($rollbackEntry['status'] ?? null) === 'failed' ? 'failed' : 'may have been interrupted' }}. Review the attempt and current account state before retrying.</p>
                            @endif
                                <form method="post" action="{{ route('admin.migration.cpanel.store', 'step', absolute: false) }}" class="space-y-3">
                                    @csrf
                                    <input type="hidden" name="run" value="{{ $current['id'] }}">
                                    <input type="hidden" name="step" value="rollback">
                                    <label class="block text-sm">Type ROLLBACK to confirm cancellation
                                        <input name="confirmation" required pattern="ROLLBACK" autocomplete="off" class="{{ $control }}">
                                    </label>
                                    @if ($rollbackRetry)
                                        <label class="block text-sm"><input type="checkbox" name="retry" value="1" required> Reviewed previous attempt</label>
                                    @endif
                                    <button class="rounded-lg border border-red-300 px-4 py-2 text-sm font-semibold text-red-700">Cancel migration and undo website</button>
                                </form>

                        </div>
                    </details>
                </div>
            @endif
        </section>
    @elseif ($run)
        <p role="alert" class="text-sm text-red-700">This migration run could not be loaded.</p>
    @endif

    @if ($plan)
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">Review and map components</h2>
            <p class="mt-2 break-all text-sm">{{ $plan['target']['username'] ?? 'Destination to be selected' }} · {{ $plan['target']['domain'] ?? $plan['account_metadata']['domain'] ?? 'Domain not detected' }} · {{ $plan['selected_website_prefix'] }}</p>
            <p class="mt-1 break-all text-xs text-slate-600">SHA-256 {{ $plan['mapping']['sha256'] }}</p>
            @include('cpanel-compatibility')
            <details class="mt-4 rounded-lg border border-slate-200 p-3" @if($accounts->isEmpty()) open @endif>
                <summary class="cursor-pointer text-sm font-semibold">Create destination account from backup</summary>
                <p class="mt-2 text-sm text-slate-600">Review the detected identity and choose a new account password. ASDesk will provision the account using its normal account creation workflow.</p>
                <form method="post" action="{{ route('admin.migration.cpanel.provision', absolute: false) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                    @csrf
                    <input type="hidden" name="migration_plan" value="{{ $job }}">
                    <label class="text-sm">Username
                        <input name="username" required maxlength="16" value="{{ old('username', $plan['account_metadata']['username'] ?? '') }}" class="{{ $control }}">
                    </label>
                    <label class="text-sm">Primary domain
                        <input name="primary_domain" required value="{{ old('primary_domain', $plan['account_metadata']['domain'] ?? '') }}" class="{{ $control }}">
                    </label>
                    <label class="text-sm">Contact name
                        <input name="contact_name" required maxlength="120" value="{{ old('contact_name') }}" class="{{ $control }}">
                    </label>
                    <label class="text-sm">Contact email
                        <input type="email" name="contact_email" required value="{{ old('contact_email', $plan['account_metadata']['email'] ?? '') }}" class="{{ $control }}">
                    </label>
                    <label class="text-sm">New password
                        <input type="password" name="password" required minlength="12" maxlength="128" autocomplete="new-password" class="{{ $control }}">
                    </label>
                    <label class="text-sm">Confirm password
                        <input type="password" name="password_confirmation" required minlength="12" maxlength="128" autocomplete="new-password" class="{{ $control }}">
                    </label>
                    <label class="text-sm">PHP version
                        <select name="php_version" required class="{{ $control }}">
                            @if (isset($plan['php_versions'][0]) && ! in_array($plan['php_versions'][0], $phpVersions, true))
                                <option value="" selected>Source PHP {{ $plan['php_versions'][0] }} · select a supported version after compatibility review</option>
                            @endif
                            @foreach ($phpVersions as $version)
                                <option value="{{ $version }}" @selected($version === ($plan['php_versions'][0] ?? $defaultPhp))>{{ $version }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm">Hosting package
                        <select name="hosting_package_id" class="{{ $control }}">
                            <option value="">Server defaults</option>
                            @foreach ($packages as $package)
                                <option value="{{ $package->id }}">{{ $package->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div><button class="{{ $primary }}">Create Destination Account</button></div>
                </form>
            </details>
            <form method="post" action="{{ route('admin.migration.cpanel.store', 'initialize', absolute: false) }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="plan" value="{{ $job }}">
                <label class="block text-sm">Provisioned destination account
                    <select name="account" required class="{{ $control }}">
                        <option value="">Select an account after provisioning finishes</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected((string) $selectedAccount === (string) $account->id)>{{ $account->username }} · {{ $account->primary_domain }}</option>
                        @endforeach
                    </select>
                </label>
                <p class="text-sm text-slate-600">Leave unmapped components blank or unchecked to skip them.</p>
                @foreach ($groups as $kind => $group)
                    <fieldset class="space-y-2 rounded-lg border border-slate-200 p-3">
                        <legend class="px-1 text-sm font-semibold">{{ $group['label'] }}</legend>
                        @forelse ($plan[$group['candidates']] as $index => $candidate)
                            <label class="grid items-center gap-2 text-sm md:grid-cols-2">
                                <span class="break-all">{{ $candidate['path'] }}</span>
                                @if ($kind === 'dns')
                                    <span><input type="checkbox" name="selections[dns][{{ $index }}]" value="{{ $candidate['zone'] }}"> Map to {{ $candidate['zone'] }}</span>
                                @else
                                    <span>{{ $group['hint'] }}
                                        <input name="selections[{{ $kind }}][{{ $index }}]" value="{{ old("selections.$kind.$index") }}" class="{{ $control }}">
                                    </span>
                                @endif
                            </label>
                        @empty
                            <p class="text-sm text-slate-600">No candidates found.</p>
                        @endforelse
                    </fieldset>
                @endforeach
                <label class="block text-sm"><input type="checkbox" name="confirmation" value="1" required> I reviewed the website path and component mappings.</label>
                <button class="{{ $primary }}">Create Migration Run</button>
            </form>
        </section>
    @endif

    <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Inspect a cPanel backup</h2>
        <p class="mt-2 text-sm text-slate-600">Transfer the archive to <code>/var/lib/asdesk-cpanel-inbox/</code> over SSH. Set its owner to root and its mode to <code>0600</code>. Provision required destination domains and mailboxes before importing.</p>
        <form data-cpanel-upload method="post" enctype="multipart/form-data" action="{{ route('admin.migration.cpanel.store', 'plan', absolute: false) }}" class="mt-4 space-y-4">
            @csrf
            <div class="grid gap-3 lg:grid-cols-3">
                <label class="text-sm">Destination account
                    <select name="account" class="{{ $control }}">
                        <option value="">Inspect first, then create or select an account</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected((string) old('account') === (string) $account->id)>{{ $account->username }} · {{ $account->primary_domain }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm">Archive filename on server
                    <input name="archive" maxlength="247" value="{{ old('archive') }}" placeholder="cpmove-account.tar.gz" class="{{ $control }}">
                </label>
                <label class="text-sm">Website path (optional)
                    <input name="prefix" maxlength="512" value="{{ old('prefix') }}" placeholder="Defaults to homedir/public_html" class="{{ $control }}">
                </label>
            </div>
            <label class="block text-sm">Upload backup from this computer
                <input type="file" name="backup" accept=".tar,.tar.gz,.tgz" class="{{ $control }}">
                <span class="mt-1 block text-xs text-slate-600">Choose an upload or enter a server filename above. Upload limit is 64 MiB, subject to PHP and web server limits. Larger archives can be transferred over SSH.</span>
            </label>
            <div data-cpanel-upload-feedback hidden class="space-y-2" role="status">
                <progress data-cpanel-upload-progress max="100" value="0" class="block h-2 w-full"></progress>
                <p data-cpanel-upload-message class="text-sm text-slate-600"></p>
            </div>
            <button class="{{ $primary }}">Inspect Archive</button>
        </form>
        <p class="mt-3 text-sm text-slate-600">Recreate cPanel-specific settings, credentials, grants, forwarding rules, scheduled jobs, and certificates in ASDesk. Website rollback only reverses website publishing.</p>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Recent migration runs</h2>
        @if (! $available || $skipped)
            <p role="status" class="mt-2 text-sm text-slate-600">{{ $available ? 'Some runs could not be read.' : 'Run history is temporarily unavailable.' }}</p>
        @endif
        <div class="mt-2 divide-y divide-slate-200">
            @forelse ($runs as $history)
                <div class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                    <div>
                        <p class="font-medium">{{ $history['account'] }} · {{ $history['id'] }}</p>
                        <p class="text-xs text-slate-600">Destination account {{ $history['account'] }} (ID {{ $history['account_id'] }}) · {{ $history['updated_at'] }} UTC</p>
                        <dl class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                            @foreach ($history['checks'] as $label => $result)
                                <div><dt class="inline font-medium">{{ $label }}</dt><dd class="inline"> · {{ $result }}</dd></div>
                            @endforeach
                        </dl>
                    </div>
                    <a class="{{ $secondary }}" href="{{ route('admin.migration.cpanel', ['run' => $history['id']], absolute: false) }}">Open Run</a>
                </div>
            @empty
                @if ($available && ! $skipped)
                    <p class="py-2 text-sm text-slate-600">No migration runs yet.</p>
                @endif
            @endforelse
        </div>
    </section>
</div>
<script src="{{ asset('asdesk-cpanel-migration.js') }}?v=1" defer></script>
@endsection
