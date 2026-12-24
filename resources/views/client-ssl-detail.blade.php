<h3>{{ $domain?->name ?? $account->primary_domain }}</h3>
<dl class="client-domain-facts">
    @foreach(['Account'=>$account->username,'SSL state'=>$domain?->ssl_status ?? $account->ssl_status,'Certificate'=>$certificate['status'] ?? 'Not collected','Issuer'=>$certificate['issuer'] ?? 'Unavailable','Expires (UTC)'=>$certificate['notAfter'] ?? 'Unavailable','Days left'=>$certificate['remaining_days'] ?? 'Unavailable','Renewal'=>$certificate['renewal'] ?? 'Unavailable','Inventory checked'=>$certificateCheckedAt ?? 'Not collected'] as $label=>$value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
</dl>
@if($certificate)
<details><summary>Certificate details</summary><p class="client-domain-note">Subject: {{ $certificate['subject'] ?? 'Unavailable' }}<br>SHA-256: {{ $certificate['sha256 Fingerprint'] ?? 'Unavailable' }}</p></details>
@endif
@if(!$domain)
    <p class="client-domain-note">Your administrator manages SSL for the primary domain. Contact them to issue or renew its certificate.</p>
@elseif($busy)
    <p class="client-domain-note">An operation is already running. Wait for it to finish before requesting SSL.</p>
    @if($pendingOperation)<button type="button" data-track-domain="{{ route('client.domains.operation-progress',$pendingOperation->id,absolute:false) }}">View progress</button>@endif
@elseif(!in_array($domain->kind,['addon','subdomain'],true) || !in_array($domain->status,['active','ssl_pending','dns_pending'],true) || !in_array($account->status,['active','ssl_pending'],true))
    <p class="client-domain-note">This website is not ready for SSL changes. Contact your administrator.</p>
@elseif($domain->ssl_status==='issued')
    <p class="client-domain-note">SSL is already issued. Renewal runs on the server; ask your administrator to review an expired or expiring certificate.</p>
@else
    <form data-client-domain-operation action="{{ route('client.domains.operate',$domain->id,absolute:false) }}" method="post">@csrf<input type="hidden" name="action" value="ssl"><p class="client-domain-note">AutoSSL checks public DNS before requesting a certificate. HTTP stays available while SSL is pending.</p><button class="customer-primary">Request / Retry AutoSSL</button></form>
@endif
