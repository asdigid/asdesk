<section aria-labelledby="client-spf-title">
<h3 id="client-spf-title">SPF sender authorization</h3>
<p class="client-mail-note">Review the published SPF record and authorize every service that sends mail for your domain. Merge changes into the existing SPF record; never add a second SPF record.</p>
<p class="client-mail-note">Publish records through <a href="{{ route('client.domains.index',['workspace'=>'dns','tab'=>'dns'],absolute:false) }}">DNS</a> or your external DNS provider. These actions do not change DNS automatically.</p>
<div class="client-mail-table"><div><table><thead><tr><th style="width:22%">Domain</th><th style="width:12%">Owner</th><th style="width:20%">SPF DNS status</th><th style="width:46%">DNS record</th></tr></thead><tbody>
@forelse($rows as $domain)
@php
$details=$domain->details ?? [];
$dns=$details['dns'] ?? [];
$records=array_values(array_filter(explode("\n",$dns['spf'] ?? ''),fn($line)=>preg_match('/^"?v=spf1(?:\s|"|$)/i',trim($line))));
$spfStatus=empty($dns['checked'])?'DNS not checked':(count($records)>1?'Multiple SPF records — review':(count($records)===1?'Record found — review senders':'No SPF record detected'));
$published=implode("\n",$records) ?: 'No published SPF record in this snapshot. Check DNS before making changes.';
$canEdit=$ready && $domain->managed && $domain->status!=='review';
@endphp
<tr data-client-dkim-open="client-spf-{{ $domain->id }}" tabindex="0" aria-label="SPF details for {{ $domain->name }}" style="cursor:pointer;vertical-align:top">
<td><strong>{{ $domain->name }}</strong></td><td>{{ $account?->username ?? '—' }}</td>
<td>{{ $spfStatus }}@if(!empty($dns['checked']))<p class="client-mail-note">Checked {{ gmdate('d M Y, H:i',(int)$dns['checked']) }} UTC</p>@endif
@include('mail-auth-verification', ['verification' => $dns['verification'] ?? null])
</td>
<td><strong class="client-mail-note">Published SPF · {{ $domain->name }}</strong>
<pre style="white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-all;max-height:128px;overflow:auto;font-size:12px">{{ $published }}</pre>
@if(!empty($details['spf_value']))<p class="client-mail-note"><strong>Suggested baseline for this server</strong></p><pre style="white-space:pre-wrap;overflow-wrap:anywhere;font-size:12px">{{ $details['spf_value'] }}</pre><p class="client-mail-note">Preserve other authorized senders when merging this baseline. A detected record does not prove delivery authentication passes.</p>@endif
</td></tr>
<template id="client-spf-{{ $domain->id }}">
<h3>SPF sender authorization</h3><p><strong>{{ $domain->name }}</strong> · {{ $spfStatus }}</p>
<label>Published SPF<textarea readonly rows="4">{{ $published }}</textarea></label>
@if(!empty($details['spf_value']))<label>Suggested baseline<textarea readonly rows="2">{{ $details['spf_value'] }}</textarea></label>@endif
<p class="client-mail-note">Merge authorized senders into one SPF record in DNS. Check DNS after publishing. These actions do not edit DNS or prove authentication passes for actual messages.</p>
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
