@extends('admin-layout')
@section('title', 'CSF Firewall')
@section('content')
@php
    $installed = ($csf['ok'] ?? false) && ($csf['installed'] ?? false);
    $canChange = $installed && ($csf['can_change'] ?? false);
    $installStatus = $installer ?? [];
    $installRunning = (bool) ($installStatus['running'] ?? false);
    $canInstall = ($installStatus['ok'] ?? false) && ! $installRunning && ($installStatus['blocked'] ?? null) === '';
    $actionUrl = route('admin.security.csf-action');
    $button = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium disabled:opacity-50';
@endphp
<div class="space-y-4">
    <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h1 class="text-2xl font-semibold">CSF Firewall</h1>
        <p class="mt-1 text-sm text-slate-600">ConfigServer Security &amp; Firewall and the Login Failure Daemon (lfd).</p>
        @if (! ($csf['ok'] ?? false))
            <p class="mt-2 text-sm text-amber-800">{{ $csf['message'] ?? 'CSF status is unavailable.' }}</p>
        @elseif (! $installed)
            <p class="mt-2 text-sm text-amber-800">CSF is not installed on this server.</p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <a data-csf-install-open href="https://aetherinox.github.io/csf-firewall/install/install/" target="_blank" rel="noopener noreferrer"
                    class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-blue-700">Installation guide</a>
                <a href="{{ route('admin.security.csf-firewall') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-blue-700">Check again</a>
            </div>
        @else
            <div class="mt-2 flex flex-wrap gap-2" aria-label="Firewall status">
                <span class="asdig-status" data-tone="{{ $csf['disabled'] ? 'neutral' : 'info' }}">CSF {{ $csf['disabled'] ? 'disabled' : 'configured' }}</span>
                @foreach (['lfd' => 'LFD', 'firewalld' => 'Firewalld'] as $key => $label)
                    @php($state = $csf[$key] ?: 'unknown')
                    <span class="asdig-status" data-tone="{{ ['active' => 'success', 'failed' => 'danger', 'activating' => 'warning', 'deactivating' => 'warning'][$state] ?? 'neutral' }}">{{ $label }} {{ $state }}</span>
                @endforeach
            </div>
            @unless ($canChange)
                <p class="mt-2 text-sm text-amber-800">CSF changes require Firewalld to be inactive.</p>
            @endunless
        @endif
    </section>

    @foreach ($errors->all() as $error)
        <p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $error }}</p>
    @endforeach
    @if (session('csf_status'))
        <p role="status" class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ session('csf_status') }}</p>
    @endif
    @isset($csfOutput)
        <section class="rounded-xl border border-slate-200 bg-white p-4">
            <h2 class="text-sm font-medium">CSF result</h2>
            @if ($csfOutput['truncated'] ?? false) <p class="mt-2 text-xs text-slate-600">Showing the first 20 KB.</p> @endif
            <pre class="mt-2 max-h-96 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">{{ $csfOutput['output'] }}</pre>
        </section>
    @endisset

    @if (! $installed || ! empty($installStatus['log']) || $installRunning)
        <section id="csf-panel-installer" data-install-running="{{ $installRunning ? '1' : '0' }}" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-semibold">Install CSF from ASDesk</h2>
                @if ($installRunning || ! empty($installStatus['log']))
                    <button type="button" data-csf-view-progress hidden class="text-sm text-blue-700">View installation log</button>
                @endif
                <form data-csf-inline-progress method="GET" action="{{ route('admin.security.csf-firewall') }}#csf-panel-installer">
                    <button type="submit" class="text-sm text-blue-700">Refresh installation status</button>
                </form>
            </div>
            @if ($installRunning)
                <p data-csf-inline-progress role="status" class="text-sm text-blue-700">Installation is running.</p>
            @elseif (! empty($installStatus['result']))
                <p data-csf-inline-progress role="status" class="text-sm">Last installation result <strong>{{ $installStatus['result'] }}</strong></p>
            @endif
            @if (! empty($installStatus['log']))
                <pre data-csf-inline-progress class="max-h-64 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">{{ $installStatus['log'] }}</pre>
            @endif
            @unless ($installed || $installRunning)
                @if (! ($installStatus['ok'] ?? false))
                    <p class="text-sm text-amber-800">{{ $installStatus['message'] ?? 'Installer checks are unavailable.' }}</p>
                @elseif (! $canInstall)
                    <p class="text-sm text-amber-800">{{ $installStatus['blocked'] }}</p>
                @else
                    <p class="text-sm text-slate-600">Install verified standalone CSF {{ $installStatus['version'] }} in testing mode. Confirm the ports you use to reach this server.</p>
                    <form data-csf-install-form data-csf-confirm="INSTALL" method="POST" action="{{ $actionUrl }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <input type="hidden" name="operation" value="install-csf">
                        <label class="text-xs">SSH port
                            <input name="ssh_port" type="number" min="1" max="65535" required value="{{ old('ssh_port', 2248) }}" class="mt-1 block rounded border border-slate-300 px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs">Panel port
                            <input name="panel_port" type="number" min="1" max="65535" required value="{{ old('panel_port', 2087) }}" class="mt-1 block rounded border border-slate-300 px-3 py-2 text-sm">
                        </label>
                        <label data-csf-typed-confirm class="text-xs">Type INSTALL to confirm
                            <input name="confirmation" required pattern="INSTALL" maxlength="7" autocomplete="off" class="mt-1 block rounded border border-slate-300 px-3 py-2 text-sm">
                        </label>
                        <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Install CSF</button>
                    </form>
                @endif
            @endunless
        </section>
    @endif

    <section class="rounded-xl border border-slate-200 bg-white">
        <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">Quick IP actions</h2>
        <div class="grid gap-4 p-4 lg:grid-cols-3">
            @foreach (['allow' => ['Allow IP', 'Allow & whitelist', 'IP address or CIDR'], 'block' => ['Block IP', 'Block & deny', 'IP address or CIDR'], 'unblock' => ['Unblock IP', 'Remove blocks', 'IP address']] as $operation => [$heading, $label, $ipLabel])
                <form method="POST" action="{{ $actionUrl }}" class="asdig-csf-ip-form rounded-lg p-4" data-ip-action="{{ $operation }}">
                    @csrf
                    <input type="hidden" name="operation" value="{{ $operation }}">
                    <fieldset class="space-y-2" @disabled(! $canChange)>
                        <legend class="font-semibold">{{ $heading }}</legend>
                        <label class="block text-xs">{{ $ipLabel }}
                            <input name="ip" required maxlength="64" placeholder="203.0.113.5" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </label>
                        @if ($operation !== 'unblock')
                            <label class="block text-xs">Comment (optional)
                                <input name="comment" maxlength="120" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </label>
                        @endif
                        @if ($operation === 'block')
                            <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="permanent" value="1"> Permanent block</label>
                            <p class="text-xs text-slate-600">Temporary blocks last 1 hour and require a single IP.</p>
                        @elseif ($operation === 'unblock')
                            <p class="text-xs text-slate-600">Removes temporary and permanent denies for this IP.</p>
                        @endif
                        <label class="block text-xs">Type APPLY to confirm
                            <input name="confirmation" required pattern="APPLY" maxlength="5" autocomplete="off" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </label>
                        <button class="{{ $button }}">{{ $label }}</button>
                    </fieldset>
                </form>
            @endforeach
        </div>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white">
        <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">Firewall &amp; lfd control</h2>
        <div class="space-y-3 p-4">
            <form data-csf-control-form data-csf-confirm="APPLY" method="POST" action="{{ $actionUrl }}">
                @csrf
                <fieldset class="flex flex-wrap items-end gap-2" @disabled(! $canChange)>
                    <label data-csf-typed-confirm class="text-xs">Type APPLY to confirm
                        <input name="confirmation" required pattern="APPLY" maxlength="5" autocomplete="off" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    </label>
                    @foreach (['enable' => 'Enable', 'disable' => 'Disable', 'restart' => 'Restart', 'quick-restart' => 'Quick restart', 'flush-permanent' => 'Flush permanent blocks', 'flush-temporary' => 'Flush temporary entries', 'lfd-restart' => 'lfd restart'] as $operation => $label)
                        <button name="operation" value="{{ $operation }}" class="{{ $button }}">{{ $label }}</button>
                    @endforeach
                </fieldset>
            </form>
            <p class="text-xs text-slate-600">Flushing temporary entries clears both temporary allows and denies.</p>
            <form method="POST" action="{{ $actionUrl }}">
                @csrf
                <fieldset class="flex flex-wrap gap-2" @disabled(! $installed)>
                    @foreach (['iptables' => 'View iptables rules', 'ip6tables' => 'View ip6tables rules', 'lfd-status' => 'lfd status', 'check-updates' => 'Check for updates', 'iptables-test' => 'Test iptables'] as $operation => $label)
                        <button name="operation" value="{{ $operation }}" class="{{ $button }}">{{ $label }}</button>
                    @endforeach
                </fieldset>
            </form>
        </div>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white">
        <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">Configuration files</h2>
        <form data-csf-config-files method="POST" action="{{ $actionUrl }}" class="p-4">
            @csrf
            <fieldset class="flex flex-wrap gap-2" @disabled(! $installed)>
                @foreach (['config' => 'csf.conf', 'allow-file' => 'csf.allow', 'deny-file' => 'csf.deny', 'pre-script' => 'PRE script (csfpre.sh)', 'post-script' => 'POST script (csfpost.sh)'] as $operation => $label)
                    <button name="operation" value="{{ $operation }}" class="{{ $button }}">{{ $label }}</button>
                @endforeach
            </fieldset>
        </form>
    </section>
</div>
@if (($csf['ok'] ?? false) && ! $installed)
    <dialog id="csf-install-guide" aria-labelledby="csf-install-title" class="m-auto w-full max-w-xl rounded-xl border border-slate-200 bg-white p-5 text-slate-900 backdrop:bg-slate-900/40">
        <div class="flex items-center justify-between gap-3">
            <h2 id="csf-install-title" class="text-lg font-semibold">Install CSF on this server</h2>
            <form method="dialog"><button class="rounded-lg border border-slate-200 px-3 py-1 text-sm">Close</button></form>
        </div>
        <ol class="mt-4 list-decimal space-y-3 pl-5 text-sm text-slate-700">
            <li>Check the current firewall from a root shell before following the standalone CSF guide.
                <pre class="mt-2 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">systemctl is-active firewalld
firewall-cmd --list-all-zones</pre>
            </li>
            <li>If Firewalld is active, plan the cutover from the server console. Verify your SSH and panel ports in the CSF configuration before enabling its rules.</li>
            <li>Follow the guide's generic Linux installation steps. Return here and select <strong>Check again</strong> to detect the installation.</li>
        </ol>
        <div class="mt-5 flex flex-wrap items-center gap-2">
            <a href="https://aetherinox.github.io/csf-firewall/install/install/" target="_blank" rel="noopener noreferrer" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Open standalone CSF guide</a>
        </div>
    </dialog>
@endif
@if ($canChange || ! $installed || ! empty($installStatus['log']) || $installRunning)
    <dialog id="csf-install-progress" data-status-url="{{ route('admin.security.csf-firewall') }}"
        aria-labelledby="csf-progress-title" class="m-auto w-[calc(100%-2rem)] max-w-2xl rounded-xl border border-slate-200 bg-white p-5 text-slate-900 backdrop:bg-slate-900/40">
        <header class="flex items-center justify-between gap-3">
            <h2 id="csf-progress-title" class="text-lg font-semibold">CSF installation</h2>
            <button type="button" data-csf-dismiss-progress disabled aria-label="Close and refresh"
                class="{{ $button }}">&times;</button>
        </header>
        <p data-csf-progress-status role="status" class="mt-2 text-sm text-slate-700"></p>
        <pre data-csf-progress-log aria-label="Installer output" tabindex="0" class="mt-3 max-h-80 min-h-24 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-900 p-3 text-xs text-slate-100">{{ $installStatus['log'] ?? '' }}</pre>
        <footer class="mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-3">
            <span data-csf-copy-feedback role="status" class="text-sm text-slate-600"></span>
            <button type="button" data-csf-copy-log disabled class="{{ $button }}">Copy log</button>
            <button type="button" data-csf-check-progress hidden class="{{ $button }}">Check status</button>
            <button type="button" data-csf-close-progress disabled class="{{ $button }}">Close and refresh</button>
        </footer>
    </dialog>
@endif
<dialog id="csf-confirm-action" aria-labelledby="csf-confirm-title" aria-describedby="csf-confirm-details"
    class="m-auto w-full max-w-md rounded-xl border border-slate-200 bg-white p-5 text-slate-900 backdrop:bg-slate-900/40">
    <form method="dialog">
        <h2 id="csf-confirm-title" class="text-lg font-semibold">Confirm CSF action</h2>
        <p id="csf-confirm-details" class="mt-2 text-sm text-slate-700"></p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button value="cancel" autofocus class="{{ $button }}">Cancel</button>
            <button value="confirm" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Confirm</button>
        </div>
    </form>
</dialog>
@if ($installed)
    <dialog id="csf-config-modal" aria-labelledby="csf-config-title"
        class="m-auto w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-5 text-slate-900 backdrop:bg-slate-900/40">
        <header class="flex items-center justify-between gap-3">
            <h2 id="csf-config-title" class="text-lg font-semibold">CSF configuration</h2>
            <form method="dialog"><button aria-label="Close" class="{{ $button }}">&times;</button></form>
        </header>
        <p data-csf-config-status role="status" class="mt-2 text-sm text-slate-700"></p>
        <form data-csf-port-editor hidden method="POST" action="{{ $actionUrl }}" class="mt-3 space-y-3">
            @csrf
            <input type="hidden" name="operation" value="add-tcp-ports">
            <dl class="space-y-1 text-sm">
                <div><dt class="font-medium">Testing mode</dt><dd data-csf-setting="TESTING"></dd></div>
                <div><dt class="font-medium">IPv4 inbound TCP</dt><dd data-csf-setting="TCP_IN" class="break-words font-mono"></dd></div>
                <div><dt class="font-medium">IPv6 inbound TCP</dt><dd data-csf-setting="TCP6_IN" class="break-words font-mono"></dd></div>
                <div><dt class="font-medium">IPv4 outbound TCP</dt><dd data-csf-setting="TCP_OUT" class="break-words font-mono"></dd></div>
                <div><dt class="font-medium">IPv6 outbound TCP</dt><dd data-csf-setting="TCP6_OUT" class="break-words font-mono"></dd></div>
            </dl>
            <label class="block text-sm">Add ports to inbound and outbound lists
                <input name="tcp_ports" required maxlength="256" value="2248,2087"
                    class="mt-1 block rounded border border-slate-300 px-3 py-2 text-sm">
            </label>
            <button class="{{ $button }}">Save ports</button>
            <p class="text-xs text-slate-600">Adds the ports to IPv4 and IPv6 inbound and outbound TCP lists. Reload CSF separately to apply the saved rules.</p>
        </form>
        <form data-csf-file-editor hidden method="POST" action="{{ $actionUrl }}" class="mt-3 space-y-2">
            @csrf
            <label for="csf-file-content" class="block text-sm font-medium">File contents</label>
            <textarea id="csf-file-content" rows="15" spellcheck="false" wrap="off"
                class="block max-h-[45vh] w-full resize-y rounded-lg border border-slate-300 bg-slate-50 p-3 font-mono text-sm"></textarea>
            <p class="text-xs text-slate-600">Saving updates the file. Use the firewall controls when you are ready to apply it.</p>
            <button type="submit" disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save changes</button>
        </form>
        <pre data-csf-config-output hidden tabindex="0" aria-label="File contents" class="mt-3 max-h-64 overflow-auto rounded-lg bg-slate-50 p-3 text-xs"></pre>
        <footer class="mt-4 flex justify-end border-t border-slate-200 pt-3">
            <form method="dialog"><button class="{{ $button }}">Close</button></form>
        </footer>
    </dialog>
@endif
<script src="{{ asset('asdesk-csf-install-guide.js') }}?progress=6" defer></script>
@endsection
