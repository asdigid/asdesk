@extends(($resellerDomainWorkspace ?? false) ? 'reseller-layout' : 'admin-layout')
@section('title', 'Domain Setup')
@section('content')
@php
    $busy = in_array($domain->status, ['queued', 'provisioning'], true);
    $observed = $domain->kind === 'observed';
    $alias = $domain->kind === 'alias';
    $steps = $alias
        ? ['queued' => 'Queued', 'website' => 'Configure alias', 'dns' => 'Check public DNS', 'ssl' => 'SSL certificate', 'complete' => 'Complete']
        : ['queued' => 'Queued', 'website' => 'Website setup', 'php' => 'PHP check', 'dns' => 'DNS setup', 'ssl' => 'SSL certificate', 'complete' => 'Complete'];
    $headline = match ($domain->status) {
        'active' => (match ($domain->kind) { 'alias' => 'Domain alias created successfully', 'addon' => 'Addon domain created successfully', default => 'Subdomain created successfully' }),
        'ssl_pending' => $alias ? 'Alias SSL pending' : 'Website ready — SSL pending',
        'dns_pending' => $alias ? 'Alias DNS pending' : 'Website ready — DNS needs attention',
        'failed' => 'Domain setup stopped',
        'observed' => 'Existing website — read-only inventory',
        default => (match ($domain->kind) { 'alias' => 'Creating your domain alias', 'addon' => 'Creating your addon domain', default => 'Creating your subdomain' }),
    };
@endphp
<div class="mb-7 flex flex-wrap items-center justify-between gap-4"><div><h1 class="text-2xl font-semibold">{{ $domain->name }}</h1><p class="mt-2 text-sm text-slate-500">Owned by {{ $domain->account->username }}</p></div><a href="{{ (($resellerDomainWorkspace ?? false) ? route('reseller.workspace.show', 'domains', absolute: false) : route('admin.domains.index', absolute: false)) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Back to Domains</a></div>
<section data-domain-progress data-domain-id="{{ $domain->id }}" data-progress-url="{{ route(($resellerDomainWorkspace ?? false) ? 'reseller.domains.progress' : 'admin.domains.progress', $domain, absolute: false) }}" data-domain-name="{{ $domain->name }}" data-domain-state="{{ $domain->status }}" data-domain-stage="{{ $domain->stage }}" data-domain-dns="{{ $domain->dns_status }}" data-domain-ssl="{{ $domain->ssl_status }}" data-domain-kind="{{ $domain->kind }}" data-domain-ssl-requested="{{ $domain->ssl_requested ? 'true' : 'false' }}" data-domain-message="{{ $domain->message }}" data-domain-next="{{ $domain->next_attempt_at?->format('c') }}" class="asdig-domain-flow rounded-xl border border-slate-200 bg-white p-6 sm:p-8">
<div class="flex items-start gap-4"><span data-domain-spinner @if(! $busy) hidden @endif class="asdig-domain-spinner mt-1 shrink-0" aria-hidden="true"></span><div><h2 data-domain-status class="text-xl font-semibold text-blue-700">{{ $headline }}</h2><p data-domain-message role="status" aria-live="polite" class="mt-3 text-sm leading-6 text-slate-600">{{ $domain->message }}</p><p data-domain-note class="mt-2 text-xs leading-6 text-slate-500">{{ $busy ? 'Keep this page open to follow progress. Work continues if you leave.' : 'The current result is shown below.' }}</p></div></div>
<ol data-domain-steps aria-label="Domain setup progress" @if($observed) hidden @endif class="my-8 grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
@foreach($steps as $key => $label)
<li data-domain-step="{{ $key }}" data-step-state="waiting" class="asdig-domain-step rounded-xl border border-slate-200 p-4"><span data-step-marker class="asdig-domain-marker">{{ $loop->iteration }}</span><span class="mt-3 block text-sm font-semibold">{{ $label }}</span><span data-step-label class="mt-1 block text-xs text-slate-500">Waiting</span>@if($key === 'complete')@include('setup-total', ['setup' => $domain])@else
@include('setup-stage-time', ['setup' => $domain, 'stageKey' => $key])@endif</li>
@endforeach
</ol>
<div data-domain-error hidden role="alert" class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"></div><button type="button" data-domain-recheck hidden class="mt-3 rounded-lg border border-blue-200 px-4 py-2 text-sm font-medium text-blue-700">Check again</button>
<dl class="mt-6 grid gap-6 border-t border-slate-100 pt-6 sm:grid-cols-2 lg:grid-cols-3"><div><dt class="text-xs text-slate-500">Website path</dt><dd class="mt-2 break-words text-sm font-medium">{{ $domain->kind === 'alias' ? 'Shared with '.$domain->parent_domain : $domain->document_root }}</dd></div><div><dt class="text-xs text-slate-500">PHP version</dt><dd class="mt-2 text-sm font-medium">{{ $domain->php_version }}</dd></div><div><dt class="text-xs text-slate-500">DNS</dt><dd data-domain-dns-value class="mt-2 text-sm font-medium">{{ $domain->dns_status === 'ready' ? 'Authoritative DNS ready' : 'Not verified' }}</dd></div><div><dt class="text-xs text-slate-500">SSL</dt><dd data-domain-ssl-value class="mt-2 text-sm font-medium">{{ str_replace('_', ' ', ucfirst($domain->ssl_status)) }}</dd></div><div><dt class="text-xs text-slate-500">Parent domain</dt><dd class="mt-2 text-sm font-medium">{{ $domain->parent_domain ?? '—' }}</dd></div><div><dt class="text-xs text-slate-500">Type</dt><dd class="mt-2 text-sm font-medium">{{ $domain->kind }}</dd></div></dl>
<div data-domain-result-actions @if($busy) hidden @endif class="mt-8 flex flex-wrap gap-3"><a data-domain-open hidden target="_blank" rel="noopener noreferrer" class="rounded-lg border border-blue-200 px-5 py-3 text-sm font-semibold text-blue-700">Open Website</a><a href="{{ (($resellerDomainWorkspace ?? false) ? route('reseller.workspace.show', 'domains', absolute: false) : route('admin.domains.index', absolute: false)) }}" class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">Back to Domains</a></div>
<noscript><p class="mt-5 text-sm text-slate-500">Reload this page to see the latest progress.</p></noscript>
</section>
@if($observed)<p class="mt-5 text-sm text-slate-500">This is a read-only inventory record. Configuration has not been adopted, verified or modified.</p>@endif
<style>
.asdig-domain-flow [hidden] { display:none !important; }
.asdig-domain-spinner { width:1.35rem; height:1.35rem; border:3px solid var(--color-blue-100); border-top-color:var(--asdig-accent); border-radius:50%; animation:asdig-domain-spin .8s linear infinite; }
.asdig-domain-marker { display:inline-flex; align-items:center; justify-content:center; width:1.6rem; height:1.6rem; border-radius:50%; background:var(--color-surface-subtle); color:var(--color-text-secondary); font-size:.8rem; font-weight:600; }
.asdig-domain-step[data-step-state="done"] { border-color:var(--color-blue-200); background:var(--asdig-accent-soft); }
.asdig-domain-step[data-step-state="done"] .asdig-domain-marker { background:var(--asdig-accent); color:var(--color-on-primary); }
.asdig-domain-step[data-step-state="running"] { border-color:var(--asdig-accent); box-shadow:0 0 0 1px var(--asdig-accent); }
.asdig-domain-step[data-step-state="running"] .asdig-domain-marker { background:var(--color-blue-100); color:var(--asdig-accent); }
.asdig-domain-step[data-step-state="attention"],.asdig-domain-step[data-step-state="failed"] { border-color:var(--color-warning); background:var(--color-warning-bg); }
.asdig-domain-step[data-step-state="skipped"] { opacity:.65; }
@keyframes asdig-domain-spin { to { transform:rotate(360deg); } }
@media(prefers-reduced-motion:reduce) { .asdig-domain-spinner { animation:none; } }
</style>
<script src="{{ asset('asdesk-domain-progress.js') }}?v={{ hash_file('sha256', public_path('asdesk-domain-progress.js')) }}" defer></script>
<script src="{{ asset('asdesk-setup-total.js') }}?v=1" defer></script>
@endsection
