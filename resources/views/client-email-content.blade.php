<div data-client-email @if($tab==='explorer') data-client-explorer @endif data-page-title="{{ $groups[$group]['label'] }}" data-email-group="{{ $group }}" class="client-mail">
@include('client-email-style')
<style>
[data-client-explorer] .client-mail-toolbar{display:none!important}
[data-client-explorer] .client-mail-tabs{gap:0;margin:20px 0;border-bottom:1px solid var(--color-border)}[data-client-explorer] .client-mail-tabs a{padding:10px 12px;font-size:13px;color:var(--color-text-secondary)}[data-client-explorer] .client-mail-tabs a[aria-current]{background:transparent;color:var(--color-link);border-bottom:2px solid var(--color-border)}
[data-client-explorer] .client-mail-explorer-panel{background:var(--color-surface);border:1px solid var(--color-border);border-radius:10px;padding:20px;box-shadow:0 1px 2px color-mix(in srgb, var(--color-shadow) 2.35%, transparent)}[data-client-explorer] .client-mail-explorer-panel>h2{margin:0;font-size:15px}[data-client-explorer] .client-mail-explorer-panel>.client-mail-note{margin:8px 0 14px;line-height:1.6}[data-client-explorer] .client-mail-explorer-panel>button{padding:8px 12px;font-size:13px;border-radius:6px;background:var(--color-primary);border:1px solid var(--color-border);color:var(--color-on-primary);font-weight:600;box-shadow:0 2px 4px color-mix(in srgb, var(--color-shadow) 7.06%, transparent)}[data-client-explorer] .client-mail-search-results{border:0!important;border-radius:0!important;padding:0!important;margin:24px 0 0!important}[data-client-explorer] .client-mail-search-results h3{font-size:14px;margin:0 0 12px}[data-client-explorer] .client-mail-search-table{margin:0}[data-client-explorer] .client-mail-search-table table{table-layout:auto;min-width:650px}[data-client-explorer] .client-mail-search-table td{word-break:normal;overflow-wrap:anywhere}[data-client-explorer] .client-mail-search-table :is(th,td){padding:10px 12px}[data-client-explorer] .client-mail-explorer-account{margin:16px 0}[data-client-explorer] .client-mail-explorer-account label{display:grid;gap:6px;font-size:13px;max-width:360px}
</style>

<div class="client-mail-heading"><div><h1>{{ $groups[$group]['label'] }}</h1><p>Manage mail for your hosting account. Last verified: {{ $checkedAt ? $checkedAt->utc()->format('Y-m-d H:i:s').' UTC' : 'Not recorded' }}</p></div>
@if($account)<button type="button" data-mail-refresh data-check="{{ $tab==='rdns' ? 'rdns_check' : 'check' }}" data-account="{{ $account->id }}" data-url="{{ route('client.email.refresh',absolute:false) }}">Refresh Mail</button>@endif</div>
<nav class="client-mail-tabs" aria-label="Email sections">@foreach($groups[$group]['tabs'] as $key=>$label)<a data-mail-page href="{{ route('client.email.index',['group'=>$group,'tab'=>$key,'account'=>$account?->id],absolute:false) }}" @if($tab===$key) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => $label])
{{ $label }}</a>@endforeach</nav>
@if($tab!=='explorer')<h2 class="client-mail-section-title">{{ $groups[$group]['tabs'][$tab] }}</h2>@endif
@if(!in_array($tab,['webmail','explorer','queue','logs'],true))
<form data-mail-filter method="GET" action="{{ route('client.email.index',absolute:false) }}" class="client-mail-filters"><input type="hidden" name="group" value="{{ $group }}"><input type="hidden" name="tab" value="{{ $tab }}">
@if($tab!=='statistics')<label>Search<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Mail resource or domain"></label>@endif<label>Hosting account<select name="account">@foreach($accounts as $item)<option value="{{ $item->id }}" @selected($account?->id===$item->id)>{{ $item->username }} · {{ $item->primary_domain }}</option>@endforeach</select></label>
@if(in_array($tab,['domains','mailboxes','aliases','auto_forward','autoresponders','sending_limits','explorer'],true))<label>Status<select name="status"><option value="">All statuses</option>@foreach($resources->pluck('status')->unique()->sort() as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '')===$status)>{{ ucfirst(str_replace('_',' ',$status)) }}</option>@endforeach</select></label>@endif
@if($tab==='statistics')<label>Period<select name="period">@foreach(['1'=>'Last hour','6'=>'Last 6 hours','24'=>'Last 24 hours'] as $key=>$label)<option value="{{ $key }}" @selected($period===(string)$key)>{{ $label }}</option>@endforeach</select></label>
@else<label>Entries per page<select name="per_page">@foreach([10,20,50] as $size)<option value="{{ $size }}" @selected($perPage===$size)>{{ $size }}</option>@endforeach</select></label>@endif
<a aria-label="Reset filters" data-mail-page class="client-mail-reset" href="{{ route('client.email.index',['group'=>$group,'tab'=>$tab,'account'=>$account?->id],absolute:false) }}">Reset</a></form>
@endif
@if($tab==='explorer' && $accounts->count()>1)
<form data-mail-filter method="GET" action="{{ route('client.email.index',absolute:false) }}" class="client-mail-explorer-account"><input type="hidden" name="group" value="{{ $group }}"><input type="hidden" name="tab" value="explorer"><label>Hosting account<select name="account">@foreach($accounts as $item)<option value="{{ $item->id }}" @selected($account?->id===$item->id)>{{ $item->username }} · {{ $item->primary_domain }}</option>@endforeach</select></label></form>
@endif
@if(!$account)<p>No active hosting account is available.</p>@elseif(!$ready)<p class="client-mail-note" role="status">Mail verification needs refreshing. Use Refresh Mail before changing mail settings.</p>@endif
<div class="client-mail-toolbar">
@if($account && !in_array($tab,['webmail','mailing_lists','spam','rdns','statistics','queue','logs','explorer','auto_forward','autoresponders','sending_limits','dkim','spf','dmarc'],true))<button type="button" data-mail-open class="customer-primary" @disabled(!$ready)>{{ ['domains'=>'Add Mail Domain','mailboxes'=>'Create Mailbox','aliases'=>'Add Alias / Forwarder','explorer'=>'Search Mailbox'][$tab] ?? 'Manage '.$groups[$group]['tabs'][$tab] }}</button>@endif
@if($account && in_array($tab,['domains','mailboxes','aliases'],true))<a class="client-mail-export" href="{{ route('client.email.export',['account'=>$account->id,'kind'=>['domains'=>'domain','mailboxes'=>'mailbox','aliases'=>'alias'][$tab],'q'=>$filters['q'] ?? '', 'status'=>$filters['status'] ?? ''],absolute:false) }}">Export Filtered List (CSV)</a>@endif
</div>
@if($tab==='webmail')
<div class="client-mail-webmail-grid" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;margin-top:18px">
@foreach(['SOGo'=>['Primary webmail','SOGo Webmail','Email, shared folders, contacts and calendars. Sign in using your full mailbox address and its mailbox password.'],'WebMail Lite'=>['Alternative webmail','WebMail Lite','A simpler email interface using the same mailbox credentials. Webmail preferences are separate; message folders are stored on the same mail server.'],'SnappyMail'=>['Webmail','SnappyMail','Sign in with your full mailbox address and mailbox password.']] as $provider=>$card)
@continue(! isset($webmailStatuses[$provider]))
<section class="client-mail-webmail-card {{ $provider==='SOGo' ? 'client-mail-webmail-primary' : '' }}">
<span class="client-mail-note">{{ $card[0] }}</span><h3>{{ $card[1] }}</h3>
<p>Status: <strong>{{ $webmailStatuses[$provider] }}</strong></p>
<p class="client-mail-note">{{ $card[2] }}</p>
@if(isset($webmailLinks[$provider]))<a class="{{ $provider==='SOGo' ? 'customer-primary' : 'client-mail-export' }}" href="{{ $webmailLinks[$provider] }}" target="_blank" rel="noopener noreferrer">Open {{ $provider }}</a>@else<p class="client-mail-note">Contact your administrator to set up this webmail application.</p>@endif
</section>
@endforeach
</div>
@elseif($tab==='spam')
<section><p>Server spam protection is managed by your administrator and applies to incoming mail. Server-wide sender lists are kept private.</p><dl>@foreach($spamPolicy as $key=>$value)<dt>{{ ucfirst(str_replace('_',' ',$key)) }}</dt><dd>{{ $value }}</dd>@endforeach</dl><p>Account-specific spam lists are not supported by the installed mail worker.</p></section>
@elseif($tab==='rdns')
<section><p>Reverse DNS and sending identity are shared server settings managed by your administrator.</p>@forelse($rdns as $key=>$value)<p><strong>{{ ucfirst(str_replace('_',' ',$key)) }}</strong>: {{ is_scalar($value) ? (string)$value : 'See administrator verification' }}</p>@empty<p>No public reverse DNS result is available yet.</p>@endforelse</section>
@elseif($tab==='statistics')
@if($counts!==null)<div class="client-mail-cards">@foreach($counts as $key=>$value)<article>{{ ucfirst($key) }}<strong>{{ $value }}</strong></article>@endforeach</div>@else<p>{{ $statisticsUnavailable ? 'Statistics collection is currently unavailable. Use Refresh Mail to try again; ask your administrator to inspect collection if this continues.' : 'Statistics have not been collected. Use Refresh Mail.' }}</p>@endif
<p class="client-mail-note">Counts include observed events attributed to your mail domains only. Journal coverage may be partial. SMTP receipt events without a recipient domain cannot be attributed and are excluded.</p>
@elseif($tab==='mailing_lists')
@if(!$lists['available'])<p>Mailing lists are available only when the configured Mailman domain is a verified local mail domain owned by this account. Ask your administrator to configure that domain.</p>
@else
@if(isset($lists['error']))<p role="status">{{ $lists['error'] }}</p>@else
<section><h3>Lists</h3>@forelse($lists['entries'] ?? [] as $list)<p><a data-mail-page href="{{ route('client.email.index',['group'=>'accounts','tab'=>'mailing_lists','account'=>$account->id,'list_name'=>$list['list_name'] ?? explode('@',$list['fqdn_listname'] ?? '')[0]],absolute:false) }}">{{ $list['fqdn_listname'] ?? $list['list_id'] ?? 'Private list' }}</a></p>@empty<p>No private lists are available.</p>@endforelse</section>
@if($lists['name'])<section><h3>{{ $lists['name'] }}</h3><h4>Members</h4>@foreach($lists['members'] ?? [] as $member)<p>{{ $member['email'] ?? $member['address'] ?? 'Member' }} · ID {{ $member['member_id'] ?? $member['id'] ?? '—' }}</p>@endforeach<h4>Held posts</h4>@foreach($lists['held'] ?? [] as $post)<p>ID {{ $post['request_id'] ?? $post['id'] ?? '—' }} · {{ $post['subject'] ?? 'Held post' }}</p>@endforeach</section>@endif
@endif
@foreach(['lists'=>'Lists','members'=>'Members','held'=>'Held posts'] as $key=>$label)
@if($key==='lists' || $lists['name'])<nav class="client-mail-pagination" aria-label="{{ $label }} pages">{{ $label }} · Page {{ $filters[$key.'_page'] ?? 1 }}
@if(($filters[$key.'_page'] ?? 1)>1)<a data-mail-page href="{{ route('client.email.index',array_merge($filters,['group'=>'accounts','tab'=>'mailing_lists','account'=>$account->id,$key.'_page'=>($filters[$key.'_page'] ?? 1)-1]),absolute:false) }}">Previous</a>@endif
@if($lists[$key.'_more'] ?? false)<a data-mail-page href="{{ route('client.email.index',array_merge($filters,['group'=>'accounts','tab'=>'mailing_lists','account'=>$account->id,$key.'_page'=>($filters[$key.'_page'] ?? 1)+1]),absolute:false) }}">Next</a>@endif</nav>@endif
@endforeach
<form data-mail-list-operation action="{{ route('client.email.lists',absolute:false) }}" method="POST">@csrf<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><div class="client-mail-form-grid"><label>Action<select name="action"><option value="create">Create private list</option><option value="invite">Invite member</option><option value="remove">Remove member</option><option value="moderate">Moderate post</option></select></label><label>List name<input name="name" value="{{ $lists['name'] }}" pattern="[a-z0-9][a-z0-9-]{0,62}" required></label><label>Email for invitation<input name="email" type="email"></label><label>Member ID<input name="member" type="number" min="1"></label><label>Held post ID<input name="post" type="number" min="1"></label><label>Decision<select name="decision"><option value="discard">Discard</option><option value="accept">Accept</option></select></label></div><button type="submit">Apply List Operation</button></form>
@endif
@elseif($tab==='dmarc')
@include('client-mail-dmarc')
@elseif($tab==='spf')
@include('client-mail-spf')
@elseif($tab==='dkim')
@include('client-mail-dkim')
@elseif($tab==='sending_limits')
@include('client-mail-sending-limits')
@elseif($tab==='auto_forward')
@include('client-mail-auto-forward')
@elseif($tab==='autoresponders')
@include('client-mail-autoresponders')
@elseif($tab==='explorer')
<section class="client-mail-explorer-panel"><h2>Mail Explorer</h2><p class="client-mail-note">Inspect up to 50 messages from one active managed mailbox. Results contain headers and sizes only.</p>@if($account)<button type="button" data-mail-open class="customer-primary" @disabled(!$ready)>Search Mailbox</button>@endif<div data-client-mail-explorer-results aria-live="polite"></div></section>
@elseif(in_array($tab,['logs','queue'],true))
@include('client-mail-activity-card')
@else
<section class="client-mail-table"><div><table><thead><tr><th>Name</th><th>Owner</th><th>Status</th><th>Quota</th><th>Updated</th>@if($tab!=='mailboxes')<th>Details</th>@endif</tr></thead><tbody>@php
$mailboxWebmailUrl = $webmailLinks['SOGo'] ?? $webmailLinks['WebMail Lite'] ?? $webmailLinks['SnappyMail'] ?? null;
@endphp
@forelse($rows as $row)@php
$clientDelegates = collect($row->details['delegates'] ?? [])->filter(fn ($entry) => is_array($entry) && $mailboxes->contains('name', $entry['delegate'] ?? null))->map(fn ($entry) => array_intersect_key($entry, array_flip(['delegate','folders','access','send_as'])))->values()->all();
$clientRecord = ['id'=>$row->id,'name'=>$row->name,'kind'=>$row->kind,'status'=>$row->status,'quota_bytes'=>$row->quota_bytes,'details'=>['domain'=>$row->details['domain'] ?? null,'routing'=>$row->details['routing'] ?? null,'destination'=>$row->details['destination'] ?? null,'delegates'=>$clientDelegates]];
@endphp
<tr @if($tab === 'mailboxes' && $row->kind === 'mailbox' && $row->status === 'active' && $mailboxWebmailUrl) data-mail-webmail="{{ $mailboxWebmailUrl }}" @endif data-mail-record='@json($clientRecord)' data-mail-row="{{ $row->id }}" data-mail-kind="{{ $row->kind }}" data-mail-name="{{ $row->name }}" data-mail-status="{{ $row->status }}" data-mail-editable="{{ $row->managed && $row->status!=='review' && $ready ? '1' : '0' }}" tabindex="0" aria-label="Manage {{ $row->name }}"><td>
<strong>{{ $row->name }}</strong>
</td><td>{{ $account?->username ?? '—' }}</td><td>{{ ucfirst(str_replace('_',' ',$row->status)) }}{{ !$row->managed ? ' · Read only' : '' }}</td><td>{{ $row->kind==='mailbox' ? number_format($row->quota_bytes/1048576).' MiB' : '—' }}</td><td>{{ $row->updated_at?->utc()->format('Y-m-d H:i:s') ?? '—' }}</td>@if($tab!=='mailboxes')<td>
@if(in_array($tab,['dkim','spf','dmarc'],true))<details><summary>DNS records</summary>@foreach(['mx_value'=>'MX','spf_value'=>'SPF','dmarc_value'=>'DMARC','public_key'=>'DKIM'] as $key=>$label)@if(isset($row->details[$key]))<p>{{ $label }}<code>{{ $row->details[$key] }}</code></p>@endif
@endforeach<p>Last checks: {{ json_encode($row->details['dns'] ?? [],JSON_UNESCAPED_SLASHES) }}</p></details>
@elseif($tab==='autoresponders'){{ ($row->details['autoresponder']['enabled'] ?? false) ? 'Enabled' : 'Disabled' }}
@elseif($tab==='sending_limits'){{ !isset($sendingLimits[$row->name]) ? 'Unavailable' : ($sendingLimits[$row->name]===0 ? 'No hourly limit' : $sendingLimits[$row->name].' recipients / hour') }}
@elseif($row->kind==='mailbox')Quota {{ number_format($row->quota_bytes/1048576) }} MiB
@elseif($row->kind==='alias'){{ $row->details['destination'] ?? 'Not recorded' }}
@else{{ $row->details['routing'] ?? 'Not recorded' }}@endif
</td>@endif</tr>@empty<tr><td colspan="{{ $tab==='mailboxes' ? 5 : 6 }}">No matching mail resources.</td></tr>@endforelse</tbody></table></div></section>
@endif
@if(!in_array($tab,['webmail','mailing_lists','spam','rdns','statistics','explorer'],true))<footer class="client-mail-pagination">Showing {{ $total ? ($page-1)*$perPage+1 : 0 }}–{{ min($page*$perPage,$total) }} of {{ $total }}
@if($page>1)<a data-mail-page href="{{ route('client.email.index',array_merge($filters,['page'=>$page-1]),absolute:false) }}">Previous</a>@endif
@if($page*$perPage<$total)<a data-mail-page href="{{ route('client.email.index',array_merge($filters,['page'=>$page+1]),absolute:false) }}">Next</a>@endif</footer>@endif
@if($account)
@if($tab==='explorer')
@include('client-mail-explorer-form')
@else
<template data-mail-form-template><form data-mail-operation method="POST" action="{{ route('client.email.store',absolute:false) }}" data-initial-action="{{ ['domains'=>'domain_create','mailboxes'=>'mailbox_create','aliases'=>'alias_create','autoresponders'=>'mailbox_autoresponder','dkim'=>'dkim_prepare','spf'=>'dns_check','dmarc'=>'dns_check','sending_limits'=>'mailbox_sending_limit','explorer'=>'mailbox_explore'][$tab] ?? 'mailbox_create' }}">@csrf<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><p>Hosting account: <strong>{{ $account->username }}</strong></p>
<div class="client-mail-form-grid">
<label data-client-mail-action-field>Operation<select name="action" data-mail-action>@foreach(['domain_create'=>'Add Mail Domain','domain_route'=>'Change Mail Routing','domain_delete'=>'Delete Mail Domain','mailbox_create'=>'Create Mailbox','mailbox_password'=>'Change Mailbox Password','mailbox_quota'=>'Change Mailbox Quota','mailbox_suspend'=>'Suspend Mailbox','mailbox_resume'=>'Reactivate Mailbox','mailbox_delete'=>'Delete Mailbox','alias_create'=>'Create Alias / Forwarder','alias_update'=>'Change destination','alias_delete'=>'Delete Alias / Forwarder','mailbox_autoresponder'=>'Set Autoresponder','mailbox_delegate_update'=>'Grant Mailbox Delegation','mailbox_delegate_revoke'=>'Revoke Mailbox Delegation','dkim_prepare'=>'Prepare DKIM','dns_check'=>'Check DNS','mailbox_sending_limit'=>'Lower Sending Limit','mailbox_explore'=>'Search Mailbox Metadata'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
<label data-mail-field="resource_id">Mail resource<select name="resource_id"><option value="">Select resource</option>@foreach($resources->where('managed',true)->where('status','!=','review') as $item)<option value="{{ $item->id }}" data-kind="{{ $item->kind }}" data-delegation-revision="{{ $item->details['delegation_revision'] ?? '' }}">{{ $item->name }}</option>@endforeach</select></label>
<label data-mail-field="domain">Domain<select name="domain"><option value="">Select domain</option>@foreach($webDomains->merge($mailDomains->pluck('name'))->unique() as $name)<option value="{{ $name }}" data-local="{{ $mailDomains->where('name',$name)->where('status','local')->isNotEmpty() ? '1':'0' }}">{{ $name }}</option>@endforeach</select></label>
<label data-mail-field="routing">Routing<select name="routing"><option value="external">External mail server</option><option value="local">Local mail delivery</option></select></label>
<label data-mail-field="local_part">Mailbox / alias name<input name="local_part" maxlength="64" placeholder="info" autocomplete="off"><small>Enter a new name, without @domain.</small></label>
<label data-mail-field="destination">Forward to<input type="email" name="destination" maxlength="254" list="client-forward-mailboxes" placeholder="Search mailbox or enter external email" autocomplete="off"><datalist id="client-forward-mailboxes">@foreach($mailboxes->where('status','active') as $item)<option value="{{ $item->name }}"></option>@endforeach</datalist><small>Type to search your mailboxes, or enter an external email address.</small></label>
<label data-mail-field="quota_mb">Mailbox quota (MiB)<input type="number" name="quota_mb" min="1" max="1048576" value="64"></label>
<div data-password-fields class="client-mail-password-fields"><div class="client-mail-password-row"><label data-mail-field="password">New password<input type="password" name="password" minlength="12" maxlength="128" autocomplete="new-password"></label><label data-mail-field="password_confirmation">Confirm password<span class="client-mail-confirm-password"><input type="password" name="password_confirmation" minlength="12" maxlength="128" autocomplete="new-password" aria-describedby="client-mail-password-match"><span data-mail-password-mark aria-hidden="true" hidden></span></span><span id="client-mail-password-match" data-mail-password-match role="status" class="sr-only"></span></label></div><div class="client-mail-form-actions"><button type="button" data-mail-password-generate>Generate password</button><button type="button" data-mail-password-toggle aria-pressed="false">Show password</button></div><p data-password-note role="status"></p></div>
<label data-mail-field="delegate_id">Delegate mailbox<select name="delegate_id"><option value="">Select another mailbox</option>@foreach($mailboxes->where('status','active') as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</select></label>
<label data-mail-field="delegation_revision" hidden><input type="hidden" name="delegation_revision"></label>
<fieldset data-mail-field="folders"><legend>Shared folders</legend>@foreach(['INBOX','Sent','Drafts','Templates'] as $folder)<label class="client-mail-checkbox"><input type="checkbox" name="folders[]" value="{{ $folder }}">{{ $folder }}</label>@endforeach</fieldset>
<label data-mail-field="access">Shared access<select name="access"><option value="read">Read</option><option value="write">Read and write</option></select></label><label data-mail-field="send_as" class="client-mail-checkbox"><input type="checkbox" name="send_as" value="1">Allow send as</label>
<label data-mail-field="vacation_enabled">Autoresponder<select name="vacation_enabled"><option value="1">Enabled</option><option value="0">Disabled</option></select></label><label data-mail-field="vacation_subject">Reply subject<input name="vacation_subject" maxlength="180"></label><label data-mail-field="vacation_message">Reply message<textarea name="vacation_message" maxlength="4000"></textarea></label><label data-mail-field="vacation_start">Start (UTC, optional)<input type="datetime-local" name="vacation_start"></label><label data-mail-field="vacation_end">End (UTC, optional)<input type="datetime-local" name="vacation_end"></label>
<input type="hidden" name="limit_mode" value="custom"><label data-mail-field="recipient_limit">Recipients per hour<input type="number" name="recipient_limit" min="1" max="100000"></label>
<label data-mail-field="search_folder">Folder<select name="search_folder"><option>INBOX</option><option>Sent</option></select></label><label data-mail-field="search_days">Days<input type="number" name="search_days" min="1" max="30" value="7"></label><label data-mail-field="search_sender">Sender (optional)<input name="search_sender" maxlength="120"></label><label data-mail-field="search_recipient">Recipient (optional)<input name="search_recipient" maxlength="120"></label><label data-mail-field="search_subject">Subject (optional)<input name="search_subject" maxlength="120"></label>
<label data-mail-field="confirmation">Confirmation<input name="confirmation" autocomplete="off" maxlength="16"></label>
</div><details data-mail-sharing-info hidden><summary>Sharing details</summary><ul><li>Drafts/Templates folders must already exist.</li><li>Sent-folder access does not configure where webmail saves replies.</li><li>Manual SMTP maps require administrator review before changing send-as permissions.</li></ul></details><p class="client-mail-note" data-mail-operation-help></p><div class="client-mail-form-actions"><button type="submit" class="customer-primary">Apply Operation</button><button type="button" data-mail-close>Cancel</button></div></form></template>
@endif
@endif
</div>
