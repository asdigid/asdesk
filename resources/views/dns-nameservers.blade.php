@extends('admin-layout')
@section('title', 'Nameservers & Glue')
@section('content')
<section data-asdig-settings>
    <h1 class="text-2xl font-semibold">Nameservers &amp; Glue</h1>
    <p class="mt-2 text-sm text-slate-600">Check the public IPv4 and IPv6 addresses of the nameservers configured for new ASDesk zones.</p>
    <section class="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @include('nameserver-defaults-form')
        <div class="border-t border-slate-200 pt-5">
            <h3 class="text-base font-semibold">Sync Existing ASDesk Zones</h3>
            <p class="mt-2 text-sm text-slate-600">Apply the saved nameserver IPv4 addresses, and configured IPv6 addresses, to protected A/AAAA records in existing ASDesk-managed zones. This updates the authoritative zone data and notifies DNS secondaries. It does not change registrar glue or external DNS zones.</p>
            <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="action" value="dns_nameserver_sync">
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="acknowledge" value="1" required class="mt-1"> I confirm that existing ASDesk-managed zones should use the saved nameserver addresses.</label>
                <button type="submit" @disabled(! $workerReady) class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Sync Existing Zone Records</button>
            </form>
        </div>
    </section>
    @if(config('services.namecheap_glue.user') && config('services.namecheap_glue.sld') && config('services.namecheap_glue.tld'))
        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Namecheap registrar glue</h2>
            <p class="mt-2 text-sm text-slate-600">Check, register, or update the IPv4 address of a child nameserver under {{ config('services.namecheap_glue.sld') }}.{{ config('services.namecheap_glue.tld') }}.</p>
            @if(session('status'))<p role="status" class="mt-3 text-sm text-green-700">{{ session('status') }}</p>@endif
            @if($errors->any())<p role="alert" class="mt-3 text-sm text-red-700">{{ $errors->first() }}</p>@endif
            <form method="post" action="{{ route('admin.dns.zones.nameservers.glue', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-sm">Operation<select name="operation" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
                    <option value="check">Check registration</option><option value="create">Register nameserver</option><option value="update">Update address</option>
                </select></label>
                <label class="text-sm">Nameserver<input name="nameserver" maxlength="150" required class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">New IPv4 for register or update<input name="ipv4" maxlength="15" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Current IPv4 for update<input name="old_ipv4" maxlength="15" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Type PUBLISH for changes<input name="confirmation" autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <button type="submit" class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700">Submit to Namecheap</button>
            </form>
        </section>
    @endif
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_nameservers">
        <label class="text-sm">Managed zone for comparison (optional)
            <input name="dns_zone" list="dns-nameserver-zones" maxlength="253" value="{{ $result['zone'] ?? '' }}" placeholder="example.com" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <datalist id="dns-nameserver-zones">
            @foreach($zoneNames as $zoneName)<option value="{{ $zoneName }}"></option>@endforeach
        </datalist>
        <button type="submit" @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check Nameservers</button>
    </form>
    <p data-asdig-check-message role="status" hidden class="mt-3 text-sm text-slate-600"></p>
    @if($result)
        <div class="mt-5 overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">Public addresses for configured nameservers</caption>
                <thead class="bg-slate-50"><tr><th scope="col" class="p-4">Configured nameserver</th><th scope="col" class="p-4">A (IPv4)</th><th scope="col" class="p-4">AAAA (IPv6)</th></tr></thead>
                <tbody>
                    @forelse($result['nameservers'] as $entry)
                        <tr class="border-t border-slate-200">
                            <th scope="row" class="break-all p-4">{{ $entry['name'] }}</th>
                            @foreach(['a', 'aaaa'] as $family)
                                <td class="break-all p-4">{{ match ($entry[$family]['status']) {
                                    'ok' => implode(', ', $entry[$family]['values']),
                                    'missing' => 'No record',
                                    default => 'Lookup unavailable',
                                } }}
                                    @if(isset($entry[$family]['expected']))
                                        <span class="mt-1 block text-xs text-slate-600">Saved address {{ $entry[$family]['expected'] }}</span>
                                        <span class="mt-1 block text-xs font-medium {{ match ($entry[$family]['comparison']) {
                                            'match' => 'text-green-700',
                                            'missing' => 'text-red-700',
                                            'mismatch' => 'text-amber-800',
                                            default => 'text-slate-600',
                                        } }}">{{ match ($entry[$family]['comparison']) {
                                            'match' => 'Matches saved address',
                                            'mismatch' => 'Differs from saved address',
                                            'missing' => 'Saved address is missing from public DNS',
                                            default => 'Could not verify saved address',
                                        } }}</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="3" class="p-4">No default nameservers are configured.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($result['zone'])
            <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Public NS records for {{ $result['zone'] }}</h2>
                <p class="mt-2 text-sm text-slate-600">{{ match ($result['matches_defaults']) {
                    true => 'The public NS set matches the ASDesk defaults.',
                    false => 'The public NS set differs from the ASDesk defaults. A custom delegation can be intentional.',
                    default => $result['public_ns']['status'] === 'missing' ? 'No public NS records were returned.' : 'The public NS lookup was unavailable.',
                } }}</p>
                <ul class="mt-3 space-y-2 text-sm">
                    @foreach($result['public_ns']['values'] as $name)
                        <li class="break-all">{{ $name }}@if($name === $result['zone'] || str_ends_with($name, '.'.$result['zone'])) <span class="text-amber-800">· In-domain nameserver. Check parent glue.</span>@endif</li>
                    @endforeach
                </ul>
            </section>
        @endif
        @if(!empty($result['parent_glue']))
            @php($referral = $result['parent_glue'])
            <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Parent referral and glue</h2>
                @if($referral['status'] === 'observed')
                    <p class="mt-2 text-sm text-slate-600">Observed at {{ $referral['server'] }} ({{ $referral['address'] }}), a nameserver for {{ $referral['parent'] }}.</p>
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Delegated nameserver</th><th scope="col" class="p-3">Glue IPv4</th><th scope="col" class="p-3">Glue IPv6</th><th scope="col" class="p-3">Status</th></tr></thead>
                            <tbody>
                                @foreach($referral['nameservers'] as $peer)
                                    <tr class="border-t border-slate-200">
                                        <th scope="row" class="break-all p-3">{{ $peer['name'] }}</th>
                                        <td class="break-all p-3">{{ $peer['a'] ? implode(', ', $peer['a']) : '—' }}</td>
                                        <td class="break-all p-3">{{ $peer['aaaa'] ? implode(', ', $peer['aaaa']) : '—' }}</td>
                                        <td class="p-3">{{ ! $peer['in_domain'] ? 'Outside the delegated zone' : ($peer['a'] || $peer['aaaa'] ? 'Glue observed' : 'Glue missing in this referral') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="mt-2 text-sm text-amber-800">{{ $referral['status'] === 'parent_unavailable' ? 'A parent nameserver could not be located.' : 'The sampled parent servers did not return a usable referral. Glue status is unknown.' }}</p>
                @endif
            </section>
        @endif
        <p class="mt-3 text-xs text-slate-500">Last checked {{ $checkedAt }} UTC.</p>
    @endif
    <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Registrar glue</h2>
        <p class="mt-2 text-sm text-slate-600">When a zone delegates to a nameserver inside that same zone, register the nameserver address with the registrar or parent-zone operator. The parent referral supplies the glue addresses that resolvers need to reach the nameserver.</p>
        <p class="mt-2 text-sm text-slate-600">The public NS comparison uses recursive DNS. The glue report samples a direct parent referral over TCP. Select a managed zone to run both checks.</p>
    </section>
</section>
<script src="{{ asset('asdesk-settings-check.js') }}?v=nameserver-setup-3" defer></script>
@endsection
