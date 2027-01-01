<section class="space-y-5">
    <div>
        <h3 class="font-semibold">Copy by domain</h3>
        <p class="mt-2 text-sm text-slate-600">Complete one domain at a time. Start with the primary domain, then copy each additional domain or subdomain in its own operation. Each operation can include that domain’s website files, mail, and DNS, plus any database dumps you assign to it.</p>
        <p class="mt-2 text-sm text-slate-600">Database dumps are stored at account level in this backup, so ASDesk cannot tell which domain uses each one. Assign a dump to the domain that owns the application. A dump copied in an earlier domain process is marked below; leave it out if both domains use the same database.</p>
        @unless (array_key_exists('custom_dns_by_domain', $report))
            <p class="mt-2 text-sm text-amber-800">Run a fresh backup review to show custom TXT records under each domain.</p>
        @endunless
    </div>

    @php
        $domainSteps = $restoreDomains->values()->map(function (array $domainStep, int $stepIndex) use ($componentOperations, $pendingOperation, $restoreDomains): array {
            $domainOperation = $componentOperations->first(fn ($operation) => data_get($operation->payload, 'changes.restore_domain') === $domainStep['name']);
            $previousDomain = $stepIndex > 0 ? $restoreDomains->values()->get($stepIndex - 1)['name'] : null;
            $previousOperation = $previousDomain === null ? null : $componentOperations->first(fn ($operation) =>
                data_get($operation->payload, 'changes.restore_domain') === $previousDomain);
            $previousComplete = $previousDomain === null || $previousOperation?->status === 'succeeded';
            $pendingDomain = $pendingOperation && $pendingOperation->action === 'restore_components'
                ? data_get($pendingOperation->payload, 'changes.restore_domain') : null;
            $status = $pendingOperation
                ? ($pendingDomain === $domainStep['name'] ? 'copying' : 'locked')
                : ($domainOperation?->status === 'succeeded' ? 'completed'
                    : ($domainOperation?->status === 'failed' ? 'failed' : ($previousComplete ? 'ready' : 'locked')));

            return ['domain' => $domainStep, 'operation' => $domainOperation, 'previous' => $previousDomain,
                'previous_complete' => $previousComplete, 'status' => $status];
        });
        $activeDomainIndex = $domainSteps->search(fn (array $step): bool => $step['status'] !== 'completed');
        $activeDomainIndex = $activeDomainIndex === false ? max(0, $domainSteps->count() - 1) : $activeDomainIndex;
        $domainStepLabels = ['locked' => 'Locked', 'ready' => 'Ready', 'copying' => 'Copying', 'completed' => 'Completed', 'failed' => 'Failed'];
    @endphp

    <section data-domain-stepper class="space-y-4" aria-label="Domain copy steps">
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach ($domainSteps as $stepIndex => $step)
                @php
                    $stepDomain = $step['domain'];
                    $stepStatus = $step['status'];
                    $stepLabel = $stepDomain['kind'] === 'primary' ? 'Primary domain' : ucfirst($stepDomain['kind']);
                    $stepStatusStyle = match ($stepStatus) {
                        'completed' => 'bg-emerald-50 text-emerald-800',
                        'failed' => 'bg-rose-50 text-rose-800',
                        'copying' => 'bg-amber-50 text-amber-800',
                        'locked' => 'bg-slate-100 text-slate-500',
                        default => 'bg-blue-50 text-blue-800',
                    };
                @endphp
                <button type="button" data-domain-step="{{ $stepIndex }}" aria-controls="domain-panel-{{ $stepIndex }}"
                    @if ($stepIndex === $activeDomainIndex) aria-current="step" @endif
                    @disabled($stepStatus === 'locked' || ($pendingOperation && $stepIndex !== $activeDomainIndex))
                    class="flex min-w-0 items-center justify-between gap-3 rounded-lg border border-slate-200 bg-white px-3 py-3 text-left hover:border-blue-400 disabled:cursor-not-allowed disabled:opacity-60 {{ $stepIndex === $activeDomainIndex ? 'border-blue-600 bg-blue-50' : '' }}">
                    <span class="min-w-0"><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Step {{ $stepIndex + 1 }} · {{ $stepLabel }}</span><span class="mt-1 block truncate text-sm font-semibold text-slate-800">{{ $stepDomain['name'] }}</span></span>
                    <span class="shrink-0 rounded-full px-2 py-1 text-xs font-medium {{ $stepStatusStyle }}">{{ $domainStepLabels[$stepStatus] }}</span>
                </button>
            @endforeach
        </div>

    @foreach ($domainSteps as $index => $step)
        @php
            $restoreDomain = $step['domain'];
            $domainName = $restoreDomain['name'];
            $isPrimary = $restoreDomain['kind'] === 'primary';
            $missingFiles = $report['file_restore_websites'][$domainName] ?? [];
            $canReplacePrimary = $isPrimary && (! array_key_exists('missing_primary_restore', $report) || $report['missing_primary_restore']);
            $canRecreateDomain = ! $isPrimary && isset($report['archived_websites'][$domainName])
                && ! isset($report['restorable_websites'][$domainName]);
            $mailDomainPresent = in_array($domainName, $report['resources']['mail_domains'] ?? [], true);
            $domainMailboxes = collect($report['resources']['mailboxes'] ?? [])
                ->filter(fn ($address) => str_ends_with(strtolower($address), '@'.strtolower($domainName)));
            $dnsRecordCount = $report['custom_dns_by_domain'][$domainName] ?? 0;
            $dnsZone = $dnsZones->firstWhere('name', $domainName);
            $domainOperation = $step['operation'];
            $previousDomain = $step['previous'];
            $previousDomainComplete = $step['previous_complete'];
            $previousDomainNames = $restoreDomains->take($index)->pluck('name')->all();
            $previouslyCopiedDatabases = $componentOperations
                ->filter(fn ($operation) => $operation->status === 'succeeded'
                    && in_array(data_get($operation->payload, 'changes.restore_domain'), $previousDomainNames, true))
                ->flatMap(fn ($operation) => array_keys(data_get($operation->payload, 'changes.databases', [])))
                ->unique();
        @endphp
        <article id="domain-panel-{{ $index }}" data-domain-panel="{{ $index }}" aria-labelledby="domain-step-label-{{ $index }}" @if ($index !== $activeDomainIndex) hidden @endif class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p id="domain-step-label-{{ $index }}" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Process {{ $index + 1 }} · {{ $isPrimary ? 'Primary domain' : ucfirst($restoreDomain['kind']) }}</p>
                    <h4 class="mt-1 text-lg font-semibold">{{ $domainName }}</h4>
                </div>
                @if ($pendingOperation)
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-medium text-amber-800">Wait for operation #{{ $pendingOperation->id }}</span>
                @elseif ($domainOperation)
                    <span class="rounded-full px-3 py-1 text-xs font-medium {{ $domainOperation->status === 'succeeded' ? 'bg-emerald-50 text-emerald-800' : ($domainOperation->status === 'failed' ? 'bg-rose-50 text-rose-800' : 'bg-slate-100 text-slate-700') }}">Last process: {{ $domainOperation->status }}</span>
                @endif
            </div>

            @if ($pendingOperation)
                <a data-restore-progress data-restore-review="false" class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('admin.account-operations.show', $pendingOperation, absolute: false) }}">View current operation</a>
            @elseif (! $previousDomainComplete)
                <p class="mt-3 text-sm text-amber-800">Complete {{ $previousDomain }} first. This domain will unlock after its process succeeds.</p>
            @else
                <form data-restore-action="components" method="post" action="{{ route('admin.backup-restore.components', $review, absolute: false) }}" class="mt-4 space-y-4 border-t border-slate-100 pt-4">
                    @csrf
                    <input type="hidden" name="migration" value="1">
                    <input type="hidden" name="restore_domain" value="{{ $domainName }}">

                    <fieldset class="space-y-3 rounded-lg border border-slate-200 p-3">
                        <legend class="px-1 text-sm font-semibold">Website files</legend>
                        @if ($canReplacePrimary)
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="website" value="1" class="mt-1"> Replace the primary website directory from this backup.</label>
                            <p class="text-xs text-amber-800">Current files absent from the backup will be removed. The previous directory is retained for recovery.</p>
                        @elseif (count($missingFiles) > 0)
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="restore_missing_files" value="1" class="mt-1"> Add only files missing from this domain’s registered website directory; keep existing files.</label>
                            <p class="text-xs text-slate-600">{{ count($missingFiles) }} missing files are available.</p>
                        @elseif ($canRecreateDomain)
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="restore_website_domains" value="1" class="mt-1"> Recreate {{ $domainName }} and restore its website files.</label>
                            <p class="text-xs text-slate-600">The existing website directory, if present, is preserved.</p>
                        @else
                            <p class="text-sm text-slate-600">No safe website file restore is available for this domain in the reviewed backup.</p>
                        @endif
                    </fieldset>

                    @if (! empty($report['resources']['sql_users']))
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="restore_access" value="1" class="mt-1"> Copy archived SQL users and map their grants to database dumps selected for this domain.</label>
                        <p class="text-xs text-slate-600">Skip this if this domain shares a database and its grants were restored in an earlier process.</p>
                    @endif

                    @if ($mailDomainPresent)
                        <fieldset class="space-y-3 rounded-lg border border-slate-200 p-3">
                            <legend class="px-1 text-sm font-semibold">Mail for {{ $domainName }}</legend>
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="restore_mail_resources" value="1" class="mt-1"> Copy this domain’s mail domain, mailbox settings, and aliases.</label>
                            <input type="hidden" name="mail_domain_scope" value="{{ $domainName }}">
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="replace_credentials" value="1" class="mt-1"> Replace differing passwords and mail routing with the reviewed backup values.</label>
                        </fieldset>
                    @endif

                    @if (! $domainMailboxes->isEmpty())
                        <fieldset class="space-y-3 rounded-lg border border-slate-200 p-3">
                            <legend class="px-1 text-sm font-semibold">Mailbox messages for {{ $domainName }}</legend>
                            <label class="flex items-center gap-2 text-sm font-medium"><input type="checkbox" data-restore-select-all="mailboxes"> Copy all archived mailboxes for this domain</label>
                            @foreach ($domainMailboxes as $address)
                                <label class="block text-sm"><input type="checkbox" name="mailboxes[]" value="{{ $address }}" data-restore-mailbox> {{ $address }}</label>
                            @endforeach
                        </fieldset>
                    @endif

                    @php
                        $domainDatabases = collect($report['components'] ?? [])->filter(fn ($component) => preg_match('/\A([a-z][a-z0-9_]{2,63})\.sql\z/', $component['name']));
                    @endphp
                    @if ($domainDatabases->isNotEmpty())
                        <fieldset class="space-y-3 rounded-lg border border-slate-200 p-3">
                            <legend class="px-1 text-sm font-semibold">Database dumps assigned to {{ $domainName }}</legend>
                            <p class="text-xs text-slate-600">Choose only databases used by this domain. If the original destination name already exists, migration picks the first free _mig, _mig2, or later suffix.</p>
                            <label class="flex items-center gap-2 text-sm font-medium"><input type="checkbox" data-restore-select-all="databases"> Copy all listed database dumps for this domain</label>
                            @foreach ($domainDatabases as $component)
                                @php
                                    preg_match('/\A([a-z][a-z0-9_]{2,63})\.sql\z/', $component['name'], $match);
                                    $databaseWasCopied = $previouslyCopiedDatabases->contains($match[1]);
                                    $previousCopy = $databaseWasCopied ? $componentOperations->first(fn ($operation) =>
                                        $operation->status === 'succeeded'
                                        && in_array(data_get($operation->payload, 'changes.restore_domain'), $previousDomainNames, true)
                                        && array_key_exists($match[1], data_get($operation->payload, 'changes.databases', []))) : null;
                                    $previousSuffix = $previousCopy ? data_get($previousCopy->payload, 'changes.databases.'.$match[1]) : null;
                                    $previousDestination = $review->account->username.'_'.($previousSuffix ?? '');
                                @endphp
                                <div class="rounded-lg bg-slate-50 p-3">
                                    @if ($databaseWasCopied)
                                        <p class="text-sm font-medium">{{ $match[1] }} was already copied as {{ $previousDestination }} in an earlier domain process.</p>
                                        <p class="mt-1 text-xs text-slate-600">Leave it out if this domain uses the same database. To make a separate copy, enter a new suffix below.</p>
                                    @else
                                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="databases_as_is[]" value="{{ $match[1] }}" data-restore-database-as-is> Copy {{ $match[1] }} using its original name</label>
                                    @endif
                                    <label class="mt-2 block text-xs text-slate-600">Or copy it under a new destination name {{ $review->account->username }}_SUFFIX
                                        <input name="databases[{{ $match[1] }}]" pattern="[a-z][a-z0-9_]{0,31}" maxlength="32" placeholder="New suffix (leave blank to skip)" data-restore-database-suffix class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                                    </label>
                                </div>
                            @endforeach
                        </fieldset>
                    @endif

                    @if ($dnsRecordCount > 0)
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="restore_custom_dns" value="1" class="mt-1"> Copy {{ $dnsRecordCount }} reviewed custom TXT records for {{ $domainName }}.</label>
                        <input type="hidden" name="restore_dns_domain" value="{{ $domainName }}">
                    @endif
                    @if ($dnsZone)
                        <a class="inline-block text-sm text-blue-700 underline" href="{{ route('admin.dns.zones.show', ['dns_zone' => $dnsZone->id, 'account_review' => $review->id], absolute: false) }}">Review the {{ $domainName }} DNS zone</a>
                    @endif
                    <p class="text-xs text-slate-600">The backup copy restores custom TXT records only. Review A, MX, CNAME, nameserver, and HTTPS settings in DNS management before cutover.</p>

                    <p class="text-xs text-amber-800">This operation handles only {{ $domainName }} and its selected components. Review database assignment and verify mail delivery, DNS, and HTTPS before moving traffic.</p>
                    <label class="block text-sm">Type COPY to confirm this domain’s selected items
                        <input name="confirmation" required autocomplete="off" pattern="COPY" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    </label>
                    <label class="flex items-start gap-2 text-sm text-slate-600"><input type="checkbox" name="acknowledge" value="1" required class="mt-1"> I reviewed the selected domain, destination resources, and recovery choices.</label>
                    <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Copy selected items for {{ $domainName }}</button>
                </form>
            @endif
        </article>
    @endforeach
    </section>
</section>
