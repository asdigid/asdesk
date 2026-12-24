@extends('admin-layout')
@section('title', 'DNS Cluster')
@section('content')
<section data-asdig-settings>
    <h1 class="text-2xl font-semibold">DNS Cluster</h1>
    <p class="mt-2 text-sm text-slate-600">Check whether configured secondaries serve the current serial for a managed zone.</p>
    @include('dns-replication-status', ['replicationZoneList' => 'configured-replication-zones', 'showReplicaSetup' => false])
    <h2 class="mt-6 text-lg font-semibold">Check peers by IP</h2>
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_cluster">
        <label class="block text-sm">Managed zone
            <input name="dns_zone" list="dns-cluster-zones" maxlength="253" required value="{{ $result['zone'] ?? '' }}" placeholder="example.com" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <datalist id="dns-cluster-zones">
            @foreach($zoneNames as $zoneName)<option value="{{ $zoneName }}"></option>@endforeach
        </datalist>
        <div class="grid gap-3 sm:grid-cols-2">
            @for($index = 0; $index < 4; $index++)
                <label class="block text-sm">Peer {{ $index + 1 }} IP @if($index > 0) (optional) @endif
                    <input name="peer_ips[]" maxlength="45" @if($index === 0) required @endif value="{{ $result['peers'][$index]['ip'] ?? '' }}" placeholder="Public IPv4 or IPv6" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
            @endfor
        </div>
        <button type="submit" @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check DNS Peers</button>
    </form>
    <p data-asdig-check-message role="status" hidden class="mt-3 text-sm text-slate-600"></p>
    @unless($workerReady)<p class="mt-4 text-sm text-amber-800">The server settings worker has not published its first snapshot yet.</p>@endunless
    @if($result)
        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">SOA report for {{ $result['zone'] }}</h2>
            <p class="mt-2 text-sm text-slate-600">Local serial {{ $result['primary_serial'] ?? 'Unavailable' }} · Last checked {{ $checkedAt }} UTC</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <caption class="sr-only">Authoritative DNS peer serials</caption>
                    <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Peer IP</th><th scope="col" class="p-3">SOA serial</th><th scope="col" class="p-3">Comparison</th></tr></thead>
                    <tbody>
                        @foreach($result['peers'] as $peer)
                            <tr class="border-t border-slate-200">
                                <th scope="row" class="break-all p-3">{{ $peer['ip'] }}</th>
                                <td class="p-3">{{ $peer['serial'] ?? 'Unavailable' }}</td>
                                <td class="p-3">{{ match ($peer['status']) {
                                    'matches' => 'Matches local serial',
                                    'ahead' => 'Ahead of local serial',
                                    'behind' => 'Behind local serial',
                                    'ambiguous' => 'Serial ordering undefined',
                                    default => 'Comparison unavailable',
                                } }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    <p class="mt-5 text-sm text-slate-600">Use the manual check for addresses outside this zone’s configured peer list.</p>
</section>
<a href="{{ route('admin.dns.zones.advanced', absolute: false) }}" class="mt-4 inline-flex rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700">Configure Replication</a>
<script src="{{ asset('asdesk-settings-check.js') }}?v=workspace-tabs-1" defer></script>
@endsection
