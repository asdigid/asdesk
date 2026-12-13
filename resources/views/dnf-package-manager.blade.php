@php
    $updates = $result['updates'] ?? [];
    $store = route('admin.dnf-packages.store');
    $button = 'rounded-lg border border-slate-300 px-3 py-2 text-sm disabled:opacity-50';
@endphp
<section data-dnf-panel data-dnf-loaded="{{ request()->query('view', 'updates') }}" class="space-y-3 text-sm">
    <nav data-dnf-tabs aria-label="DNF views" class="flex flex-wrap gap-2 border-b border-slate-200 pb-2">
        @foreach (['updates' => 'System Updates', 'installed' => 'Installed Packages', 'repositories' => 'Repositories', 'automatic' => 'Automatic Updates', 'history' => 'DNF History', 'log' => 'Log Viewer', 'packages' => 'Package Tools'] as $tab => $label)
            <a href="{{ route('admin.dnf-packages.index', ['view' => $tab], absolute: false) }}" data-dnf-tab="{{ $tab }}" class="{{ $button }}">{{ $label }}</a>
        @endforeach
    </nav>
    @isset($result['kernel'])
        @php
            $runningKernel = $result['kernel']['running'];
            $installedKernel = $result['kernel']['installed'] ?? null;
            $defaultKernel = $result['kernel']['default'] ?? null;
            $kernelStatus = match (true) {
                $installedKernel === null => 'Installed kernel unavailable',
                $runningKernel === $installedKernel => 'Up to date',
                $defaultKernel === $installedKernel => 'Reboot needed',
                $defaultKernel === null => 'Boot default unavailable',
                default => 'Check boot default',
            };
        @endphp
        <dl class="flex flex-wrap items-baseline gap-4 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
            <div class="flex flex-wrap items-baseline gap-2">
                <dt class="font-medium">Latest installed kernel</dt>
                <dd><code>{{ $installedKernel ?? 'Unavailable' }}</code></dd>
            </div>
            <div class="flex flex-wrap items-baseline gap-2">
                <dt class="font-medium">Running kernel</dt>
                <dd><code>{{ $runningKernel }}</code></dd>
            </div>
            <div>
                <dt class="sr-only">Kernel status</dt>
                <dd class="font-semibold">
                    @if ($kernelStatus === 'Reboot needed')
                        <a href="{{ route('admin.reboot-server.index', absolute: false) }}" class="text-blue-700 underline">{{ $kernelStatus }}</a>
                    @else
                        {{ $kernelStatus }}
                    @endif
                </dd>
            </div>
            @if ($defaultKernel !== null && $defaultKernel !== $installedKernel)
                <div class="flex flex-wrap items-baseline gap-2">
                    <dt class="font-medium">Default boot kernel</dt>
                    <dd><code>{{ $defaultKernel }}</code></dd>
                </div>
            @endif
        </dl>
    @endisset
    <p data-dnf-view-error role="alert" class="text-red-700">{{ $result['view_error'] ?? '' }}</p>
    <div class="grid items-start gap-4" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 17rem), 1fr));">
        <section data-dnf-view="updates" class="space-y-3 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="font-semibold">Available system updates</h2>
                <div class="flex flex-wrap items-center gap-2">
                    <form method="post" action="{{ $store }}">
                        @csrf
                        <button name="operation" value="check" @disabled($result['running']) class="{{ $button }}">Check for updates</button>
                    </form>
                    <form method="post" action="{{ $store }}" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <label>Type UPGRADE to confirm
                            <input name="confirmation" required maxlength="16" autocomplete="off" class="rounded border border-slate-300 px-2 py-1">
                        </label>
                        <button name="operation" value="upgrade" @disabled($result['running']) class="{{ $button }} bg-blue-600 text-white">Update all packages</button>
                    </form>
                </div>
            </div>
            @if ($updates)
                @if ($result['updates_limited'] ?? false)
                    <p role="status">The package list is limited to the update output retained by the server.</p>
                @endif
                @include('dnf-package-table', ['packages' => $updates, 'installedTable' => false])
            @elseif ($result['running'])
                <p role="status">DNF is running. Refresh status to see the result.</p>
            @elseif ($result['exit_code'] === '100')
                <p role="status">Updates are available. See Log Viewer for the retained DNF output.</p>
            @elseif (($result['checked'] ?? false) && $result['exit_code'] === '0')
                <p role="status">No updates were available at the last check.</p>
            @elseif ($result['checked'] ?? false)
                <p role="status">The update check did not finish successfully. See Log Viewer for details.</p>
            @else
                <p>Check for updates to load the package list.</p>
            @endif
        </section>

        @include('dnf-maintenance-views')

        <section data-dnf-view="installed" class="space-y-3 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
            <h2 class="font-semibold">Installed packages</h2>
            @if (!isset($result['installed']))
                <p role="status">The installed package list is unavailable.</p>
            @elseif (!$result['installed'])
                <p role="status">No installed packages were returned by RPM.</p>
            @else
                @if ($result['installed_limited'] ?? false)
                    <p role="status">Showing the first 4,000 installed packages.</p>
                @endif
                @include('dnf-package-table', ['packages' => $result['installed'], 'installedTable' => true])
            @endif
        </section>

        <form data-dnf-view="packages" method="post" action="{{ $store }}" class="space-y-3 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
            @csrf
            <h2 class="font-semibold">Individual packages</h2>
            <label class="block">Package name
                <input name="package" required maxlength="128" value="{{ old('package', request()->string('package')->value()) }}" class="mt-1 block rounded border border-slate-300 px-3 py-2">
            </label>
            <label class="block">Type INSTALL or REMOVE to confirm
                <input name="confirmation" maxlength="16" autocomplete="off" class="mt-1 block rounded border border-slate-300 px-3 py-2">
            </label>
            <div class="flex flex-wrap gap-2">
                @foreach (['lookup' => 'Look up', 'preview-install' => 'Preview install', 'preview-remove' => 'Preview removal', 'install' => 'Install', 'remove' => 'Remove'] as $operation => $label)
                    <button name="operation" value="{{ $operation }}" @disabled($result['running']) class="{{ $button }}">{{ $label }}</button>
                @endforeach
            </div>
            <p class="text-slate-600">Review the preview before applying. Removal can also remove dependent packages.</p>
            <pre data-dnf-package-output hidden class="max-h-80 overflow-auto rounded bg-slate-50 p-3 text-xs"></pre>
        </form>

        <section data-dnf-view="log" class="space-y-2 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
            <h2 class="font-semibold">Latest DNF output</h2>
            <pre data-dnf-log class="max-h-96 overflow-auto rounded bg-slate-50 p-3 text-xs">{{ $result['output'] !== '' ? $result['output'] : 'No DNF output recorded.' }}</pre>
            @isset($result['dnf_log'])
                <h3 class="font-semibold">Recent system DNF log</h3>
                <pre class="max-h-96 overflow-auto rounded bg-slate-50 p-3 text-xs">{{ $result['dnf_log'] }}</pre>
            @endisset
        </section>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
        <span>DNF status · {{ $result['running'] ? 'Running' : ($result['status'] ?: 'Unknown') }}@if($result['result']) · {{ $result['result'] }} @endif</span>
        <a data-dnf-refresh href="{{ route('admin.dnf-packages.index', request()->filled('package') ? ['package' => request()->string('package')->value()] : []) }}" class="text-blue-700">Refresh status</a>
    </div>
</section>
