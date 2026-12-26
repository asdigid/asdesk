@php
    $view = request()->query('view', 'processes');
    $tabs = ['processes' => 'Database Processes', 'configuration' => 'MySQL Configuration', 'remote' => 'Remote MySQL', 'engines' => 'Database Engines'];
@endphp
<section
    @if ($view === 'engines')
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (app()->tagged(\App\Contracts\DatabaseEngineProvider::class) as $engineProvider)
                @include($engineProvider->serverSettingsView(), ['result' => $result])
            @endforeach
        </div>
        <p class="text-slate-600">Finish setup after installing an engine to make it available in Databases &amp; Users.</p>
        @if (isset($result['job']))
            @php($job = $result['job'])
            <section class="space-y-2 rounded-lg border border-slate-200 bg-white p-4">
                <h2 class="font-semibold">Latest database operation</h2>
                <p>{{ $job['running'] ? 'Operation in progress' : ($job['result'] === 'success' ? 'Operation completed' : 'Operation failed') }}</p>
                @if ($job['output'] !== '')<pre class="max-h-72 overflow-auto rounded bg-slate-50 p-3 text-xs">{{ $job['output'] }}</pre>@endif
                <a href="{{ route('admin.dnf-packages.index', ['view' => 'log'], absolute: false) }}" class="text-blue-700 underline">Open DNF Log Viewer</a>
            </section>
        @elseif ($result['package_busy'] ?? false)
            <p role="status">Another DNF operation is running. Refresh this tab when it finishes.</p>
        @endif
    @elseif (isset($result['read_error']))
        <p role="alert">{{ $result['read_error'] }}</p>
    @elseif ($view === 'processes')
        <p class="text-slate-600">Shows up to 100 connections, with active commands first and the longest-running activity at the top.</p>
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
                    @foreach (['ID', 'User', 'Host', 'Database', 'Command', 'Seconds', 'State'] as $heading)
                        <th scope="col" class="p-3">{{ $heading }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse ($result['rows'] as $row)
                        <tr class="border-t border-slate-100">
                            @foreach (['id', 'user', 'host', 'database', 'command', 'seconds', 'state'] as $field)
                                <td class="p-3">{{ $row[$field] ?? '—' }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-3">No database connections were reported.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @else
        @if ($view === 'remote')
            <p class="text-slate-600">Current MariaDB TCP and TLS settings. Remote access also depends on database host grants and the server firewall.</p>
        @else
            <p class="text-slate-600">Effective MariaDB server settings.</p>
        @endif
        <dl class="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">
            @forelse ($result['rows'] as $row)
                <div class="flex flex-wrap justify-between gap-2 p-3">
                    <dt><code>{{ strtolower($row['name']) }}</code></dt>
                    <dd>{{ $row['value'] ?? 'Unavailable' }}</dd>
                </div>
            @empty
                <div class="p-3"><dt>MariaDB settings</dt><dd>None were reported.</dd></div>
            @endforelse
        </dl>
    @endif
</section>
