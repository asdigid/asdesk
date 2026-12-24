<section data-dnf-view="repositories" class="space-y-3 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
    <h2 class="font-semibold">Configured repositories</h2>
    @if (!empty($result['repositories']))
        <div class="overflow-auto rounded border border-slate-200">
            <table class="w-full text-left">
                <thead class="bg-slate-100"><tr><th scope="col" class="p-2">Repository ID</th><th scope="col" class="p-2">Name</th><th scope="col" class="p-2">Status</th></tr></thead>
                <tbody>
                    @foreach ($result['repositories'] as $repo)
                        <tr class="border-t border-slate-200"><th scope="row" class="p-2 font-mono font-medium">{{ $repo['id'] }}</th><td class="p-2">{{ $repo['name'] }}</td><td class="p-2">{{ ucfirst($repo['status']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p>No repository entries to display.</p>
    @endif
</section>

<section data-dnf-view="automatic" class="space-y-3 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
    <h2 class="font-semibold">Automatic update timers</h2>
    @if (!empty($result['timers']))
        <div class="divide-y divide-slate-200">
            @foreach (['notify' => 'Check and report', 'download' => 'Download updates', 'install' => 'Install updates', 'configured' => 'Use system configuration'] as $mode => $label)
                @php
                    $timer = $result['timers'][$mode];
                    $available = ($timer['LoadState'] ?? '') === 'loaded';
                    $enabled = in_array($timer['UnitFileState'] ?? '', ['enabled', 'enabled-runtime'], true);
                    $active = ($timer['ActiveState'] ?? '') === 'active';
                    $verb = $enabled || $active ? 'disable' : 'enable';
                @endphp
                <div class="flex flex-wrap items-center justify-between gap-3 py-2">
                    <div>
                        <p class="font-medium">{{ $label }}</p>
                        <p class="text-slate-600">{{ $available ? (($enabled ? 'Enabled' : 'Disabled').' · '.($active ? 'Active' : 'Inactive')) : 'Timer unavailable' }}</p>
                        @if ($active && !empty($timer['NextElapseUSecRealtime']))
                            <p class="text-slate-600">Next run {{ $timer['NextElapseUSecRealtime'] }}</p>
                        @endif
                    </div>
                    @if ($available)
                        <form method="post" action="{{ $store }}" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input type="hidden" name="timer" value="{{ $mode }}">
                            <label>Type {{ strtoupper($verb) }} to confirm
                                <input name="confirmation" required maxlength="16" autocomplete="off" class="rounded border border-slate-300 px-2 py-1">
                            </label>
                            <button name="operation" value="automatic-{{ $verb }}" @disabled($result['running']) class="{{ $button }}">{{ ucfirst($verb) }} {{ strtolower($label) }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</section>

<section data-dnf-view="history" class="space-y-3 rounded-lg border border-slate-200 bg-white p-4" style="grid-column: 1 / -1;">
    <h2 class="font-semibold">Recent DNF transactions</h2>
    @isset($result['history_detail'])
        <pre class="max-h-80 overflow-auto rounded bg-slate-50 p-3 text-xs">{{ $result['history_detail'] }}</pre>
    @endisset
    @if (!empty($result['history']))
        <div class="overflow-auto rounded border border-slate-200">
            <table class="w-full text-left">
                <thead class="bg-slate-100"><tr>
                    @foreach (['ID', 'Command', 'Date and time', 'Actions', 'Altered', 'Details'] as $column)
                        <th scope="col" class="p-2">{{ $column }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @foreach ($result['history'] as $transaction)
                        <tr class="border-t border-slate-200">
                            @foreach ($transaction as $field)
                                <td class="p-2">{{ $field }}</td>
                            @endforeach
                            <td class="p-2"><a data-dnf-history class="text-blue-700" href="{{ route('admin.dnf-packages.index', ['view' => 'history', 'history_id' => $transaction[0]], absolute: false) }}">Details</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p>No transactions to display.</p>
    @endif
</section>
