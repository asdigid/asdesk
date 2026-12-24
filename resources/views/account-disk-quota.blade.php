@php
    $packageQuota = (int) ($account->package_snapshot['disk_space_mb'] ?? 0);
    $quotaVerification = json_decode($account->getRawOriginal('disk_quota_verification') ?? 'null', true);
@endphp
<div>
    <dt class="text-xs font-medium text-slate-500">Package disk allowance</dt>
    <dd class="mt-2 text-sm">{{ $packageQuota > 0 ? number_format($packageQuota).' MiB' : 'No package limit' }}</dd>
</div>
<div>
    <dt class="text-xs font-medium text-slate-500">Last verified filesystem hard limit</dt>
    <dd class="mt-2 text-sm">
        @if ($quotaVerification)
            {{ number_format($quotaVerification['hard_kib'] / 1024, 2) }} MiB on {{ $quotaVerification['mount'] }}
            <span class="block text-xs text-slate-500">{{ $quotaVerification['verified_at'] }}</span>
            @if ($quotaVerification['hard_kib'] !== $packageQuota * 1024)
                <span class="block text-xs text-amber-800">The package allowance has changed since verification.</span>
            @endif
        @else
            No verified limit recorded
        @endif
    </dd>
</div>
