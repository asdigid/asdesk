@extends('admin-layout')
@php($native = $mode === 'native')
@php($platform = $mode === 'cpanel' ? 'cPanel' : 'CWP')
@section('title', $native ? 'Account Recovery' : $platform.' Migration')
@section('content')
<section class="max-w-4xl space-y-5">
    <div>
        <h1 class="text-2xl font-semibold">{{ $native ? 'Account Recovery' : $platform.' Migration' }}</h1>
        <p class="mt-2 text-sm text-slate-600">{{ $native ? 'Verify an ASDesk backup and stage its components in a private directory.' : 'Review a website archive and stage regular files under an existing ASDesk account.' }}</p>
    </div>
    @if ($mode === 'cwp')
    <a class="text-sm text-blue-700 underline" href="{{ route('admin.migration.cwp', absolute: false) }}">Open CWP Migration</a>
    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 text-sm">
        <h2 class="text-base font-semibold">Run a checkpointed migration</h2>
        <p>Use the archive checksum and paths from the migration plan to prepare a root-owned mode-0600 JSON mapping. The package includes a template and the full step sequence.</p>
        <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-workflow-init /root/cwp-mapping.json
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-workflow /var/lib/asdig-agent/cwp-run-REPLACE_ME --step status</code></pre>
        <p>The workflow records component staging, imports, the DNS preview and apply operation IDs, publishing, rollback, readiness checks, and operator sign-off.</p>
    </section>
    @endif
    <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
        <h2 class="text-base font-semibold">Review the archive</h2>
        <p>Place the archive in a root-controlled directory on this server. Use a root-owned file with mode 0600.</p>
        @if ($native)
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py native-review /root/account.tar.gz</code></pre>
            <p>The report lists verified components and the archive SHA-256.</p>
        @elseif ($mode === 'cwp')
            <p>Run a migration plan for an existing target account. Replace 123 with its ASDesk account ID.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-plan /root/account.tar.gz --account 123</code></pre>
            <p>The report lists website directories, SQL dumps, Maildir paths and DNS candidates, along with the archive SHA-256 and target account. If the backup has multiple websites or a custom website directory, rerun with <code>--website-prefix 'ARCHIVE_PATH'</code> to select one.</p>
        @else
            <p>Use the exact website prefix inside the archive. For example, a cPanel archive can contain <code>cpmove-example/homedir/public_html</code>. CWP archive layouts can vary.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py {{ $mode }}-review /root/account.tar.gz \
  --website-prefix 'REPLACE_WITH_ARCHIVE_WEBSITE_PATH'</code></pre>
            <p>Review file counts, skipped links, and any database, mail, or DNS components detected.</p>
        @endif
    </section>
    <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
        <h2 class="text-base font-semibold">Stage the reviewed archive</h2>
        @if ($native)
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py native-stage /root/account.tar.gz \
  --sha256 'REPLACE_WITH_REVIEW_SHA256'</code></pre>
            <p>The command prints a root-only staging path. Website-file restore remains available from <a href="{{ route('admin.backup-restore.index') }}" class="text-blue-700 underline">Restore Backup</a>. Database, mail, DNS, and account metadata are staged for separate recovery.</p>
        @else
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py {{ $mode }}-stage /root/account.tar.gz \
  --website-prefix 'REPLACE_WITH_ARCHIVE_WEBSITE_PATH' --account 123 \
  --sha256 'REPLACE_WITH_REVIEW_SHA256'</code></pre>
            <p>Replace 123 with the target ASDesk hosting account ID. The command prints a private staging directory under the account’s home. Review the staged files before publishing. Databases, mail, and DNS require separate import.</p>
        @endif
    </section>
    @if ($mode === 'cwp')
        <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
            <h2 class="text-base font-semibold">Publish a reviewed website</h2>
            <p>Use a suspended target account with an empty document root. Review the staged website and its application configuration first. Publish reads from the original verified archive and retains the previous directory.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-website-publish /root/account.tar.gz \
  --account 123 --website-prefix 'REPLACE_WITH_REVIEWED_PATH' \
  --sha256 'REPLACE_WITH_REVIEW_SHA256' --confirm PUBLISH</code></pre>
            <p>The target stays suspended. Review the published files and configure application credentials before resuming it.</p>
            <h3 class="font-semibold">Roll back publishing</h3>
            <p>Use the journal directory printed by publishing. The target must be suspended and the retained original directory must still be empty. Rollback keeps the migrated files in the retained directory.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-website-rollback \
  /var/lib/asdig-agent/cwp-website-REPLACE_ME --confirm ROLLBACK</code></pre>
            <h3 class="font-semibold">Check the site before DNS cutover</h3>
            <p>After configuring the application and resuming the account, check local HTTP and HTTPS with the destination domain. The command reports response codes and certificate errors. It sends HEAD requests, leaves redirects for review, and uses the local listener before public DNS is changed.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-cutover-check --account 123</code></pre>
            <p>Use <code>--probe-path /health</code> if the site has a health endpoint that accepts HEAD.</p>
            <h3 class="font-semibold">Check public DNS after cutover</h3>
            <p>Compare public A, AAAA, and MX answers from two resolvers. ASDesk checks the A records against its configured IPv4 address and flags IPv6 answers for review. Check MX answers against your intended mail routing.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-public-dns-check --account 123</code></pre>
            <h3 class="font-semibold">Run the migration readiness report</h3>
            <p>Use <code>before</code> for local HTTPS verification or <code>after</code> to include public DNS. A passing web result is separate from the application data and mail delivery checks in the report.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-readiness --account 123 --phase after</code></pre>
        </section>
        <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
            <h2 class="text-base font-semibold">Stage a database, DNS zone, or mailbox</h2>
            <p>Use the exact component path and archive checksum from the migration plan. Select <code>database</code>, <code>dns</code>, or <code>mail</code>.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-component-stage /root/account.tar.gz \
  --account 123 --sha256 'REPLACE_WITH_REVIEW_SHA256' \
  --component database --component-path 'REPLACE_WITH_ARCHIVE_SQL_PATH'</code></pre>
            <p>The command prints a private payload directory and saves a receipt identifying the source and target.</p>
            <h3 class="font-semibold">Import a staged SQL dump</h3>
            <p>Use the staging directory, one level above <code>payload</code>. Choose a suffix for a new database. After import, grant the application access in SQL Manager.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-database-import \
  /var/lib/asdig-agent/cwp-component-REPLACE_ME --suffix migrated --confirm IMPORT</code></pre>
            <p>For a compatible single-database dump containing a database header, add <code>--source-database ORIGINAL_NAME</code>. Imports cover tables and data. SQL requiring views, routines, triggers, or events needs separate review.</p>
            <h3 class="font-semibold">Import a staged Maildir</h3>
            <p>Stage a <code>mail</code> component, then specify an active mailbox owned by the target account. Messages are combined in a separate recovery folder.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-mailbox-import \
  /var/lib/asdig-agent/cwp-component-REPLACE_ME --mailbox user@example.com --confirm IMPORT</code></pre>
            <h3 class="font-semibold">Import missing DNS records</h3>
            <p>Stage a <code>dns</code> component and choose an existing editable zone on the target account. Use your active ASDesk administrator ID. Replace 456 with the operation ID printed by the preview.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
stage=/var/lib/asdig-agent/cwp-component-REPLACE_ME
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-dns-preview "$stage" --zone example.com --administrator 1
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-dns-result "$stage" --zone example.com --administrator 1 --review 456</code></pre>
            <p>Wait for the preview to complete and read the diff. Then queue the reviewed changes.</p>
            <pre class="overflow-x-auto rounded bg-slate-50 p-3"><code>clear
/usr/bin/python3 /usr/local/libexec/asdig-agent/account_recovery.py cwp-dns-apply "$stage" --zone example.com --administrator 1 --review 456 --confirm RESTORE</code></pre>
        </section>
    @endif
</section>
@endsection
