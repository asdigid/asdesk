<section aria-labelledby="client-dkim-title">
<h3 id="client-dkim-title">DKIM signing records</h3>
<p class="client-mail-note">Prepare a public signing record for each managed mail domain, publish it in DNS, then check DNS to verify it. Existing keys are preserved.</p>
<p class="client-mail-note">Publish records through <a href="{{ route('client.domains.index',['workspace'=>'dns','tab'=>'dns'],absolute:false) }}">DNS</a> or your external DNS provider. These actions do not change DNS automatically.</p>
<div class="client-mail-table"><div><table><thead><tr><th style="width:22%">Domain</th><th style="width:12%">Owner</th><th style="width:20%">DKIM DNS status</th><th style="width:46%">DNS record</th></tr></thead><tbody>
@forelse($rows as $domain)
@php
$details=$domain->details ?? [];
$hasKey=!empty($details['public_key']);
$dns=$details['dns'] ?? [];
$dkimStatus=!$hasKey?'Key not prepared':(!empty($details['dkim_verified'])?'DNS verified':(!empty($dns['checked'])?'DNS needs review':'DNS not checked'));
$txt=$hasKey?'v=DKIM1; k=rsa; p='.$details['public_key']:'Prepare a DKIM key to display its public TXT value.';
$canEdit=$ready && $domain->managed && $domain->status!=='review';
@endphp
<tr data-client-dkim-open="client-dkim-{{ $domain->id }}" tabindex="0" aria-label="DKIM details for {{ $domain->name }}" style="cursor:pointer;vertical-align:top">
<td><strong>{{ $domain->name }}</strong></td><td>{{ $account?->username ?? '—' }}</td>
<td>{{ $dkimStatus }}@if(!empty($dns['checked']))<p class="client-mail-note">Checked {{ gmdate('d M Y, H:i',(int)$dns['checked']) }} UTC</p>@endif
@include('mail-auth-verification', ['verification' => $dns['verification'] ?? null])
</td>
<td><strong class="client-mail-note">TXT · asdig._domainkey.{{ $domain->name }}</strong><pre style="white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-all;max-height:128px;overflow:auto;font-size:12px">{{ $txt }}</pre></td>
</tr>
<template id="client-dkim-{{ $domain->id }}">
<p><strong>{{ $domain->name }}</strong> · {{ $dkimStatus }}</p>
<label>TXT record name<input readonly value="asdig._domainkey.{{ $domain->name }}"></label>
<label>Public TXT value<textarea readonly rows="5">{{ $txt }}</textarea></label>
<p class="client-mail-note">Publish the TXT record in DNS, then choose Check DNS. Existing signing keys are preserved.</p>
@if($domain->managed && $domain->status!=='review')
<form data-mail-operation data-client-dkim-form action="{{ route('client.email.store',absolute:false) }}" method="POST">@csrf
<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><input type="hidden" name="resource_id" value="{{ $domain->id }}">
<label>Action<select name="action"><option value="dkim_prepare">Prepare DKIM key</option><option value="dns_check" @selected($hasKey)>Verify DNS and signing key</option></select></label>
<div class="client-mail-result-actions"><button type="button" data-mail-close>Cancel</button><button type="submit" class="customer-primary" @disabled(!$canEdit)>Apply operation</button></div>
</form>
@else<p class="client-mail-note">This domain is read-only. Contact your administrator to manage signing.</p><button type="button" data-mail-close>Close</button>@endif
</template>
@empty<tr><td colspan="4">No matching mail domains. Add your domain under Mail Domains first.</td></tr>@endforelse
</tbody></table></div></div>
</section>
