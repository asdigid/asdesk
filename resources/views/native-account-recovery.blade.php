@extends('admin-layout')
@section('title', 'Recover Deleted Account')
@section('content')
@php
    $control = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm';
    $button = 'rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white';
    $state = $status['state'] ?? null;
    $report = $status['report'] ?? null;
@endphp
<div class="space-y-5" data-native-recovery>
    <header><h1 class="text-xl font-semibold">Recover Deleted Account</h1>
        <p class="mt-1 text-sm text-slate-600">Follow the steps below. Each completed step stays available as history.</p>
    </header>
    @if ($errors->any())
        <ul role="alert" class="list-inside list-disc rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    @if (session('status'))<p role="status" class="text-sm text-blue-700">{{ session('status') }}</p>@endif
    @php
        $phase = $status['phase'] ?? null;
        $trackedOperation = $pendingRestore ?? $restoreOperation ?? $restoreReview;
        $trackedBusy = $trackedOperation && in_array($trackedOperation->status, ['queued','running'], true);
        $selectionDone = $registered || ($state === 'complete' && $phase === 'inspect') || $phase === 'register';
        $activity = match (true) {
            $trackedOperation?->status === 'failed' => $trackedOperation->message ?? 'This step stopped. Review the result before retrying.',
            $trackedBusy => ($restoreOperation ? 'Restoring selected data' : 'Reviewing restore backup').' · '.str_replace('_', ' ', $trackedOperation->stage),
            $restoreOperation?->status === 'succeeded' => 'Selected data restored. Review the results and verify your website, databases, mail, DNS and HTTPS.',
            $restoreReport !== null => 'Backup review completed. Select the data to restore in step 4.',
            $state === 'failed' => $status['message'] ?? 'Recovery setup failed. Review the error before retrying.',
            $state === 'complete' && $phase === 'register' => 'Account setup is complete. Continue to Restore to select and restore your data. No data has been restored yet.',
            $state === 'complete' && $phase === 'verify' => 'Restore verification completed. Review the verification report below.',
            (bool) $automaticProvision => 'Matching the destination account or waiting for provisioning to complete…',
            $state === 'complete' && $phase === 'inspect' => 'Backup inspection completed. Confirm recovery setup to continue.',
            $phase === 'register' => 'Registering the verified backup for the destination account…',
            $phase === 'verify' => 'Verifying the restored account…',
            ! $job => 'Ready. Select a backup below to begin inspection.',
            default => 'Inspecting and verifying the retained backup…',
        };
        $activityFailed = $trackedOperation ? $trackedOperation->status === 'failed' : $state === 'failed';
        $activityFinished = ! $trackedBusy && ($trackedOperation ? in_array($trackedOperation->status, ['succeeded','failed'], true) : $state === 'complete' && ! $automaticProvision);
    @endphp
    @if ($job)<button type="button" data-native-progress-open class="text-sm text-blue-700 underline">View recovery progress</button>@endif
    <dialog data-native-activity data-auto-open="{{ $job && ! ($state === 'complete' && $phase === 'inspect') ? 'true' : 'false' }}" aria-labelledby="native-progress-title" class="rounded-xl border border-slate-200 bg-white p-5" style="--asdig-dialog-max-width:560px;width:min(560px,calc(100vw - 32px))!important;max-width:560px!important;box-sizing:border-box;max-height:85vh;overflow:auto;" aria-live="polite">
        <style>dialog[data-native-activity]::backdrop {background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}</style>
        <h2 id="native-progress-title" class="font-semibold" data-native-activity-title>Recovery activity · {{ $trackedOperation ? ($trackedBusy ? 'Processing' : ucfirst($trackedOperation->status)) : ($automaticProvision ? 'Processing' : ucfirst($state ?? 'Ready')) }}</h2>
        <progress data-native-progress @if ($activityFailed) data-progress-state="critical" @endif aria-label="Recovery activity" max="1" @if ($activityFinished || $activityFailed || ! $job) value="{{ $activityFailed || ! $job ? 0 : 1 }}" @endif style="display:block;width:100%;height:10px;margin:12px 0"></progress>
        <p class="mt-2 text-sm" data-native-activity-message>{{ $activity }}</p>
        <p class="mt-1 text-xs text-slate-500">Select backup → Prepare account → Review backup → Restore and finish</p>
        @if ($trackedBusy)
            <div data-native-operation data-url="{{ route('admin.account-dialog.operation', $trackedOperation, absolute: false) }}"></div>
        @endif
        @if ($job)
            @if (in_array($state, ['queued', 'running'], true))
                <div data-native-job data-url="{{ route('admin.native-recovery.status', $job, absolute: false) }}"></div>
            @endif
            <a class="mt-2 inline-block text-sm text-blue-700 underline" href="{{ route('admin.native-recovery.index', array_filter(['job' => $job, 'review' => request('review')]), absolute: false) }}">Refresh Status</a>
        @endif
        <div class="mt-4 flex justify-end"><button type="button" data-native-progress-close class="{{ $button }}">{{ $trackedBusy ? 'Hide progress' : (in_array($state, ['complete', 'failed'], true) ? 'Done' : 'Hide progress') }}</button></div>
    </dialog>

    <div class="space-y-4" data-native-cards>
    <section class="rounded-xl border border-slate-200 bg-white p-4" data-native-step="1">
        <h2 class="font-semibold">Step 1 · Select backup @if ($selectionDone)<span class="ml-2 text-sm text-emerald-700">Completed</span>@endif</h2>
        @if ($selectionDone)
            <p class="mt-2 text-sm">Original backup {{ $registered ? '#'.data_get($registered->payload, 'asdig_migration.source_operation_id', '—').' · '.$registered->account_username : '#'.($report['backup_id'] ?? 'selected').' · '.($report['username'] ?? 'Inspection completed') }}</p>
            <details class="mt-3"><summary class="cursor-pointer text-sm text-blue-700">View backup selection history / choose another backup</summary>
        @endif
    <section class="rounded-xl border border-slate-200 bg-white p-5" data-native-list>
        <h3 class="font-semibold">Deleted accounts and original backups</h3>
        <p class="mt-2 text-sm text-slate-600">Deleted accounts grouped by username. Expand Original backups to select a source. Prepared restore backups have separate IDs and are shown above when account setup completes. Backup files are verified when inspected.</p>
        <style>
            [data-native-filters] {grid-template-columns: minmax(0, 1fr)}
            [data-native-filters] label {min-width:0}
            [data-native-filters] :is(input:not([type="hidden"]),select,[data-native-reset]) {box-sizing:border-box;height:38px!important;min-height:38px!important}
            [data-native-reset] {display:flex;align-items:center;justify-content:center;white-space:nowrap;padding:8px 12px!important;font-size:14px!important}
            @media(min-width:640px) {[data-native-filters] {grid-template-columns:repeat(2,minmax(0,1fr))}}
            @media(min-width:1100px) {[data-native-filters] {grid-template-columns:minmax(0,1.5fr) minmax(0,1.15fr) minmax(0,1fr) minmax(100px,.65fr) auto}}
        </style>
        <form method="get" action="{{ route('admin.native-recovery.index', absolute: false) }}" data-native-filters class="mt-3 grid items-end gap-3">
            @if ($job)<input type="hidden" name="job" value="{{ $job }}">@endif
            @if (request('review'))<input type="hidden" name="review" value="{{ request('review') }}">@endif
            <label class="text-sm">Search account<input name="search" value="{{ request('search') }}" placeholder="Username" class="{{ $control }}"></label>
            <label class="text-sm">Backup availability<select name="availability" class="{{ $control }}"><option value="">All backups</option><option value="available" @selected(request('availability') === 'available')>Backup recorded</option><option value="missing" @selected(request('availability') === 'missing')>No backup recorded</option></select></label>
            <label class="text-sm">Account status<select name="account_status" class="{{ $control }}"><option value="">All accounts</option><option value="absent" @selected(request('account_status') === 'absent')>Not present</option><option value="existing" @selected(request('account_status') === 'existing')>Already exists</option></select></label>
            <label class="text-sm">Entries per page<select name="per_page" class="{{ $control }}">@foreach ([10,25,50] as $size)<option value="{{ $size }}" @selected((int) request('per_page',10) === $size)>{{ $size }}</option>@endforeach</select></label>
            <a aria-label="Reset filters" data-native-page data-native-reset class="rounded-lg border border-slate-300 bg-white text-blue-700 hover:bg-blue-50" href="{{ route('admin.native-recovery.index', array_filter(['job' => $job, 'review' => request('review')]), absolute: false) }}">Reset</a>
        </form>
        <p data-native-list-message class="mt-2 text-sm" role="status"></p>
        <div class="mt-3 overflow-auto rounded-lg border border-slate-200" style="max-height: min(55vh, 520px); scrollbar-gutter: stable;" tabindex="0" role="region" aria-label="Deleted account history table">
            <table class="w-full text-left text-sm">
                <thead class="sticky top-0 z-10 bg-slate-50 text-slate-600"><tr><th class="px-3 py-2">Account</th><th class="px-3 py-2">Last deletion (UTC)</th><th class="px-3 py-2">Current account</th><th class="px-3 py-2">Original backups</th></tr></thead>
                <tbody class="divide-y divide-slate-200">
                @forelse ($deletedAccounts as $deleted)
                    <tr class="odd:bg-white even:bg-slate-50">
                        <td class="px-3 py-3">{{ $deleted->account_username }}</td>
                        <td class="whitespace-nowrap px-3 py-3">{{ $deleted->deleted_at ?? 'Not recorded' }}</td>
                        <td class="px-3 py-3">{{ $deleted->current_status ? 'Already exists · '.str_replace('_', ' ', $deleted->current_status) : 'Not present' }}</td>
                        <td class="px-3 py-3">
                        @if ($deleted->backup_count > 0)
                            <details><summary class="cursor-pointer text-blue-700">{{ $deleted->backup_count }} original backup(s)</summary>
                                <div class="mt-2 space-y-2">
                                @foreach ($retainedBackups->get($deleted->account_username, collect()) as $backup)
                                    <form method="post" action="{{ route('admin.native-recovery.store', 'inspect', absolute: false) }}" class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-2">
                                        @csrf<input type="hidden" name="backup" value="{{ $backup->id }}">
                                        <span>#{{ $backup->id }} · {{ $backup->created_at?->format('Y-m-d H:i') }} UTC</span>
                                        <button class="{{ $button }}" aria-label="Inspect backup #{{ $backup->id }} for {{ $deleted->account_username }}">Inspect Original Backup</button>
                                    </form>
                                @endforeach
                                </div>
                            </details>
                        @else
                            <span class="text-slate-500">No original backup recorded</span>
                        @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-3 py-4 text-slate-600">No deleted accounts match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3 flex items-center justify-between gap-3 text-sm">
            <span>Showing {{ $deletedAccounts->firstItem() ?? 0 }}–{{ $deletedAccounts->lastItem() ?? 0 }} of {{ $deletedAccounts->total() }} accounts</span>
            <div class="flex gap-3">
                @if ($deletedAccounts->previousPageUrl())<a data-native-page class="text-blue-700 underline" href="{{ $deletedAccounts->previousPageUrl() }}">Previous</a>@endif
                @if ($deletedAccounts->nextPageUrl())<a data-native-page class="text-blue-700 underline" href="{{ $deletedAccounts->nextPageUrl() }}">Next</a>@endif
            </div>
        </div>
        <details class="mt-4 border-t border-slate-200 pt-3">
            <summary class="cursor-pointer text-sm text-blue-700">Inspect another backup by ID</summary>
            <form method="post" action="{{ route('admin.native-recovery.store', 'inspect', absolute: false) }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf<label class="text-sm">Backup ID<input type="number" name="backup" required min="1" class="{{ $control }}"></label><button class="{{ $button }}">Inspect Backup</button>
            </form>
        </details>
    </section>
        @if ($selectionDone)</details>@endif
    </section>
    @if ($phase === 'verify' && $state === 'complete')
        <section class="rounded-xl border border-slate-200 bg-white p-4"><h2 class="font-semibold">Step 4 · Final verification</h2>
            @foreach ($report['verification'] ?? [] as $check => $result)<p class="mt-2 text-sm">{{ str_replace('_',' ',$check) }} · {{ str_replace('_',' ',$result) }}</p>@endforeach
            <a class="mt-3 inline-block text-blue-700 underline" href="{{ route('admin.backup-restore.index', ['review' => $report['review_id']], absolute: false) }}">Open detailed report and sign off</a>
        </section>
    @endif
    @if ($registered)
        <details class="rounded-xl border border-slate-200 bg-white p-4" data-native-step="2">
            <summary class="cursor-pointer font-semibold">Step 2 · Prepare account <span class="ml-2 text-sm text-emerald-700">Completed</span></summary>
            <p class="mt-2 text-sm">{{ $registered->account_username }} is ready. Restore backup #{{ $registered->id }} was prepared from the original backup.</p>
        </details>
    @elseif ($state === 'complete' && $phase === 'inspect' && $report)
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">Step 2 · Prepare account</h2>
            <p class="mt-2 text-sm">{{ $report['username'] }} · {{ $report['primary_domain'] }} · PHP {{ $report['php_version'] }}</p>

            <div class="mt-4 rounded-lg border border-slate-200 p-3" data-native-setup-confirm="{{ $job }}">
                <p class="text-sm">Proceed with recovery setup? A matching account will be reused. If none exists, a new account will be provisioned with a generated password, then the backup will be registered. This step does not restore files or replace existing credentials.</p>
                <button type="button" class="mt-3 {{ $button }}" data-native-setup-proceed>Proceed with recovery setup</button>
            </div>
            @if ($recoveryConflict)
                <p class="mt-3 text-sm text-red-700" role="alert">An account already uses this username or domain with different recovery settings. Resolve the mismatch before continuing; no account was provisioned.</p>
            @elseif (! $automaticProvision && ! $errors->any())
                <p class="mt-3 text-sm" role="status" data-native-auto-provision>No matching account exists. After confirmation, an account will be created with a generated password.</p>
            @endif
            @if($automaticProvision)
                <p class="mt-3 text-sm" role="status">Waiting for automatic provisioning, then backup registration. Keep this page open.</p>
                <div data-native-job data-native-auto-register data-url="{{ route('admin.native-recovery.status', $job, absolute: false) }}"></div>
            @endif
            <details class="mt-4 rounded-lg border border-slate-200 p-3">
                <summary class="cursor-pointer text-sm font-semibold">Advanced account setup</summary>
                <p class="mt-2 text-sm text-slate-600">Set a new Linux account password and review package limits. Resource restoration separately reviews retained SQL and mail ownership.</p>
                <form method="post" action="{{ route('admin.native-recovery.provision', absolute: false) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                    @csrf
                    <input type="hidden" name="inspection" value="{{ $job }}">
                    <label class="text-sm sm:col-span-2"><input type="checkbox" name="automatic_recovery" value="1" checked data-native-auto-password> Generate a password automatically and register the backup after provisioning.</label>

                    <label class="text-sm">Username<input name="username" readonly required value="{{ $report['username'] }}" class="{{ $control }}"></label>
                    <label class="text-sm">Primary domain<input name="primary_domain" readonly required value="{{ $report['primary_domain'] }}" class="{{ $control }}"></label>
                    <label class="text-sm">PHP version<input name="php_version" readonly required value="{{ $report['php_version'] }}" class="{{ $control }}"></label>
                    <label class="text-sm">Hosting package<select name="hosting_package_id" class="{{ $control }}">
                        <option value="">Server defaults</option>
                        @foreach ($packages as $package)<option value="{{ $package->id }}">{{ $package->name }}</option>@endforeach
                    </select></label>
                    <label class="text-sm">Contact name<input name="contact_name" required maxlength="120" value="{{ old('contact_name', $report['contact_name'] ?? '') }}" class="{{ $control }}"></label>
                    <label class="text-sm">Contact email<input type="email" name="contact_email" required value="{{ old('contact_email', $report['contact_email'] ?? '') }}" class="{{ $control }}"></label>
                    <label class="text-sm" data-native-manual-password hidden>New password<input type="password" name="password" minlength="12" maxlength="128" required disabled autocomplete="new-password" class="{{ $control }}"></label>
                    <label class="text-sm" data-native-manual-password hidden>Confirm password<input type="password" name="password_confirmation" minlength="12" maxlength="128" required disabled autocomplete="new-password" class="{{ $control }}"></label>
                    <div><button class="{{ $button }}">Provision Account</button></div>
                </form>
            </details>
            <details class="mt-3 text-sm"><summary class="cursor-pointer text-blue-700">Manual backup registration</summary>
            <form method="post" action="{{ route('admin.native-recovery.store', 'register', absolute: false) }}" class="mt-4 space-y-3">
                @csrf
                <input type="hidden" name="inspection" value="{{ $job }}">
                <label class="block text-sm">Provisioned destination account
                    <select name="account" required class="{{ $control }}">
                        <option value="">Select a matching account after provisioning finishes</option>
                        @foreach ($accounts as $account)
                            @if ($account->username === $report['username'] && $account->primary_domain === $report['primary_domain'] && $account->php_version === $report['php_version'])
                                <option value="{{ $account->id }}">{{ $account->username }} · {{ $account->primary_domain }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm"><input type="checkbox" name="confirmation" value="1" required> Register a verified backup copy against the destination account.</label>
                <button class="{{ $button }}">Register Recovery Backup</button>
            </form>
            </details>
        </section>
    @elseif ($phase === 'register')
        <section class="rounded-xl border border-slate-200 bg-white p-4"><h2 class="font-semibold">Step 2 · Prepare account</h2><p class="mt-2 text-sm">{{ $state === 'failed' ? 'Setup stopped. Review recovery progress for the error.' : 'Registering the backup for the destination account…' }}</p></section>
    @endif
    @if ($registered)
        <section class="rounded-xl border border-slate-200 bg-white p-4" data-native-step="3">
            @if ($restoreReport)
                <details><summary class="cursor-pointer font-semibold">Step 3 · Review backup <span class="ml-2 text-sm text-emerald-700">Completed</span></summary>
            @else
                <h2 class="font-semibold">Step 3 · Review backup</h2>
            @endif
            <p class="mt-2 text-sm">Restore backup #{{ $registered->id }} → {{ $registered->account_username }}. Review checks its contents before you choose what to restore.</p>
            @if ($restoreReport)
                <p class="mt-2 text-sm">{{ $restoreReport['consistency'] ?? '' }}</p>
                <div class="mt-3 overflow-auto" style="max-height:240px"><table class="w-full text-left text-sm"><thead><tr><th class="p-2">Component</th><th class="p-2">Checksum</th></tr></thead><tbody>
                @foreach ($restoreReport['components'] ?? [] as $component)<tr class="border-t"><td class="p-2">{{ $component['name'] }}</td><td class="p-2">{{ $component['checksum'] ?? 'Not reported' }}</td></tr>@endforeach
                </tbody></table></div></details>
            @elseif ($restoreReview)
                <p class="mt-3 text-sm" role="status">Review #{{ $restoreReview->id }} · {{ $restoreReview->status }} · {{ $restoreReview->message }}</p>
                @if ($restoreReview->status === 'failed')<p class="mt-2 text-sm">The review stopped. Check the result before starting a new review.</p>@endif
            @endif
            @if (! $restoreReview || $restoreReview->status === 'failed')
                <form method="post" data-native-restore-action="review" action="{{ route('admin.backup-restore.review', $registered, absolute: false) }}" class="mt-3">@csrf<button class="{{ $button }}">Review backup and continue</button></form>
            @endif
        </section>
        @if ($restoreReport)
            <section class="rounded-xl border border-slate-200 bg-white p-4" data-native-step="4">
                <h2 class="font-semibold">Step 4 · Restore and finish</h2>
                @if ($restoreOperation)
                    <p class="mt-2 text-sm font-medium {{ $restoreOperation->status === 'succeeded' ? 'text-emerald-700' : 'text-amber-800' }}">Restore #{{ $restoreOperation->id }} · {{ $restoreOperation->status === 'succeeded' ? 'Selected data restored' : ucfirst($restoreOperation->status) }}</p>
                    <p class="mt-2 text-sm">{{ $restoreOperation->message }}</p>
                    @foreach (data_get($restoreOperation->payload, 'component_restore.steps', []) as $component => $result)<p class="mt-2 text-sm">{{ $component }} · {{ $result['status'] ?? 'unknown' }} · {{ $result['message'] ?? '' }}</p>@endforeach
                    @if ($restoreOperation->status === 'succeeded')
                        <p class="mt-3 text-sm">Verify application access, database records, mail delivery, DNS and HTTPS before moving traffic.</p>
                        <a class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.backup-restore.index', ['review' => $restoreReview->id], absolute: false) }}">Open detailed report and final verification</a>
                        <a class="ml-3 mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.native-recovery.index', absolute: false) }}">Start another recovery</a>
                    @endif
                @endif
                @if (! $restoreOperation || $restoreOperation->status === 'failed')
                    @include('backup-restore-components', ['report' => $restoreReport, 'review' => $restoreReview, 'pendingOperation' => $pendingRestore, 'componentOperations' => collect(), 'dnsZones' => collect()])
                @endif
                @if ($pendingRestore)<p class="mt-3 text-sm">Operation #{{ $pendingRestore->id }} is in progress. This card updates automatically.</p>@endif
            </section>
        @endif
    @endif

    </div>
</div>
<script src="{{ asset('asdesk-native-recovery.js') }}?v={{ hash_file('sha256', public_path('asdesk-native-recovery.js')) }}" defer></script>
@endsection
