<style>
    [data-dashboard-information] .dashboard-info-rows > * + * {
        border-top: 1px solid var(--asdig-border, var(--color-border));
    }
</style>
<div data-dashboard-information class="grid items-start gap-4 xl:grid-cols-2">
    <section data-dashboard-update="sessions" data-refresh-seconds="30" class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white" aria-labelledby="dashboard-user-activity">
        <header class="border-b border-slate-200 p-4">
            <h2 id="dashboard-user-activity" class="dashboard-icon-heading font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Zm4 3h2l1-2 2 4"/></svg><span>Active sessions</span></h2>
            <p class="mt-1 text-sm text-slate-500">Recent activity from active panel sessions.</p>
            @include('dashboard-checked', ['at' => $checkedAt])
        </header>
        <div role="region" aria-labelledby="dashboard-user-activity" tabindex="0" class="overflow-auto px-4" style="max-height: min(22rem, 60dvh)">
            <ul class="dashboard-info-rows">
                @forelse ($userActivity as $session)
                    @php($activityAt = \Illuminate\Support\Carbon::createFromTimestamp((int) $session->last_activity, 'Asia/Jakarta'))
                    <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3 text-sm">
                        <div class="min-w-0 break-words">
                            <p class="font-medium">{{ $session->ip_address ?: 'Address unavailable' }}</p>
                            <p class="text-slate-600">{{ $session->name }}</p>
                        </div>
                        <time datetime="{{ $activityAt->toIso8601String() }}" class="text-xs text-slate-500">{{ $activityAt->format('d M, H:i') }} WIB</time>
                    </li>
                @empty
                    <li class="py-4 text-sm text-slate-500">No active database sessions to display.</li>
                @endforelse
            </ul>
        </div>
    </section>
    <section data-dashboard-update="system" data-refresh-seconds="30" class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white" aria-labelledby="dashboard-system-information">
        <header class="border-b border-slate-200 p-4">
            <h2 id="dashboard-system-information" class="dashboard-icon-heading font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 4h18v13H3zM8 21h8m-4-4v4m0-11v4m0-7h.01"/></svg><span>System information</span></h2>
            <p class="mt-1 text-sm text-slate-500">Server configuration and uptime.</p>
            @include('dashboard-checked', ['at' => $checkedAt])
        </header>
        <dl class="dashboard-info-rows px-4 text-sm">
            @foreach ($systemInformation as $label => $value)
                <div class="flex items-baseline justify-between gap-3 py-2">
                    <dt class="shrink-0 text-slate-600">{{ $label }}</dt>
                    <dd class="min-w-0 break-words text-right font-medium">{{ $value ?? 'Unavailable' }}</dd>
                </div>
            @endforeach
        </dl>
        <div class="space-y-2 border-t border-slate-200 px-4 py-3 text-sm">
            <p class="break-words">
                <a href="{{ route('admin.dns.zones.nameservers') }}" class="font-medium text-blue-700">Nameservers</a>
                @forelse ($nameservers as $nameserver)
                    <span class="text-slate-600">{{ $loop->first ? ' · ' : '; ' }}{{ $nameserver['name'] }} ({{ implode(', ', array_filter([$nameserver['ipv4'] ?? null, $nameserver['ipv6'] ?? null])) ?: 'Address unavailable' }})</span>
                @empty
                    <span class="text-slate-600"> · No nameserver information recorded.</span>
                @endforelse
            </p>
            <p class="break-words">
                <span class="font-medium">Software</span>
                @foreach ($software as $label => $value)
                    <span class="text-slate-600"> · {{ $label }} {{ $value ?? 'Unavailable' }}</span>
                @endforeach
            </p>
        </div>
    </section>
</div>
