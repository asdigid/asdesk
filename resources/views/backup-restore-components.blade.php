<section class="mb-6 space-y-4">
    <h3 class="font-semibold">{{ ($migrationMode ?? false) ? 'Choose what to copy to this server' : 'Restore selected account components' }}</h3>
    <p class="text-sm text-slate-600">{{ ($migrationMode ?? false) ? 'Archived subdomains and addon domains are created first so their mail resources can pass ownership checks. Database and mailbox destinations are checked before copying. Database dumps use the selected names, and mailbox messages are copied into separate folders. Primary website files are copied with automatic suspension and recovery checks. Stop account jobs and close its SSH sessions before selecting website files.' : 'Archived subdomains and addon domains are recreated first so their mail resources can pass ownership checks. Database and mailbox destinations are checked before imports begin. Database dumps restore into the selected names, and mailbox messages are recovered into separate folders. Primary website files are restored with automatic suspension and recovery checks. Stop account jobs and close its SSH sessions before selecting website restoration.' }}</p>
    @if (! empty($report['resources']))
        <details class="rounded-lg border border-slate-200 p-3 text-sm">
            <summary class="cursor-pointer font-medium">Archived access and mail inventory</summary>
            @foreach (['sql_users' => 'SQL users', 'mail_domains' => 'Mail domains', 'mailboxes' => 'Mailboxes', 'aliases' => 'Aliases'] as $key => $label)
                <p class="mt-2 font-medium">{{ $label }} · {{ count($report['resources'][$key] ?? []) }}</p>
                <p class="break-words text-slate-600">{{ implode(', ', $report['resources'][$key] ?? []) }}</p>
            @endforeach
        </details>
    @endif
    @if (! $pendingOperation && $review->account)
        <form data-restore-action="components" method="post" action="{{ route('admin.backup-restore.components', $review, absolute: false) }}" class="space-y-4">
            @csrf
            @if ($migrationMode ?? false)<input type="hidden" name="migration" value="1">@endif
            @if (! empty($report['resources']['sql_users']))
                <label class="block text-sm"><input type="checkbox" name="restore_access" value="1"> {{ ($migrationMode ?? false) ? 'Copy archived SQL users and map their database grants to the selected destination databases.' : 'Restore archived SQL users and map their database grants to the selected destination databases.' }}</label>
            @endif
            @if (! empty($report['resources']['mail_domains']))
                <label class="block text-sm"><input type="checkbox" name="restore_mail_resources" value="1"> {{ ($migrationMode ?? false) ? 'Copy mail domains, mailboxes, and aliases from this backup, and recover verified resources retained from a deleted account.' : 'Recreate missing mail domains, mailboxes, and aliases, and recover verified resources retained from a deleted account.' }}</label>
            @endif
            <label class="block text-sm"><input type="checkbox" name="replace_credentials" value="1"> Replace differing passwords, SQL access profiles, and mail routing with the reviewed backup values. Existing resources must pass ownership checks.</label>
                @if (array_key_exists('missing_primary_restore', $report) && ! $report['missing_primary_restore'])
                    @if (! empty($report['file_restore_websites']))
                        <div class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                            <p>The primary website directory already exists and this account has additional websites. Full website replacement is unavailable here. Check both options to add missing files safely.</p>
                            <label class="flex items-start gap-2"><input type="checkbox" name="website" value="1" class="mt-1"> Select the website component.</label>
                            <label class="flex items-start gap-2"><input type="checkbox" name="restore_missing_files" value="1" class="mt-1"> Add only files that are missing from the registered website directories. Existing files are preserved.</label>
                            <p>Missing files are available for: {{ implode(', ', array_keys($report['file_restore_websites'])) }}.</p>
                        </div>
                    @else
                        <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">The primary website directory already exists and this account has additional websites. Full website replacement is unavailable; no missing website files were found in this backup.</p>
                    @endif
                @else
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="website" value="1" class="mt-1"> {{ ($migrationMode ?? false) ? 'Copy the primary website files to this server and preserve its current files for recovery.' : 'Replace the primary website files and preserve the previous website for recovery.' }}</label>
                @endif
            @if (! empty($report['archived_websites']))
                <label class="block text-sm"><input type="checkbox" name="restore_website_domains" value="1" @checked($report['staged_migration'] ?? false)> Recreate missing subdomains and addon domains and restore their website files.</label>
                <p class="break-words text-sm text-slate-600">{{ implode(', ', array_keys($report['archived_websites'])) }}. Existing website directories are preserved.</p>
            @endif
            @if (! empty($report['custom_dns_record_count']))
                <label class="block text-sm"><input type="checkbox" name="restore_custom_dns" value="1" @checked(! ($migrationMode ?? false) && ($report['staged_migration'] ?? false))> {{ ($migrationMode ?? false) ? 'Copy custom DNS TXT records into this server’s managed zone' : 'Restore custom DNS TXT records' }} ({{ $report['custom_dns_record_count'] }}).</label>
            @endif
            <fieldset class="space-y-3 rounded-lg border border-slate-200 p-3">
                <legend class="px-1 text-sm font-medium">Databases</legend>
                <p class="text-xs text-slate-600">{{ ($migrationMode ?? false) ? 'Select a database to copy. Keeping its original name stops safely if that name already exists on this server. Or enter a new suffix for its destination name. Assign application SQL users and update connection settings after copying.' : 'Select a database to restore it. Restore as is keeps its original database name; it stops safely if that name already exists on the destination. Or enter a new suffix to restore it under a different name. Assign application SQL users and update connection settings after restoration.' }}</p>
                <label class="flex items-center gap-2 text-sm font-medium"><input type="checkbox" data-restore-select-all="databases"> {{ ($migrationMode ?? false) ? 'Copy all databases using their current names' : 'Select all databases as is' }}</label>
                @foreach ($report['components'] as $component)
                    @if (preg_match('/\A([a-z][a-z0-9_]{2,63})\.sql\z/', $component['name'], $match))
                        <div class="rounded-lg bg-slate-50 p-3">
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="databases_as_is[]" value="{{ $match[1] }}" data-restore-database-as-is> {{ ($migrationMode ?? false) ? 'Copy' : 'Restore' }} {{ $match[1] }} using its original name</label>
                                <label class="mt-2 block text-xs text-slate-600">{{ ($migrationMode ?? false) ? 'Or copy it under new destination name' : 'Or use new destination name' }} {{ $review->account->username }}_SUFFIX
                                <input name="databases[{{ $match[1] }}]" pattern="[a-z][a-z0-9_]{0,31}" maxlength="32" placeholder="New suffix (leave blank to skip)" data-restore-database-suffix class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            </label>
                        </div>
                    @endif
                @endforeach
            </fieldset>
            <fieldset class="space-y-3 rounded-lg border border-slate-200 p-3">
                <legend class="px-1 text-sm font-medium">Mailbox messages</legend>
                <label class="flex items-center gap-2 text-sm font-medium"><input type="checkbox" data-restore-select-all="mailboxes"> {{ ($migrationMode ?? false) ? 'Copy all archived mailboxes' : 'Select all archived mailboxes' }}</label>
                <p class="text-xs text-slate-600">Mailboxes that do not already exist must be included with “Recreate missing mail domains, mailboxes, and aliases” above.</p>
                @foreach ($report['components'] as $component)
                    @if (preg_match('/\Amail-(.+@.+)\.tar\.gz\z/', $component['name'], $match))
                        <label class="block text-sm">
                            <input type="checkbox" name="mailboxes[]" value="{{ $match[1] }}" data-restore-mailbox>
                            {{ $match[1] }}
                            @if (! in_array($match[1], $activeMailboxes, true))
                                <span class="text-amber-800">Select mail resource recovery to recreate this mailbox, or activate it in Mail Accounts.</span>
                            @endif
                        </label>
                    @endif
                @endforeach
            </fieldset>
            <p class="text-sm text-amber-800">Each completed component is retained if a later step fails. Review the results and destination resources before retrying. Account passwords are set during provisioning. Verify recovered websites, DNS, HTTPS, and custom service settings before cutover.</p>
            <label class="block text-sm">Type {{ ($migrationMode ?? false) ? 'COPY' : 'RESTORE' }} to confirm
                <input name="confirmation" required pattern="{{ ($migrationMode ?? false) ? 'COPY' : 'RESTORE' }}" autocomplete="off" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <label class="block text-sm"><input type="checkbox" name="acknowledge" value="1" required> I reviewed the destinations, component coverage, and website replacement.</label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ ($migrationMode ?? false) ? 'Copy selected items to this server' : 'Restore Selected Components' }}</button>
        </form>
    @endif

    @foreach ($componentOperations as $operation)
        <article class="rounded-lg border border-slate-200 p-3 text-sm">
            <h4 class="font-semibold">Restore #{{ $operation->id }} · {{ ucfirst($operation->status) }}</h4>
            @foreach (data_get($operation->payload, 'component_restore.steps', []) as $key => $step)
                <p class="mt-1">{{ $key }} · {{ ucfirst($step['status']) }} @if (! empty($step['message'])) · {{ $step['message'] }} @endif</p>
            @endforeach
            @if (data_get($operation->payload, 'component_restore.verification'))
                <dl class="mt-3 space-y-1">
                    @foreach (data_get($operation->payload, 'component_restore.verification', []) as $check => $result)
                        <div><dt class="inline font-medium">{{ str_replace('_', ' ', $check) }}</dt><dd class="inline"> · {{ str_replace('_', ' ', $result) }}</dd></div>
                    @endforeach
                </dl>
            @endif
            @if ($operation->status === 'succeeded')
                <form method="post" action="{{ route('admin.native-recovery.store', 'verify', absolute: false) }}" class="mt-3">
                    @csrf
                    <input type="hidden" name="restore" value="{{ $operation->id }}">
                    <button class="rounded-lg border border-blue-200 px-3 py-2 text-blue-700">Refresh Final Verification</button>
                </form>
                @if (data_get($operation->payload, 'recovery_signoff.verified_at'))
                    <p class="mt-3 font-medium text-emerald-700">Operator sign-off recorded · {{ data_get($operation->payload, 'recovery_signoff.verified_at') }}</p>
                @elseif (data_get($operation->payload, 'component_restore.verification.website_runtime') === 'verified')
                    <form method="post" action="{{ route('admin.backup-restore.signoff', $operation, absolute: false) }}" class="mt-3 space-y-2">
                        @csrf
                        <label class="block"><input type="checkbox" name="application" value="1" required> Application logins and known database records verified.</label>
                        <label class="block"><input type="checkbox" name="mail" value="1" required> Required mailbox access, forwarding, and send/receive checks completed.</label>
                        <label class="block"><input type="checkbox" name="dns_ssl" value="1" required> Public DNS and HTTPS verified after cutover.</label>
                        <label class="block">Type VERIFIED<input name="confirmation" required pattern="VERIFIED" autocomplete="off" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2"></label>
                        <button class="rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white">Sign Off Recovery</button>
                    </form>
                @endif
            @endif
            <a data-restore-progress class="mt-2 inline-block text-blue-700 underline" href="{{ route('admin.account-operations.show', $operation, absolute: false) }}">View Progress</a>
        </article>
    @endforeach

    @if ($dnsZones->isNotEmpty())
        <h4 class="text-sm font-semibold">DNS review</h4>
        <p class="text-sm text-slate-600">Open each zone to preview the archived records and confirm the diff before applying.</p>
        <div class="flex flex-wrap gap-3">
            @foreach ($dnsZones as $zone)
                <a class="text-sm text-blue-700 underline" href="{{ route('admin.dns.zones.show', ['dns_zone' => $zone->id, 'account_review' => $review->id], absolute: false) }}">{{ $zone->name }}</a>
            @endforeach
        </div>
    @endif
    <p class="text-sm text-slate-600">After restoring, verify database access, application data, mail delivery, DNS, and SSL before moving traffic.</p>
</section>
