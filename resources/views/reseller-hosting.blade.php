@extends('reseller-layout')
@section('title', $tab === 'dns' ? 'DNS Records' : 'SSL / TLS')

@push('head')
    @if ($tab === 'dns')
        <style>
            {!! file_get_contents(public_path('asdesk-account-workspace.css')) !!}
            {!! file_get_contents(public_path('asdesk-creation-flow.css')) !!}
        </style>
    @endif
    <style>
        #customer-content .reseller-dns-heading { margin-block: 16px 12px; }
        #customer-content [data-reseller-zone] { padding: 14px; margin-block: 12px; }
        #customer-content [data-reseller-zone] > h2 { margin-bottom: 4px; }
        #customer-content .reseller-dns-table :is(th, td) { padding: 8px 12px; vertical-align: middle; }
        #customer-content [data-reseller-zone] :is(.reseller-dns-toolbar, .reseller-dns-add-actions, .reseller-dns-table) button { padding: 6px 10px; font-size: .8125rem; }
        #customer-content [data-reseller-zone] .reseller-dns-toolbar summary { padding: 6px 10px; font-size: .8125rem; }
    </style>
@endpush

@section('content')
    @if ($tab === 'dns')
        <header class="reseller-dns-heading flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold">DNS Records</h1>
                <p class="mt-1 text-sm" style="color:var(--color-text-secondary)">Manage DNS records for your hosting domains.</p>
            </div>
            <a class="rounded-lg border border-slate-200 px-3 py-2 text-sm" href="{{ route('reseller.workspace.show', 'dns', absolute: false) }}">Back to DNS Zones</a>
        </header>
        @foreach ($names as $name)
            @php($zone = $zones->get($name))
            <section data-reseller-zone="{{ $name }}">
                <h2>{{ $name }}</h2>
                @if ($zone)
                    @include('reseller-dns-records', $dnsListings->get($name) + ['canEdit' => $dnsEditable->contains($name)])
                @else
                    <p>This domain has no dedicated local zone visible here. Ask Admin about shared zones, or update externally hosted DNS at its provider.</p>
                    @if ($sharedIp)<p class="mt-2">Expected website A record · {{ $name }} → {{ $reseller->shared_ip ?? $sharedIp }}</p>@endif
                @endif
            </section>
        @endforeach
    @else
        <header class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-2xl font-semibold">SSL / TLS</h1>
            <a class="rounded-lg border border-slate-200 px-3 py-2 text-sm" href="{{ route('reseller.workspace.show', 'ssl', absolute: false) }}">Back to SSL</a>
        </header>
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
    <section data-reseller-dns-history>
        <h2>Recent operations</h2>
        @forelse ($recentDns->concat($recentIssuance)->concat($recentSsl)->sortByDesc('created_at') as $operation)
            <p class="mb-2">#{{ $operation->id }} · {{ ucfirst($operation->status) }} · {{ $operation->message }}</p>
        @empty
            <p>No recent operations.</p>
        @endforelse
    </section>
@endsection

@push('scripts')
    @if ($tab === 'dns')
        <script>
            {!! file_get_contents(public_path('asdesk-creation-flow.js')) !!}
        </script>
    @endif
@endpush
