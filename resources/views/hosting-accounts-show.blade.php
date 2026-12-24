@extends('admin-layout')

@section('title', 'Account details')

@section('content')
<div id="asdig-account-status" data-account-id="{{ $account->id }}" data-account-status="{{ $account->status }}">
@php
    $steps = [
        'queued' => 'Account request queued',
        'dns' => 'Configure authoritative DNS',
        'linux_user' => 'Create Linux user and website files',
        'php' => 'Configure isolated PHP pool',
        'nginx' => 'Configure Nginx website',
        'verification' => 'Verify website and PHP identity',
    ];
    $steps[$account->ssl_requested ? 'ssl' : 'ssl_skipped'] = $account->ssl_requested ? 'Issue and verify SSL certificate' : 'SSL not requested';
    $steps['complete'] = 'Complete';
    $titles = ['queued' => 'Queued', 'dns' => 'DNS setup', 'linux_user' => 'Linux user', 'php' => 'PHP pool', 'nginx' => 'Website setup', 'verification' => 'PHP check', 'ssl' => 'SSL certificate', 'ssl_skipped' => 'SSL certificate', 'complete' => 'Complete'];
    $complete = $account->status === 'active';
    $failed = $account->status === 'failed';
    $suspended = $account->status === 'suspended';
    $phase = $account->provisioning_stage ?? match ($account->status) {
        'provisioning' => 'linux_user',
        'ssl_pending' => 'ssl',
        default => 'queued',
    };
    $position = array_search($phase, array_keys($steps), true);
    $busy = in_array($account->status, ['pending', 'provisioning'], true);
    $position = ($complete || $suspended) ? count($steps)-1 : ($position === false ? 0 : $position);
    $heading = $suspended ? 'Account suspended' : ($complete ? 'Account created successfully' : ($failed ? 'Account setup needs attention' : ($account->status === 'ssl_pending' ? 'Website ready — SSL pending' : 'Creating your account')));
    $caption = $suspended ? 'Website and PHP access are suspended. Files, databases, DNS, and certificates are preserved.' : ($complete ? ($account->ssl_status === 'issued' ? 'Website, DNS and HTTPS are ready.' : 'The website is ready over HTTP.') : ($failed ? 'Provisioning stopped. Review the message below before attempting recovery.' : ($account->status === 'ssl_pending' ? 'The website works over HTTP. SSL will be retried automatically while public DNS becomes ready.' : ($phase === 'queued' ? 'Your request is queued. Setup will start automatically.' : ($steps[$phase] ?? 'Preparing your account.')))));
@endphp
@if (! $complete)
<section class="asdig-account-flow mb-8 rounded-xl border border-slate-200 bg-white p-6 sm:p-8" aria-labelledby="account-progress-title">
    <div class="flex items-start gap-4">
        @if ($busy)<span class="asdig-account-spinner mt-1 shrink-0" aria-hidden="true"></span>@endif
        <div class="min-w-0 flex-1"><h1 id="account-progress-title" class="text-xl font-semibold text-blue-700">{{ $heading }}</h1><p role="status" aria-live="polite" class="mt-3 text-sm leading-6 text-slate-600">{{ $caption }}</p><p class="mt-2 break-all text-sm font-medium text-blue-600">{{ $account->primary_domain }} · {{ $account->username }}</p>@if($busy)<p class="mt-2 text-xs text-slate-500">Updates automatically. Work continues if you leave this page.</p>@endif</div>
        <span class="shrink-0 rounded-full bg-blue-50 px-3 py-1 text-xs font-medium text-blue-700">{{ $account->statusLabel() }}</span>
    </div>
    @if(! $suspended)
    <ol class="my-8 grid gap-3 sm:grid-cols-2 md:grid-cols-4 xl:grid-cols-8" aria-label="Account provisioning progress" data-account-progress-cards>
    @foreach ($steps as $key => $label)
        @php
            $done = $complete || $loop->index < $position;
            $current = ! $complete && $loop->index === $position;
            $state = $key === 'ssl_skipped' ? 'skipped' : ($done ? 'done' : ($current ? ($failed ? 'failed' : ($account->status === 'ssl_pending' ? 'attention' : 'running')) : 'waiting'));
            $stepLabel = match ($state) { 'done' => 'Completed', 'skipped' => 'Not requested', 'failed' => 'Stopped', 'attention' => 'Waiting for SSL', 'running' => $key === 'queued' ? 'Queued' : 'In progress', default => 'Waiting' };
        @endphp
        <li data-account-step="{{ $key }}" data-step-state="{{ $state }}" @if($current && $busy) aria-current="step" @endif class="asdig-account-step rounded-xl border border-slate-200 p-4" title="{{ $label }}"><span class="asdig-account-marker" aria-hidden="true">{{ $state === 'done' ? '✓' : (in_array($state, ['attention', 'failed'], true) ? '!' : ($state === 'skipped' ? '—' : $loop->iteration)) }}</span><span class="mt-3 block text-sm font-semibold">{{ $titles[$key] }}</span><span class="mt-1 block text-xs text-slate-500">{{ $stepLabel }}</span>@if($key === 'complete')@include('setup-total', ['setup' => $account])@else
@include('setup-stage-time', ['setup' => $account, 'stageKey' => $key])@endif</li>
    @endforeach
    </ol>
    @endif
    <dl class="mt-6 grid gap-6 border-t border-slate-100 pt-6 sm:grid-cols-2 lg:grid-cols-3"><div><dt class="text-xs text-slate-500">Website path</dt><dd class="mt-2 break-words text-sm font-medium">{{ $account->document_root ?? '/home/'.$account->username.'/public_html' }}</dd></div><div><dt class="text-xs text-slate-500">PHP version</dt><dd class="mt-2 text-sm font-medium">{{ $account->php_version }}</dd></div><div><dt class="text-xs text-slate-500">SSL</dt><dd class="mt-2 text-sm font-medium">{{ $account->sslLabel() }}</dd></div></dl>
</section>
@else
<div class="mb-6 flex items-start justify-between gap-4">
    <div><h1 class="text-2xl font-semibold">{{ $account->username }}</h1><p class="mt-2 break-all text-sm text-slate-500">{{ $account->primary_domain }}</p></div>
    <span class="rounded-full bg-blue-50 px-3 py-1 text-xs font-medium text-blue-700">{{ $account->statusLabel() }}</span>
</div>
@endif
@if ($account->provisioning_error)
<div role="alert" class="mb-6 rounded-xl border {{ $account->status === 'ssl_pending' ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-red-200 bg-red-50 text-red-800' }} p-5 text-sm leading-7">{{ $account->provisioning_error }}</div>
@endif
<div class="mb-6 flex flex-wrap gap-3"><a href="{{ route('admin.hosting-accounts.edit', $account, absolute: false) }}" class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white">Edit Account</a><a href="{{ route('admin.account-operations.create', $account, absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm font-medium text-slate-700">Manage / Suspend</a>
@if (! $busy)
    @if ($complete || $account->status === 'ssl_pending')
    <a href="{{ ($complete && $account->ssl_status === 'issued' ? 'https://' : 'http://').$account->primary_domain }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-blue-200 bg-white px-4 py-2.5 text-sm font-semibold text-blue-700">{{ $complete && $account->ssl_status === 'issued' ? 'Open Website' : 'Open HTTP Website' }}</a>
    @endif
    @if ($complete || $account->status === 'ssl_pending')
    <a href="{{ route('admin.hosting-accounts.create', absolute: false) }}" class="rounded-lg border border-blue-200 bg-white px-4 py-2.5 text-sm font-semibold text-blue-700">Create Another Account</a>
    @endif
@endif
<a href="{{ route('admin.account-operations.delete', $account, absolute: false) }}" class="ml-auto rounded-lg bg-red-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-red-700">Delete Account</a>
</div>
<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
    <div class="border-b border-slate-100 px-6 py-5"><h2 class="font-semibold">Account details</h2></div>
    <dl class="grid gap-x-8 gap-y-7 p-6 sm:grid-cols-2 xl:grid-cols-3">
        <div><dt class="text-xs font-medium text-slate-500">Contact name</dt><dd class="mt-2 text-sm">{{ $account->contact_name }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Contact email</dt><dd class="mt-2 break-all text-sm">{{ $account->contact_email }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Requested username</dt><dd class="mt-2 text-sm">{{ $account->username }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Primary domain</dt><dd class="mt-2 break-all text-sm">{{ $account->primary_domain }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Requested PHP version</dt><dd class="mt-2 text-sm">{{ $account->php_version }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Website path</dt><dd class="mt-2 break-all font-mono text-sm">{{ $account->document_root ?? '/home/'.$account->username.'/public_html' }}</dd></div>
        @include('account-disk-quota')
        <div><dt class="text-xs font-medium text-slate-500">Free SSL</dt><dd class="mt-2 text-sm">{{ $account->sslLabel() }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Created by</dt><dd class="mt-2 text-sm">{{ $account->createdBy?->name ?? 'Unavailable' }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Created at (UTC)</dt><dd class="mt-2 text-sm">{{ $account->created_at->utc()->format('Y-m-d H:i') }}</dd></div>
    </dl>
</section>

@if ($account->provisioned_at)
<p class="mt-4 text-xs text-slate-500">Website provisioned at {{ $account->provisioned_at->utc()->format('Y-m-d H:i') }} UTC.</p>
@endif
@include('account-package-summary', ['account' => $account])
@include('account-client-login')
</div>
<p id="asdig-account-refresh-note" role="status" aria-live="polite" class="mt-4 text-xs text-slate-500"></p>
<style>
.asdig-account-flow [hidden] { display:none !important; }
.asdig-account-spinner { width:1.35rem; height:1.35rem; border:3px solid var(--color-blue-100); border-top-color:var(--asdig-accent); border-radius:50%; animation:asdig-account-spin .8s linear infinite; }
.asdig-account-marker { display:inline-flex; align-items:center; justify-content:center; width:1.6rem; height:1.6rem; border-radius:50%; background:var(--color-surface-subtle); color:var(--color-text-secondary); font-size:.8rem; font-weight:600; }
.asdig-account-step[data-step-state="done"] { border-color:var(--color-blue-200); background:var(--asdig-accent-soft); }
.asdig-account-step[data-step-state="done"] .asdig-account-marker { background:var(--asdig-accent); color:var(--color-on-primary); }
.asdig-account-step[data-step-state="running"] { border-color:var(--asdig-accent); box-shadow:0 0 0 1px var(--asdig-accent); }
.asdig-account-step[data-step-state="running"] .asdig-account-marker { background:var(--color-blue-100); color:var(--asdig-accent); }
.asdig-account-step[data-step-state="attention"],.asdig-account-step[data-step-state="failed"] { border-color:var(--color-warning); background:var(--color-warning-bg); }
.asdig-account-step[data-step-state="skipped"] { opacity:.65; }
@keyframes asdig-account-spin { to { transform:rotate(360deg); } }
@media(prefers-reduced-motion:reduce) { .asdig-account-spinner { animation:none; } }
</style>
<script src="{{ asset('asdesk-account-status.js') }}?v=2" defer></script>
<script src="{{ asset('asdesk-setup-total.js') }}?v=1" defer></script>
@endsection
