@extends('admin-layout')
@section('title', 'Reseller Accounts')
@section('content')
<template data-reseller-overview-template>
    <div data-reseller-modal-content data-reseller-overview>
        <div class="asdig-reseller-identity">
            <div><h2>{{ $reseller->name }}</h2><p>{{ $reseller->contact_email ?: 'No contact email' }}</p></div>
            <span class="asdig-reseller-status">{{ $reseller->archived_at ? 'Archived' : ($reseller->is_active ? 'Active' : 'Inactive') }}</span>
        </div>
        <nav class="asdig-reseller-tabs" aria-label="Reseller details">
            <span aria-current="page">Overview</span>
            <a data-reseller-modal href="{{ route('admin.resellers.settings', $reseller, absolute: false) }}">Settings</a>
        </nav>
        <dl class="asdig-reseller-details">
            <div><dt>Contact email</dt><dd>{{ $reseller->contact_email ?: 'Not set' }}</dd></div>
            <div><dt>Linked hosting account</dt><dd>{{ $reseller->hostingAccount?->username ?? 'Not linked' }}</dd></div>
            <div><dt>Reseller package</dt><dd>{{ $reseller->resellerPackage?->name ?? 'Custom limits' }}</dd></div>
            <div><dt>Assigned accounts</dt><dd>{{ $accounts->total() }} / {{ $reseller->account_limit ?: 'Unlimited' }}</dd></div>
            <div><dt>Remaining account slots</dt><dd>{{ $remaining ?? 'Unlimited' }}</dd></div>
            <div><dt>Active or awaiting SSL</dt><dd>{{ ($usage['active'] ?? 0) + ($usage['ssl_pending'] ?? 0) }}</dd></div>
            <div><dt>Suspended accounts</dt><dd>{{ $usage['suspended'] ?? 0 }}</dd></div>
            <div><dt>Disk quota</dt><dd>{{ $reseller->disk_quota_mb ? number_format($reseller->disk_quota_mb).' MiB' : 'Unlimited' }}</dd></div>
            <div><dt>Monthly bandwidth allowance</dt><dd>{{ $reseller->bandwidth_limit_gb ? number_format($reseller->bandwidth_limit_gb).' GiB' : 'Unlimited' }}</dd></div>
            @foreach (['disk' => ['Measured disk usage', 1048576, 'MiB'], 'bandwidth' => ['Measured monthly bandwidth', 1073741824, 'GiB']] as $metric => [$caption, $unit, $suffix])
                @php($reading = $usageReport[$metric])
                <div><dt>{{ $caption }}</dt><dd>{{ $reading['samples']->isEmpty() && $reading['total'] ? 'Unavailable' : number_format($reading['used'] / $unit, 2).' '.$suffix }}{{ $reading['complete'] ? '' : ' · Partial reading' }}@if ($reading['warning'])<span class="asdig-reseller-warning">Usage reached the {{ $reseller->usage_warning_percent }}% warning threshold.</span>@endif</dd></div>
            @endforeach
        </dl>
        <div data-reseller-overview-actions class="asdig-reseller-actions">
            <a data-reseller-modal href="{{ route('admin.resellers.edit', $reseller, absolute: false) }}" class="asdig-reseller-primary">Edit reseller</a>
            <a data-reseller-modal href="{{ route('admin.resellers.settings', $reseller, absolute: false) }}">Settings</a>
        </div>
    </div>
</template>
<div data-reseller-modal-content>
<div class="mb-6 space-y-2">
    <a href="{{ route('admin.resellers.index', absolute: false) }}" class="text-sm text-blue-700">← Reseller Center</a>
    <h1 class="text-2xl font-semibold">{{ $reseller->name }}</h1>
    <p class="text-sm text-slate-600">{{ $reseller->contact_email }} · {{ $reseller->archived_at ? 'Archived' : ($reseller->is_active ? 'Available for assignment' : 'Inactive') }}</p>
    @if ($reseller->hostingAccount)
        <p class="text-sm text-slate-600">Linked hosting account: {{ $reseller->hostingAccount->username }}</p>
    @endif
    @if ($reseller->resellerPackage)
        @php($overrides = collect($reseller->package_limits ?? [])->filter(fn ($value, $field) => (int) $reseller->$field !== (int) $value)->isNotEmpty())
        <p class="text-sm text-slate-600">Reseller package {{ $reseller->resellerPackage->name }}{{ $overrides ? ' · Custom overrides' : '' }}</p>
    @else
        <p class="text-sm text-slate-600">Custom limits</p>
    @endif
    <div class="flex flex-wrap gap-4 text-sm">
        <a href="{{ route('admin.resellers.lifecycle', $reseller) }}" class="text-blue-700 underline">Usage policy and offboarding</a>
        <a data-reseller-modal href="{{ route('admin.resellers.edit', $reseller, absolute: false) }}" class="text-blue-700 underline">Edit reseller</a>
        <a data-reseller-modal href="{{ route('admin.resellers.settings', $reseller) }}" class="text-blue-700 underline">Settings</a>
    </div>
</div>
<section class="mb-6 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">Account usage</h2>
    <dl class="mt-3 flex flex-wrap gap-6 text-sm">
        <div><dt>Total assigned</dt><dd class="font-semibold">{{ $accounts->total() }} / {{ $reseller->account_limit ?: 'Unlimited' }}</dd></div>
        <div><dt>Remaining slots</dt><dd class="font-semibold">{{ $remaining ?? 'Unlimited' }}</dd></div>
        <div><dt>Active or awaiting SSL</dt><dd class="font-semibold">{{ ($usage['active'] ?? 0) + ($usage['ssl_pending'] ?? 0) }}</dd></div>
        <div><dt>Suspended</dt><dd class="font-semibold">{{ $usage['suspended'] ?? 0 }}</dd></div>
        <div><dt>Disk quota · saved</dt><dd class="font-semibold">{{ $reseller->disk_quota_mb ? number_format($reseller->disk_quota_mb).' MiB' : 'Unlimited' }}</dd></div>
        <div><dt>Monthly bandwidth · saved</dt><dd class="font-semibold">{{ $reseller->bandwidth_limit_gb ? number_format($reseller->bandwidth_limit_gb).' GiB' : 'Unlimited' }}</dd></div>
    </dl>
</section>
@include('reseller-usage-report')
<section class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">Assigned accounts</h2>
    <div class="mt-4 overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr><th class="p-3">Account</th><th class="p-3">Primary domain</th><th class="p-3">Status</th><th class="p-3">Disk (MiB)</th><th class="p-3">Monthly bandwidth (GiB)</th><th class="p-3">Actions</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($accounts as $account)
                    <tr><td class="p-3">{{ $account->username }}</td><td class="p-3">{{ $account->primary_domain }}</td><td class="p-3">{{ $account->statusLabel() }}</td>
                        <td class="p-3">{{ $usageReport['disk']['samples']->has($account->id) ? number_format($usageReport['disk']['samples'][$account->id] / 1048576, 2) : 'Unavailable' }}</td>
                        <td class="p-3">{{ $usageReport['bandwidth']['samples']->has($account->id) ? number_format($usageReport['bandwidth']['samples'][$account->id] / 1073741824, 2) : 'Unavailable' }}</td>
                        <td class="p-3"><a href="{{ route('admin.account-operations.create', $account, absolute: false) }}" class="text-blue-700 underline">Manage account</a></td></tr>
                @empty
                    <tr><td colspan="6" class="p-3 text-slate-500">No accounts are assigned to this reseller.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4"><div data-reseller-modal-pagination>{{ $accounts->links() }}</div></div>
</section>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">Activity history</h2>
    <table class="mt-3 w-full text-left text-sm">
        <thead><tr><th class="p-2">Time (UTC)</th><th class="p-2">Actor</th><th class="p-2">Event</th></tr></thead>
        <tbody class="divide-y">
            @forelse($activity as $entry)
                <tr><td class="p-2">{{ $entry->created_at }}</td><td class="p-2">{{ $entry->actor_name ?? 'Unavailable' }}</td><td class="p-2">{{ $entry->event }}</td></tr>
            @empty<tr><td colspan="3" class="p-2">No activity recorded yet.</td></tr>@endforelse
        </tbody>
    </table>
    <div class="mt-3"><div data-reseller-modal-pagination>{{ $activity->links() }}</div></div>
</section>
</div>
@endsection
