<div data-client-domains data-workspace="ssl" data-workspace-title="SSL" data-list-url="{{ route('client.domains.index', absolute:false) }}">
    <div class="client-domain-heading"><div><h1>SSL Certificates</h1><p>Review certificates and request AutoSSL for your websites.</p></div></div>
    @include('client-domain-workspace-tabs')
    <button type="button" data-client-ssl-refresh data-csrf="{{ csrf_token() }}" data-url="{{ route('client.ssl-inventory.store',absolute:false) }}" class="customer-primary">Refresh certificates</button>
    <p role="status" aria-live="polite" data-client-ssl-refresh-status></p>
    <p class="client-domain-note">Click a row for SSL details, or select eligible addon domains/subdomains to request AutoSSL together. Primary-domain SSL is administrator-managed.</p>
    <form data-client-domain-filter method="get" action="{{ route('client.domains.index', absolute:false) }}" class="client-domain-filters">
        <input type="hidden" name="workspace" value="ssl"><input type="hidden" name="tab" value="autossl"><input type="hidden" name="sort" value="name"><input type="hidden" name="direction" value="asc">
        <label>Search<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Domain or account"></label>
        <label>Hosting account<select name="account"><option value="">All my accounts</option>@foreach($accounts as $account)<option value="{{ $account->id }}" @selected((string)($filters['account'] ?? '') === (string)$account->id)>{{ $account->username }}</option>@endforeach</select></label>
        <label>SSL state<select name="ssl"><option value="">All states</option>@foreach(['issued','pending','not_requested','not_checked'] as $state)<option value="{{ $state }}" @selected(($filters['ssl'] ?? '') === $state)>{{ ucfirst(str_replace('_',' ',$state)) }}</option>@endforeach</select></label>
        <label>Entries per page<select name="per_page">@foreach([10,20,50] as $size)<option @selected((int)($filters['per_page'] ?? 20) === $size)>{{ $size }}</option>@endforeach</select></label>
        <a data-domain-page class="client-domain-filter-reset" href="{{ route('client.domains.index',['workspace'=>'ssl','tab'=>'autossl'],absolute:false) }}">Reset</a>
    </form>
    <p class="client-domain-note">Certificate inventory last checked: {{ $certificates['checked_at'] ?? 'Not collected' }}. Metadata refreshes after website SSL changes and hourly. Use Refresh certificates to check now.</p>
    <section class="client-domain-bulk-toolbar" data-client-domain-toolbar><span data-client-domain-count>0 selected</span><label><span class="sr-only">Bulk action</span><select data-client-domain-action aria-label="Bulk action"><option value="ssl">Request / Retry AutoSSL</option></select></label><button type="button" data-client-domain-review class="customer-primary" disabled>Review requests</button><button type="button" data-client-domain-clear>Clear selection</button><small data-client-domain-selection-note>Select eligible domains on this page. Maximum 20 per request.</small></section>
    <section class="client-domain-list"><div class="client-domain-table-scroll"><table><thead><tr><th><input type="checkbox" data-client-domain-select-page aria-label="Select eligible domains on this page"></th>@foreach(['Domain','Account','SSL state','Certificate','Expires (UTC)','Days left','Renewal'] as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead><tbody>
    @forelse($sites as $site)
        @php($certificate = $certificates['rows'][($site->source==='primary' ? 'account-' : 'site-').$site->id] ?? null)
        @php($canRenew = $site->status === 'active' && ($certificate['renewal'] ?? null) === 'Certbot')
        @php($bulkEligible = $site->source === 'site' && in_array($site->kind, ['addon','subdomain'], true) && in_array($site->status, ['active','ssl_pending','dns_pending'], true) && in_array($accounts->firstWhere('id',$site->account_id)?->status, ['active','ssl_pending'],true) && !in_array($site->id,$busyDomainIds,true) && !in_array($site->account_id,$busyAccountIds,true) && ($site->ssl_status !== 'issued' || $canRenew))
        <tr data-domain-detail="{{ route('client.domains.detail',['kind'=>$site->source,'id'=>$site->id,'ssl_details'=>1],absolute:false) }}" tabindex="0" aria-label="View SSL for {{ $site->name }}">
            <td><input type="checkbox" data-client-domain-select value="{{ $site->id }}" data-domain-name="{{ $site->name }}" data-domain-ssl="{{ $site->ssl_status }}" data-domain-renewable="{{ $canRenew ? 'true' : 'false' }}" data-domain-eligible="{{ $bulkEligible ? 'true' : 'false' }}" data-operation-url="{{ route('client.domains.operate',$site->id,absolute:false) }}" @disabled(!$bulkEligible) aria-label="Select {{ $site->name }}"></td><td><button type="button" class="client-domain-row" data-domain-detail="{{ route('client.domains.detail',['kind'=>$site->source,'id'=>$site->id,'ssl_details'=>1],absolute:false) }}">{{ $site->name }}</button></td><td>{{ $site->owner }}</td><td>{{ ucfirst(str_replace('_',' ',$site->ssl_status)) }}</td><td>{{ $certificate['status'] ?? 'Not collected' }}</td><td>{{ $certificate['notAfter'] ?? '—' }}</td><td>{{ $certificate['remaining_days'] ?? '—' }}</td><td>{{ $certificate['renewal'] ?? 'Unavailable' }}</td>
        </tr>
    @empty<tr><td colspan="8">No owned domains match these filters.</td></tr>@endforelse
    </tbody></table></div></section>
    <footer class="client-domain-pagination"><span>Showing {{ $sites->firstItem() ?? 0 }}–{{ $sites->lastItem() ?? 0 }} of {{ $sites->total() }}</span><div>
        @if($sites->previousPageUrl())<a data-domain-page href="{{ $sites->previousPageUrl() }}">Previous</a>@endif
        @if($sites->nextPageUrl())<a data-domain-page href="{{ $sites->nextPageUrl() }}">Next</a>@endif
    </div></footer>
</div>
