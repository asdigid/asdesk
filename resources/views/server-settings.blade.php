@extends('admin-layout')
@section('title', 'Server Settings')
@section('content')
<style>
    #asdig-server-settings .service-ssl-table-scroll { max-height: 400px; overflow: auto; }
    #asdig-server-settings .service-ssl-table-scroll table { min-width: 1000px; }
    #asdig-server-settings .service-ssl-table-scroll th { position: sticky; top: 0; z-index: 1; background: var(--color-surface); box-shadow: inset 0 -1px var(--color-shadow); }
    #asdig-server-settings .service-ssl-hostname,
    #asdig-server-settings .service-ssl-expiry { white-space: nowrap; }
</style>
@php
$snapshotAt = $checkedAt ? \Illuminate\Support\Carbon::parse($checkedAt)->utc() : null;
$snapshotStale = ! $snapshotAt || $snapshotAt->lt(now('UTC')->subMinutes(7));
@endphp
<div id="asdig-server-settings" data-operation-id="{{ $operation?->id }}" data-checked-at="{{ $checkedAt }}">
<div class="mb-6 flex flex-wrap items-start justify-between gap-4"><div><h1 class="text-2xl font-semibold">Hostname &amp; Network Identity</h1><p class="mt-2 text-sm text-slate-500">Hostname, public DNS and reverse DNS.</p></div></div>
<p data-server-message role="status" aria-live="polite" class="mb-5 text-sm text-blue-700"></p>
<p data-server-snapshot class="mb-5 text-xs {{ $snapshotStale ? 'text-amber-800' : 'text-slate-500' }}">@if (! $snapshotAt) Waiting for the first server snapshot. @else Last snapshot: <time datetime="{{ $snapshotAt->toIso8601String() }}">{{ $snapshotAt->format('Y-m-d H:i:s') }} UTC</time>. @if ($snapshotStale) The server worker snapshot is stale. @else Updates automatically. @endif @endif</p>
@if (! $checkedAt)<p class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-800">Waiting for the first server snapshot. This page will update automatically when the worker publishes it.</p>@endif
@if ($operation)<div class="mb-6 flex flex-wrap items-center gap-4 rounded-xl border border-blue-100 bg-blue-50 p-4 text-sm text-blue-800"><span>{{ $operation->message }}</span><button type="button" data-server-progress="{{ $operation->id }}" class="rounded-lg border border-blue-200 px-3 py-2 font-semibold">View Progress</button></div>@endif
@php
$addresses = $facts['hostname_dns']['A']['values'] ?? [];
$dnsLookup = $facts['hostname_dns']['A']['status'] ?? null;
$dnsSummary = $dnsLookup === 'ok' ? (count($addresses) === 1 && in_array($facts['primary_ip'] ?? '', $addresses, true) ? 'Points to this server' : 'Mismatch') : ($dnsLookup === 'missing' ? 'Missing' : ($dnsLookup === 'lookup_failed' ? 'Check unavailable' : 'Not checked'));
$primaryPtr = collect($facts['rdns'] ?? [])->firstWhere('ip', $facts['primary_ip'] ?? '');
$ptrFresh = $primaryPtr && ($primaryPtr['expected'] ?? '') === ($facts['hostname'] ?? '') && isset($primaryPtr['ptr_status']);
$ptrSummary = $ptrFresh ? (['match'=>'Match','mismatch'=>'Mismatch','missing'=>'Missing','check_unavailable'=>'Check unavailable'][$primaryPtr['ptr_status']] ?? 'Check unavailable') : 'Not checked';
$ptrClasses = match ($ptrSummary) {
    'Match' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
    'Mismatch' => 'border-amber-200 bg-amber-50 text-amber-800',
    'Missing' => 'border-red-200 bg-red-50 text-red-800',
    default => 'border-slate-200 bg-slate-50 text-slate-700',
};
@endphp
<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6"><div class="flex flex-wrap items-center justify-between gap-4"><h2 class="text-lg font-semibold">Current identity</h2><form data-server-setting method="POST" action="{{ route('admin.server-settings.store', absolute: false) }}">@csrf<input type="hidden" name="action" value="check"><button @disabled($operation || ! $checkedAt) class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">Recheck DNS / PTR</button></form></div><dl class="mt-5 grid gap-6 sm:grid-cols-2 xl:grid-cols-4">
@foreach (['Server hostname'=>($facts['hostname'] ?? 'Not checked'),'Primary IP'=>($facts['primary_ip'] ?? 'Not checked'),'DNS A record'=>$dnsSummary,'rDNS / PTR'=>$ptrSummary] as $label=>$value)<div class="rounded-lg border p-3 {{ $label === 'rDNS / PTR' ? $ptrClasses : 'border-transparent' }}"><dt class="text-xs font-medium {{ $label === 'rDNS / PTR' ? 'text-inherit' : 'text-slate-500' }}">{{ $label }}</dt><dd class="mt-2 break-all text-sm font-medium">{{ $value }}</dd>@if($label==='DNS A record' && $addresses)<p class="mt-1 break-all text-xs text-slate-500">{{ implode(', ', $addresses) }}</p>@elseif($label==='rDNS / PTR' && $ptrFresh)<p class="mt-1 break-all text-xs">{{ implode(', ', $primaryPtr['ptr'] ?? []) ?: 'No PTR record detected' }}</p>@endif</div>@endforeach
</dl></section>
<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="text-lg font-semibold">Change server hostname</h2><p class="mt-2 text-sm leading-6 text-slate-500">Review and apply the system hostname. ASDesk then creates a missing A record where it manages DNS. Public DNS and rDNS do not block the hostname change. The panel address and mail identity are preserved.</p>
<form id="server-hostname-change" data-server-setting data-hostname-form method="POST" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 space-y-4">@csrf<input type="hidden" name="action" value="hostname"><input type="hidden" name="expected_hostname" value="{{ $facts['hostname'] ?? '' }}"><label class="block text-sm font-medium">New hostname<input name="hostname" value="{{ $facts['hostname'] ?? '' }}" required maxlength="253" autocomplete="off" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5"></label>
</form>
<div data-server-setting class="mt-4 flex flex-wrap items-start justify-between gap-4"><button type="submit" form="server-hostname-change" @disabled($operation || ! $checkedAt) class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Review Hostname Change</button>
<form data-server-setting method="POST" action="{{ route('admin.server-settings.store', absolute: false) }}" class="flex flex-col items-start gap-2 sm:items-end">@csrf<input type="hidden" name="action" value="create_dns"><input type="hidden" name="hostname" value="{{ $facts['hostname'] ?? '' }}"><input type="hidden" name="expected_hostname" value="{{ $facts['hostname'] ?? '' }}"><button @disabled($operation || ! $checkedAt) class="rounded-lg border border-blue-600 px-4 py-2.5 text-sm font-semibold text-blue-600 hover:bg-blue-50 disabled:opacity-50">Retry A Record Setup</button><span class="text-xs text-slate-500">{{ $facts['hostname'] ?? '' }} → {{ $facts['primary_ip'] ?? '' }} · A · TTL 300</span></form></div>
<p class="mt-4 text-xs leading-6 text-slate-500">Existing address records and aliases are never overwritten. For external DNS, add the A record at your provider. A stopped Postfix service is not started.</p></section>
<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6"><div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-lg font-semibold">Service SSL</h2><a class="mt-2 inline-block text-sm text-blue-700" href="{{ route('admin.security.ssl-certificates', ['tab' => 'autossl'], absolute: false) }}">Open SSL Certificates</a><p class="mt-2 text-sm text-slate-500">Reuse valid Certbot certificates, renew when due, or issue when missing. Service hostnames stay unchanged.</p></div><form data-server-setting method="POST" action="{{ route('admin.server-settings.store', absolute:false) }}">@csrf<input type="hidden" name="action" value="ssl_scan"><button @disabled($operation || !$checkedAt) class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Refresh Certificates</button></form></div>
@if(empty($facts['service_ssl']['revision']))<p class="mt-4 text-sm text-slate-500">Refresh certificates to detect panel and mail services.</p>@else
<form data-server-setting data-service-ssl-form method="POST" action="{{ route('admin.server-settings.store', absolute:false) }}" class="mt-5">@csrf<input type="hidden" name="action" value="ssl"><input type="hidden" name="revision" value="{{ $facts['service_ssl']['revision'] }}"><div class="service-ssl-table-scroll" role="region" aria-label="Service SSL certificates" tabindex="0"><table class="w-full text-left text-sm"><thead class="border-b border-slate-200 text-xs text-slate-500"><tr><th class="p-3">Select</th><th class="p-3">Service</th><th class="p-3">Hostname</th><th class="p-3">Certificate</th><th class="p-3">Expires (UTC)</th><th class="p-3">Service status</th></tr></thead><tbody>
@forelse($facts['service_ssl']['targets'] ?? [] as $target)<tr class="border-b border-slate-100 align-top"><td class="p-3"><input type="checkbox" name="services[]" value="{{ $target['id'] }}" aria-label="Select {{ $target['label'] }}" @disabled($operation || !($target['available'] ?? false))></td><td class="p-3 font-medium">{{ $target['label'] }}@if(!empty($target['managed_renewal']))<span class="mt-1 block text-xs text-slate-500">Registered for automatic renewal</span>@endif</td><td class="service-ssl-hostname p-3">{{ $target['hostname'] ?? 'Not available' }}</td><td class="p-3">{{ !empty($target['up_to_date']) ? 'Up to date' : (['reuse'=>'Reuse existing','renew'=>'Renew when due','issue'=>'Issue certificate'][$target['action'] ?? ''] ?? 'Unavailable') }}<span class="mt-1 block break-all text-xs text-slate-500">{{ $target['certificate'] ?? $target['message'] ?? '' }}</span>@if(!empty($target['renewal_error']))<span class="mt-2 block text-xs text-amber-800">{{ $target['renewal_error'] }}</span>@endif</td>@php
$expiryLabel = 'Not available';
if (! empty($target['expiry'])) {
    try {
        $expiryLabel = (new \DateTimeImmutable($target['expiry']))->setTimezone(new \DateTimeZone('UTC'))->format('d M Y, H:i').' UTC';
    } catch (\Exception) {
        $expiryLabel = 'Not available';
    }
}
@endphp
<td class="service-ssl-expiry p-3">{{ $expiryLabel }}</td><td class="p-3">{{ ucfirst($target['service_status'] ?? 'unknown') }}</td></tr>@empty<tr><td colspan="6" class="p-4 text-slate-500">No supported service certificate targets detected.</td></tr>@endforelse
</tbody></table></div>@include('service-ssl-contact')<p class="mt-3 text-xs leading-6 text-slate-500">Only selected services are changed. Up to date describes installed certificate files; active TLS is verified when applying. Stopped services remain stopped. Certificates and private keys are backed up before mail installation. Webmail and FTP are not configured as supported targets on this server. Website SSL remains managed under Domains.</p><button @disabled($operation) class="mt-4 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">Review and Apply SSL</button></form>@endif</section>
<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="text-lg font-semibold">Global customer Manage proxies</h2><p class="mt-2 max-w-4xl text-sm leading-6 text-slate-600">Create white-label HTTPS addresses for every active hosted domain: <span class="font-mono">manage.customer-domain:2083</span> opens the client panel; <span class="font-mono">manage.customer-domain:2087</span> opens the administrator panel, while keeping the customer hostname in the browser. NGINX proxies requests to the matching local panel ports.</p><p class="mt-2 max-w-4xl text-sm leading-6 text-amber-800">Before applying, customers must point <span class="font-mono">manage.customer-domain</span> to this server. Website and mail DNS may point elsewhere. The worker checks DNS and issues HTTPS certificates for the ready aliases. Reapply after adding hosted domains.</p>
<form data-server-setting data-service-proxy-form method="POST" action="{{ route('admin.server-settings.store', absolute:false) }}" class="mt-5 grid gap-4 md:grid-cols-2">@csrf<input type="hidden" name="action" value="service_proxy_apply"><input type="hidden" name="expected_hostname" value="{{ $facts['hostname'] ?? '' }}"><label class="block text-sm font-medium">Canonical Manage service URL<input name="manage_target" type="url" required maxlength="255" value="{{ $manageTarget }}" placeholder="https://manage.example.com:2087" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5"><span class="mt-1 block text-xs font-normal text-slate-500">The local panel service, normally HTTPS port 2087. Used for TLS verification.</span></label><div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm leading-6 text-slate-600"><strong class="font-semibold text-slate-800">Manage hostname</strong><p class="mt-1">Only the Manage hostname is included in its HTTPS certificate. Mail DNS and SOGo are not required.</p></div><div class="md:col-span-2"><button @disabled($operation || ! $checkedAt) class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">Review and Apply Global Proxies</button></div></form></section>

<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="text-lg font-semibold">Global customer Mail proxies</h2>
    <p class="mt-2 max-w-4xl text-sm leading-6 text-slate-600">Open the same webmail service as your canonical Mail URL at <span class="font-mono">https://mail.customer-domain</span>, keeping the customer hostname throughout sign-in and mailbox navigation. Mail uses HTTPS port 443.</p>
    <p class="mt-2 max-w-4xl text-sm leading-6 text-amber-800">Point <span class="font-mono">mail.customer-domain</span> to this server. The worker checks Mail DNS, issues Mail certificates, and validates NGINX. Manage and website DNS are independent. Reapply after adding hosted domains.</p>
    <form data-server-setting data-mail-proxy-form method="POST" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 grid gap-4 md:grid-cols-2">
        @csrf
        <input type="hidden" name="action" value="service_proxy_apply">
        <input type="hidden" name="proxy_service" value="mail">
        <input type="hidden" name="expected_hostname" value="{{ $facts['hostname'] ?? '' }}">
        <label class="block text-sm font-medium">Canonical Mail service URL
            <input name="mail_target" type="url" required maxlength="255" value="{{ $mailTarget }}" placeholder="https://mail.example.com" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5">
            <span class="mt-1 block text-xs font-normal text-slate-500">The existing HTTPS webmail hostname on this server, normally port 443.</span>
        </label>
        <div class="md:col-span-2">
            <button @disabled($operation || ! $checkedAt) class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">Review and Apply Mail Proxies</button>
        </div>
    </form>
</section>

<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="text-lg font-semibold">Global customer Webmail proxies</h2>
    @if ($webmailProxyOperation)
        <div class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm">
            <p>Last Webmail apply #{{ $webmailProxyOperation->id }}: {{ $webmailProxyOperation->status }} — {{ $webmailProxyOperation->message }}</p>
            @foreach ($webmailProxyResult['skipped_domains'] ?? [] as $skipped)
                <p class="mt-2 text-amber-800">{{ $skipped['domain'] }}: {{ $skipped['reason'] }}</p>
            @endforeach
        </div>
    @endif

    <p class="mt-2 max-w-4xl text-sm leading-6 text-slate-600">Open the same webmail service as your canonical Webmail URL at <span class="font-mono">https://webmail.customer-domain</span>, keeping the customer hostname throughout sign-in and mailbox navigation. Webmail uses HTTPS port 443.</p>
    <p class="mt-2 max-w-4xl text-sm leading-6 text-amber-800">Point <span class="font-mono">webmail.customer-domain</span> to this server. The worker creates missing Webmail A records where ASDesk is the verified DNS provider, preserves existing DNS, issues certificates for ready hosts, and validates NGINX. For external DNS, add the required record at your provider. Mail, Manage and website DNS are independent. Reapply after adding hosted domains.</p>
    <form data-server-setting data-webmail-proxy-form method="POST" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 grid gap-4 md:grid-cols-2">
        @csrf
        <input type="hidden" name="action" value="service_proxy_apply">
        <input type="hidden" name="proxy_service" value="webmail">
        <input type="hidden" name="expected_hostname" value="{{ $facts['hostname'] ?? '' }}">
        <label class="block text-sm font-medium">Canonical Webmail service URL
            <input name="webmail_target" type="url" required maxlength="255" value="{{ $webmailTarget }}" placeholder="https://webmail.example.com" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5">
            <span class="mt-1 block text-xs font-normal text-slate-500">The existing HTTPS webmail hostname on this server, normally port 443.</span>
        </label>
        <div class="md:col-span-2">
            <button @disabled($operation || ! $checkedAt) class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">Review and Apply Webmail Proxies</button>
        </div>
    </form>
</section>

<details class="mb-6 rounded-xl border border-slate-200 bg-white p-6"><summary class="cursor-pointer text-sm font-semibold">Advanced identity details</summary><div class="mt-5"><div><dl class="mt-5 grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
@foreach (['Server hostname' => ($facts['hostname'] ?? 'Not checked'), 'Primary IP (agent configuration)' => ($facts['primary_ip'] ?? 'Not checked'), 'Panel address' => url('/admin'), 'Configured mail hostname' => ($facts['mail_hostname'] ?? 'Not configured'), 'Postfix service' => ($facts['mail_service_status'] ?? 'Not checked'), 'Effective SMTP hostname' => ($facts['smtp_hostname'] ?? 'Not configured'), 'Expected server PTR hostname' => ($facts['expected_ptr'] ?? 'Not configured'), 'Hostname A records' => (implode(', ', $facts['hostname_dns']['A']['values'] ?? []) ?: str_replace('_', ' ', $facts['hostname_dns']['A']['status'] ?? 'Not checked')), 'Hostname AAAA records' => (implode(', ', $facts['hostname_dns']['AAAA']['values'] ?? []) ?: str_replace('_', ' ', $facts['hostname_dns']['AAAA']['status'] ?? 'Not checked')), 'Timezone' => ($facts['timezone'] ?? 'Not checked'), 'Mail TLS certificate' => str_replace('_', ' ', $facts['mail_tls'] ?? 'Not checked')] as $label => $value)
<div><dt class="text-xs font-medium text-slate-500">{{ $label }}</dt><dd class="mt-2 break-all text-sm font-medium">{{ $value }}</dd></div>
@endforeach
</dl><p class="mt-5 text-xs leading-6 text-slate-500">TLS checks cover certificate hostname and expiry only. They do not establish public SMTP connectivity, certificate-chain trust or mail delivery.</p></div>
<section class="mb-6 rounded-xl border border-slate-200 bg-white p-6"><div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="text-lg font-semibold">rDNS / PTR results</h2><p class="mt-2 text-sm text-slate-500">Check whether PTR matches, differs or is missing. These results never block hostname changes. Forward DNS is shown separately.</p></div><span class="text-xs text-slate-500">Last PTR check: {{ $facts['rdns_checked_at'] ?? 'Recheck DNS / PTR to refresh' }}</span></div>
<div class="mt-5 overflow-x-auto"><table class="w-full text-left text-sm"><thead class="border-b border-slate-200 text-xs text-slate-500"><tr>@foreach (['IP / family', 'Expected server hostname', 'Detected PTR', 'Server rDNS result', 'SMTP hostname', 'SMTP match', 'Forward DNS'] as $column)<th class="px-3 py-3 font-medium">{{ $column }}</th>@endforeach</tr></thead><tbody>
@forelse ($facts['rdns'] ?? [] as $row)
@php
$fresh = ($row['expected'] ?? '') === ($facts['hostname'] ?? '') && isset($row['ptr_status']);
$ptrStatus = $fresh ? $row['ptr_status'] : 'recheck_required';
$ptrLabels = ['match'=>'Match','mismatch'=>'Mismatch','missing'=>'Missing','check_unavailable'=>'Check unavailable','recheck_required'=>'Recheck required'];
@endphp
<tr class="border-b border-slate-100 align-top"><td class="px-3 py-4"><span class="font-mono">{{ $row['ip'] }}</span><span class="mt-1 block text-xs text-slate-500">{{ $row['family'] }}</span></td><td class="break-all px-3 py-4">{{ $facts['hostname'] ?? '' }}</td><td class="break-all px-3 py-4">{{ implode(', ', $row['ptr']) ?: 'None detected' }}</td><td class="px-3 py-4"><span class="rounded-full px-3 py-1 text-xs font-semibold {{ $ptrStatus === 'match' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800' }}">{{ $ptrLabels[$ptrStatus] ?? 'Check unavailable' }}</span></td><td class="break-all px-3 py-4">{{ $row['mail_hostname'] ?? $facts['smtp_hostname'] ?? 'Not configured' }}</td><td class="px-3 py-4">{{ ! $fresh ? 'Recheck required' : ($ptrStatus === 'check_unavailable' ? 'Check unavailable' : (empty($row['ptr']) ? 'Missing' : (($row['mail_hostname_match'] ?? null) === null ? 'Not configured' : ($row['mail_hostname_match'] ? 'Match' : 'Mismatch')))) }}</td><td class="px-3 py-4">@foreach ($row['forward'] as $forward)<p class="mb-2 break-all">{{ $forward['hostname'] }} → {{ implode(', ', $forward['addresses']) ?: str_replace('_', ' ', $forward['status']) }}</p>@endforeach</td></tr>
@empty<tr><td colspan="7" class="px-3 py-6 text-slate-500">No current PTR results. Use Recheck DNS / PTR.</td></tr>@endforelse
</tbody></table></div>
@if ($checkedAt && ! ($facts['ipv6'] ?? false))<p class="mt-4 text-xs text-slate-500">IPv6: no public IPv6 address detected on the server. Provider-assigned or NAT addresses may require separate review.</p>@endif
<p class="mt-4 text-xs leading-6 text-slate-500">PTR records are usually controlled by your VPS provider. This page checks public DNS through 1.1.1.1 and falls back to 8.8.8.8 on lookup failure; it does not change provider reverse DNS.</p></section>
</div></details>
<section class="rounded-xl border border-slate-200 bg-white p-6"><h2 class="text-lg font-semibold">Recent settings operations</h2><div data-server-history role="region" aria-label="Recent settings operations" tabindex="0" class="asdig-server-history mt-4 overflow-y-auto"><ul data-server-history-list class="divide-y divide-slate-100">@forelse ($recent as $item)<li data-history-id="{{ $item->id }}" class="flex flex-wrap items-start justify-between gap-3 py-4 text-sm"><div><button type="button" data-server-progress="{{ $item->id }}" class="font-medium text-blue-600">{{ ['hostname' => 'Hostname change', 'preflight' => 'Hostname readiness', 'create_dns' => 'Create hostname A record', 'pin_mail' => 'Preserve mail identity', 'check' => 'Identity / DNS check', 'ssl'=>'Service SSL', 'ssl_scan'=>'Service certificate inventory', 'service_proxy_apply'=>'Global customer proxies'][$item->action] ?? $item->action }} #{{ $item->id }}</button><p class="mt-2 text-xs text-slate-500">{{ $item->message }}</p></div><span class="text-xs text-slate-500">{{ ucfirst($item->status) }} · {{ $item->created_at }} UTC</span></li>@empty<li class="py-4 text-sm text-slate-500">No operations yet.</li>@endforelse</ul></div><div class="mt-4 flex flex-wrap items-center gap-3"><button type="button" data-server-load-history data-before="{{ $recent->last()?->id }}" data-history-url="{{ route('admin.server-settings.history', absolute:false) }}" @if(! $recentHasMore) hidden @endif class="rounded-lg border border-slate-300 px-4 py-2 text-sm disabled:opacity-50">Load more</button><span data-server-history-message role="status" class="text-xs text-slate-500"></span></div></section>
</div>
<style>.asdig-server-history{max-height:240px;overscroll-behavior:contain;scrollbar-gutter:stable}@media(min-width:640px){.asdig-server-history{max-height:300px}}</style>
<script src="{{ asset('asdesk-server-settings.js') }}?v={{ hash_file('sha256', public_path('asdesk-server-settings.js')) }}" defer></script>
@endsection
