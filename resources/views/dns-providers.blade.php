@extends('admin-layout')
@section('title', 'Check Public DNS')
@section('content')
<section data-asdig-settings>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-semibold">Check Public DNS</h1>
        <a href="{{ route('admin.dns.zones.index', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Back to DNS Zones</a>
    </div>
    <p class="mt-2 text-sm text-slate-600">Look up a domain’s public NS records and compare them with the local zone when ASDesk manages it.</p>
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_providers">
        <label class="text-sm">Domain
            <input name="public_domain" list="dns-provider-zones" maxlength="253" required value="{{ $result['zone'] ?? '' }}" placeholder="example.com" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <datalist id="dns-provider-zones">
            @foreach($zoneNames as $zoneName)<option value="{{ $zoneName }}"></option>@endforeach
        </datalist>
        <button type="submit" @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check Public DNS</button>
    </form>
    <p data-asdig-check-message role="status" hidden class="mt-3 text-sm text-slate-600"></p>
    @unless($workerReady)<p class="mt-4 text-sm text-amber-800">The server settings worker has not published its first snapshot yet.</p>@endunless
    @if($result)
        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Public NS records for {{ $result['zone'] }}</h2>
            <p class="mt-2 text-sm text-slate-600">Last checked {{ $checkedAt }} UTC · Resolver {{ $result['resolver'] }}</p>
            @if($result['public_status'] === 'ok')
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Public nameserver</th><th scope="col" class="p-3">Likely provider</th></tr></thead>
                        <tbody>
                            @foreach($result['nameservers'] as $entry)
                                <tr class="border-t border-slate-200"><th scope="row" class="break-all p-3">{{ $entry['name'] }}</th><td class="p-3">{{ $entry['provider'] ?? 'Unidentified' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="mt-4 text-sm text-amber-800">{{ $result['public_status'] === 'missing' ? 'No public NS records were returned.' : 'Public NS lookup unavailable.' }}</p>
            @endif
            <h3 class="mt-5 font-semibold">Local zone comparison</h3>
            <p class="mt-2 text-sm text-slate-600">{{ match ($result['local_status']) {
                'available' => match ($result['matches_local']) {
                    true => 'Public and local NS records match.',
                    false => 'Public and local NS records differ.',
                    default => 'Public NS records are unavailable for comparison.',
                },
                'not_managed' => 'ASDesk has no approved local zone for this exact domain.',
                default => 'Local zone records could not be read.',
            } }}</p>
            @if($result['local_nameservers'])
                <p class="mt-2 break-all text-sm">{{ implode(', ', $result['local_nameservers']) }}</p>
            @endif
        </section>
    @endif
    <p class="mt-5 text-sm text-slate-600">Provider labels are hints based on nameserver naming patterns. This report uses recursive DNS and can reflect cached records. Cloudflare records can be managed from the linked workspace.</p>
    <a href="{{ route('admin.dns.zones.external', absolute: false) }}" class="mt-3 inline-flex rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700">Manage Cloudflare DNS</a>
</section>
<script src="{{ asset('asdesk-settings-check.js') }}?v=workspace-tabs-1" defer></script>
@endsection
