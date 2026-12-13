@php
    $view = request()->query('view', 'processes');
    $tabs = ['processes' => 'Database Processes', 'configuration' => 'MySQL Configuration', 'remote' => 'Remote MySQL', 'engines' => 'Database Engines'];
@endphp
<section
    @if ($view === 'engines') data-dnf-panel data-dnf-status-url="{{ route('admin.dnf-packages.index', absolute: false) }}" @endif
    class="space-y-4 text-sm">
    <nav aria-label="Database Server tabs" class="flex flex-wrap gap-2 border-b border-slate-200 pb-2">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.database-server.index', ['view' => $key], absolute: false) }}"
                @if ($view === $key) aria-current="page" @endif
                class="rounded-lg border border-slate-200 px-3 py-2 {{ $view === $key ? 'bg-blue-50 text-blue-700' : 'bg-white' }}">{{ $label }}</a>
        @endforeach
    </nav>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p>MariaDB service <strong>{{ ucfirst($result['mariadb_status'] ?? 'unknown') }}</strong></p>
        <a @if ($view === 'engines') data-dnf-refresh @endif class="text-blue-700 underline" href="{{ route('admin.database-server.index', ['view' => $view], absolute: false) }}">Refresh</a>
    </div>

    @if ($view === 'engines')
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (['install-postgresql' => ['PostgreSQL', 'AppStream'], 'install-mongodb' => ['MongoDB Community 8.0', 'MongoDB repository']] as $action => [$name, $source])
                @php($engine = $result['engines'][$action] ?? [])
                <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-4">
                    <h2 class="font-semibold">{{ $name }}</h2>
                    <dl class="space-y-1">
                        <div class="flex flex-wrap gap-2"><dt>Package source</dt><dd>{{ $source }}</dd></div>
                        <div class="flex flex-wrap gap-2"><dt>Installed version</dt><dd><strong>{{ $engine['version'] ?? 'Not installed' }}</strong></dd></div>
                        <div class="flex flex-wrap gap-2"><dt>Service</dt><dd>{{ ucfirst($engine['status'] ?? 'unknown') }}</dd></div>
                        @if (!empty($engine['version']))
                            <div class="flex flex-wrap gap-2"><dt>Start at boot</dt><dd>{{ ($engine['enabled'] ?? false) ? 'Enabled' : 'Disabled' }}</dd></div>
                        @endif
                    </dl>
                    @if (empty($engine['version']))
                        <form method="post" action="{{ route('admin.database-server.store', absolute: false) }}" class="flex flex-wrap items-end gap-3">
                            @csrf
                            <label class="block">Type INSTALL to confirm
                                <input name="confirmation" required pattern="INSTALL" maxlength="7" autocomplete="off" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                            </label>
                            <button name="operation" value="{{ $action }}" @disabled($result['package_busy'] ?? false) class="rounded-lg bg-blue-600 px-4 py-2 text-white disabled:opacity-50">Install {{ $name }}</button>
                        </form>
                    @else
                        @if ($action === 'install-postgresql' && (($engine['status'] ?? null) !== 'active' || !($engine['enabled'] ?? false)))
                            <form method="post" action="{{ route('admin.database-server.store', absolute: false) }}">
                                @csrf
                                <button name="operation" value="setup-postgresql"
                                    @disabled(($result['package_busy'] ?? false) || !in_array($engine['status'] ?? null, ['active', 'inactive', 'failed'], true))
                                    class="rounded-lg bg-blue-600 px-4 py-2 text-white disabled:opacity-50">Finish PostgreSQL setup</button>
                                <p class="mt-2 text-slate-600">Initialize the default cluster if needed, start PostgreSQL, and enable it at boot.</p>
                            </form>
                        @elseif ($action === 'install-mongodb')
                            <details class="space-y-3">
    <summary class="cursor-pointer text-blue-700">Finish MongoDB setup</summary>
    <form data-asdig-mongo-native method="post" action="{{ route('admin.database-server.store', absolute: false) }}" class="space-y-3">
        @csrf
        <label class="block">MongoDB administrator username
            <input name="mongodb_username" required maxlength="64" autocomplete="off"
                class="mt-1 block w-full rounded border px-3 py-2">
        </label>
        <label class="block">Password
            <input name="password" type="password" required minlength="12" maxlength="128"
                autocomplete="new-password" class="mt-1 block w-full rounded border px-3 py-2">
        </label>
        <label class="block">Confirm password
            <input name="password_confirmation" type="password" required minlength="12" maxlength="128"
                autocomplete="new-password" class="mt-1 block w-full rounded border px-3 py-2">
        </label>
        
                                <button name="operation" value="setup-mongodb"
                                    @disabled(($result['package_busy'] ?? false) || !in_array($engine['status'] ?? null, ['active', 'inactive', 'failed'], true))
                                    class="rounded-lg bg-blue-600 px-4 py-2 text-white disabled:opacity-50">Finish MongoDB setup</button>
                                <p class="mt-2 text-slate-600">Enable authorization, create the first administrator if needed, and verify local access before enabling MongoDB at boot.</p>
                            
    </form>
</details>
                        @endif
                        <form data-dnf-uninstall hidden method="post" action="{{ route('admin.database-server.store', absolute: false) }}">
                            @csrf
                            <button name="operation" value="{{ str_replace('install-', 'uninstall-', $action) }}"
                                @disabled(($result['package_busy'] ?? false) || !in_array($engine['status'] ?? null, ['inactive', 'failed'], true))
                                class="rounded-lg border border-red-300 px-4 py-2 text-red-700 disabled:opacity-50">Uninstall {{ $name }}</button>
                            @if (!in_array($engine['status'] ?? null, ['inactive', 'failed'], true))
                                <p class="mt-2 text-slate-600">Stop the service before uninstalling.</p>
                            @endif
                        </form>
                    @endif
                </section>
            @endforeach
        </div>
        <p class="text-slate-600">Finish setup after installing an engine to make it available in Databases &amp; Users.</p>
        @if (isset($result['job']))
            @php($job = $result['job'])
            <section class="space-y-2 rounded-lg border border-slate-200 bg-white p-4">
                <h2 class="font-semibold">Latest database operation</h2>
                <p>{{ $job['running'] ? 'Operation in progress' : ($job['result'] === 'success' ? 'Operation completed' : 'Operation failed') }}</p>
                @if ($job['output'] !== '')
                    <pre class="max-h-72 overflow-auto rounded bg-slate-50 p-3 text-xs">{{ $job['output'] }}</pre>
                @endif
                <a href="{{ route('admin.dnf-packages.index', ['view' => 'log'], absolute: false) }}" class="text-blue-700 underline">Open DNF Log Viewer</a>
            </section>
        @elseif ($result['package_busy'] ?? false)
            <p role="status">Another DNF operation is running. Refresh this tab when it finishes.</p>
        @endif
    @elseif (isset($result['read_error']))
        <p role="alert">{{ $result['read_error'] }}</p>
    @elseif ($view === 'processes')
        <p class="text-slate-600">Shows up to 100 connections, with active commands first and the longest-running activity at the top.</p>
        <div class="overflow-auto rounded-lg border border-slate-200 bg-white">
            <table class="w-full text-left">
                <thead class="bg-slate-50"><tr>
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
