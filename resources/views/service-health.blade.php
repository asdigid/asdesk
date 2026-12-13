<section data-dashboard-update="health" class="min-w-0 rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="service-health-heading">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="service-health-heading" class="dashboard-icon-heading font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8ZM3 12h5l2-3 3 6 2-3h6"/></svg><span>Service health</span></h2>
        @if ($healthReady)
            <p class="text-xs text-slate-600" data-dashboard-checked="{{ $health['checked_at_epoch'] }}" data-max-age="240">Checked {{ $overviewTime($health['checked_at']) }} · Alerts {{ $health['alerts_enabled'] ? 'on' : 'off' }}
                @if ($health['alerts_pending'] > 0)
                    · {{ $health['alerts_pending'] }} pending
                @endif
                <span class="font-semibold text-amber-800" data-dashboard-stale @unless ($healthStale) hidden @endunless> · Stale</span>
            </p>
        @endif
    </div>
    <div class="dashboard-top-scroll" role="region" aria-label="Service health details" tabindex="0">

        @if (! $healthReady)
            <p class="mt-2 text-sm text-slate-600">Waiting for the first health check.</p>
        @else
            @if ($healthStale)
                <p role="status" class="mt-2 text-sm text-amber-800">Health data is stale. Last recorded results are shown below.</p>
            @endif
            <p class="mt-2 text-sm font-medium">{{ $healthyChecks->count() }} of {{ $healthChecks->count() }} healthy{{ $healthStale ? ' at last check' : '' }}</p>
            @foreach (['problems' => $problemChecks, 'healthy' => $healthyChecks] as $group => $checks)
                @continue($checks->isEmpty())
                @if ($group === 'healthy')
                    <details open data-dashboard-detail="healthy" class="mt-3 text-sm">
                        <summary class="cursor-pointer font-medium">Healthy check details</summary>
                @endif
                <dl class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($checks as $check)
                        @php
                            $healthCheckKey = array_search($check['label'], $healthLabels, true);
                            $healthMaintenanceEnd = 0;
                            foreach ($healthWindows as $window) {
                                if ($window['starts'] <= time() && in_array($healthCheckKey, $window['checks'], true)) {
                                    $healthMaintenanceEnd = max($healthMaintenanceEnd, $window['ends']);
                                }
                            }
                        @endphp
                        <div data-dashboard-health="{{ $check['status'] }}" class="rounded-lg border border-slate-200 p-3">
                            <div class="flex items-center justify-between gap-2 text-sm">
                                <dt class="font-medium">{{ $check['label'] }}</dt>
                                <dd class="{{ match ($check['status']) {
                                    'Healthy' => 'text-green-800',
                                    'Degraded' => 'text-amber-800',
                                    'Down' => 'text-red-800',
                                    default => 'text-slate-600',
                                } }}">{{ $check['status'] }}</dd>
                            </div>
                            @if ($healthMaintenanceEnd)
                                <dd class="mt-1 text-xs font-medium text-amber-800">Maintenance until {{ $healthTime($healthMaintenanceEnd) }} WIB</dd>
                            @endif
                            @if (isset($check['target']))
                                <dd class="mt-1 break-all text-xs text-slate-600">{{ $check['target'] }}</dd>
                            @endif
                            <dd class="mt-1 text-xs text-slate-600">{{ $check['detail'] }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if ($group === 'healthy')
                    </details>
                @endif
            @endforeach
            <details data-dashboard-detail="incidents" class="mt-3 border-t border-slate-100 pt-3 text-sm">
                <summary class="cursor-pointer font-medium">Recent incidents ({{ count($health['incidents']) }})</summary>
                <ul class="mt-2 space-y-2">
                    @forelse ($health['incidents'] as $incident)
                        <li class="border-b border-slate-100 py-1">
                            <p><strong>{{ $incident['label'] }}</strong> · {{ $incident['outcome'] ?? ($incident['closed_at'] ? 'Recovered' : 'Open') }} · {{ $incident['reason'] }}</p>
                            <p class="text-xs text-slate-600">{{ $overviewTime($incident['opened_at']) }} → {{ $incident['closed_at'] ? $overviewTime($incident['closed_at']) : 'Ongoing' }}</p>
                        </li>
                    @empty
                        <li class="text-slate-600">No incidents recorded.</li>
                    @endforelse
                </ul>
            </details>
        @endif
    </div>
</section>
