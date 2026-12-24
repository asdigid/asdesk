@extends('admin-layout')
@section('title', 'SSL Certificates')
@section('content')
@php
    $workspaceUrl = route('admin.security.ssl-certificates', absolute: false);
    $store = route('admin.security.ssl-store', absolute: false);
    $button = 'rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white';
    $field = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2';
    $inventoryCheckedAt = ! empty($inventory['checked_at']) ? \Illuminate\Support\Carbon::parse($inventory['checked_at'])->utc() : null;
    $inventoryStale = ! $inventoryCheckedAt || $inventoryCheckedAt->lt(now('UTC')->subMinutes(10));
@endphp
<div data-ssl-workspace data-tab="{{ $tab }}">
    <h1 class="text-2xl font-semibold">SSL Certificates</h1>
    <p class="mt-2 text-sm text-slate-500">Inspect, issue, install, and generate certificates for websites and server services.</p>
    <nav data-workspace-tabs aria-label="SSL Certificates tabs" class="my-4 flex flex-wrap border-b border-slate-200">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.security.ssl-certificates', ['tab' => $key], absolute: false) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <div data-ssl-status hidden tabindex="-1" role="status"
        class="mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-800">
        <strong data-ssl-status-title class="block"></strong>
        <p data-ssl-status-message></p>
    </div>
    <section data-ssl-content class="space-y-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-semibold">{{ $tabs[$tab] }}</h2>
            @if ($tab !== 'generate')
                <form method="post" action="{{ $store }}" data-ssl-action>
                    @csrf
                    <input type="hidden" name="action" value="ssl_inventory">
                    <button class="{{ $button }}">Refresh inventory</button>
                </form>
            @endif
        </div>

        @if ($tab === 'history')
            <p class="text-slate-500">Certificate operations requested by your administrator account. Private keys, request payloads, and generated material are excluded.</p>
            <form method="get" action="{{ $workspaceUrl }}" data-ssl-history-filter class="flex flex-wrap items-end gap-3">
                <input type="hidden" name="tab" value="history">
                <label>Status<select name="operation_status" class="{{ $field }}"><option value="">All statuses</option>
                    @foreach (['queued','running','succeeded','completed','failed','cancelled'] as $status)<option value="{{ $status }}" @selected(($filters['operation_status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach
                </select></label>
                <label>Action<select name="operation_action" class="{{ $field }}"><option value="">All actions</option>
                    @foreach (\App\Http\Controllers\SslCertificatesController::ACTIONS as $action)<option value="{{ $action }}" @selected(($filters['operation_action'] ?? '') === $action)>{{ ucfirst(str_replace('_', ' ', substr($action, 4))) }}</option>@endforeach
                </select></label>
                <label>Entries per page<select name="per_page" class="{{ $field }}">@foreach([10,20,50] as $size)<option value="{{ $size }}" @selected((int)($filters['per_page'] ?? 20) === $size)>{{ $size }}</option>@endforeach</select></label>
                <button class="{{ $button }}">Filter</button><a data-ssl-history-link href="{{ route('admin.security.ssl-certificates', ['tab'=>'history'], absolute:false) }}" class="text-blue-700">Reset</a>
            </form>
            <p data-ssl-history-loading hidden role="status">Loading operations…</p>
            <div class="overflow-auto"><table class="w-full text-left"><thead class="bg-slate-100"><tr>@foreach(['Operation','Action','Status','Stage','Result / Reason','Requested (UTC)','Finished (UTC)'] as $label)<th scope="col" class="p-3">{{ $label }}</th>@endforeach</tr></thead><tbody>
                @forelse($operations as $operation)<tr class="border-b border-slate-200"><td class="p-3">#{{ $operation->id }}</td><td class="p-3">{{ ucfirst(str_replace('_',' ',substr($operation->action,4))) }}</td><td class="p-3 {{ $operation->status==='failed' ? 'text-red-700 font-semibold' : '' }}">{{ ucfirst($operation->status) }}</td><td class="p-3">{{ str_replace('_',' ',$operation->stage) }}</td><td class="p-3 break-words">{{ $operation->message }}</td><td class="p-3">{{ $operation->created_at }}</td><td class="p-3">{{ $operation->finished_at ?? '—' }}</td></tr>
                @empty<tr><td colspan="7" class="p-3 text-slate-500">No certificate operations match these filters.</td></tr>@endforelse
            </tbody></table></div>
            <div class="flex flex-wrap items-center gap-4 text-sm"><span>Showing {{ $operations->firstItem() ?? 0 }}–{{ $operations->lastItem() ?? 0 }} of {{ $operations->total() }}</span>
                @if($operations->previousPageUrl())<a data-ssl-history-link href="{{ $operations->previousPageUrl() }}" class="text-blue-700">Previous</a>@endif
                @if($operations->nextPageUrl())<a data-ssl-history-link href="{{ $operations->nextPageUrl() }}" class="text-blue-700">Next</a>@endif
            </div>
        @elseif ($tab === 'installed')
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" aria-label="Certificate expiry summary">
                @foreach($summary as $status=>$count)<div class="rounded-lg border p-4 {{ in_array($status,['Expired','Expiring soon'],true) ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-slate-50' }}"><p class="text-slate-600">{{ $status }}</p><strong class="mt-1 block text-2xl">{{ $count }}</strong></div>@endforeach
            </div>

            @if (empty($inventory['checked_at']))
                <p>Refresh inventory to read the certificates configured on this server.</p>
            @else
                <p data-ssl-snapshot class="text-slate-600">Last scan <time datetime="{{ $inventoryCheckedAt->toIso8601String() }}">{{ $inventoryCheckedAt->format('Y-m-d H:i:s') }} UTC</time> · @if ($inventoryStale)<span class="text-amber-800">Snapshot is stale; the next worker scan is pending.</span>@else<span>Snapshot current</span>@endif</p>
                <label class="block">Search certificates
                    <input type="search" data-ssl-filter class="{{ $field }}" placeholder="Hostname, account, service, issuer, or renewal status">
                </label>
                <label class="block">Certificate status
                    <select data-ssl-status-filter class="{{ $field }}">
                        <option value="">All statuses</option>
                        @foreach (['Valid', 'Expiring soon', 'Expired', 'Unavailable'] as $status)
                            <option>{{ $status }}</option>
                        @endforeach
                    </select>
                </label>
                <p data-ssl-empty role="status" hidden>No certificates match.</p>
                <div class="overflow-auto">
                    <table class="w-full text-left">
                        <thead class="bg-slate-100"><tr>
                            @foreach (['Hostname', 'Account', 'Target', 'Issuer', 'Expires (UTC)', 'Status', 'Renewal', 'Actions'] as $column)
                                <th scope="col" class="p-3">{{ $column }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @forelse ($inventory['rows'] ?? [] as $row)
                                <tr data-ssl-row data-status="{{ $row['status'] ?? 'Unavailable' }}" class="border-b border-slate-200">
                                    <td class="p-3">
                                        <details>
                                            <summary class="cursor-pointer">{{ $row['hostname'] ?? 'Unavailable' }}</summary>
                                            <dl class="mt-2 text-xs">
                                                <dt>Subject</dt><dd>{{ $row['subject'] ?? 'Unavailable' }}</dd>
                                                <dt>SHA-256 fingerprint</dt><dd class="break-all">{{ $row['sha256 Fingerprint'] ?? 'Unavailable' }}</dd>
                                            </dl>
                                        </details>
                                    </td>
                                    <td class="p-3">{{ $row['owner'] ?? '—' }}</td>
                                    <td class="p-3">{{ $row['label'] }}</td>
                                    <td class="p-3">{{ $row['issuer'] ?? '—' }}</td>
                                    <td class="p-3">{{ $row['notAfter'] ?? '—' }}</td>
                                    <td class="p-3">{{ $row['status'] ?? '—' }}</td>
                                    <td class="p-3">{{ $row['renewal'] }}</td>
                                    <td class="p-3"><a data-security-tool-link class="text-blue-700" href="{{ route('admin.security.ssl-certificates', ['tab' => 'autossl', 'target' => $row['id']], absolute: false) }}">AutoSSL</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="8" class="p-3">No certificate targets found.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
            <section class="space-y-3 border-t border-slate-200 pt-4" aria-labelledby="ssl-mail-tls-heading">
                <h3 id="ssl-mail-tls-heading" class="font-semibold">Mail and webmail TLS</h3>
                @if (empty($inventory['mail_tls']['checked_at']))
                    <p>Refresh inventory to check the certificates served by mail and webmail.</p>
                @elseif (empty($inventory['mail_tls']['rows']))
                    <p>No mail or webmail TLS endpoints were detected.</p>
                @else
                    <p class="text-slate-600">Last checked from this server {{ $inventory['mail_tls']['checked_at'] }}</p>
                    <div class="overflow-auto">
                        <table class="w-full text-left" aria-labelledby="ssl-mail-tls-heading">
                            <thead class="bg-slate-100"><tr>
                                @foreach (['Service', 'Hostname', 'Port', 'Issuer', 'Expires (UTC)', 'Live verification', 'AutoSSL'] as $column)
                                    <th scope="col" class="p-3">{{ $column }}</th>
                                @endforeach
                            </tr></thead>
                            <tbody>
                                @foreach ($inventory['mail_tls']['rows'] as $row)
                                    <tr class="border-b border-slate-200">
                                        <th scope="row" class="p-3 font-medium">{{ $row['label'] }}</th>
                                        <td class="p-3">{{ $row['hostname'] ?? '—' }}</td>
                                        <td class="p-3">{{ $row['port'] }}</td>
                                        <td class="p-3">{{ $row['issuer'] ?? '—' }}</td>
                                        <td class="p-3">{{ $row['notAfter'] ?? '—' }}</td>
                                        <td class="p-3">{{ $row['verification'] }}</td>
                                        <td class="p-3">{{ $row['autossl'] ? 'Available' : 'Unavailable' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
            <div class="space-y-3 border-t border-slate-200 pt-4">
                <h3 class="font-semibold">Unused certificates</h3>
                <p>Certbot certificates for deleted domains whose retired Nginx configuration has been removed.</p>
                @if (!empty($inventory['retired_certificates']))
                    <form method="post" action="{{ $store }}" data-ssl-action data-ssl-delete-preview class="space-y-2">
                        @csrf
                        <input type="hidden" name="action" value="ssl_delete_preview">
                        <div data-ssl-selection-tools hidden class="flex flex-wrap items-center gap-3">
                            <label class="inline-flex items-center gap-2">
                                <input type="checkbox" data-ssl-select-all>
                                {{ count($inventory['retired_certificates']) > 20 ? 'Select first 20' : 'Select all' }}
                            </label>
                            <button type="button" data-ssl-reset-selection class="rounded-lg border border-slate-200 px-3 py-2">Reset</button>
                            <span data-ssl-selected-count role="status" class="text-slate-600"></span>
                        </div>
                        @foreach ($inventory['retired_certificates'] as $lineage => $hostname)
                            <label class="block">
                                <input type="checkbox" name="lineages[]" value="{{ $lineage }}">
                                {{ $hostname }} · {{ $lineage }}
                            </label>
                        @endforeach
                        <button class="rounded-lg border border-red-700 px-4 py-2 font-semibold text-red-700">Review deletion</button>
                    </form>
                @else
                    <p>No retired domain certificates are available. Refresh inventory after retired configuration cleanup.</p>
                @endif
            </div>
        @elseif ($tab === 'autossl')
            <p>Issue or retry certificates for websites. For supported services, ASDesk reuses a valid certificate or renews it when due.</p>
            <label class="block">Website
                <select data-ssl-website class="{{ $field }}">
                    <option value="">Choose a website</option>
                    @foreach ($accounts as $account)
                        <option @selected($target === 'account-'.$account->id) value="{{ route('admin.account-operations.store', $account->id, absolute: false) }}"
                            @disabled(!$account->ssl_requested || $account->ssl_status === 'issued')>{{ $account->primary_domain }} · {{ !$account->ssl_requested ? 'Enable SSL in Edit Account' : $account->ssl_status }}</option>
                    @endforeach
                    @foreach ($domains as $domain)
                        <option @selected($target === 'site-'.$domain->id) value="{{ route('admin.domains.operations', $domain->id, absolute: false) }}"
                            @disabled($domain->ssl_status === 'issued')>{{ $domain->name }} · {{ $domain->ssl_status }}</option>
                    @endforeach
                </select>
            </label>
            <form data-ssl-website-form method="post" data-ssl-action data-review="Issue or retry SSL for the selected website?">
                @csrf<input type="hidden" name="action" value="ssl">
                <button class="{{ $button }}" disabled data-ssl-website-submit>Review website SSL</button>
            </form>
            <form method="post" action="{{ $store }}" data-ssl-action data-review="Renew the selected website certificate if due?" class="space-y-3 border-t border-slate-200 pt-4">
                @csrf<input type="hidden" name="action" value="ssl_website_renew"><input type="hidden" name="acknowledge" value="1">
                <label class="block">Website certificate
                    <select name="target" required class="{{ $field }}">
                        <option value="">Choose a Certbot-managed website</option>
                        @foreach ($inventory['rows'] ?? [] as $row)
                            @if ($row['label'] === 'Website' && $row['renewal'] === 'Certbot')
                                <option value="{{ $row['id'] }}" @selected($target === $row['id'])>{{ $row['hostname'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <button class="{{ $button }}">Review website renewal</button>
            </form>
            @if (!empty($services['revision']))
                <form method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" data-ssl-action data-review="Apply AutoSSL to the selected services?" class="space-y-3 border-t border-slate-200 pt-4">
                    @csrf
                    <input type="hidden" name="action" value="ssl">
                    <input type="hidden" name="revision" value="{{ $services['revision'] }}">
                    <input type="hidden" name="acknowledge" value="1">
                    <fieldset class="space-y-2">
                        <legend class="font-semibold">Services</legend>
                        @foreach ($services['targets'] ?? [] as $service)
                            <label class="block"><input type="checkbox" name="services[]" value="{{ $service['id'] }}" @disabled(empty($service['available'])) @checked(!empty($service['available']) && $target === $service['id'])>
                                {{ $service['label'] }} · {{ $service['hostname'] ?? ($service['message'] ?? 'Unavailable') }}</label>
                        @endforeach
                    </fieldset>
                    @include('service-ssl-contact')
                    <button class="{{ $button }}">Review service SSL</button>
                </form>
            @endif
        @elseif ($tab === 'install')
            <p>Select a TLS target and a certificate source. You can paste a CA-signed PEM chain for a CSR generated in ASDesk. The matching private key stays on the server.</p>
            <form action="{{ $store }}" method="post" data-ssl-action data-ssl-preview class="space-y-3">
                @csrf<input type="hidden" name="action" value="ssl_preview">
                <label class="block">TLS target
                    <select name="target" required class="{{ $field }}">
                        <option value="">Choose a TLS target</option>
                        @foreach ($inventory['rows'] ?? [] as $row)
                            @if (isset($row['notAfter']) && $row['renewal'] !== 'Managed service' && !in_array($row['id'], ['panel', 'hostname_panel'], true))
                                <option value="{{ $row['id'] }}" @selected($target === $row['id'])>{{ $row['hostname'] }} · {{ $row['label'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label class="block">Certificate source
                    <select name="source" class="{{ $field }}">
                        <option value="generated">Generated in ASDesk</option>
                        <option value="managed">Existing Certbot certificate</option>
                    </select>
                </label>
                <div data-ssl-source="generated" class="space-y-3">
                    <label class="block">Generated certificate or CSR
                        <select name="generated" class="{{ $field }}">
                            <option value="">Choose a generated item</option>
                            @foreach ($generated as $item)
                                <option value="{{ $item['id'] }}">{{ $item['hostname'] }} · {{ $item['kind'] }} · #{{ $item['id'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block">Upload signed certificate and intermediates (PEM)
                        <input type="file" data-ssl-pem-upload accept=".pem,.crt,.cer" class="{{ $field }}">
                    </label>
                    <label class="block">Or paste signed certificate and intermediates (PEM)
                        <textarea name="certificate" rows="5" maxlength="24576" class="{{ $field }} font-mono" placeholder="Paste the leaf certificate first. Leave blank to use a generated self-signed certificate."></textarea>
                    </label>
                </div>
                <div data-ssl-source="managed" hidden>
                    <label class="block">Managed certificate
                        <select name="lineage" class="{{ $field }}">
                            <option value="">Choose a certificate</option>
                            @foreach ($inventory['lineages'] ?? [] as $lineage)
                                <option>{{ $lineage }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <button class="{{ $button }}">Validate and review</button>
            </form>
        @elseif ($tab === 'generate')
            <form method="post" action="{{ $store }}" data-ssl-action class="flex flex-wrap items-end gap-3">
                @csrf<input type="hidden" name="action" value="ssl_generate">
                <label>Hostname<input name="hostname" required maxlength="253" placeholder="example.com" class="{{ $field }}"></label>
                <label>Type<select name="kind" class="{{ $field }}"><option value="csr">Certificate signing request (CSR)</option><option value="self-signed">Self-signed certificate (30 days)</option></select></label>
                <button class="{{ $button }}">Generate</button>
            </form>
            @foreach ($generated as $item)
                <details class="border-t border-slate-200 pt-3">
                    <summary class="cursor-pointer">{{ $item['hostname'] }} · {{ $item['kind'] }} · #{{ $item['id'] }}</summary>
                    <textarea readonly rows="8" class="{{ $field }} font-mono" aria-label="Generated public PEM">{{ $item['pem'] }}</textarea>
                </details>
            @endforeach
        @else
            <p>Certbot handles website renewal. ASDesk’s service renewal timer checks registered panel and mail certificates.</p>
            @foreach ($inventory['timers'] ?? [] as $unit => $state)
                <details class="border-t border-slate-200 pt-3"><summary class="cursor-pointer">{{ $unit }}</summary><pre class="overflow-auto">{{ $state }}</pre></details>
            @endforeach
            @foreach ($inventory['renewals'] ?? [] as $service => $renewal)
                <div class="border-t border-slate-200 pt-3">
                    <strong>{{ $service }}</strong>
                    <p>Contact email {{ $renewal['email'] ?? '—' }}</p>
                    <p>Last attempt {{ $renewal['renew_attempted_at'] ? gmdate('Y-m-d H:i:s', $renewal['renew_attempted_at']).' UTC' : '—' }}</p>
                    @if ($renewal['last_error']) <p role="status">{{ $renewal['last_error'] }}</p> @endif
                </div>
            @endforeach
            <form method="post" action="{{ $store }}" data-ssl-action data-review="Check registered service certificates and renew those due?">
                @csrf<input type="hidden" name="action" value="ssl_renew_check"><input type="hidden" name="acknowledge" value="1">
                <button class="{{ $button }}">Review renewal check</button>
            </form>
        @endif
    </section>
    <dialog data-review-dialog data-ssl-review class="rounded-lg border border-slate-200 bg-white p-5 shadow-lg backdrop:bg-slate-900/40">
        <h2 class="text-lg font-semibold" data-ssl-review-title>Review certificate operation</h2>
        <pre data-ssl-review-text class="my-3 whitespace-pre-wrap break-words text-sm"></pre>
        <form method="dialog" class="flex justify-end gap-3">
            <button value="cancel" class="rounded-lg border border-slate-200 px-4 py-2 text-sm" autofocus>Cancel</button>
            <button value="apply" class="{{ $button }}">Confirm</button>
        </form>
    </dialog>
    @include('web-site-progress')
    <dialog data-review-dialog data-ssl-result aria-labelledby="ssl-result-title"
        class="rounded-lg border border-slate-200 bg-white p-5 shadow-lg backdrop:bg-slate-900/40">
        <h2 id="ssl-result-title" class="text-lg font-semibold"></h2>
        <p data-ssl-result-message class="my-3 whitespace-pre-line break-words text-sm"></p>
        <form method="dialog" class="flex justify-end"><button class="{{ $button }}" autofocus>Done</button></form>
    </dialog>
    <template data-ssl-install-form>
        <form method="post" action="{{ $store }}">
            @csrf<input type="hidden" name="action" value="ssl_install"><input type="hidden" name="review"><input type="hidden" name="acknowledge" value="1">
        </form>
    </template>
</div>
<script src="{{ asset('asdesk-ssl-certificates.js') }}?v={{ hash_file('sha256', public_path('asdesk-ssl-certificates.js')) }}" defer></script>
@endsection
