@php
    $diskReading = app(\App\Support\DashboardReadings::class)->disk($dashboardDisks);
    if ($diskReading === null && $dashboardDisks !== []) {
        $savedFacts = json_decode(\Illuminate\Support\Facades\DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
    }
@endphp
<section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="dashboard-disk">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="dashboard-disk" class="dashboard-icon-heading font-semibold"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 13l3-8h10l3 8M4 13h16v6H4zM8 16h.01"/></svg><span>Disk usage</span></h2>
        <a href="{{ route('admin.disk-usage.index') }}" class="text-sm text-blue-700">Disk details</a>
    </div>
    <div class="dashboard-top-scroll" role="region" aria-label="Disk usage details" tabindex="0">
        <div data-dashboard-update="disk" data-refresh-seconds="30" class="mt-3 space-y-3">
            @include('dashboard-checked', ['at' => $diskReading['checked_at'] ?? $savedFacts['disk_usage']['checked_at'] ?? null, 'maxAge' => 90])
            @forelse (($diskReading['filesystems'] ?? $dashboardDisks) as $disk)
                <div>
                    <p class="flex flex-wrap justify-between gap-2 text-sm">
                        <span>{{ $disk['mount_point'] }}</span>
                        <span>{{ $dashboardGiB($disk['used_bytes']) }} used · {{ $dashboardGiB($disk['available_bytes']) }} available</span>
                    </p>
                    @if (is_numeric($disk['used_percent'] ?? null))
                        <progress aria-label="Disk usage for {{ $disk['mount_point'] }}" value="{{ $disk['used_percent'] }}" max="100" class="dashboard-usage-bar"></progress>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500">Disk inventory is unavailable. Use Disk details to refresh it.</p>
            @endforelse
        </div>
        <div class="mt-4 border-t border-slate-200 pt-4">
            <h3 class="font-semibold">Memory usage</h3>
            <div data-dashboard-update="memory" class="mt-3 space-y-2">
                @include('dashboard-checked', ['at' => $dashboardMemory ? $checkedAt : null])
                @forelse ($dashboardMemory as [$label, $used, $total])
                    <div>
                        <p class="flex flex-wrap justify-between gap-2 text-sm">
                            <span>{{ $label }}</span>
                            <span>{{ $total > 0 ? $dashboardGiB($used).' / '.$dashboardGiB($total) : 'Not configured' }}</span>
                        </p>
                        @if ($total > 0)
                            <progress aria-label="{{ $label }}" value="{{ $used }}" max="{{ $total }}" class="dashboard-usage-bar"></progress>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-slate-500">Memory readings are unavailable.</p>
                @endforelse
            </div>
            <div data-dashboard-update="cache-operation">
            @if ($dashboardCacheOperation)
                <p role="status" class="mt-3 text-sm text-slate-600">Drop cache #{{ $dashboardCacheOperation->id }} · {{ ucfirst($dashboardCacheOperation->status) }}. {{ $dashboardCacheOperation->message }}</p>
            @endif
            </div>
            @error('drop_cache')
                <p role="alert" class="mt-3 text-sm text-red-700">{{ $message }}</p>
            @enderror
            <details class="mt-3 text-sm" @if ($errors->has('drop_cache')) open @endif>
                <summary class="cursor-pointer font-medium text-blue-700">Drop RAM cache</summary>
                <form method="POST" action="{{ route('admin.dashboard.drop-cache') }}" class="mt-2 space-y-2">
                    @csrf
                    <p class="text-slate-600">Clears clean filesystem page cache. File access may slow temporarily as Linux rebuilds the cache.</p>
                    <label class="flex items-center gap-2">
                        <input type="checkbox" name="drop_cache" value="yes" required> Confirm drop page cache
                    </label>
                    <button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-sm font-medium text-white">Drop cache</button>
                </form>
            </details>
        </div>
    </div>
</section>
