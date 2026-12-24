@extends('admin-layout')
@php
$facts=$server?->facts ?? [];
$services=! empty($facts['services'])?$facts['services']:['postfix'=>'not checked','dovecot'=>'not checked','rspamd'=>'not checked','asdesk-mail-redis'=>'not checked'];
$webmailLiteStatus = strtolower(trim((string) ($facts['webmail_lite'] ?? '')));
$webmailLiteLabel = in_array($webmailLiteStatus, ['configured', 'ready'], true) ? 'Ready' : ucfirst($facts['webmail_lite'] ?? 'Not configured');
$mailGroups = \App\PanelFeatureSettings::emailGroups();
$mailGroup = 'accounts';
foreach ($mailGroups as $key=>$definition) { if (isset($definition['tabs'][$tab])) { $mailGroup=$key; break; } }
$mailHeading = $mailGroups[$mailGroup]['label'];
$mailTabs = $mailGroups[$mailGroup]['tabs'];
$mailDescription = match ($mailGroup) {
    'accounts' => 'Manage mailboxes, domains, forwarding and webmail access.',
    'protection' => 'Review spam protection and domain authentication.',
    'activity' => 'Inspect delivery statistics, the queue and mail logs.',
    'server' => 'Check mail service readiness and connection settings.',
};

@endphp
@section('title', $mailHeading)
@section('content')
<section data-mail-workspace data-mail-groups='@json($mailGroups)' data-local-management="{{ ($localManagement ?? false) ? 'true' : 'false' }}" data-ready="{{ $ready?'true':'false' }}">
<div data-mail-header class="mb-5 flex flex-wrap items-start justify-between gap-4"><div><h1 data-mail-heading tabindex="-1" class="text-2xl font-semibold">{{ $mailHeading }}</h1><p class="mt-2 text-sm text-slate-500">{{ $mailDescription }}</p></div>
@if(in_array($tab, ['overview', 'configuration', 'sender_ip'], true) || (in_array($tab, ['domains', 'mailboxes'], true) && ! $ready && ! ($localManagement ?? false)))
<button type="button" data-mail-create="check" class="rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm text-blue-700">Check Server</button>
@endif
</div>
<div data-mail-navigation data-mail-group="{{ $mailGroup }}">
<nav data-mail-tabs class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4" aria-label="{{ $mailHeading }} tabs">
@foreach($mailTabs as $key=>$label)
<a data-mail-tab="{{ $key }}" href="{{ route('admin.email.index',['tab'=>$key],absolute:false) }}" @if($tab===$key) aria-current="page" @endif class="rounded-lg border px-3 py-2 text-sm {{ $tab===$key?'border-blue-600 bg-blue-50 text-blue-700':'border-slate-200 bg-white text-slate-600' }}">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span></a>
@endforeach
</nav>
</div>
<div data-email-tab-loader></div>
<div data-mail-tab-heading>
    @unless(in_array($tab, ['explorer', 'sending_limits', 'rdns', 'statistics'], true))
        <h2 class="mb-4 text-lg font-semibold">{{ $mailTabs[$tab] ?? 'Mailbox' }}</h2>
    @endunless
</div>
<div data-mail-global-limits>
@if($tab==='sending_limits')
@php
    $policyPath = '/etc/asdig-sending-limits.json';
    $overridePath = '/etc/asdig-sending-limits-mailboxes.json';
    $policy = is_readable($policyPath) ? json_decode(file_get_contents($policyPath) ?: '{}', true) : [];
    $overrides = is_readable($overridePath) ? json_decode(file_get_contents($overridePath) ?: '{}', true) : [];
    $defaultLimit = $policy['recipients_per_hour'] ?? null;
    $canSave = $ready && is_int($defaultLimit) && is_array($overrides);
@endphp
@include('mail-sending-limits', ['showGlobalLimits' => true])
@endif
</div>
<form data-mail-filter method="get" class="mb-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-5 sm:grid-cols-3" @if(! in_array($tab,['domains','mailboxes','aliases','dkim','spf','dmarc','statistics','sending_limits','autoresponders','auto_forward'],true)) hidden @endif>
<input type="hidden" name="tab" value="{{ $tab }}"><input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
<label data-mail-resource-filter @if($tab==='statistics') hidden @endif class="text-sm">Search<input name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Name or queue identifier" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-resource-filter @if($tab==='statistics') hidden @endif class="text-sm">Owner<select name="account" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All owners</option>
@foreach($accounts as $account)
<option value="{{ $account->id }}" @selected((string)($filters['account'] ?? '')===(string)$account->id)>{{ $account->username }}</option>
@endforeach
</select></label>
<label data-mail-resource-filter @if($tab==='statistics') hidden @endif class="text-sm">Status<select name="state" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All statuses</option>
@foreach(['active','suspended','local','external','review'] as $state)
<option value="{{ $state }}" @selected(($filters['state'] ?? '')===$state)>{{ ucfirst($state) }}</option>
@endforeach
</select></label>
<label data-mail-resource-filter @if($tab==='statistics') hidden @endif class="text-sm">Entries per page<select name="per_page" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">@foreach([10,20,50] as $size)<option value="{{ $size }}" @selected((int)($filters['per_page'] ?? 20)===$size)>{{ $size }}</option>@endforeach</select></label>
<label data-mail-stat-filter @if($tab!=='statistics') hidden @endif class="text-sm">Period<select name="stat_period" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
@foreach(['1'=>'Last hour','6'=>'Last 6 hours','24'=>'Last 24 hours'] as $hours=>$label)<option value="{{ $hours }}" @selected((string)($filters['stat_period'] ?? '24')===(string)$hours)>{{ $label }}</option>@endforeach
</select></label>
<label data-mail-stat-filter @if($tab!=='statistics') hidden @endif class="text-sm">Recipient domain<select name="stat_domain" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All server events</option>
@foreach(array_keys($facts['statistics']['periods']['24']['domains'] ?? []) as $name)<option value="{{ $name }}" @selected(($filters['stat_domain'] ?? '')===$name)>{{ $name }}</option>@endforeach
</select></label><a aria-label="Reset filters" data-mail-link data-mail-reset href="{{ route('admin.email.index',['tab'=>$tab],absolute:false) }}" class="text-sm text-blue-600">Reset</a>
</form>
<style>[data-mail-feedback]:empty{display:none}[data-mail-workspace] [data-mail-filter]{grid-template-columns:minmax(0,1.4fr) minmax(0,1.2fr) minmax(0,1fr) minmax(0,.7fr) auto;align-items:end;gap:12px}[data-mail-workspace] [data-mail-filter] label{min-width:0}[data-mail-workspace] [data-mail-filter] [data-mail-reset]{white-space:nowrap;padding:9px 0}@media(max-width:640px){[data-mail-workspace] [data-mail-filter]{grid-template-columns:repeat(2,minmax(0,1fr))}}</style>
<p data-mail-feedback role="status" class="mb-3 text-sm text-slate-500">@unless(in_array($tab, ['overview', 'sending_limits', 'rdns', 'autoresponders', 'auto_forward', 'mailing_lists', 'queue', 'logs'], true))Updates are automatic when filters change. Click a row for details and available actions.@endunless</p>
<div data-mail-results data-tab="{{ $tab }}">
@if ($tab === 'configuration' && gethostname() === 'jkt.asdesk.web.id')
    @include('managed-mail-setup-form')
@endif

@if(in_array($tab, ['configuration', 'sender_ip', 'explorer'], true))
@include('mail-advanced', ['tab' => $tab, 'configuration' => $facts['configuration'] ?? [], 'revision' => $facts['configuration_revision'] ?? null, 'checkedAt' => $server?->checked_at, 'ready' => $ready, 'mailboxes' => $delegateMailboxes])
@elseif($tab==='sending_limits')
@include('mail-sending-limits', ['showGlobalLimits' => false])
@elseif($tab==='mailing_lists')
{!! $mailingListPanel !!}
@elseif($tab==='auto_forward')
@include('mail-auto-forward')
@elseif($tab==='autoresponders')
<section aria-labelledby="mail-autoresponders-title" class="rounded-xl border border-slate-200 bg-white p-6">
    <h2 id="mail-autoresponders-title" class="text-xl font-semibold">Mailbox autoresponders</h2>
    <p class="mt-2 text-sm text-slate-600">Send a vacation reply at most once per sender per day. Automated messages and mailing list traffic are skipped. Schedule times are in UTC.</p>
    @if($errors->any())
        <p role="alert" class="mt-3 text-sm text-red-800">{{ $errors->first() }}</p>
    @endif
    <div class="mt-5 overflow-x-auto rounded-lg border border-slate-200">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50"><tr><th scope="col" class="p-3" style="width:28%">Mailbox</th><th scope="col" class="p-3" style="width:11%">Status</th><th scope="col" class="p-3" style="width:44%">Schedule (UTC)</th><th scope="col" class="p-3" style="width:17%"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                @forelse($items as $mailbox)
                    @php
                        $rule = $mailbox->details['autoresponder'] ?? null;
                        $clock = gmdate('Y-m-d\TH:i');
                        $status = match (true) {
                            ! $rule => 'Off',
                            $mailbox->status !== 'active' => 'Mailbox suspended',
                            ! empty($rule['end']) && $rule['end'] <= $clock => 'Expired',
                            ! empty($rule['start']) && $rule['start'] > $clock => 'Scheduled',
                            default => 'Active',
                        };
                        $dialogId = 'mail-vacation-'.$mailbox->id;
                    @endphp
                    <tr class="border-t border-slate-200">
                        <th scope="row" class="break-all p-3">{{ $mailbox->name }}</th>
                        <td class="p-3">{{ $status }}</td>
                        <td class="p-3">{{ $rule ? (str_replace('T', ' ', $rule['start'] ?? 'Immediate').' → '.str_replace('T', ' ', $rule['end'] ?? 'No end')) : '—' }}</td>
                        <td class="p-3 text-right">
                            <button type="button" command="show-modal" commandfor="{{ $dialogId }}" aria-label="Edit autoresponder for {{ $mailbox->name }}" @disabled(! $ready || (! $rule && $mailbox->status !== 'active')) class="whitespace-nowrap rounded-lg border border-blue-200 px-4 py-2 text-blue-700 disabled:opacity-50">Edit reply</button>
                            <dialog id="{{ $dialogId }}" aria-labelledby="{{ $dialogId }}-title" class="asdig-discard-dialog rounded-xl border border-slate-200 bg-white p-6 text-left">
                                <h3 id="{{ $dialogId }}-title" class="text-lg font-semibold">Mailbox autoresponder</h3>
                                <p class="mt-1 break-all text-sm text-slate-600">{{ $mailbox->name }}</p>
                                <form data-mail-autoresponder-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
                                    @csrf
                                    <input type="hidden" name="action" value="mailbox_autoresponder">
                                    <input type="hidden" name="resource_id" value="{{ $mailbox->id }}">
                                    <label class="block">State
                                        <select name="vacation_enabled" class="mt-1 block w-full rounded-lg border border-slate-300 p-2">
                                            <option value="0" @selected(! $rule)>Off</option>
                                            <option value="1" @selected($rule) @disabled($mailbox->status !== 'active')>Enabled</option>
                                        </select>
                                    </label>
                                    <label class="block">Subject<input name="vacation_subject" maxlength="180" value="{{ $rule['subject'] ?? '' }}" class="mt-1 block w-full rounded-lg border border-slate-300 p-2"></label>
                                    <label class="block">Reply message<textarea name="vacation_message" rows="4" maxlength="4000" class="mt-1 block w-full rounded-lg border border-slate-300 p-2">{{ $rule['message'] ?? '' }}</textarea></label>
                                    <label class="block">Start (UTC)<input type="datetime-local" name="vacation_start" value="{{ $rule['start'] ?? '' }}" class="mt-1 block w-full rounded-lg border border-slate-300 p-2"></label>
                                    <label class="block">End (UTC)<input type="datetime-local" name="vacation_end" value="{{ $rule['end'] ?? '' }}" class="mt-1 block w-full rounded-lg border border-slate-300 p-2"></label>
                                    <p class="text-xs text-slate-600">Leave Start blank for immediate replies and End blank to keep replying until turned off.</p>
                                    <p data-sending-limit-error role="alert" hidden class="text-sm text-red-800"></p>
                                    <div class="flex justify-end gap-3">
                                        <button type="button" command="close" commandfor="{{ $dialogId }}" class="rounded-lg border border-slate-200 px-4 py-2">Cancel</button>
                                        <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Save reply</button>
                                    </div>
                                </form>
                            </dialog>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-4 text-slate-500">No matching managed mailboxes.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-mail-pagination class="mt-4">{{ $items->links() }}</div>
</section>
@elseif($tab==='rdns')
@php
    $rdns = $facts['rdns'] ?? null;
    $rdnsStatuses = ['pass' => 'Aligned', 'missing_ptr' => 'PTR missing', 'hostname_mismatch' => 'SMTP hostname mismatch', 'forward_mismatch' => 'Forward DNS mismatch', 'multiple_ptr' => 'Multiple PTR records', 'lookup_failed' => 'DNS check unavailable'];
@endphp
<section aria-labelledby="mail-rdns-title" class="rounded-xl border border-slate-200 bg-white p-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h2 id="mail-rdns-title" class="text-xl font-semibold">rDNS Checker</h2>
            <p class="mt-2 text-sm text-slate-600">Compare the default Postfix SMTP HELO hostname with public reverse and forward DNS.</p>
        </div>
        <button type="button" data-mail-create="rdns_check" @disabled(! $ready) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check reverse DNS</button>
    </div>
    @unless($ready)
        <p class="mt-4 text-sm text-amber-800">Run Check Server to verify the mail foundation before starting this check.</p>
    @endunless
    @if($rdns)
        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-500">Default SMTP HELO hostname</dt><dd class="font-semibold">{{ $rdns['helo'] }}</dd></div>
            <div><dt class="text-slate-500">Last checked</dt><dd>{{ $rdns['checked_at'] }}</dd></div>
        </dl>
        @if($rdns['routed'])
            <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Postfix has custom routing or relay settings. A recipient may see the relay's IP and hostname.</p>
        @endif
        <div class="mt-5 space-y-4">
            @forelse($rdns['checks'] as $check)
                @php
                    [$cardTone, $statusTone] = match ($check['status']) {
                        'pass' => ['border-emerald-200 bg-emerald-50', 'text-emerald-800'],
                        'hostname_mismatch', 'forward_mismatch', 'multiple_ptr' => ['border-amber-200 bg-amber-50', 'text-amber-900'],
                        'missing_ptr' => ['border-red-200 bg-red-50', 'text-red-800'],
                        default => ['border-slate-200 bg-slate-50', 'text-slate-700'],
                    };
                @endphp
                <article class="rounded-lg border p-4 text-sm {{ $cardTone }}">
                    <h3 class="font-semibold">{{ $check['ip'] }} <span class="font-normal text-slate-500">{{ $check['source'] }}</span></h3>
                    <p class="mt-2 font-semibold {{ $statusTone }}">{{ $rdnsStatuses[$check['status']] ?? 'Review required' }}</p>
                    <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div><dt class="text-slate-500">PTR records</dt><dd class="break-all">{{ $check['ptr'] ? implode(', ', $check['ptr']) : 'None reported' }}</dd></div>
                        <div><dt class="text-slate-500">Forward DNS</dt>
                            @forelse($check['forward'] as $forward)
                                <dd class="break-all">{{ $forward['hostname'] }} → {{ $forward['addresses'] ? implode(', ', $forward['addresses']) : ($forward['status'] === 'lookup_failed' ? 'Lookup unavailable' : 'No address') }}</dd>
                            @empty
                                <dd>Unavailable</dd>
                            @endforelse
                        </div>
                    </dl>
                    <p class="mt-3">{{ $check['guidance'] }}</p>
                </article>
            @empty
                <p class="text-sm text-amber-800">No public SMTP bind or configured mail IP matched the enabled Postfix address families.</p>
            @endforelse
        </div>
        <p class="mt-4 text-xs text-slate-500">This check uses configured address candidates. It does not measure public egress through NAT, relays, or destination-specific routes.</p>
    @else
        <p class="mt-5 text-sm text-slate-600">No reverse DNS check has been run yet.</p>
    @endif
</section>
@elseif($tab==='statistics')
@php
$statistics=$facts['statistics'] ?? [];
$period=(string)($filters['stat_period'] ?? '24');
$statDomain=$filters['stat_domain'] ?? '';
$bucket=$statistics['periods'][$period] ?? [];
$totals=$statDomain!==''?($bucket['domains'][$statDomain] ?? null):($bucket['all'] ?? null);
@endphp
<section aria-label="Mail Statistics" class="rounded-xl border border-slate-200 bg-white p-6">
<div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-xl font-semibold">Mail Statistics</h2><button data-mail-create="check" class="rounded-lg border border-blue-200 px-4 py-2 text-sm text-blue-700">Collect / Refresh</button></div>
<p class="mt-3 text-sm text-slate-500">Read-only journal snapshot. Collect / Refresh uses the Check Server review and progress workflow. Periods end at collection time; refresh to collect newer activity.</p>
<p class="mt-3 text-sm">Collected: {{ $statistics['collected_at'] ?? 'Not collected' }}</p>
@if(($statistics['status'] ?? '')==='available' && is_array($totals))
<p class="mt-2 text-sm">Source: {{ $statistics['source'] }}. Requested window: {{ $statistics['window_start'] }} to {{ $statistics['window_end'] }}.</p>
<p class="mt-2 text-sm">Observed journal records: {{ $statistics['first_observed'] ?? 'None' }} to {{ $statistics['last_observed'] ?? 'None' }}. Scanned: {{ $statistics['records_scanned'] }}; unreadable: {{ $statistics['invalid_records'] }}.</p>
<p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Coverage is partial / unverified. Journal retention, missing mail-facility logging and rotation can omit events; zero means no matching observed events, not proof of no mail. @if($statistics['limited'] ?? false)The newest 50,000 records were used; earlier records were omitted.@endif @if($statistics['journal_warning'] ?? false)Journal reported a warning; inspect journalctl as root.@endif</p>
<div class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
@foreach(['received'=>'SMTP accepted queue events','sent'=>'Successful recipient deliveries','deferred'=>'Deferred delivery attempts','rejected'=>'SMTP rejections'] as $kind=>$label)
<div class="rounded-lg border border-slate-200 p-4"><p class="text-sm text-slate-500">{{ $label }}</p><p class="mt-3 text-2xl font-semibold">{{ $statDomain!=='' && $kind==='received'?'Unavailable':($totals[$kind] ?? 0) }}</p></div>
@endforeach
</div>
<p class="mt-4 text-sm text-slate-500">Delivery counts include SMTP, LMTP, local and virtual transports, including local delivery. These are log events, not unique messages: retries and multiple recipients count separately. Rejections count NOQUEUE reject records. Domain filters match the logged recipient domain only; outbound sender-domain reporting is unavailable. SMTP acceptance records have no recipient domain, so accepted totals are server-wide only. Bodies, subjects and addresses are not retained in statistics.</p>
@else
<p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{{ $statistics['message'] ?? 'No statistics snapshot is available for this selection. Run Collect / Refresh after the mail foundation is verified.' }}</p>
@endif
</section>
@elseif($tab==='overview')
<div data-mail-server-status class="mb-5 rounded-xl border {{ $ready?'border-blue-200 bg-blue-50':'border-amber-200 bg-amber-50' }} p-4 text-sm"><strong>{{ $ready?'Mail services verified':'Setup or verification required' }}</strong><p class="mt-2">{{ $server?->message ?? 'The root mail worker has not checked this server yet. Install the mail foundation, then run Check Server. Mail-changing actions stay locked.' }}</p><p class="mt-2 text-xs text-slate-500">Last checked: {{ $server?->checked_at?$server->checked_at->utc()->format('Y-m-d H:i:s').' UTC':'Not checked' }}. Public inbound connectivity and DNS propagation require separate verification.</p>@if(array_key_exists('sogo_mail_alias_ready',$facts))<p class="mt-2 text-xs text-slate-600">SOGo alias HTTPS status for <code>{{ $facts['sogo_mail_alias_url'] }}</code>: <strong>{{ $facts['sogo_mail_alias_ready']?'Reachable':'Unavailable' }}</strong>.</p>@endif</div>
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
@foreach($services as $name=>$status)
<div class="rounded-xl border border-slate-200 bg-white p-5"><p class="text-sm text-slate-500">{{ $name }}</p><p class="mt-3 font-semibold">{{ ucfirst($status) }}</p></div>
@endforeach
</div><div class="mt-5 grid gap-4 sm:grid-cols-3"><div class="rounded-xl border border-slate-200 bg-white p-5"><p class="text-sm text-slate-500">SMTP hostname</p><p class="mt-2 break-all font-semibold">{{ $facts['hostname'] ?? 'Awaiting installation' }}</p></div><div class="rounded-xl border border-slate-200 bg-white p-5"><p class="text-sm text-slate-500">Inbound mail</p><p class="mt-2 font-semibold">{{ $facts['inbound'] ?? 'Standby until verified' }}</p></div><div class="rounded-xl border border-slate-200 bg-white p-5"><p class="text-sm text-slate-500">Queued messages</p><p class="mt-2 text-xl font-semibold">{{ $facts['queue_count'] ?? '—' }}</p></div></div>
<div class="mt-5 rounded-xl border border-slate-200 bg-white p-5 text-sm leading-6"><strong>Connection settings</strong><p class="mt-2">IMAPS: port 993 with SSL/TLS. SMTP submission: port 587 with STARTTLS, or 465 with SSL/TLS. Use the full mailbox address and its separate mailbox password.</p><p class="mt-2">Start with Mail Domains, choose local or external routing, then add a mailbox. Local SMTP activation requires at least one enabled local mailbox. Switching routing does not change MX records.</p></div>
@elseif(in_array($tab,['dkim','spf','dmarc'],true))
<div class="mb-5 rounded-xl border border-blue-100 bg-blue-50 p-5 text-sm">
<h2 class="font-semibold">{{ match($tab){'dkim'=>'DKIM signing records','spf'=>'SPF sender authorization',default=>'DMARC policy records'} }}</h2>
<p class="mt-2">{{ $tab==='dkim'?'Prepare a public signing record for each managed mail domain, publish it in DNS, then check DNS to verify it. Existing keys are preserved.':($tab==='spf'?'Review the published SPF record and authorize every service that sends mail for your domain. Merge changes into the existing SPF record; never add a second SPF record.':'Review the policy published at _dmarc for each domain. Start with monitoring when no policy exists, and review legitimate sending services before applying a stricter policy. Preserve an existing policy unless you intend to change it.') }}</p>
<p class="mt-2">Records are published through <a href="{{ route('admin.dns.zones.index',absolute:false) }}" class="font-semibold text-blue-600">DNS Zones</a> or your external DNS provider. These views do not change DNS automatically.</p>
</div>
<div class="overflow-x-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
@foreach(['name'=>'Domain','owner'=>'Owner'] as $key=>$label)
<th class="p-4" aria-sort="{{ ($filters['sort'] ?? 'name')===$key?(($filters['direction'] ?? 'asc')==='asc'?'ascending':'descending'):'none' }}"><a data-mail-link href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>($filters['sort'] ?? 'name')===$key && ($filters['direction'] ?? 'asc')==='asc'?'desc':'asc','page'=>1]) }}">{{ $label }} ↕</a></th>
@endforeach
<th class="p-4">{{ strtoupper($tab).' DNS status' }}</th><th class="p-4">DNS record</th></tr></thead><tbody>
@forelse($items as $item)
@php
$details=$item->details ?? [];
$dns=$details['dns'] ?? [];
$hasKey=!empty($details['public_key']);
$spfRecords=array_values(array_filter(explode("\n",$dns['spf'] ?? ''),fn ($line)=>preg_match('/^"?v=spf1(?:\s|"|$)/i',trim($line))));
$authenticationStatus=$tab==='dkim'?(!$hasKey?'Key not prepared':(!empty($details['dkim_verified'])?'DNS verified':(!empty($dns['checked'])?'DNS needs review':'DNS not checked'))):(empty($dns['checked'])?'DNS not checked':(count($spfRecords)>1?'Multiple SPF records — review':(count($spfRecords)===1?'Record found — review senders':'No SPF record detected')));
$dmarcRecords=array_values(array_filter(explode("\n",$dns['dmarc'] ?? ''),fn ($line)=>preg_match('/^"?v=DMARC1(?:;|\s|"|$)/i',trim($line))));
if($tab==='dmarc'){
    $authenticationStatus=empty($dns['checked'])?'DNS not checked':(count($dmarcRecords)>1?'Multiple DMARC records — review':(count($dmarcRecords)===1?'Record found — review policy':'No DMARC record detected'));
}
$row=['id'=>$item->id,'name'=>$item->name,'kind'=>$item->kind,'owner'=>$item->hosting_account_id,'owner_name'=>$item->account?->username,'managed'=>$item->managed,'status'=>$item->status,'quota_bytes'=>$item->quota_bytes,'details'=>$details];
@endphp
<tr data-mail-record='@json($row)' tabindex="0" class="cursor-pointer border-t border-slate-100 align-top hover:bg-blue-50"><td class="p-4 font-semibold text-blue-600">{{ $item->name }}</td><td class="p-4">{{ $item->account?->username ?? 'Server / Unassigned' }}</td><td class="p-4">{{ $authenticationStatus }}@if(!empty($dns['checked']))<p class="mt-2 text-xs text-slate-500">Checked {{ gmdate('d M Y, H:i',(int)$dns['checked']) }} UTC</p>@endif
@include('mail-auth-verification', ['verification' => $dns['verification'] ?? null])
<button type="button" data-mail-verify @disabled(!$ready || !$item->managed || $item->status === 'review') class="mt-3 rounded-lg border border-blue-200 px-3 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Verify DNS and signing key</button>
</td><td class="p-4">
@if($tab==='dkim')
<p class="text-xs font-semibold">TXT · asdig._domainkey.{{ $item->name }}</p>
<pre class="mt-2 max-h-32 overflow-auto whitespace-pre-wrap break-all text-xs">{{ $hasKey?'v=DKIM1; k=rsa; p='.$details['public_key']:'Prepare a DKIM key to display its public TXT value.' }}</pre>
@elseif($tab==='dmarc')
<p class="text-xs font-semibold">TXT · _dmarc.{{ $item->name }}</p><pre class="mt-2 max-h-32 overflow-auto whitespace-pre-wrap break-all text-xs">{{ implode("\n",$dmarcRecords) ?: 'No published DMARC record in this snapshot. Check DNS before making changes.' }}</pre>
@if(!$dmarcRecords)<p class="mt-3 text-xs font-semibold">Suggested starting policy · monitoring</p><pre class="mt-1 whitespace-pre-wrap break-all text-xs">{{ $details['dmarc_value'] ?? 'v=DMARC1; p=none' }}</pre>@endif
<p class="mt-2 text-xs text-slate-500">A published policy alone does not prove SPF or DKIM alignment passes for actual messages.</p>
@else
<p class="text-xs font-semibold">Published SPF · {{ $item->name }}</p><pre class="mt-2 max-h-32 overflow-auto whitespace-pre-wrap break-all text-xs">{{ implode("\n",$spfRecords) ?: 'No published SPF record in this snapshot. Check DNS before making changes.' }}</pre>
@if(!empty($details['spf_value']))<p class="mt-3 text-xs font-semibold">Suggested baseline for this server</p><pre class="mt-1 whitespace-pre-wrap break-all text-xs">{{ $details['spf_value'] }}</pre><p class="mt-1 text-xs text-slate-500">Preserve other authorized senders when merging this baseline. A detected record does not prove delivery authentication passes.</p>@endif
@endif
</td></tr>
@empty<tr><td colspan="4" class="p-6 text-slate-500">No matching mail domains. Add your domain under Mail Domains first.</td></tr>@endforelse
</tbody></table></div><div data-mail-pagination class="mt-4">{{ $items->links() }}</div>
@elseif($tab==='queue')
@include('mail-queue')
@elseif(in_array($tab,['domains','mailboxes','aliases'],true))
@php
$mailboxWebmailUrl = null;
$webmailFeatures = \App\PanelFeatureSettings::current();
if ($webmailFeatures['sogo_enabled'] && ($facts['sogo'] ?? '') === 'ready' && preg_match('~\Ahttps://[a-z0-9.-]+/(?:SOGo/)?\z~', $facts['sogo_url'] ?? '')) {
    $mailboxWebmailUrl = $facts['sogo_url'];
} elseif ($webmailFeatures['webmail_lite_enabled'] && $webmailLiteStatus === 'configured' && preg_match('~\Ahttps://[a-z0-9.-]+/\z~', $facts['webmail_lite_url'] ?? '')) {
    $mailboxWebmailUrl = $facts['webmail_lite_url'];
} elseif ($webmailFeatures['snappymail_enabled'] && preg_match('~\Ahttps://[a-z0-9.-]+/\z~', $facts['snappymail_url'] ?? '')) {
    $mailboxWebmailUrl = $facts['snappymail_url'];
}
@endphp
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
<div class="flex gap-3">
@if($tab==='domains')<button type="button" data-mail-create="domain_create" @disabled(! $ready && ! ($localManagement ?? false)) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Add Mail Domain</button>@endif
@if($tab==='mailboxes')<button type="button" data-mail-create="mailbox_create" @disabled(! $ready && ! ($localManagement ?? false)) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Create Mailbox</button>@endif
@if($tab==='aliases')<button type="button" data-mail-create="alias_create" @disabled(! $ready) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Create Alias / Forwarder</button>@endif
</div><a data-mail-export href="{{ route('admin.email.export',request()->except('page'),absolute:false) }}" class="rounded-lg border border-blue-200 px-4 py-2 text-sm text-blue-700">Export Filtered List (CSV)</a></div>
<div class="overflow-x-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
@foreach(['name'=>'Name','owner'=>'Owner','status'=>'Status','quota_bytes'=>'Quota','updated_at'=>'Checked'] as $key=>$label)
<th class="p-4" aria-sort="{{ ($filters['sort'] ?? 'name')===$key?(($filters['direction'] ?? 'asc')==='asc'?'ascending':'descending'):'none' }}"><a data-mail-link href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>($filters['sort'] ?? 'name')===$key && ($filters['direction'] ?? 'asc')==='asc'?'desc':'asc','page'=>1]) }}">{{ $label }} ↕</a></th>
@endforeach
</tr></thead><tbody>
@forelse($items as $item)
@php
$row=['id'=>$item->id,'name'=>$item->name,'kind'=>$item->kind,'owner'=>$item->hosting_account_id,'owner_name'=>$item->account?->username,'managed'=>$item->managed,'status'=>$item->status,'quota_bytes'=>$item->quota_bytes,'details'=>$item->details ?? []];
@endphp
@php
if ($tab === 'mailboxes' && $item->kind === 'mailbox' && $item->status === 'active' && $mailboxWebmailUrl) {
    $row['webmail_url'] = $mailboxWebmailUrl;
}
@endphp
<tr data-mail-record='@json($row)' tabindex="0" class="cursor-pointer border-t border-slate-100 hover:bg-blue-50"><td class="p-4 font-semibold text-blue-600">
{{ $item->name }}
</td><td class="p-4">{{ $item->account?->username ?? 'Server / Unassigned' }}</td><td class="p-4">{{ ucfirst($item->status) }}{{ $item->managed?'':' · Read-only' }}</td><td class="p-4">{{ $item->kind==='mailbox'?number_format($item->quota_bytes/1048576).' MB':'—' }}</td><td class="p-4 text-xs text-slate-500">{{ $item->updated_at?->utc()->format('Y-m-d H:i:s') }}</td></tr>
@empty
<tr><td colspan="5" class="p-6 text-slate-500">No matching resources. Inventory refreshes when the root worker is available. Existing mail records remain read-only until explicitly registered.</td></tr>
@endforelse
</tbody></table></div><div data-mail-pagination class="mt-4">{{ $items->links() }}</div>
@if($tab==='domains')<p class="mt-4 text-sm text-slate-500">Use each domain’s details for DKIM preparation, DNS status and recommended records. Publish reviewed records in <a href="{{ route('admin.dns.zones.index',absolute:false) }}" class="text-blue-600">DNS Zones</a>. SPF recommendations must be merged with existing senders; do not publish a second SPF record.</p>@endif
@elseif($tab==='spam')
<div class="rounded-xl border border-slate-200 bg-white p-5"><h2 class="text-lg font-semibold">Rspamd Protection</h2><p class="mt-3 text-sm leading-6 text-slate-600">SPF, DKIM and DMARC verification are handled by Rspamd. DKIM signing is enabled per domain only after its public key is verified in DNS. Separate SpamAssassin, OpenDKIM and OpenDMARC daemons are not required by this configuration.</p><div class="mt-5 grid gap-4 sm:grid-cols-2"><p class="text-sm">Add spam header at score: <strong>{{ $facts['spam']['header_score'] ?? 6 }}</strong></p><p class="text-sm">Reject at score: <strong>{{ $facts['spam']['reject_score'] ?? 15 }}</strong></p></div><button data-mail-create="spam_update" @disabled(! $ready) class="mt-5 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Edit Spam Protection</button><p class="mt-4 text-xs text-slate-500">Sender allowlists reduce score; they do not bypass authentication checks. Blocklists reject matching envelope senders. Greylisting remains disabled in this stage.</p></div>
@elseif($tab==='logs')
@include('mail-delivery-events')
<details class="mt-5 rounded-xl border border-slate-200 bg-white p-5"><summary class="cursor-pointer font-semibold">Recent Mail Service Logs</summary><p class="mt-2 text-xs text-slate-500">Bounded root-worker snapshot from the last hour. No message bodies are shown. Recognized credential fields are redacted.</p><pre class="mt-4 max-h-[32rem] overflow-auto whitespace-pre-wrap break-all rounded-lg bg-slate-50 p-4 text-xs">{{ implode("\n",$facts['logs'] ?? ['Logs are available after the mail foundation is verified.']) }}</pre></details>
@php
$cliLogs=[
    ['Mail services', 'systemd journal: /var/log/journal/ or /run/log/journal/', "journalctl -u postfix -u dovecot -u rspamd --since '1 hour ago' --no-pager -n 120 -o short-iso"],
    ['Live mail activity', 'systemd journal', 'journalctl -f -u postfix -u dovecot -u rspamd -o short-iso'],
    ['Traditional mail log (if configured)', '/var/log/maillog', "if [ -f /var/log/maillog ]; then tail -n 120 /var/log/maillog; else echo 'No maillog file; use journalctl above.'; fi"],
    ['Root system mailbox', '/var/spool/mail/root or /var/mail/root', "# Read local system notifications without deleting messages.\nif [ -s /var/spool/mail/root ]; then\n  less /var/spool/mail/root\nelif [ -s /var/mail/root ]; then\n  less /var/mail/root\nelse\n  echo 'No messages found in the standard root mailbox paths.'\nfi\n# In less: Space = next page; /text = search; q = quit."],
    ['SOGo webmail', '/var/log/sogo/sogo.log; systemd journal', "tail -n 120 /var/log/sogo/sogo.log\njournalctl -u sogod --since '1 hour ago' --no-pager -n 120"],
    ['WebMail Lite PHP errors', '/var/lib/asdig-webmail/php-error.log', 'tail -n 120 /var/lib/asdig-webmail/php-error.log'],
    ['Webmail proxy / PHP services', 'systemd journal', "journalctl -u nginx -u php84-php-fpm --since '1 hour ago' --no-pager -n 120"],
    ['Failed panel mail operations', '/var/lib/asdig-agent/mail-manager/<ID>-error.json', "ls -lt /var/lib/asdig-agent/mail-manager/*-error.json\n# Replace 14 with the failed operation ID.\npython3 -m json.tool /var/lib/asdig-agent/mail-manager/14-error.json"],
];
@endphp
<div class="mt-5 rounded-xl border border-slate-200 bg-white p-5" data-mail-cli-logs><h2 class="font-semibold">CLI Log Reference</h2><p class="mt-2 text-sm text-slate-500">Run these commands as root over SSH. Select and copy a command below. File logs are available only when their service is installed and logging to that path; journal files are read with journalctl. These commands display logs without changing configuration.</p>
<div class="mt-4 asdig-mail-log-scroll" role="region" aria-label="CLI log commands" tabindex="0"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="p-4">Purpose / Log location</th><th class="p-4">CLI command</th></tr></thead><tbody>
@foreach($cliLogs as [$purpose,$location,$command])
<tr class="border-t border-slate-100 align-top"><td class="p-4"><strong>{{ $purpose }}</strong><p class="mt-2 break-all text-xs text-slate-500">{{ $location }}</p></td><td class="p-4"><pre class="overflow-auto whitespace-pre-wrap break-all rounded-lg bg-slate-50 p-4 text-xs"><code>{{ $command }}</code></pre></td></tr>
@endforeach
</tbody></table></div><p class="mt-3 text-xs text-slate-500">Root system mail is separate from hosted webmail and can contain cron reports, alerts and delivery failures. CLI output is not redacted like the panel snapshot. Remove credentials and private message information before sharing logs. Failed-operation details are root-only; the ID also identifies its diagnostic directory under /var/lib/asdig-agent/mail-manager/.</p></div>

@elseif($tab==='webmail')
<div class="grid gap-5 sm:grid-cols-2">
@php($webmailFeatures = \App\PanelFeatureSettings::current())
@if($webmailFeatures['sogo_enabled'])
<div class="rounded-xl border border-blue-200 bg-white p-6"><span class="text-xs font-semibold text-blue-700">Primary webmail</span><h2 class="mt-2 text-lg font-semibold">SOGo Webmail</h2><p class="mt-3 text-sm">Status: <strong>{{ ucfirst($facts['sogo'] ?? 'Not configured') }}</strong></p><p class="mt-3 text-sm leading-6 text-slate-600">Email, shared folders, contacts and calendars. Sign in using your full mailbox address and its mailbox password.</p>
@if(($facts['sogo'] ?? '')==='ready' && preg_match('~^https://[a-z0-9.-]+/(?:SOGo/)?$~',$facts['sogo_url'] ?? ''))<a href="{{ $facts['sogo_url'] }}" target="_blank" rel="noopener noreferrer" class="mt-5 inline-block rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Open SOGo</a>@else<button data-mail-create="webmail_install" data-webmail-provider="sogo" @disabled(! $ready) class="mt-5 rounded-lg bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50">Install / Set Up SOGo</button>@endif
</div>
@endif
@if($webmailFeatures['webmail_lite_enabled'])
<div class="rounded-xl border border-slate-200 bg-white p-6"><span class="text-xs font-semibold text-slate-500">Alternative webmail</span><h2 class="mt-2 text-lg font-semibold">WebMail Lite</h2><p class="mt-3 text-sm">Status: <strong>{{ $webmailLiteLabel }}</strong></p><p class="mt-3 text-sm leading-6 text-slate-600">A simpler email interface using the same mailbox credentials. Webmail preferences are separate; message folders are stored on the same mail server.</p>
@if(($facts['webmail_lite'] ?? '')==='configured' && preg_match('~^https://[a-z0-9.-]+/$~',$facts['webmail_lite_url'] ?? ''))<a href="{{ $facts['webmail_lite_url'] }}" target="_blank" rel="noopener noreferrer" class="mt-5 inline-block rounded-lg border border-blue-200 px-4 py-2 text-sm text-blue-700">Open WebMail Lite</a>@else<button data-mail-create="webmail_install" data-webmail-provider="lite" @disabled(! $ready) class="mt-5 rounded-lg bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50">Install / Set Up WebMail Lite</button>@endif
</div>
@endif
@if($webmailFeatures['snappymail_enabled'])
<div class="rounded-xl border border-slate-200 bg-white p-6">
<h2 class="text-lg font-semibold">SnappyMail</h2>
<p class="mt-3 text-sm">Status: <strong>{{ ucfirst($facts['snappymail'] ?? 'Not configured') }}</strong></p>
@if(preg_match('~^https://[a-z0-9.-]+/$~',$facts['snappymail_url'] ?? ''))<a href="{{ $facts['snappymail_url'] }}" target="_blank" rel="noopener noreferrer" class="mt-5 inline-block text-blue-700">Open SnappyMail</a>@endif
</div>
@endif
</div>
@endif
</div>
<dialog data-mail-dialog closedby="none" aria-labelledby="mail-resource-title" style="position:fixed;inset:0;margin:auto;width:min(94vw,760px);max-height:90vh;overflow:auto;border:1px solid var(--color-border);border-radius:12px;padding:24px;" class="bg-white">
<form data-mail-form action="{{ route('admin.email.operations.store',absolute:false) }}" method="post">@csrf
<div class="flex items-center justify-between gap-4"><h2 id="mail-resource-title" data-mail-title class="text-lg font-semibold">Mail resource</h2><button data-mail-close type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></div>
<div data-mail-overview></div>
<details data-mail-resource-details class="mt-4 rounded-lg border border-slate-200 p-3"><summary class="cursor-pointer text-sm font-semibold text-slate-600">Resource details</summary><pre data-mail-details class="mt-3 max-h-64 overflow-auto whitespace-pre-wrap break-all text-sm text-slate-600"></pre></details>
<fieldset data-mail-controls class="mt-5 grid gap-4 sm:grid-cols-2"><input type="hidden" name="resource_id">
<label data-mail-field="hosting_account_id" class="text-sm">Owner<select name="hosting_account_id" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select owner</option>
@foreach($accounts as $account)<option value="{{ $account->id }}" data-domain="{{ $account->primary_domain }}">{{ $account->username }}</option>@endforeach
</select></label>
<label data-mail-action-field class="text-sm">Action<select name="action" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
@foreach(['check'=>'Check Server','rdns_check'=>'Check reverse DNS','webmail_install'=>'Install Webmail','domain_create'=>'Add Mail Domain','domain_route'=>'Change Routing','domain_delete'=>'Remove Mail Domain','dkim_prepare'=>'Prepare DKIM Key','dns_check'=>'Verify DNS and signing key','mailbox_create'=>'Create Mailbox','mailbox_delegate_update'=>'Grant or Update Access','mailbox_delegate_revoke'=>'Remove Shared Access','mailbox_password'=>'Change Password','mailbox_quota'=>'Change Quota','mailbox_suspend'=>'Suspend Mailbox','mailbox_resume'=>'Resume Mailbox','mailbox_delete'=>'Delete Mailbox & Archive','alias_create'=>'Create Alias / Forwarder','alias_update'=>'Change destination','alias_delete'=>'Delete Alias','spam_update'=>'Edit Spam Protection','queue_retry'=>'Retry Delivery','queue_hold'=>'Hold Message','queue_release'=>'Release Message','queue_delete'=>'Delete Queued Message'] as $key=>$label)
<option value="{{ $key }}">{{ $label }}</option>
@endforeach
</select></label>
<label data-mail-field="webmail_provider" class="text-sm">Webmail application<select name="webmail_provider" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="sogo" @disabled(($facts['sogo'] ?? '')==='ready')>SOGo — community build</option><option value="lite" @disabled(($facts['webmail_lite'] ?? '')==='configured')>WebMail Lite</option></select></label>
<label data-mail-field="webmail_hostname" class="text-sm">Webmail hostname<input name="webmail_hostname" maxlength="253" placeholder="mail.example.com" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><span class="mt-1 block text-xs text-slate-500">Use a dedicated unused hostname with an A record pointing to {{ $facts['server_ip'] ?? 'this server’s public IPv4 address' }}.</span></label>
<label data-mail-field="certificate_email" class="text-sm sm:col-span-2">HTTPS certificate contact<input name="certificate_email" type="email" maxlength="254" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-field="delegate_id" class="text-sm sm:col-span-2">Share with<select name="delegate_id" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select a user mailbox</option>
@foreach($tab==='mailboxes'?$delegateMailboxes:[] as $mailbox)<option value="{{ $mailbox->id }}" data-owner="{{ $mailbox->hosting_account_id }}" data-email="{{ $mailbox->name }}">{{ $mailbox->name }}</option>@endforeach
</select><span class="mt-1 block text-xs text-slate-500">Select the user who will receive access to this mailbox.</span></label>
<label data-mail-field="folders" class="text-sm">Folders to Share<select name="folders[]" multiple size="4" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="INBOX" selected>Inbox</option><option value="Sent" selected>Sent</option><option value="Drafts">Drafts</option><option value="Templates">Templates</option></select><span class="mt-1 block text-xs text-slate-500">Use Ctrl or Command to select folders. Drafts and Templates are optional; create them in the owner’s webmail first. Use edit access to prepare shared drafts. Copy templates into a new message to keep the original. Avoid editing the same draft simultaneously.</span></label>
<label data-mail-field="access" class="text-sm">Access Level<select name="access" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="read">Read only</option><option value="write">Read, flag, add and delete messages</option></select></label>
<label data-mail-field="send_as" class="flex items-center gap-2 text-sm sm:col-span-2"><input name="send_as" type="checkbox" value="1" class="rounded border-slate-300 text-blue-600"><span data-mail-send-as-label>Allow sending as this mailbox</span></label>
<label data-mail-field="delegation_revision" hidden><input type="hidden" name="delegation_revision"></label>
<label data-mail-field="domain" class="text-sm">Domain<input name="domain" list="mail-domain-options" maxlength="253" placeholder="example.com" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<datalist id="mail-domain-options">@foreach($domains as $domain)<option value="{{ $domain->name }}" data-owner="{{ $domain->hosting_account_id }}">{{ $domain->name }}</option>@endforeach</datalist>
<label data-mail-field="local_part" class="text-sm">Mailbox / alias name<input name="local_part" maxlength="64" placeholder="info" autocomplete="off" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-field="routing" class="text-sm">Mail routing<select name="routing" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="external">External — do not deliver locally</option><option value="local">Local — deliver to this server</option></select></label>
<label data-mail-field="destination" class="text-sm">Forward to<input type="email" name="destination" maxlength="254" list="mail-forward-options" autocomplete="off" placeholder="Search mailbox or enter external email" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><span class="mt-1 block text-xs text-slate-500">Choose a mailbox in the selected domain, or enter an external email address.</span></label>
<datalist id="mail-forward-options"></datalist><datalist id="mail-forward-options-source">@foreach($delegateMailboxes as $mailbox)<option value="{{ $mailbox->name }}" data-owner="{{ $mailbox->hosting_account_id }}"></option>@endforeach</datalist>
<label data-mail-field="quota_mb" class="text-sm sm:col-span-2">Mailbox quota (MB)<input type="number" name="quota_mb" min="1" max="1048576" value="1024" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-field="password" class="text-sm">Password (12–128 characters)<input type="password" name="password" minlength="12" maxlength="128" autocomplete="new-password" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-field="password_confirmation" class="text-sm">Confirm password<span class="admin-mail-confirm-password mt-2 block"><input type="password" name="password_confirmation" minlength="12" maxlength="128" autocomplete="new-password" aria-describedby="admin-mail-password-match" class="block w-full rounded-lg border border-slate-300 px-3 py-2"><span data-mail-password-mark aria-hidden="true" hidden></span></span><span id="admin-mail-password-match" data-mail-password-match role="status" class="sr-only"></span></label>
<div data-mail-password-tools hidden class="flex flex-wrap items-center gap-2 sm:col-span-2">
    <button data-mail-generate type="button" class="text-sm text-blue-600">Generate password</button>
    <button data-mail-password-toggle type="button" aria-pressed="false" class="text-sm text-blue-600">Show password</button>
</div>
<label data-mail-field="reject_score" class="text-sm">Reject score<input type="number" name="reject_score" min="5" max="50" value="{{ $facts['spam']['reject_score'] ?? 15 }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-field="header_score" class="text-sm">Spam header score<input type="number" name="header_score" min="1" max="40" value="{{ $facts['spam']['header_score'] ?? 6 }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-mail-field="allowlist" class="text-sm">Sender allowlist<textarea name="allowlist" rows="5" placeholder="One address or domain per line" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">{{ implode("\n",$facts['spam']['allow'] ?? []) }}</textarea></label>
<label data-mail-field="blocklist" class="text-sm">Sender blocklist<textarea name="blocklist" rows="5" placeholder="One address or domain per line" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">{{ implode("\n",$facts['spam']['block'] ?? []) }}</textarea></label>
<label data-mail-field="confirmation" class="text-sm sm:col-span-2"><span data-mail-confirm-label>Type DELETE to confirm</span><input name="confirmation" autocomplete="off" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
</fieldset><details data-mail-sharing-info hidden><summary>Sharing details</summary><ul><li>Drafts/Templates folders must already exist.</li><li>Sent-folder access does not configure where webmail saves replies.</li><li>Manual SMTP maps require administrator review before changing send-as permissions.</li></ul></details><p data-mail-warning class="mt-4 text-sm leading-6 text-amber-800"></p><p data-mail-error role="alert" hidden class="mt-4 text-sm text-red-700"></p><div class="mt-5 flex flex-wrap gap-3"><button data-mail-save class="rounded-lg bg-blue-600 px-4 py-3 text-sm font-semibold text-white disabled:opacity-50">Review Operation</button><button data-mail-cancel type="button" class="rounded-lg border border-slate-300 px-4 py-3 text-sm font-semibold">Cancel</button></div>
</form></dialog>
</section><style>
[data-mail-workspace] button,[data-mail-workspace] a[data-mail-export],[data-mail-workspace] [data-mail-results] a[target="_blank"],[data-mail-compact-dialog] button{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:34px;padding:7px 12px;border-radius:6px;font-size:13px;line-height:18px;font-weight:600;white-space:nowrap;transition:background-color .15s,box-shadow .15s;box-shadow:0 1px 2px color-mix(in srgb, var(--color-shadow) 5%, transparent)}
[data-mail-workspace] button:disabled,[data-mail-compact-dialog] button:disabled{opacity:.5;cursor:not-allowed;box-shadow:none}
[data-mail-workspace] button:focus-visible,[data-mail-compact-dialog] button:focus-visible{outline:2px solid var(--color-focus-ring);outline-offset:2px}
[data-mail-workspace] button:not(:disabled):hover,[data-mail-compact-dialog] button:not(:disabled):hover{filter:brightness(.97)}
[data-mail-overview] .asdig-mail-overview-header { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .375rem 1rem; margin-bottom: .625rem; }
[data-mail-overview] .asdig-mail-overview-header h3 { margin: 0; }
[data-mail-overview] .asdig-mail-overview-header a { color: var(--color-link); text-decoration: underline; font-size: .875rem; }
.asdig-mail-resource-overview{padding:14px!important;margin:14px 0;border:1px solid var(--color-border);border-radius:8px;background:var(--color-surface-subtle)}.asdig-mail-resource-overview h3,.asdig-mail-resource-overview h4{font-size:14px;font-weight:600;margin:0 0 10px}.asdig-mail-resource-overview h4{margin-top:16px}.asdig-mail-resource-overview dl{display:grid;grid-template-columns:auto 1fr;gap:6px 16px;font-size:13px}.asdig-mail-resource-overview dt{color:var(--color-text-secondary)}.asdig-mail-resource-overview dd{margin:0;overflow-wrap:anywhere}.asdig-mail-delegate-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;border-top:1px solid var(--color-border);padding:10px 0}.asdig-mail-delegate-row p{flex:1;min-width:160px;font-size:13px}.asdig-mail-resource-overview button{margin-top:6px;border:1px solid var(--color-border);background:var(--color-surface);color:inherit}
@media(prefers-reduced-motion:reduce){[data-mail-workspace] button,[data-mail-compact-dialog] button{transition:none}}
[data-mail-workspace] [hidden]{display:none!important}[data-mail-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}
@media(min-width:640px){[data-mail-dialog][data-mail-alias="true"] [data-mail-field="confirmation"]{grid-column:auto!important}[data-mail-dialog][data-mail-alias="true"] [data-mail-action-field]{grid-column:1/-1;grid-row:1}[data-mail-dialog][data-mail-alias="true"] [data-mail-field="hosting_account_id"]{grid-column:1;grid-row:2}[data-mail-dialog][data-mail-alias="true"] [data-mail-field="domain"]{grid-column:2;grid-row:2}[data-mail-dialog][data-mail-alias="true"] :is([data-mail-field="local_part"],[data-mail-field="destination"]){align-self:start}}
.admin-mail-confirm-password { position: relative; }
.admin-mail-confirm-password input { padding-inline-end: 2.5rem; }
.admin-mail-confirm-password [data-mail-password-mark] {
    position: absolute;
    inset-inline-end: .875rem;
    top: 50%;
    transform: translateY(-50%);
    font-weight: 700;
    pointer-events: none;
}
[data-mail-password-mark][data-match="true"] { color: var(--color-text-green); }
[data-mail-password-mark][data-match="false"] { color: var(--color-danger); }
[data-mail-dialog] input[aria-invalid="true"][name="password_confirmation"] { border-color: var(--color-danger); }
[data-mail-dialog] :is([data-mail-field="quota_mb"], [data-mail-field="local_part"], [data-mail-field="destination"]) {
    align-self: start;
    min-width: 0;
}
[data-mail-dialog] :is(input[name="local_part"], input[name="quota_mb"], input[name="destination"]),
[data-mail-dialog][data-operation="mailbox_create"] :is(select[name="hosting_account_id"], select[name="action"]),
[data-mail-dialog] :is(input[name="password"], input[name="password_confirmation"]),
[data-mail-auto-forward-form] select {
    box-sizing: border-box;
    height: 38px;
    min-height: 38px;
}
@media (min-width: 640px) {
    [data-mail-dialog][data-operation="mailbox_create"] [data-mail-controls] {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        align-items: start;
    }
    [data-mail-dialog][data-operation="mailbox_password"] [data-mail-action-field] { grid-column: 1 / -1; }
    [data-mail-dialog][data-operation="mailbox_password"] [data-mail-controls] {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        align-items: start;
    }
    [data-mail-dialog][data-operation="mailbox_create"] [data-mail-field="domain"] { grid-column: 1 / -1; }
    [data-mail-dialog][data-operation="mailbox_create"] [data-mail-field="quota_mb"] { grid-column: auto; }
}
[data-mail-dialog][data-operation="alias_update"] :is([data-mail-action-field], [data-mail-field="destination"]) {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
}
[data-mail-dialog][data-operation="alias_update"] :is(select[name="action"], input[name="destination"]) {
    box-sizing: border-box;
    width: 100%;
    height: 38px;
    margin: 0;
}
@media (min-width: 640px) {
    [data-mail-dialog][data-operation="alias_update"] [data-mail-controls] {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        align-items: start;
    }
    [data-mail-dialog][data-operation="alias_update"] [data-mail-controls] [data-mail-action-field] { grid-column: 1; }
    [data-mail-dialog][data-operation="alias_update"] [data-mail-field="destination"] { grid-column: 2; grid-row: 1; }
}
</style>
<script src="{{ asset('asdesk-mail-resource-overview.js') }}?v={{ hash_file('sha256', public_path('asdesk-mail-resource-overview.js')) }}" defer></script>
<script src="{{ asset('asdesk-mail-manager.js') }}?v={{ hash_file('sha256', public_path('asdesk-mail-manager.js')) }}" defer></script>
@endsection
