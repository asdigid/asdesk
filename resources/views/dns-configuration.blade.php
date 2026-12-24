@extends('admin-layout')
@section('title', 'DNS Configuration')
@section('content')
<section data-asdig-settings>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">DNS Configuration</h1>
            <p class="mt-2 text-sm text-slate-600">Review the defaults used by Add Zone and check BIND on this server.</p>
        </div>
        <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}">
            @csrf
            <input type="hidden" name="action" value="dns_health">
            <button type="submit" @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Check DNS Server</button>
        </form>
    </div>
    <p data-asdig-check-message role="status" hidden class="mt-3 text-sm text-slate-600"></p>
    @unless($workerReady)
        <p class="mt-4 text-sm text-amber-800">The server settings worker has not published its first snapshot yet.</p>
    @endunless
    @if($result)
        <div class="mt-6 grid gap-4 sm:grid-cols-2">
            <section aria-labelledby="dns-defaults-title" class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 id="dns-defaults-title" class="text-lg font-semibold">Zone defaults</h2>
                <dl class="mt-4 space-y-3 text-sm">
                    <div><dt class="text-slate-500">Default IPv4 address</dt><dd>{{ $result['ipv4'] }}</dd></div>
                    <div><dt class="text-slate-500">Configured nameservers</dt>
                        @forelse($result['nameservers'] as $nameserver)
                            <dd class="break-all">{{ $nameserver }}</dd>
                        @empty
                            <dd class="text-amber-800">Unavailable</dd>
                        @endforelse
                    </div>
                </dl>
            </section>
            <section aria-labelledby="dns-health-title" class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 id="dns-health-title" class="text-lg font-semibold">BIND health</h2>
                <dl class="mt-4 space-y-3 text-sm">
                    <div><dt class="text-slate-500">Configuration and zone files</dt><dd>{{ $result['configuration'] ? 'Passed' : 'Check failed' }}</dd></div>
                    <div><dt class="text-slate-500">BIND control channel</dt><dd>{{ $result['control_channel'] ? 'Responding' : 'Check failed' }}</dd></div>
                    <div><dt class="text-slate-500">Local authoritative SOA</dt><dd>{{ $result['sample_zone'] ?? 'No managed zone available to sample' }}@if($result['sample_zone']) · {{ $result['soa_authoritative'] ? 'Verified' : 'Could not verify' }}@endif</dd></div>
                </dl>
                <p class="mt-4 text-xs text-slate-500">Last checked {{ $checkedAt }} UTC. The SOA check samples one managed zone over loopback.</p>
            </section>
        </div>
    @else
        <p class="mt-6 rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">Run Check DNS Server to load the zone defaults and BIND health report.</p>
    @endif
    <section id="bind-editor" class="mt-6 rounded-xl border border-slate-200 bg-white p-5"
        data-store="{{ route('admin.bind-configuration.store', absolute: false) }}"
        data-result="{{ route('admin.bind-configuration.result', ['operation' => 0], absolute: false) }}"
        data-csrf="{{ csrf_token() }}">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">Advanced BIND Configuration</h2>
                <p class="mt-1 text-sm text-slate-600">View /etc/named.conf and edit comments, formatting, or existing numeric cache TTL and client limits. Includes, zones, access rules and key settings are protected.</p>
            </div>
            <button type="button" id="bind-open" @disabled(! $workerReady) class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Open Configuration</button>
        </div>
        <details class="mt-3 text-xs text-slate-600">
            <summary class="cursor-pointer">Supported numeric settings</summary>
            <p class="mt-2"><code>max-cache-ttl</code>, <code>max-ncache-ttl</code>, <code>min-cache-ttl</code>, <code>min-ncache-ttl</code>, <code>recursive-clients</code>, and <code>tcp-clients</code> can be edited when already present in the top-level <code>options</code> block.</p>
        </details>
        <p id="bind-status" role="status" class="mt-3 text-sm text-slate-600"></p>
        <div id="bind-editor-panel" hidden class="mt-4">
            <div class="mb-3 flex flex-wrap items-end gap-3">
                <label class="text-sm">Search
                    <input id="bind-search" type="search" class="block rounded-lg border border-slate-300 px-3 py-2" placeholder="Find in configuration">
                </label>
                <button type="button" id="bind-search-prev" class="rounded-lg border px-3 py-2 text-sm" disabled>Previous</button>
                <button type="button" id="bind-search-next" class="rounded-lg border px-3 py-2 text-sm" disabled>Next</button>
                <label class="flex items-center gap-2 py-2 text-sm"><input id="bind-search-case" type="checkbox"> Match case</label>
                <span id="bind-search-count" role="status" class="py-2 text-xs text-slate-500"></span>
            </div>
            <div class="flex overflow-hidden rounded-lg border border-slate-300 bg-slate-50">
                <pre id="bind-lines" aria-hidden="true" class="select-none overflow-hidden px-3 py-2 text-right text-sm leading-6 text-slate-500" style="height:min(60vh,36rem);margin:0"></pre>
                <textarea id="bind-content" aria-label="BIND configuration" spellcheck="false" wrap="off" class="min-w-0 flex-1 resize-none overflow-auto border-0 bg-white px-3 py-2 font-mono text-sm leading-6" style="height:min(60vh,36rem)"></textarea>
            </div>
            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button id="bind-review" type="button" class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50" disabled>Review Changes</button>
                <button id="bind-discard" type="button" class="rounded-lg border px-4 py-2 text-sm">Cancel</button>
            </div>
        </div>
        <dialog id="bind-dialog" class="rounded-xl border border-slate-300 bg-white p-6">
            <h3 class="text-lg font-semibold">Review BIND changes</h3>
            <p class="mt-2 text-sm text-slate-600">BIND validated the draft and primary zone files. Applying saves a recovery copy, reloads BIND, and checks local DNS.</p>
            <pre id="bind-diff" tabindex="0" aria-label="Configuration changes" class="my-4 overflow-auto rounded-lg bg-slate-50 p-4 text-sm" style="max-height:50vh"></pre>
            <form id="bind-confirm">
                <label class="text-sm">Type APPLY to confirm <input id="bind-confirmation" required pattern="APPLY" autocomplete="off" class="rounded-lg border px-3 py-2"></label>
                <div class="mt-4 flex gap-3">
                    <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Apply</button>
                    <button id="bind-cancel" type="button" class="rounded-lg border px-4 py-2 text-sm">Back to Editor</button>
                </div>
            </form>
        </dialog>
    </section>
</section>
<a href="{{ route('admin.dns.zones.advanced', absolute: false) }}" class="mt-4 inline-flex rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700">Replication & DNSSEC</a>
<script src="{{ asset('asdesk-settings-check.js') }}?v=workspace-tabs-1" defer></script>
<script src="{{ asset('asdesk-bind-editor.js') }}?v=workspace-tabs-1" defer></script>
@endsection
