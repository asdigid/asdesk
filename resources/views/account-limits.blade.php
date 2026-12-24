@extends('admin-layout')
@section('title', 'Account Limits')
@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-4">
    <div><h1 class="text-2xl font-semibold">Account Limits</h1><p class="mt-2 text-sm text-slate-600">Captured package limits and recorded usage. Database and mailbox counts are from panel inventory.</p></div>
    @if ($filtered)
        <a class="text-sm text-blue-700 underline" href="{{ route('admin.account-limits.index', absolute: false) }}">Show all accounts</a>
    @endif
</div>
<form class="mb-4 flex flex-wrap items-end gap-2" method="get" action="{{ route('admin.account-limits.index', absolute: false) }}">
    <label class="block text-sm">Account or domain <input class="mt-1 block rounded-lg border border-slate-300 p-2" name="search" value="{{ $search }}" maxlength="100"></label>
    <button class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Search</button>
</form>
<div class="overflow-auto rounded-xl border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="border-b border-slate-200 bg-slate-50"><tr><th class="p-4">Account</th><th class="p-4">Captured package</th><th class="p-4">Additional domains</th><th class="p-4">Databases</th><th class="p-4">Mailboxes</th><th class="p-4">Disk quota</th><th class="p-4">PHP-FPM</th>@foreach ($accountLimitExtensions as $extension)@foreach ($extension->headers() as $header)<th class="p-4">{{ $header }}</th>@endforeach @endforeach<th class="p-4">Recorded allowances</th></tr></thead>
        <tbody>
            @forelse ($accounts as $account)
                @php
                    $snapshot = $account->package_snapshot ?? [];
                    $rawQuota = $account->getRawOriginal('disk_quota_verification');
                    $quota = is_string($rawQuota) ? json_decode($rawQuota, true) : null;
                @endphp
                <tr class="border-b border-slate-200 align-top">
                    <td class="p-4"><a class="font-semibold text-blue-700 underline" href="{{ route('admin.hosting-accounts.show', $account, absolute: false) }}">{{ $account->username }}</a></td>
                    <td class="p-4">{{ $snapshot['name'] ?? 'Server defaults' }}@if (isset($snapshot['revision']))<p>Revision {{ $snapshot['revision'] }}</p>@endif</td>
                    @foreach (['additional_domains' => 'domains_limit', 'database_count' => 'databases_limit', 'mailbox_count' => 'mailboxes_limit'] as $count => $limit)
                        <td class="p-4">{{ $account->$count }} / {{ ($snapshot[$limit] ?? 0) ?: 'Unlimited' }}</td>
                    @endforeach
                    <td class="p-4">
                        <p>Package: {{ ($snapshot['disk_space_mb'] ?? 0) ? $snapshot['disk_space_mb'].' MiB' : 'Unlimited' }}</p>
                        <p>{{ isset($quota['hard_kib']) ? 'Last verified: '.($quota['hard_kib'] ? $quota['hard_kib'].' KiB' : 'Unlimited') : 'No verification recorded' }}</p>
                    </td>
                    <td class="p-4"><p>{{ $account->php_max_children ?? 'Default' }} workers</p><p>{{ $account->request_timeout ?? 'Default' }} timeout {{ $account->request_timeout ? '(seconds)' : '' }}</p><p>{{ $account->open_files ?? 'Default' }} open files</p></td>
                    @foreach ($accountLimitExtensions as $extension)
                        @foreach ($extension->values($account) as $value)
                            <td class="p-4">{{ $value }}</td>
                        @endforeach
                    @endforeach
                    <td class="p-4">
                        <p>Bandwidth: {{ ($snapshot['bandwidth_gb'] ?? 0) ? $snapshot['bandwidth_gb'].' GiB' : 'Unlimited' }}</p>
                        <p>FTP accounts: {{ ($snapshot['ftp_accounts_limit'] ?? 0) ?: 'Unlimited' }}</p>
                        <p>Processes: {{ $snapshot['process_limit'] ?? 'Default' }}</p>
                    </td>
                </tr>
            @empty
                <tr><td colspan="{{ 8 + collect($accountLimitExtensions)->sum(fn ($extension) => count($extension->headers())) }}" class="p-4 text-slate-600">No hosting accounts found.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<p class="mt-4 text-sm text-slate-600">Additional domain counts include pending and failed entries because they reserve a slot. Disk quota verification records the last applied limit. Bandwidth, FTP account, and total process allowances remain informational.</p>
<div class="mt-4">{{ $accounts->links() }}</div>
@endsection
