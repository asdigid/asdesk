@extends('reseller-layout')
@section('title', 'SSL Certificates')

@push('head')
    @include('client-domains-style')
@endpush

@section('content')
    @php
        $workspace = route('reseller.workspace.show', 'ssl', absolute: false);
    @endphp
    <div class="client-domain-heading">
        <div>
            <h1>SSL Certificates</h1>
            <p>Review certificates and manage SSL for your assigned websites.</p>
        </div>
    </div>
    <nav class="client-domain-tabs" aria-label="SSL Certificates">
        @foreach (['autossl' => 'Auto SSL', 'custom' => 'Custom SSL'] as $key => $label)
            <a href="{{ $workspace }}?tab={{ $key }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @unless ($reseller->allows('ssl'))
        <p>Ask an administrator to enable SSL access for your reseller account.</p>
    @elseif ($tab === 'custom')
        <section>
            <h2>Custom SSL</h2>
            @if ($sites->isEmpty())
                <p>No eligible assigned websites.</p>
            @else
                <p class="client-domain-note">Generate a CSR, obtain a signed certificate, then review and install it. Private keys stay on this server. Websites need an existing HTTPS configuration.</p>
                @include('custom-ssl-form', [
                    'customSslUrl' => route('reseller.ssl.store', absolute: false),
                    'customSslSites' => $sites->map(fn ($site) => [
                        'target' => ($site->kind === 'primary' ? 'account' : 'site').'-'.$site->id,
                        'hostname' => $site->hostname,
                    ]),
                ])
                @push('scripts')
                    <script>{!! file_get_contents(public_path('asdesk-client-custom-ssl.js')) !!}</script>
                @endpush
            @endif
        </section>
    @else
        <div data-reseller-ssl-auto>
            <form method="POST" action="{{ route('reseller.ssl.store', absolute: false) }}" data-ssl-inventory>
                @csrf
                <input type="hidden" name="action" value="ssl_inventory">
                <button class="customer-primary" @disabled($accounts->isEmpty())>Refresh certificates</button>
            </form>
            <p class="client-domain-note">Click a domain for certificate details or select websites to request or retry AutoSSL.</p>
            <form method="GET" action="{{ $workspace }}" class="client-domain-filters">
                <input type="hidden" name="tab" value="autossl">
                <label>Search<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Domain or account"></label>
                <label>Hosting account<select name="account"><option value="">All assigned accounts</option>@foreach ($accounts as $account)<option value="{{ $account->id }}" @selected((string) ($filters['account'] ?? '') === (string) $account->id)>{{ $account->username }}</option>@endforeach</select></label>
                <label>SSL state<select name="ssl"><option value="">All states</option>@foreach (['issued', 'pending', 'not_requested', 'not_checked'] as $state)<option value="{{ $state }}" @selected(($filters['ssl'] ?? '') === $state)>{{ ucfirst(str_replace('_', ' ', $state)) }}</option>@endforeach</select></label>
                <label>Entries per page<select name="per_page">@foreach ([10, 20, 50] as $size)<option @selected((int) ($filters['per_page'] ?? 20) === $size)>{{ $size }}</option>@endforeach</select></label>
                <div class="flex items-end gap-2"><button type="submit">Filter</button><a href="{{ $workspace }}">Reset</a></div>
            </form>
            <div data-ssl-results>
                <p class="client-domain-note">Certificate inventory last checked {{ $inventory['checked_at'] ?? 'not yet collected' }}.</p>
                <section class="client-domain-bulk-toolbar">
                    <span data-ssl-count aria-live="polite">0 selected</span>
                    <button type="button" data-ssl-bulk disabled>Review AutoSSL requests</button>
                    <button type="button" data-ssl-clear disabled>Clear selection</button>
                </section>
                <section class="client-domain-list">
                    <div class="client-domain-table-scroll">
                        <table>
                            <thead><tr><th scope="col"><input type="checkbox" data-ssl-select-page aria-label="Select eligible websites on this page"></th>
                                @foreach (['Domain', 'Account', 'SSL state', 'Certificate', 'Expires (UTC)', 'Days left', 'Renewal'] as $column)<th scope="col">{{ $column }}</th>@endforeach
                            </tr></thead>
                            <tbody>
                                @forelse ($sites as $site)
                                    @php
                                        $target = ($site->kind === 'primary' ? 'account' : 'site').'-'.$site->id;
                                        $certificate = $inventory['rows'][$target] ?? [];
                                        if (($certificate['hostname'] ?? null) !== $site->hostname || ($certificate['owner'] ?? null) !== $site->username) {
                                            $certificate = [];
                                        }
                                        $expires = isset($certificate['notAfter']) ? strtotime($certificate['notAfter']) : false;
                                        $remainingDays = $expires === false ? null : (int) ceil(($expires - now()->timestamp) / 86400);
                                        $details = route('reseller.hosting.show', ['account' => $site->account_id, 'tab' => 'ssl'], absolute: false);
                                    @endphp
                                    <tr data-ssl-row>
                                        <td><input type="checkbox" data-ssl-choice value="{{ $target }}" data-hostname="{{ $site->hostname }}"
                                            data-ssl-action="{{ $site->ssl_status === 'issued' ? 'Check renewal' : 'Request AutoSSL' }}"
                                            data-endpoint="{{ route('reseller.hosting.ssl.store', $site->account_id, absolute: false) }}"
                                            @disabled($site->ssl_status === 'issued' && ($certificate['renewal'] ?? null) !== 'Certbot') aria-label="Select {{ $site->hostname }}"></td>
                                        <td><a data-ssl-details class="font-semibold" href="{{ $details }}">{{ $site->hostname }}</a></td>
                                        <td>{{ $site->username }}</td>
                                        <td>{{ ucfirst(str_replace('_', ' ', $site->ssl_status ?? 'not_checked')) }}</td>
                                        <td>{{ $certificate['status'] ?? 'Not collected' }}</td>
                                        <td>{{ $certificate['notAfter'] ?? '—' }}</td>
                                        <td>{{ $remainingDays ?? '—' }}</td>
                                        <td>{{ $certificate['renewal'] ?? 'Unavailable' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="8">No assigned websites match these filters.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
                {{ $sites->links() }}
            </div>
            <dialog class="client-domain-modal" style="max-width:680px" aria-labelledby="reseller-ssl-details-title" data-ssl-details-dialog>
                <h2 id="reseller-ssl-details-title">Certificate details</h2>
                <dl data-ssl-details-fields class="client-domain-facts"></dl>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" data-ssl-details-action hidden></button>
                    <form method="dialog"><button>Close</button></form>
                </div>
            </dialog>
            <dialog class="client-domain-modal" style="max-width:680px" aria-labelledby="reseller-ssl-operation-title" data-ssl-operation>
                <h2 id="reseller-ssl-operation-title" data-ssl-operation-title>Review AutoSSL requests</h2>
                <ol data-ssl-operation-rows class="my-3 space-y-2" aria-live="polite"></ol>
                <progress data-ssl-progress hidden class="w-full"></progress>
                <p data-ssl-operation-note role="status"></p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" data-ssl-apply>Request AutoSSL</button>
                    <button type="button" data-ssl-close>Close</button>
                </div>
            </dialog>
        </div>
        @push('scripts')
            <script>{!! file_get_contents(public_path('asdesk-reseller-ssl.js')) !!}</script>
        @endpush
    @endunless
@endsection
