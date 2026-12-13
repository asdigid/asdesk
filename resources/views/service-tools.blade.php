@extends('admin-layout')
@php
    $title = match ($tool) {
        'admin.service-monitor.monit' => 'Monit',
        'admin.service-monitor.terminal' => 'Terminal',
        'admin.service-monitor.shell-commands' => 'Shell Commands',
        'admin.service-monitor.screen-sessions' => 'Screen Sessions',
    };
    $screen = $tool === 'admin.service-monitor.screen-sessions';
    $monit = $tool === 'admin.service-monitor.monit';
@endphp
@section('title', $title)
@section('content')
<div data-service-tools data-csrf="{{ csrf_token() }}" class="space-y-4">
    <h1 class="text-xl font-semibold">{{ $title }}</h1>
    <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-4">
        @if ($tool === 'admin.service-monitor.terminal')
            @include('web-terminal-console')
            <script src="{{ asset('asdesk-web-terminal.js') }}?v=inline-1" defer></script>
        @else
            <p class="text-sm text-slate-600">
                @if ($screen)
                    List root-owned GNU Screen sessions. To start a session, run <code>screen -S name</code> over SSH. To resume a detached session, run <code>screen -r session-id</code> as the session owner.
                @elseif ($monit)
                    Read the current service summary from the local Monit daemon. Monit must be running with its local control interface configured.
                @else
                    Select a preset or type a supported diagnostic command. For other commands, use the <a href="{{ route('admin.service-monitor.terminal', absolute: false) }}" class="underline">Web Terminal</a>.
                @endif
            </p>
            <form data-tool-run class="flex flex-wrap items-end gap-3">
                @if ($screen || $monit)
                    <input type="hidden" name="module" value="{{ $screen ? 'screen-list' : 'monit-summary' }}">
                @else
                    <label class="min-w-0 flex-1 text-sm">Command
                        <input type="text" name="command" maxlength="128" required autocomplete="off" spellcheck="false"
                            value="uptime" aria-describedby="shell-presets"
                            class="mt-1 block w-full rounded-lg border border-slate-200 px-3 py-2 font-mono">
                    </label>
                @endif
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ $screen ? 'Refresh sessions' : ($monit ? 'Refresh summary' : 'Run command') }}</button>
            </form>
            @if (! $screen && ! $monit)
                <div id="shell-presets" class="flex flex-wrap items-center gap-2 text-sm" aria-label="Command presets">
                    <span class="text-slate-600">Presets</span>
                    @foreach ([
                        ['uptime', 'shell-uptime', 'Uptime and load'],
                        ['df -h -l', 'shell-disk', 'Local filesystem usage'],
                        ['free -h', 'shell-memory', 'Memory and swap'],
                        ['systemctl --failed --no-pager --plain', 'shell-failed-units', 'Failed systemd units'],
                        ['vmstat', 'shell-vmstat', 'CPU and virtual memory'],
                        ['free -m', 'shell-memory-mib', 'Memory in MiB'],
                        ['ip address show', 'shell-interfaces', 'Network interfaces and addresses', '/sbin/ifconfig|ifconfig'],
                        ['ss -tulnp', 'shell-ports', 'Listening TCP and UDP ports', 'netstat -tulpn'],
                    ] as $preset)
                        @php([$command, $module, $label] = $preset)
                        <button type="button" data-shell-preset="{{ $module }}" data-command="{{ $command }}"
                            data-aliases="{{ $preset[3] ?? '' }}" title="{{ $label }}"
                            class="rounded-lg border border-slate-200 px-3 py-2 font-mono text-blue-700">{{ $command }}</button>
                    @endforeach
                </div>
            @endif
            <p data-tool-status role="status" class="text-sm text-slate-600"></p>
            <pre data-tool-output hidden tabindex="0" aria-label="Command output" class="max-h-96 overflow-auto rounded-lg bg-slate-50 p-3 text-sm"></pre>
        @endif
    </section>
    @unless ($tool === 'admin.service-monitor.terminal')
        @include('web-site-progress')
    @endunless
</div>
<script src="{{ asset('asdesk-live-inventory.js') }}" defer></script>
<script src="{{ asset('asdesk-service-tools.js') }}?v=3" defer></script>
@endsection
