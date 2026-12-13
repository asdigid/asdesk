<div class="mb-6 rounded-xl border border-blue-100 bg-blue-50 p-5 text-sm leading-6 text-blue-900">
    <p class="font-semibold">How package settings apply</p>
    <p class="mt-2">Accounts capture resource settings at assignment. PHP-FPM limits apply per pool or worker. ASDesk checks additional domain, database, and mailbox allowances at creation. Disk limits require configured filesystem quota enforcement.</p>
    <p class="mt-2">Bandwidth, FTP accounts, and total Linux processes are recorded allowances. Backup preferences supply a default for scheduling. SSH access is configured separately on each account.</p>
    <p class="mt-2">Open <a class="underline" href="{{ route('admin.account-limits.index', absolute: false) }}">Account Limits</a> to review an account’s captured settings.</p>
</div>
