@extends('reseller-layout')
@section('title', $tab === 'dns' ? 'DNS Zones' : 'SSL / TLS')
@section('content')
    <header>
        <a href="{{ route('reseller.accounts.index', absolute: false) }}">← Hosting Accounts</a>
        @if ($tab === 'dns')<a class="ml-4 underline" href="{{ route('reseller.workspace.show', 'dns', absolute: false) }}">DNS Zones</a>@endif
        <h1>{{ $hosting->username }} · {{ $hosting->primary_domain }}</h1>
    </header>
    <nav aria-label="Account tools" class="flex gap-4">
        @if ($canDns)<a href="{{ route('reseller.hosting.show', ['account' => $hosting, 'tab' => 'dns']) }}" @if ($tab === 'dns') aria-current="page" @endif>DNS Zones</a>@endif
        @if ($canSsl)<a href="{{ route('reseller.hosting.show', ['account' => $hosting, 'tab' => 'ssl']) }}" @if ($tab === 'ssl') aria-current="page" @endif>SSL / TLS</a>@endif
    </nav>
    @if ($errors->any())
        <ul role="alert" class="text-red-800">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    @if ($tab === 'dns')
        @foreach ($names as $name)
            @php($zone = $zones->get($name))
            <section data-reseller-zone="{{ $name }}">
                <h2>{{ $name }}</h2>
                @if (session('status'))<p data-zone-feedback>{{ session('status') }}</p>@endif
                @if ($zone)
                    @php($lastChange = $recentDns->firstWhere('dns_zone_id', $zone->id))
                    @if ($lastChange)
                        <p class="text-sm">Latest change {{ ucfirst($lastChange->status) }}. {{ $lastChange->message }}</p>
                    @endif
                    <div class="flex flex-wrap gap-3" data-zone-filters hidden>
                        <label>Search records <input type="search" data-zone-search placeholder="Name or value"></label>
                        <label>Record type
                            <select data-zone-type>
                                <option value="">All types</option>
                                @foreach (collect($zone->records ?? [])->pluck('type')->unique()->sort() as $type)
                                    <option>{{ $type }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="overflow-x-auto">
                        <table>
                            <thead><tr><th>Name</th><th>Type</th><th>TTL</th><th>Value</th>@if ($dnsEditable->contains($name))<th>Actions</th>@endif</tr></thead>
                            <tbody>
                                @foreach ($zone->records ?? [] as $record)
                                    <tr data-zone-record="{{ $record['type'] }}">
                                        <td>{{ $record['name'] }}</td><td>{{ $record['type'] }}</td><td>{{ $record['ttl'] }}</td><td class="break-all">{{ $record['value'] }}</td>
                                        @if ($dnsEditable->contains($name))
                                        <td>
                                            @if ($record['editable'] ?? false)
                                                <details>
                                                    <summary>Edit or delete</summary>
                                                    <form method="POST" action="{{ route('reseller.hosting.dns.store', ['account' => $hosting, 'zone' => $zone]) }}" class="space-y-2">
                                                        @csrf
                                                        <input type="hidden" name="revision" value="{{ $zone->revision }}">
                                                        <input type="hidden" name="record_id" value="{{ $record['id'] }}">
                                                        <label>Name <input required name="name" value="{{ $record['name'] }}"></label>
                                                        <label>Type <input required name="type" value="{{ $record['type'] }}"></label>
                                                        <label>TTL <input required name="ttl" type="number" min="60" max="604800" value="{{ $record['ttl'] }}"></label>
                                                        <label>Value <input required name="value" value="{{ $record['value'] }}"></label>
                                                        <button name="action" value="edit">Save record</button>
                                                    </form>
                                                    <form method="POST" action="{{ route('reseller.hosting.dns.store', ['account' => $hosting, 'zone' => $zone]) }}">
                                                        @csrf
                                                        <input type="hidden" name="revision" value="{{ $zone->revision }}">
                                                        <input type="hidden" name="record_id" value="{{ $record['id'] }}">
                                                        <label>Type DELETE <input required name="confirmation" pattern="DELETE"></label>
                                                        <button name="action" value="delete">Delete record</button>
                                                    </form>
                                                </details>
                                            @endif
                                        </td>
                                        @endif
                                    </tr>
                                @endforeach
                                <tr data-zone-empty @if (! empty($zone->records)) hidden @endif><td colspan="{{ $dnsEditable->contains($name) ? 5 : 4 }}">No matching records.</td></tr>
                            </tbody>
                        </table>
                    </div>
                    @if ($dnsEditable->contains($name))
                        <details class="mt-3">
                            <summary>Add DNS record</summary>
                            <form method="POST" action="{{ route('reseller.hosting.dns.store', ['account' => $hosting, 'zone' => $zone]) }}" class="space-y-2">
                                @csrf
                                <input type="hidden" name="revision" value="{{ $zone->revision }}">
                                <label>Name <input required name="name" placeholder="{{ $name }}"></label>
                                <label>Type <select name="type">@foreach (['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'] as $type)<option>{{ $type }}</option>@endforeach</select></label>
                                <label>TTL <input required name="ttl" type="number" min="60" max="604800" value="3600"></label>
                                <label>Value <input required name="value"></label>
                                <button name="action" value="add">Queue record</button>
                            </form>
                        </details>
                    @else
                        <p class="mt-2 text-sm">This DNS zone is read-only.</p>
                    @endif
                @else
                    <p>This domain has no dedicated local zone visible here. Ask Admin about shared zones, or update externally hosted DNS at its provider.</p>
                    @if ($sharedIp)<p class="mt-2">Expected website A record · {{ $name }} → {{ $reseller->shared_ip ?? $sharedIp }}</p>@endif
                @endif
            </section>
        @endforeach
    @else
        <section>
            <h2>Certificates</h2>
            <div class="overflow-x-auto">
                <table>
                    <thead><tr><th>Domain</th><th>Status</th><th>Expiry</th><th>Action</th></tr></thead>
                    <tbody>
                        @foreach ($sslTargets as $target => $entry)
                            @php($certificate = $certificates->get($target))
                            <tr>
                                <td>{{ $entry->primary_domain ?? $entry->name }}</td>
                                <td>{{ $certificate['status'] ?? ucfirst(str_replace('_', ' ', $entry->ssl_status ?? 'unavailable')) }}</td>
                                <td>{{ $certificate['notAfter'] ?? $entry->certificate_expires_at ?? 'Unavailable' }}</td>
                                <td>
                                    @if ($entry->ssl_status !== 'issued' || ($certificate['renewal'] ?? null) === 'Certbot')
                                        <form method="POST" action="{{ route('reseller.hosting.ssl.store', $hosting) }}">
                                            @csrf
                                            <button name="target" value="{{ $target }}">{{ $entry->ssl_status === 'issued' ? 'Check renewal' : ($entry->ssl_requested ? 'Retry SSL' : 'Request SSL') }}</button>
                                        </form>
                                    @else
                                        <span>Automatic or administrator-managed renewal</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    <section>
        <h2>Recent operations</h2>
        @forelse ($recentDns->concat($recentIssuance)->concat($recentSsl)->sortByDesc('created_at') as $operation)
            <p class="mb-2">#{{ $operation->id }} · {{ ucfirst($operation->status) }} · {{ $operation->message }}</p>
        @empty
            <p>No recent operations.</p>
        @endforelse
    </section>
@endsection
