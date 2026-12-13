@extends('admin-layout')
@section('title', 'ModSecurity')
@section('content')
@php
    $ok = ($result['ok'] ?? false) === true;
    $integrated = $ok && ($result['integrated'] ?? false);
    $editable = $integrated && ($result['editable'] ?? false);
@endphp
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white lg:col-span-2">
        <div class="space-y-4 p-5">
            <nav data-workspace-tabs aria-label="ModSecurity sections" class="flex gap-2 border-b border-slate-200 bg-slate-50 p-3">
                <a data-workspace-tab href="{{ route('admin.security.modsecurity') }}" @if (! $logs) aria-current="page" @endif class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Installation</a>
                <a data-workspace-tab href="{{ route('admin.security.modsecurity', ['view' => 'logs']) }}" @if ($logs) aria-current="page" @endif class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Logs</a>
            </nav>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-semibold">{{ $logs ? 'ModSecurity Logs' : 'ModSecurity' }}</h1>
                @unless ($logs)
                    <span class="rounded-lg bg-slate-100 px-2 py-1 text-xs font-medium">{{ ! $ok ? 'Status unavailable' : ($integrated ? 'NGINX integration detected' : 'Integration not detected') }}</span>
                @endunless
            </div>
            <div data-modsec-feedback>
            @if (session('security_status'))
                <p role="status" class="text-sm text-green-700">{{ session('security_status') }}</p>
            @endif
            @foreach ($errors->all() as $error)
                <p role="alert" class="text-sm text-red-800">{{ $error }}</p>
            @endforeach
            </div>
            <p data-modsec-apply-status role="status" hidden></p>
            @if (! $ok)
                <p role="status" class="text-sm text-amber-800">{{ $result['message'] ?? 'Security Center could not reach the server service.' }}</p>
            @elseif ($logs)
                <form method="GET" action="{{ route('admin.security.modsecurity') }}" class="flex flex-wrap items-end gap-2 text-sm">
                    <input type="hidden" name="view" value="logs">
                    <label>Website
                        <select name="account" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                            <option value="">All managed websites</option>
                            @foreach ($result['sites'] ?? [] as $site)
                                <option value="{{ $site['id'] }}" @selected((int) ($result['selected'] ?? 0) === (int) $site['id'])>{{ $site['domain'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="rounded-lg border border-slate-300 px-3 py-2">Show events</button>
                </form>
                <p class="text-sm text-slate-600">Recent matches from the NGINX journal and default error log.</p>
                <div class="max-h-96 overflow-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th>Time</th><th>Website</th><th>Rule ID</th><th>Path</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse ($result['events'] ?? [] as $event)
                                <tr class="border-b border-slate-200">
                                    @foreach (['time', 'site', 'rule', 'path', 'action'] as $field)
                                        <td class="break-all px-2 py-2">{{ $event[$field] }}</td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-3 text-slate-600">No matching events in the available logs.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @else
                <section data-modsec-shared-result class="rounded-xl border border-slate-200">
                    <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">Shared Rules Engine</h2>
                    <div class="space-y-3 p-4 text-sm">
                        <p class="text-slate-600">Applies to websites using the shared rules file. New managed HTTPS websites use this policy when the shared rules file is configured.</p>
                        <p>Reported mode <strong>{{ $result['mode'] }}</strong></p>
                        @if ($editable)
                            <form data-modsec-apply method="POST" action="{{ route('admin.security.store', ['page' => 'modsecurity']) }}" class="space-y-3">
                                @csrf
                                <fieldset class="space-y-2">
                                    <legend class="sr-only">Rules engine mode</legend>
                                    @foreach (['DetectionOnly' => 'Detection only', 'On' => 'Enforce rules', 'Off' => 'Off'] as $mode => $label)
                                        <label class="flex items-center gap-2"><input type="radio" name="mode" value="{{ $mode }}" @checked(strcasecmp($result['mode'], $mode) === 0) required>{{ $label }}</label>
                                    @endforeach
                                </fieldset>
                                <button name="operation" value="waf-mode" class="rounded-lg bg-blue-600 px-4 py-2 font-medium text-white">Test configuration and apply</button>
                            </form>
                        @elseif ($integrated)
                            <p class="text-slate-600">ASDesk could not identify an editable rules engine directive in its managed configuration.</p>
                        @else
                            <p class="text-slate-600">Set up the NGINX connector and rules before changing the engine mode.</p>
                        @endif
                        <div class="space-y-2 border-t border-slate-200 pt-3">
                            @php
                                $crsEnabled = $result['crs_enabled'] ?? false;
                                $canEnableCrs = ($result['crs_ready'] ?? false) && strcasecmp($result['mode'], 'DetectionOnly') === 0;
                            @endphp
                            <form data-modsec-apply method="POST" action="{{ route('admin.security.store', ['page' => 'modsecurity']) }}" class="space-y-2">
                                @csrf
                                <label class="block">Default rule set
                                    <select name="operation" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2" @disabled(! $editable)>
                                        <option value="waf-crs-disable" @selected(! $crsEnabled)>Base rules</option>
                                        <option value="waf-crs-enable" @selected($crsEnabled) @disabled(! $crsEnabled && ! $canEnableCrs)>Base rules + OWASP CRS</option>
                                    </select>
                                </label>
                                @if (! $crsEnabled && ! ($result['crs_ready'] ?? false))
                                    <p>Place a verified OWASP CRS release in <code>/etc/nginx/modsec/crs</code> with <code>crs-setup.conf</code> and the <code>rules</code> directory.</p>
                                @elseif (! $crsEnabled && ! $canEnableCrs)
                                    <p>Set the shared engine to Detection only before enabling CRS.</p>
                                @endif
                                <button type="submit" @disabled(! $editable) class="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-50">Test and apply rule set</button>
                            </form>
                        </div>
                    </div>
                </section>
                <section class="space-y-3 rounded-xl border border-slate-200 p-4 text-sm">
                    <h2 class="font-semibold">Website protection</h2>
                    <p>Connector package <strong>{{ ($result['connector'] ?? false) ? 'Installed' : 'Not detected' }}</strong></p>
                    <form data-modsec-site-picker method="GET" action="{{ route('admin.security.modsecurity') }}" class="flex flex-wrap items-end gap-2">
                        <label class="text-sm">Website
                            <select name="account" required class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                                <option value="">Select a website</option>
                                @foreach (($result['sites'] ?? []) as $site)
                                    <option value="{{ $site['id'] }}" @selected((int) ($result['selected'] ?? 0) === (int) $site['id'])>{{ $site['domain'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button data-modsec-site-check class="rounded-lg border border-slate-300 px-3 py-2">Check website</button>
                    </form>
                    <p data-modsec-site-status role="status" class="text-sm text-slate-600"></p>
                    <div data-modsec-site-result data-account="{{ (int) ($result['selected'] ?? 0) }}" class="space-y-3">
                        @if (isset($result['site_error']))
                            <p role="alert" class="text-amber-800">{{ $result['site_error'] }}</p>
                        @elseif (isset($result['site_mode']))
                            @php($siteModes = ['Off' => 'Off', 'DetectionOnly' => 'Detection only', 'On' => 'Blocking'])
                            <p>Effective HTTPS mode <strong>{{ $siteModes[$result['site_mode']] ?? $result['site_mode'] }}</strong></p>
                            @if ($result['site_manual'])
                                <p class="text-slate-600">Applying a mode brings this website’s configuration under ASDesk management.</p>
                            @endif
                            <form data-modsec-apply method="POST" action="{{ route('admin.security.store', ['page' => 'modsecurity']) }}" class="flex flex-wrap items-end gap-2">
                                @csrf
                                <input type="hidden" name="account" value="{{ $result['selected'] }}">
                                <label>Rules engine
                                    <select name="mode" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                                        @foreach ((($result['shared_ready'] ?? false) ? ['Shared' => 'Use shared policy'] : []) + $siteModes as $mode => $label)
                                            <option value="{{ $mode }}" @selected(strcasecmp($result['site_policy'] ?? $result['site_mode'], $mode) === 0)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <button name="operation" value="waf-site-mode" class="rounded-lg bg-blue-600 px-3 py-2 font-medium text-white">Test and apply</button>
                            </form>
                        @endif
                    </div>
                </section>
                <script src="{{ asset('asdesk-modsecurity-site-status.js') }}?v=default-rules-compat-1" defer></script>
            @endif
        </div>
    </section>
    <aside class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Quick Actions</h2>
        <a href="{{ route('admin.security.modsecurity', $logs ? ['view' => 'logs'] : []) }}" class="block rounded-lg border border-slate-200 px-3 py-2 text-center text-sm text-blue-700">{{ $logs ? 'Refresh logs' : 'Check status' }}</a>
        @if (! $logs && Route::has('admin.dnf-packages.index') && Route::has('admin.dnf-packages.store'))
            <a href="{{ route('admin.dnf-packages.index', ['package' => 'nginx-mod-modsecurity']) }}" data-modsec-install-open class="block rounded-lg bg-blue-600 px-3 py-2 text-center text-sm font-medium text-white">Install connector in ASDesk</a>
            <p class="text-xs text-slate-600">Review the proposed package changes before installing.</p>
        @endif
        <a href="https://modsecurity.org/docs/2-installation/2-2-libmodsecurity-v3-nginx/" target="_blank" rel="noopener noreferrer" class="block rounded-lg border border-slate-200 px-3 py-2 text-center text-sm text-blue-700">NGINX setup guide</a>
        @unless ($logs)
            <p class="text-xs text-slate-600">For a new OWASP Core Rule Set deployment, review matches in Detection only before enabling enforcement.</p>
        @endunless
    </aside>
</div>
@if (! $logs && Route::has('admin.dnf-packages.index') && Route::has('admin.dnf-packages.store'))
    <dialog data-modsec-install-dialog aria-labelledby="modsec-install-title"
        data-status-url="{{ route('admin.dnf-packages.index', absolute: false) }}"
        data-action-url="{{ route('admin.dnf-packages.store', absolute: false) }}"
        data-csrf="{{ csrf_token() }}"
        class="m-auto w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-5 text-slate-900 backdrop:bg-slate-900/40">
        <div class="flex items-center justify-between gap-3">
            <h2 id="modsec-install-title" class="text-lg font-semibold">Install ModSecurity connector</h2>
            <form method="dialog"><button class="rounded-lg border border-slate-200 px-3 py-1 text-sm">Close</button></form>
        </div>
        <p class="mt-3 text-sm text-slate-600">Package <code>nginx-mod-modsecurity</code>. Preview and review any NGINX package changes. Website activation is a separate step.</p>
        <p data-modsec-install-status role="status" class="mt-3 text-sm text-slate-700">Run Preview install first to check whether DNF needs to make any package changes.</p>
        <pre data-modsec-install-output hidden class="mt-2 max-h-64 overflow-auto rounded-lg bg-slate-50 p-3 text-xs"></pre>
        <div class="mt-4 flex flex-wrap items-end gap-3">
            <button type="button" data-modsec-preview class="rounded-lg border border-slate-300 px-4 py-2 text-sm disabled:opacity-50">Preview install</button>
            <label class="text-sm">Type INSTALL to confirm
                <input data-modsec-confirm autocomplete="off" maxlength="7" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <button type="button" data-modsec-apply disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50">Install connector</button>
        </div>
    </dialog>
    <script src="{{ asset('asdesk-modsecurity-install-modal.js') }}?v=installed-state-1" defer></script>
@endif
@endsection
