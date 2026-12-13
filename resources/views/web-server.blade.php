@extends('admin-layout')
@section('title', 'Web Server')
@section('content')
@php
    $webTabs = ['overview' => 'Overview', 'configuration' => 'Main Configuration', 'domains' => 'Domain Configuration', 'conf-editor' => 'Web Server Conf Editor'];
    $requestedTab = request()->query('tab');
    $webTab = is_string($requestedTab) && isset($webTabs[$requestedTab]) ? $requestedTab : 'overview';
@endphp
<section id="web-workspace" data-status="{{ route('admin.web-server.status', absolute: false) }}" data-store="{{ route('admin.web-server.store', absolute: false) }}" data-csrf="{{ csrf_token() }}">
<div class="mb-6 flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-semibold">Web Server</h1><p class="mt-2 text-sm text-slate-500">NGINX health and configuration inspection for ASDesk websites.</p></div><button id="web-refresh" type="button" class="rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm text-blue-700">Check Web Server</button></div>
<p id="web-error" role="alert" class="mb-4 text-sm text-red-800" hidden></p>
<p id="web-status" role="status" class="mb-4 text-sm text-slate-600">Loading web server snapshot…</p>
<nav data-workspace-tabs class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4" aria-label="Web server sections">
@foreach($webTabs as $key => $label)
<a id="web-tab-{{ $key }}" data-workspace-tab data-web-tab="{{ $key }}" href="{{ route('admin.web-server.index', array_replace(request()->only(['q', 'kind', 'state', 'sort', 'direction']), ['tab' => $key]), absolute: false) }}" @if($webTab === $key) aria-current="page" @endif class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-600">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span></a>
@endforeach
@foreach(config('admin-navigation.web.items') as $item)
    @include('admin-planned-tab', ['label' => $item['label']])
@endforeach
</nav>
<div id="web-panel-overview" data-web-panel="overview" role="region" aria-labelledby="web-tab-overview" @if($webTab !== 'overview') hidden @endif>
<h2 class="mb-4 text-lg font-semibold">Overview</h2>
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
@foreach(['service'=>'NGINX runtime','version'=>'Installed version','validation'=>'Configuration test','count'=>'Configuration files inspected'] as $key=>$label)
<div class="rounded-xl border border-slate-200 bg-white p-5"><p class="text-sm text-slate-500">{{ $label }}</p><p id="web-card-{{ $key }}" class="mt-3 font-semibold">Not checked</p></div>
@endforeach
</div>
<p id="web-validation" class="mt-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">Run Check Web Server to collect diagnostics.</p>
<p id="web-coverage" class="mt-4 text-sm text-slate-600"></p>
<div class="mt-5 rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Current hosting stack</h2><p class="mt-3 text-sm">ASDesk provisions NGINX websites with PHP-FPM. Stack switching, Apache rebuilds, template editing, Node.js and Tomcat management are not developed in this workspace.</p><p class="mt-3 text-sm">Runtime controls are available in <a href="{{ route('admin.service-monitor.index', absolute: false) }}" class="text-blue-700 underline">Service Manager</a>. PHP settings remain in <a href="{{ route('admin.php-settings.index', absolute: false) }}" class="text-blue-700 underline">PHP Management</a>.</p></div>
</div>
<div id="web-panel-configuration" data-web-panel="configuration" role="region" aria-labelledby="web-tab-configuration" @if($webTab !== 'configuration') hidden @endif>
<h2 class="mb-4 text-lg font-semibold">Main Configuration</h2>
<form id="web-settings-form" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
    <fieldset id="web-settings-fields" disabled>
        <legend class="sr-only">Main Configuration</legend>
        <h2 class="border-b border-slate-200 px-5 py-3 font-semibold">NGINX Defaults</h2>
        <div class="grid gap-2 border-b border-slate-200 px-5 py-4 text-sm sm:grid-cols-2">
            <span class="font-medium">Default virtual host template</span>
            <span>ASDesk managed NGINX + PHP-FPM</span>
        </div>
        <div class="grid gap-2 border-b border-slate-200 bg-slate-50 px-5 py-4 text-sm sm:grid-cols-2">
            <label for="web-body-limit" class="font-medium">Maximum request body size (MiB)</label>
            <div>
                <input id="web-body-limit" type="number" min="1" max="2048" step="1" aria-describedby="web-body-limit-help" class="w-full max-w-sm rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                <p id="web-body-limit-help" class="mt-2 text-xs text-slate-500">Leave blank to remove the ASDesk override. Per-domain overrides take precedence.</p>
            </div>
        </div>
        <h2 class="border-b border-slate-200 px-5 py-3 font-semibold">Website PHP Defaults</h2>
        <div class="grid gap-2 border-b border-slate-200 px-5 py-4 text-sm sm:grid-cols-2">
            <span class="font-medium">Default PHP-FPM version</span>
            <div>PHP {{ \App\WebsitePhpDefault::version() }} <a href="{{ route('admin.php-settings.index', absolute: false) }}" class="ml-2 text-blue-700 hover:underline">PHP Management</a></div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 bg-slate-50 px-5 py-4">
            <label class="inline-flex items-center gap-2 text-sm">
                <input id="web-settings-acknowledge" type="checkbox" required class="rounded border-slate-300 text-blue-600">
                Validate and reload NGINX after saving
            </label>
            <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Apply Changes</button>
        </div>
    </fieldset>
    <p id="web-settings-status" role="status" class="border-t border-slate-200 px-5 py-3 text-sm text-slate-600">Loading managed settings…</p>
</form>
<section class="mt-4 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">NGINX configuration file</h2>
    <dl id="web-main" class="mt-4 space-y-3 text-sm"></dl>
</section>
</div>
<div id="web-panel-conf-editor" data-web-panel="conf-editor" role="region" aria-labelledby="web-tab-conf-editor" @if ($webTab !== 'conf-editor') hidden @endif>
    @if ($webTab === 'conf-editor')
        @include('web-conf-editor')
    @endif
</div>
<div id="web-panel-domains" data-web-panel="domains" role="region" aria-labelledby="web-tab-domains" @if($webTab !== 'domains') hidden @endif>
<h2 class="mb-4 text-lg font-semibold">Domain Configuration</h2>
@if ($webTab === 'domains')
    @include('web-domain-configuration')
@endif
@include('web-site-diagnostics')
@include('web-site-progress')
<p class="mb-4 text-sm text-slate-500">On-disk ASDesk account and domain configuration files. Inspection confirms safe readability, not agreement with a provisioning receipt or inclusion in the running configuration. Click Details for SHA-256 and timestamps.</p>
<div class="mb-4 grid gap-4 rounded-xl border border-slate-200 bg-white p-5 sm:grid-cols-3">
<label class="text-sm">Search<input id="web-search" type="search" placeholder="File or server name" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Type<select id="web-kind" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All types</option><option value="account">Primary account</option><option value="domain">Additional domain</option></select></label>
<label class="text-sm">Inspection<select id="web-state" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All results</option><option value="inspected">Inspected</option><option value="unavailable">Needs review</option></select></label>
</div>
<p id="web-visible" role="status" class="mb-3 text-sm text-slate-500"></p><p id="web-sites-warning" class="mb-3 text-sm text-red-800" hidden></p>
<div class="overflow-auto rounded-xl border border-slate-200 bg-white" style="max-height:480px"><table class="w-full text-left text-sm"><thead class="sticky top-0 bg-slate-50 text-slate-500"><tr>
@foreach(['name'=>'Configuration file','kind'=>'Type','status'=>'Inspection','modified_at'=>'Modified (UTC)'] as $key=>$label)
<th class="p-4" data-web-sort-heading="{{ $key }}"><button type="button" data-web-sort="{{ $key }}">{{ $label }}</button></th>
@endforeach
<th class="p-4">Details</th></tr></thead><tbody id="web-rows"></tbody></table></div>
</div>
<section id="web-checks" class="mt-6 rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="web-checks-title">
    <h2 id="web-checks-title" class="font-semibold">{{ $webHistory ? 'Web server check history' : 'Recent web server checks' }}</h2>
    <ul id="web-history" class="mt-3" @if($webHistory) data-history-page="{{ $webHistory->getCollection()->toJson() }}" @endif></ul>
    <div class="mt-3 text-sm">
        @if ($webHistory)
            {{ $webHistory->links() }}
            <a class="mt-2 inline-block text-blue-700 hover:underline focus-visible:underline" href="{{ route('admin.web-server.index', request()->except(['checks', 'checks_page']), absolute: false) }}#web-checks">Back to recent checks</a>
        @else
            <a class="text-blue-700 hover:underline focus-visible:underline" href="{{ route('admin.web-server.index', array_replace(request()->only('tab'), ['checks' => 'all']), absolute: false) }}#web-checks">View all checks</a>
        @endif
    </div>
</section>
<dialog id="web-review" class="asdig-modal asdig-discard-dialog" closedby="none" aria-labelledby="web-review-title"><div class="p-6"><h2 id="web-review-title" class="text-lg font-semibold">Check Web Server</h2><p class="mt-4 text-sm text-slate-600">Read NGINX status, run nginx -t, and inspect the main configuration plus bounded ASDesk virtual-host file metadata. This collects a snapshot without reloading services or editing configuration.</p><div class="mt-6 flex justify-end gap-3"><button id="web-review-cancel" type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Cancel</button><button id="web-review-confirm" type="button" class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Run Check</button></div></div></dialog>
<dialog id="web-details" class="asdig-modal" closedby="none" aria-labelledby="web-details-title"><div class="p-6"><h2 id="web-details-title" class="text-lg font-semibold">Configuration Inspection</h2><dl id="web-details-body" class="mt-4 space-y-3 text-sm"></dl><div class="mt-6 flex justify-end"><button id="web-details-close" type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Close</button></div></div></dialog>
</section>
<script src="{{ asset('asdesk-web-conf-editor.js') }}?v={{ hash_file('sha256', public_path('asdesk-web-conf-editor.js')) }}" defer></script>
<script src="{{ asset('asdesk-web-site-progress.js') }}?v=1" defer></script>
<script src="{{ asset('asdesk-live-inventory.js') }}" defer></script>
<script src="{{ asset('asdesk-web-server.js') }}?v={{ hash_file('sha256', public_path('asdesk-web-server.js')) }}" defer></script>
@endsection
