<section class="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
    <datalist id="{{ $replicationZoneList }}">
        @foreach ($replicationZoneNames as $name)
            <option value="{{ $name }}"></option>
        @endforeach
    </datalist>
    <h2 class="text-lg font-semibold">Configured secondaries</h2>
    <p class="text-sm text-slate-600">Check the peers configured for this primary zone. NOTIFY asks the peers to refresh. A matching authoritative SOA serial confirms they serve the same version.</p>
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="flex flex-wrap items-end gap-3">
        @csrf
        <input type="hidden" name="action" value="dns_advanced">
        <input type="hidden" name="dns_mode" value="replication_status">
        <label class="text-sm">Primary zone
            <input name="advanced_zone" list="{{ $replicationZoneList }}" value="{{ $replication['zone'] ?? '' }}" maxlength="253" required class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <button type="submit" @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check Configured Peers</button>
    </form>
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="flex flex-wrap items-end gap-3 border-t border-slate-200 pt-4">
        @csrf
        <input type="hidden" name="action" value="dns_advanced">
        <input type="hidden" name="dns_mode" value="replication_notify">
        <label class="text-sm">Primary zone
            <input name="advanced_zone" list="{{ $replicationZoneList }}" value="{{ $replication['zone'] ?? '' }}" maxlength="253" required class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <label class="flex items-center gap-2 text-sm"><input name="acknowledge" type="checkbox" value="1" required> Send NOTIFY to the configured peers.</label>
        <button type="submit" @disabled(! $workerReady) class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Resend NOTIFY</button>
    </form>

    @if ($replication)
        <div class="border-t border-slate-200 pt-4">
            <h3 class="font-semibold">{{ $replication['zone'] }}</h3>
            <p class="mt-2 text-sm text-slate-600">{{ $replication['message'] }} · {{ $replicationCheckedAt }} UTC</p>
            @if (! empty($replication['peers']))
                <p class="mt-2 text-sm">Primary serial {{ $replication['primary_serial'] ?? 'Unavailable' }}</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Configured peer</th><th scope="col" class="p-3">SOA serial</th><th scope="col" class="p-3">Comparison</th></tr></thead>
                        <tbody>
                            @foreach ($replication['peers'] as $peer)
                                <tr class="border-t border-slate-200">
                                    <th scope="row" class="p-3">{{ $peer['ip'] }}</th>
                                    <td class="p-3">{{ $peer['serial'] ?? 'Unavailable' }}</td>
                                    <td class="p-3">{{ match ($peer['status']) {
                                        'matches' => 'Matches primary',
                                        'behind' => 'Behind primary',
                                        'ahead' => 'Ahead of primary',
                                        'ambiguous' => 'Serial ordering undefined',
                                        default => 'No usable authoritative comparison',
                                    } }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($showReplicaSetup && ! empty($replication['replicas']))
                <details class="mt-4">
                    <summary class="cursor-pointer font-semibold">Secondary installation commands</summary>
                    <p class="mt-2 text-sm text-slate-600">On each peer, load its matching TSIG key and include the root-owned /etc/named.asdig-secondaries.conf at the top level of named.conf. Run the command as root on that peer, or add the stanza to its BIND configuration manually. Keep TSIG secrets on the DNS servers.</p>
                    @foreach ($replication['replicas'] as $replica)
                        <h4 class="mt-3 text-sm font-semibold">Peer {{ $replica['ip'] }}</h4>
                        <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-sm">clear
{{ $replica['command'] }}</pre>
                        <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-sm">{{ $replica['configuration'] }}</pre>
                    @endforeach
                </details>
            @endif
        </div>
    @endif
</section>
