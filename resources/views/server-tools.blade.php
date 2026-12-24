@extends('admin-layout')
@section('title', $title)
@section('content')
<div class="space-y-5">

    @if ($page === 'network-configuration')
        <header class="mb-6"><p class="text-2xl font-semibold">Networking</p><p class="mt-2 text-sm text-slate-500">Manage server IP addresses and network settings.</p></header>
        <nav aria-label="Networking tabs" class="flex flex-wrap gap-2 border-b border-slate-200 pb-4">
            @foreach (['ip-manager' => 'IP Manager', 'ip-nat' => 'IP & NAT'] as $section => $label)
                <a href="{{ route('admin.asdig-settings.index', ['section' => $section]) }}" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span></a>
            @endforeach
            <span aria-current="page" class="rounded-lg border border-blue-600 bg-blue-50 px-3 py-2 text-sm text-blue-700">@include('admin-menu-icon', ['iconLabel' => 'Network Configuration'])<span>Network Configuration</span></span>
        </nav>
    @endif
    <h1 class="text-2xl font-semibold">{{ $title }}</h1>
    @if (session('server_tool_status'))
        <p role="status" class="text-sm text-green-700">{{ session('server_tool_status') }}</p>
    @endif
    @foreach ($errors->all() as $message)
        <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
    @endforeach
    @if ($page === 'user-crontabs')
        <form data-user-crontab-picker method="get" action="{{ route('admin.user-crontabs.index') }}" class="flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-5">
            <label class="block text-sm">Hosting account
                <select name="account" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                    <option value="">Choose an account</option>
                    @foreach ($accounts as $option)
                        <option value="{{ $option->id }}" @selected($option->id === $account)>{{ $option->username }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Open crontab</button>
        </form>
    @endif

    @if ($result !== null && !($result['ok'] ?? false))
        <p role="status" class="rounded-lg border border-slate-200 bg-white p-5">{{ $result['message'] ?? 'The server maintenance service is unavailable.' }}</p>
    @elseif ($result !== null)
        @if ($page === 'network-configuration')
            <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="font-semibold">Live interfaces</h2>
                <p class="text-sm text-slate-600">Refresh this page to read the operating system configuration again.</p>
                <ul class="divide-y divide-slate-200">
                    @foreach ($result['interfaces'] as $interface)
                        <li class="py-2"><strong>{{ $interface['name'] }}</strong> · {{ $interface['state'] }} · {{ implode(', ', $interface['addresses']) ?: 'No address' }}</li>
                    @endforeach
                </ul>
                <h2 class="font-semibold">Default routes</h2>
                <ul class="divide-y divide-slate-200">
                    @forelse ($result['routes'] as $route)
                        <li class="py-2">{{ $route['interface'] }} {{ $route['gateway'] }} @if($route['metric'] !== null) · Metric {{ $route['metric'] }} @endif</li>
                    @empty
                        <li>No default routes found.</li>
                    @endforelse
                </ul>
                <h2 class="font-semibold">Configured DNS resolvers</h2>
                <p>{{ implode(', ', $result['nameservers']) ?: 'No resolvers found.' }}</p>
            </section>
            <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="font-semibold">NetworkManager connection settings</h2>
                @if ($result['trial'] ?? null)
                    <p role="status">Trial active on {{ $result['trial']['device'] }}. About {{ $result['trial']['seconds'] }} seconds remained when this page loaded.</p>
                    <form method="post" action="{{ route('admin.network-configuration.store') }}" class="flex flex-wrap gap-3">
                        @csrf
                        <input type="hidden" name="trial_token" value="{{ $result['trial']['token'] }}">
                        <button name="operation" value="network-confirm" @disabled(!$result['trial']['ready'] || $result['trial']['seconds'] < 30) class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Confirm and save</button>
                        <button name="operation" value="network-rollback" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Roll back now</button>
                    </form>
                @elseif (!empty($result['profiles']))
                    <p class="text-sm text-slate-600">Test the new settings before confirming. NetworkManager rolls back after three minutes. Changing the address can interrupt panel access.</p>
                    <form method="post" action="{{ route('admin.network-configuration.store') }}" class="space-y-3">
                        @csrf
                        <label class="block text-sm">Active Ethernet profile
                            <select name="profile" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                                @foreach ($result['profiles'] as $profile)
                                    <option value="{{ $profile['uuid'] }}">{{ $profile['device'] }} ({{ $profile['uuid'] }})</option>
                                @endforeach
                            </select>
                        </label>
                        @foreach ([4, 6] as $version)
                            <fieldset class="space-y-2 rounded-lg border border-slate-200 p-3">
                                <legend class="px-2 text-sm font-semibold">IPv{{ $version }} DNS</legend>
                                <label class="block text-sm">Resolver mode
                                    <select name="dns_mode{{ $version }}" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                                        <option value="keep">Keep current settings</option>
                                        <option value="automatic">Use automatic DNS</option>
                                        <option value="override">Use these DNS addresses</option>
                                    </select>
                                </label>
                                <label class="block text-sm">DNS addresses, separated by spaces or commas
                                    <input name="dns{{ $version }}" maxlength="200" class="mt-1 block w-full rounded border border-slate-300 px-3 py-2">
                                </label>
                            </fieldset>
                        @endforeach
                        <fieldset class="space-y-2 rounded-lg border border-slate-200 p-3">
                            <legend class="px-2 text-sm font-semibold">Static IPv4 replacement</legend>
                            <p class="text-sm text-slate-600">For profiles with one existing static address. Leave both fields blank to keep the address and gateway. Enter an address and leave the gateway blank to clear it.</p>
                            <label class="block text-sm">IPv4 address and prefix
                                <input name="address4" maxlength="18" placeholder="192.0.2.10/24" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                            </label>
                            <label class="block text-sm">IPv4 gateway
                                <input name="gateway4" maxlength="15" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                            </label>
                        </fieldset>
                        <button name="operation" value="network-trial" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Start network trial</button>
                    </form>
                @else
                    <p class="text-sm text-slate-600">No editable active Ethernet profiles were found in NetworkManager.</p>
                @endif
            </section>
        @elseif (in_array($page, ['root-crontab', 'user-crontabs'], true))
            <form method="post" action="{{ route('admin.'.$page.'.store', $account ? ['account' => $account] : []) }}" class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                @csrf
                <input type="hidden" name="operation" value="save">
                <input type="hidden" name="revision" value="{{ $result['revision'] }}">
                @if ($account)
                    <input type="hidden" name="account" value="{{ $account }}">
                @endif
                @include('user-crontab-jobs', ['cronOwner' => $page === 'root-crontab' ? 'root' : $accounts->firstWhere('id', $account)?->username])
                <details data-cron-source open>
                    <summary class="cursor-pointer text-sm font-medium">Crontab source</summary>
                    <textarea aria-label="Current crontab" name="crontab" rows="7" maxlength="65536" spellcheck="false" class="mt-1 block w-full rounded border border-slate-300 p-3 font-mono text-sm">{{ $result['crontab'] }}</textarea>
                </details>
                <p class="text-sm text-slate-600">Saving replaces the current user crontab after Cronie validates its syntax. An empty crontab schedules no jobs.</p>
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save crontab</button>
            </form>
            <script src="{{ asset('asdesk-crontab.js') }}?v=3" defer></script>
        @elseif ($page === 'database-server')
            @include('database-server')
        @elseif ($page === 'dnf-packages')
            @include('dnf-package-manager')
        @elseif ($page === 'reboot-server')
            <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
                @if ($result['pending'])
                    <p role="status">A reboot is scheduled.</p>
                    <form method="post" action="{{ route('admin.reboot-server.store') }}">
                        @csrf
                        <button name="operation" value="cancel" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Cancel reboot</button>
                    </form>
                @else
                    <p class="text-sm text-slate-600">A reboot temporarily interrupts panel access and hosted services. ASDesk gives you one minute to cancel.</p>
                    <form method="post" action="{{ route('admin.reboot-server.store') }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <label class="text-sm">Type REBOOT to confirm
                            <input name="confirmation" required maxlength="16" autocomplete="off" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                        </label>
                        <button name="operation" value="schedule" class="rounded-lg border border-red-300 px-4 py-2 text-sm font-semibold text-red-700">Schedule reboot</button>
                    </form>
                @endif
            </section>
        @endif
    @endif
</div>
@if (($result['ok'] ?? false) && ($page === 'dnf-packages' || ($page === 'database-server' && request()->query('view') === 'engines')))
    <dialog data-dnf-dialog aria-labelledby="dnf-dialog-title" style="--asdig-dialog-max-width: 760px;" class="rounded-xl border border-slate-200 bg-white p-5 backdrop:bg-slate-900/40">
        <form method="dialog" class="space-y-4">
            <h2 id="dnf-dialog-title" class="text-lg font-semibold"></h2>
            <label data-dnf-confirm hidden class="block text-sm">
                <span></span>
                <input maxlength="16" autocomplete="off" class="mt-1 block rounded border border-slate-300 px-3 py-2">
            </label>
            <p data-dnf-status role="status" class="text-sm text-slate-600"></p>
            <progress data-dnf-progress hidden aria-label="DNF transaction progress" class="w-full"></progress>
            <pre data-dnf-live-output hidden tabindex="0" aria-label="Live DNF output" class="max-h-72 overflow-auto rounded bg-slate-50 p-3 text-xs"></pre>
            <div class="flex justify-end gap-2">
                <button type="button" data-dnf-close class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Close</button>
                <button data-dnf-run class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Continue</button>
            </div>
        </form>
    </dialog>
    <script src="{{ asset('asdesk-dnf-dialog.js') }}?v={{ substr(hash_file('sha256', public_path('asdesk-dnf-dialog.js')), 0, 12) }}" defer></script>
@endif
@endsection
