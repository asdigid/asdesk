@extends('admin-layout')
@section('title', $heading.' · Monitoring & Logs')
@section('content')
<section data-live-monitor data-csrf="{{ csrf_token() }}" class="space-y-4">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-semibold">{{ $heading }}</h1>
        <div class="flex flex-wrap items-center gap-4">
            <label class="text-sm"><input type="checkbox" data-monitor-auto checked> Auto-refresh every 30 seconds</label>
            <button type="button" data-monitor-refresh class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Refresh now</button>
        </div>
    </header>
    <p data-monitor-status role="status" class="text-sm text-slate-600"></p>
    @if ($logTab === 'processes')
        <div class="flex flex-wrap gap-4">
            <label class="text-sm">Search processes <input type="search" data-process-search class="rounded-lg border border-slate-300 px-3 py-2"></label>
            <label class="text-sm">Sort by <select data-process-sort class="rounded-lg border border-slate-300 px-3 py-2"><option value="cpu">CPU</option><option value="rss">Memory</option></select></label>
        </div>
    @endif
    @fragment('snapshot')
        <div data-monitor-snapshot class="space-y-4">
            @if (!$snapshot)
                <p class="text-sm text-slate-600">Waiting for the first server snapshot.</p>
            @else
                @php
                    $bytes = static function (?int $value): string {
                        if ($value === null) {
                            return 'Unavailable';
                        }
                        foreach ([1073741824 => 'GiB', 1048576 => 'MiB', 1024 => 'KiB'] as $size => $unit) {
                            if ($value >= $size) {
                                return number_format($value / $size, 1).' '.$unit;
                            }
                        }

                        return $value.' B';
                    };
                    $memory = $snapshot['memory'];
                    $uptime = $snapshot['uptime'];
                    $metrics = [
                        'CPU usage' => isset($snapshot['cpu']) ? $snapshot['cpu'].'%' : 'Unavailable',
                        'Load average (1, 5, 15 min)' => implode(' / ', $snapshot['load']),
                        'RAM used' => $bytes($memory['MemTotal'] - $memory['MemAvailable']).' / '.$bytes($memory['MemTotal']),
                        'Swap used' => $bytes($memory['SwapTotal'] - $memory['SwapFree']).' / '.$bytes($memory['SwapTotal']),
                    ];
                    if ($logTab === 'live-monitor') {
                        $metrics['Uptime'] = sprintf('%d d %02d h %02d min', intdiv($uptime, 86400), intdiv($uptime % 86400, 3600), intdiv($uptime % 3600, 60));
                        $services = collect($snapshot['services'] ?? [])->where('installed', true);
                        $metrics['Active services'] = isset($snapshot['services']) ? $services->where('state', 'active')->count().' / '.$services->count() : 'Unavailable';
                    }
                    $tables = match ($logTab) {
                        'bandwidth' => [[
                            'Interface traffic', ['Interface', 'Received/s', 'Sent/s', 'Received total', 'Sent total'],
                            array_map(fn ($row) => [$row['name'], $row['rx_rate'] === null ? 'Unavailable' : $bytes($row['rx_rate']).'/s', $row['tx_rate'] === null ? 'Unavailable' : $bytes($row['tx_rate']).'/s', $bytes($row['rx']), $bytes($row['tx'])], $snapshot['interfaces']),
                        ]],
                        'network' => [
                            ['TCP connections by state', ['State', 'Connections'], collect($snapshot['connections'] ?? [])->map(fn ($count, $state) => [$state, $count])],
                            ['Listening sockets', ['Protocol', 'State', 'Local address and port'], array_map(fn ($row) => [$row['protocol'], $row['state'], $row['address']], $snapshot['listeners'] ?? [])],
                        ],
                        'service-status' => [[
                            'Managed services', ['Service', 'Unit', 'Group', 'State', 'Startup'],
                            array_map(fn ($row) => [$row['name'], $row['id'], $row['group'], $row['installed'] ? $row['state'].' · '.$row['substate'] : 'Not installed', $row['startup']], $snapshot['services'] ?? []),
                        ]],
                        'processes' => [[
                            'Top processes', ['PID', 'Process', 'User', 'CPU %', 'Memory %', 'Resident memory'], $snapshot['processes'] ?? [],
                        ]],
                        default => [],
                    };
                    $error = match ($logTab) {
                        'network' => $snapshot['network_error'] ?? null,
                        'processes' => $snapshot['process_error'] ?? null,
                        'service-status' => $snapshot['service_error'] ?? null,
                        default => null,
                    };
                @endphp
                <p class="text-sm text-slate-600">Last collected <time datetime="{{ $snapshot['checked_at'] }}">{{ str_replace('T', ' ', substr($snapshot['checked_at'], 0, 19)) }} UTC</time></p>
                @if (in_array($logTab, ['live-monitor', 'cpu-memory'], true))
                    <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach ($metrics as $label => $value)
                            <div class="rounded-lg border border-slate-200 bg-white p-4">
                                <dt class="text-sm text-slate-600">{{ $label }}</dt>
                                <dd class="mt-1 text-lg font-semibold">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
                @if ($error)
                    <p class="text-sm text-amber-800">{{ $error }}</p>
                @endif
                @if ($logTab === 'network' && ($snapshot['listener_count'] ?? 0) > 200)
                    <p class="text-sm text-slate-600">Showing 200 of {{ $snapshot['listener_count'] }} listening sockets.</p>
                @elseif ($logTab === 'processes' && isset($snapshot['process_count']))
                    <p class="text-sm text-slate-600">Showing up to 50 processes each by CPU and resident memory out of {{ $snapshot['process_count'] }}. CPU percentages are process lifetime averages.</p>
                @endif
                @foreach ($tables as [$label, $columns, $rows])
                    <div class="max-h-96 overflow-auto rounded-lg border border-slate-200 bg-white" tabindex="0">
                        <table class="w-full text-left text-sm">
                            <caption class="p-3 text-left font-semibold">{{ $label }}</caption>
                            <thead class="sticky top-0 bg-slate-100 text-xs text-slate-600">
                                <tr>@foreach ($columns as $column)<th scope="col" class="px-3 py-2">{{ $column }}</th>@endforeach</tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @forelse ($rows as $row)
                                    @if ($logTab === 'processes')
                                        <tr data-process-row data-cpu="{{ $row['cpu'] }}" data-rss="{{ $row['rss'] }}">
                                            @foreach ([$row['pid'], $row['name'], $row['user'], $row['cpu'], $row['memory'], $bytes($row['rss'])] as $value)
                                                <td class="px-3 py-2">{{ $value }}</td>
                                            @endforeach
                                        </tr>
                                    @else
                                        <tr>@foreach ($row as $value)<td class="px-3 py-2">{{ $value }}</td>@endforeach</tr>
                                    @endif
                                @empty
                                    <tr><td colspan="{{ count($columns) }}" class="px-3 py-2 text-slate-600">No entries available.</td></tr>
                                @endforelse
                                @if ($logTab === 'processes' && $rows !== [])
                                    <tr data-process-empty hidden><td colspan="{{ count($columns) }}" class="px-3 py-2 text-slate-600">No matching processes.</td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                @endforeach
            @endif
        </div>
    @endfragment
    @include('web-site-progress')
</section>
<script src="{{ asset('asdesk-live-inventory.js') }}" defer></script>
<script src="{{ asset('asdesk-live-monitor.js') }}?v=1" defer></script>
@endsection
