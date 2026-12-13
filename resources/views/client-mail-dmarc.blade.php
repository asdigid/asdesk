<section aria-labelledby="client-dmarc-title">
<h3 id="client-dmarc-title">DMARC policy records</h3>
<p class="client-mail-note">Review the policy published at _dmarc for each domain. Start with monitoring when no policy exists, and review legitimate sending services before applying a stricter policy. Preserve an existing policy unless you intend to change it.</p>
<p class="client-mail-note">Publish records through <a href="{{ route('client.domains.index',['workspace'=>'dns','tab'=>'dns'],absolute:false) }}">DNS</a> or your external DNS provider. These actions do not change DNS automatically.</p>
<div class="client-mail-table"><div><table><thead><tr><th style="width:22%">Domain</th><th style="width:12%">Owner</th><th style="width:20%">DMARC DNS status</th><th style="width:46%">DNS record</th></tr></thead><tbody>
@forelse($rows as $domain)
@php
$details=$domain->details ?? [];
$dns=$details['dns'] ?? [];
$records=array_values(array_filter(explode("\n",$dns['dmarc'] ?? ''),fn($line)=>preg_match('/^"?v=DMARC1(?:;|\s|"|$)/i',trim($line))));
$dmarcStatus=empty($dns['checked'])?'DNS not checked':(count($records)>1?'Multiple DMARC records — review':(count($records)===1?'Record found — review policy':'No DMARC record detected'));
$published=implode("\n",$records) ?: 'No published DMARC record in this snapshot. Check DNS before making changes.';
$canEdit=$ready && $domain->managed && $domain->status!=='review';
@endphp
<tr data-client-dkim-open="client-dmarc-{{ $domain->id }}" tabindex="0" aria-label="DMARC details for {{ $domain->name }}" style="cursor:pointer;vertical-align:top">
<td><strong>{{ $domain->name }}</strong></td><td>{{ $account?->username ?? '—' }}</td>
<td>{{ $dmarcStatus }}@if(!empty($dns['checked']))<p class="client-mail-note">Checked {{ gmdate('d M Y, H:i',(int)$dns['checked']) }} UTC</p>@endif
@include('mail-auth-verification', ['verification' => $dns['verification'] ?? null])
</td>
<td><strong class="client-mail-note">TXT · _dmarc.{{ $domain->name }}</strong>
<pre style="white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-all;max-height:128px;overflow:auto;font-size:12px">{{ $published }}</pre>
@if(!$records)<p class="client-mail-note"><strong>Suggested starting policy · monitoring</strong></p><pre style="white-space:pre-wrap;overflow-wrap:anywhere;font-size:12px">{{ $details['dmarc_value'] ?? 'v=DMARC1; p=none' }}</pre>@endif
<p class="client-mail-note">A published policy alone does not prove SPF or DKIM alignment passes for actual messages.</p>
</td></tr>
<template id="client-dmarc-{{ $domain->id }}">
<h3>DMARC policy records</h3><p><strong>{{ $domain->name }}</strong> · {{ $dmarcStatus }}</p>
<label>Published DMARC<textarea readonly rows="4">{{ $published }}</textarea></label>
@if(!$records)<label>Suggested starting policy<textarea readonly rows="2">{{ $details['dmarc_value'] ?? 'v=DMARC1; p=none' }}</textarea></label>@endif
<p class="client-mail-note">Publish one DMARC policy at _dmarc in DNS. Check DNS after publishing. These actions do not edit DNS or prove SPF or DKIM alignment passes for actual messages.</p>
@if($domain->managed && $domain->status!=='review')
<form data-mail-operation data-client-dkim-form method="POST" action="{{ route('client.email.store',absolute:false) }}">@csrf
<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><input type="hidden" name="resource_id" value="{{ $domain->id }}"><input type="hidden" name="action" value="dns_check">
<div class="client-mail-result-actions"><button type="button" data-mail-close>Cancel</button><button type="submit" class="customer-primary" @disabled(!$canEdit)>Verify DNS and signing key</button></div>
</form>
@else<p class="client-mail-note">This domain is read-only. Contact your administrator to manage it.</p><button type="button" data-mail-close>Close</button>@endif
</template>
@empty<tr><td colspan="4">No matching mail domains. Add your domain under Mail Domains first.</td></tr>@endforelse
</tbody></table></div></div>
</section>
