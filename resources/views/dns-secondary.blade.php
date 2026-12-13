@extends('admin-layout')
@section('title', 'Secondary DNS')
@section('content')
<section data-asdig-settings>
    <h1 class="text-2xl font-semibold">Secondary DNS</h1>
    <p class="mt-2 text-sm text-slate-600">Configure TSIG-protected zone transfers, install each secondary, and verify the serial it serves.</p>
    @include('dns-replication-setup', ['replicationZoneList' => 'configured-replication-zones'])
    @include('dns-replication-status', ['replicationZoneList' => 'configured-replication-zones', 'showReplicaSetup' => true])
    <h2 class="mt-6 text-lg font-semibold">Check a secondary by IP</h2>
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_secondary">
        <label class="text-sm">Managed zone
            <input name="dns_zone" list="dns-secondary-zones" maxlength="253" required value="{{ $result['zone'] ?? '' }}" placeholder="example.com" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <datalist id="dns-secondary-zones">
            @foreach($zoneNames as $zoneName)<option value="{{ $zoneName }}"></option>@endforeach
        </datalist>
        <label class="text-sm">Public secondary IP
            <input name="secondary_ip" maxlength="45" required value="{{ $result['secondary_ip'] ?? '' }}" placeholder="IPv4 or IPv6" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <button type="submit" @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check Secondary DNS</button>
    </form>
    <p data-asdig-check-message role="status" hidden class="mt-3 text-sm text-slate-600"></p>
    @unless($workerReady)<p class="mt-4 text-sm text-amber-800">The server settings worker has not published its first snapshot yet.</p>@endunless
    @if($result)
        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">SOA report for {{ $result['zone'] }}</h2>
            <p class="mt-3 rounded-lg p-3 text-sm {{ $result['status'] === 'matches' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900' }}">{{ match ($result['status']) {
                'matches' => 'The authoritative serials match.',
                'ahead' => 'The secondary serves a newer serial.',
                'behind' => 'The secondary serves an older serial.',
                'ambiguous' => 'The serial ordering is undefined because the values differ by half the serial range.',
                default => 'At least one server did not return a usable authoritative SOA answer.',
            } }}</p>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="text-slate-500">Local primary serial</dt><dd>{{ $result['primary_serial'] ?? 'Unavailable' }}</dd></div>
                <div><dt class="text-slate-500">Secondary serial · {{ $result['secondary_ip'] }}</dt><dd>{{ $result['secondary_serial'] ?? 'Unavailable' }}</dd></div>
            </dl>
            <p class="mt-4 text-xs text-slate-500">Last checked {{ $checkedAt }} UTC.</p>
        </section>
    @endif
    <p class="mt-5 text-sm text-slate-600">SOA checks show the serial served by each server. Update public delegation after verifying the secondary.</p>
</section>
<a href="{{ route('admin.dns.zones.advanced', absolute: false) }}" class="mt-4 inline-flex rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700">Configure Replication</a>
<script src="{{ asset('asdesk-settings-check.js') }}?v=workspace-tabs-1" defer></script>
@endsection
