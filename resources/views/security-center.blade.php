@extends('admin-layout')
@section('title', $title)
@section('content')
    @include('security-tool-tabs')
<div class="space-y-5">
    <h1 class="text-2xl font-semibold">{{ $title }}</h1>

    @if (session('security_status'))
        <p role="status" class="text-sm text-green-700">{{ session('security_status') }}</p>
    @endif
    @foreach ($errors->all() as $message)
        <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
    @endforeach

    @if ($page === 'ssh-keys' && Route::has('admin.sftp-accounts.index'))
        <a href="{{ route('admin.sftp-accounts.index') }}" class="inline-block text-sm text-blue-700">Manage hosting SFTP keys</a>
    @endif
    @if ($page === 'ssh-keys')
        <form data-ssh-key-account-picker method="get" action="{{ route('admin.security.ssh-keys', absolute: false) }}" class="flex flex-wrap items-end gap-3">
            <label data-ssh-account-search-field hidden class="block text-sm">Search accounts
                <input type="search" data-ssh-account-search autocomplete="off" placeholder="Search by username"
                    aria-controls="ssh-key-account" class="mt-1 block rounded border border-slate-300 px-3 py-2">
            </label>
            <label class="block text-sm">Shell-enabled hosting account
                <select id="ssh-key-account" name="account" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                    <option value="">Choose an account</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}" @selected($selectedAccount === $account->id)>{{ $account->username }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Open account keys</button>
            <p data-ssh-account-search-status class="w-full text-sm text-slate-600" role="status" hidden></p>
        </form>
    @endif
    @if ($page === 'ssh-login-manager')
        <a href="{{ route('admin.security.access-rules') }}" class="inline-block text-sm text-blue-700">Manage source-based firewall allow rules</a>
    @endif
    @if ($page === 'ssl-certificates')
        <div class="flex flex-wrap gap-4 text-sm text-blue-700">
            <a href="{{ route('admin.server-settings.index') }}">Manage panel and mail certificates</a>
            <a href="{{ route('admin.hosting-accounts.index') }}">Manage hosting certificates</a>
        </div>
    @endif

    @if (!($result['ok'] ?? false))
        <p role="status" class="rounded-lg border border-slate-200 bg-white p-5">{{ $result['message'] ?? 'Security Center could not reach the server service.' }}</p>
    @else
        <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
            @if ($page === 'login-security')
                <p class="text-sm text-slate-600">Only active administrator accounts can sign in here. Sign-in attempts are limited per account and per source IP.</p>
                @if ($result['other_sessions'] !== null)
                    <p>Other saved sessions for your administrator account: {{ $result['other_sessions'] }}</p>
                    <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}">
                        @csrf
                        <button name="operation" value="revoke-sessions" @disabled(!$result['other_sessions']) class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Sign out other sessions</button>
                    </form>
                @else
                    <p class="text-sm text-slate-600">Other-session management requires database session storage.</p>
                @endif
            @elseif (in_array($page, ['firewall-rules', 'access-rules'], true) && ($result['backend'] ?? null) === 'csf')
                <h2 class="font-semibold">CSF firewall active</h2>
                <p class="text-sm text-slate-600">CSF manages this server's ports and IP access rules. Open CSF Firewall to manage inbound ports, allow or block an IP address, and edit the allow and deny lists.</p>
                <a href="{{ route('admin.security.csf-firewall') }}" class="inline-block text-sm text-blue-700">Manage CSF firewall rules</a>
            @elseif (in_array($page, ['firewall-rules', 'access-rules'], true))
                <h2 class="font-semibold">Try an allow rule</h2>
                <p class="text-sm text-slate-600">An unsaved rule expires after three minutes. Saving applies the rule now and after reboot. The inventory below includes existing rules from outside ASDesk.</p>
                <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="block text-sm">Active zone
                        <select name="zone" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                            @foreach ($result['zones'] as $zone)
                                <option>{{ $zone }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm">Port
                        <input name="port" type="number" min="1" max="65535" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                    </label>
                    <label class="block text-sm">Protocol
                        <select name="protocol" class="mt-1 block rounded border border-slate-300 px-3 py-2"><option>tcp</option><option>udp</option></select>
                    </label>
                    @if ($page === 'access-rules')
                        <label class="block text-sm">Source IP or CIDR
                            <input name="source" required maxlength="64" placeholder="192.0.2.20/32" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                        </label>
                    @endif
                    <button name="operation" value="firewall-trial" @disabled(!$result['zones']) class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Start trial</button>
                </form>
                @foreach ($result['rules'] as $rule)
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 py-3">
                        <p class="break-all text-sm">{{ $rule['zone'] }} · {{ $rule['rule'] }} · {{ $rule['saved'] ? 'Saved' : 'Trial' }}</p>
                        <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex gap-2">
                            @csrf
                            <input type="hidden" name="rule_id" value="{{ $rule['id'] }}">
                            @if (!$rule['saved'])
                                <button name="operation" value="firewall-save" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Save rule</button>
                            @endif
                            <button name="operation" value="firewall-remove" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Remove rule</button>
                        </form>
                    </div>
                @endforeach
            @elseif ($page === 'modsecurity')
                <p>{{ $result['integrated'] ? 'NGINX has ModSecurity enabled in its configuration.' : 'No active NGINX ModSecurity configuration was detected.' }}</p>
                <p>Rule engine: {{ $result['mode'] }}</p>
                @if ($result['editable'])
                    <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <label class="block text-sm">Rule engine mode
                            <select name="mode" class="mt-1 block rounded border border-slate-300 px-3 py-2">
                                @foreach (['DetectionOnly' => 'Detection only', 'On' => 'Enforce rules', 'Off' => 'Off'] as $mode => $label)
                                    <option value="{{ $mode }}" @selected(strcasecmp($result['mode'], $mode) === 0)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button name="operation" value="waf-mode" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Test configuration and apply</button>
                    </form>
                @endif
            @elseif ($page === 'ssh-configuration')
                <p class="text-sm text-slate-600">Change the authentication limits for the primary SSH service. ASDesk validates the resulting settings before reloading SSH.</p>
                <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="block text-sm">Maximum authentication attempts
                        <input type="number" name="tries" min="2" max="10" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                    </label>
                    <label class="block text-sm">Login grace time in seconds
                        <input type="number" name="grace" min="15" max="120" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                    </label>
                    <button name="operation" value="ssh-hardening" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Validate and apply</button>
                </form>
                <div class="space-y-4 border-t border-slate-200 pt-5">
                    <div>
                        <h2 class="font-semibold">SSH listening ports</h2>
                        <p class="mt-1 text-sm text-slate-600">Add a port while keeping the current listener active. ASDesk updates sshd and its SELinux port label. It does not change local firewall or VPS provider firewall rules.</p>
                        <p class="mt-1 text-sm text-slate-600">Open the new TCP port in <a href="{{ route('admin.security.firewall-rules') }}" class="font-medium text-blue-700">Firewall Manager</a> and your provider firewall, then test an SSH login in a separate terminal before removing the old port.</p>
                    </div>
                    <div class="flex flex-wrap gap-2" aria-label="Active SSH ports">
                        @forelse (($result['ports'] ?? []) as $activePort)
                            <span class="rounded-full bg-slate-100 px-3 py-1 text-sm font-medium text-slate-700">TCP {{ $activePort }}</span>
                        @empty
                            <span role="status" class="text-sm text-amber-700">Active SSH ports are unavailable.</span>
                        @endforelse
                    </div>
                    <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <label class="block text-sm">New SSH port
                            <input type="number" name="ssh_port" min="1024" max="65535" value="{{ old('ssh_port') }}" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                        </label>
                        <button name="operation" value="ssh-port-add" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Add listener</button>
                    </form>
                    @if (count($result['ports'] ?? []) > 1)
                        <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-end gap-3 border-t border-slate-100 pt-4">
                            @csrf
                            <label class="block text-sm">Listener to remove
                                <select name="remove_port" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                                    @foreach ($result['ports'] as $activePort)
                                        <option value="{{ $activePort }}" @selected((string) old('remove_port') === (string) $activePort)>TCP {{ $activePort }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="flex items-center gap-2 pb-2 text-sm text-slate-700">
                                <input type="checkbox" name="port_tested" value="1" @checked(old('port_tested')) required class="rounded border-slate-300 text-blue-600">
                                I tested a new SSH login from a separate terminal
                            </label>
                            <button name="operation" value="ssh-port-remove" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-medium text-red-700">Remove listener</button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="space-y-3 border-t border-slate-200 pt-5">
                        @csrf
                        <div>
                            <h2 class="font-semibold">Main sshd_config editor</h2>
                            <p class="mt-1 text-sm text-slate-600">Edit <code>/etc/ssh/sshd_config</code>. ASDesk validates the file, keeps the current listening ports, and reloads SSH. Managed settings in included files remain separate.</p>
                        </div>
                        <label class="block text-sm font-medium text-slate-700" for="sshd_config">SSH daemon configuration</label>
                        <textarea id="sshd_config" name="sshd_config" rows="18" maxlength="65536" spellcheck="false" required class="block w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('sshd_config', $result['sshd_config'] ?? '') }}</textarea>
                        <label class="flex items-start gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="ssh_config_recovery" value="1" @checked(old('ssh_config_recovery')) required class="mt-1 rounded border-slate-300 text-blue-600">
                            I have another active SSH session or access to the VPS provider console for recovery.
                        </label>
                        <button name="operation" value="ssh-config-save" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Validate and apply configuration</button>
                    </form>
                </div>
            @elseif ($page === 'ssh-keys' && $selectedAccount && isset($result['keys']))
                <h2 class="font-semibold">Managed account keys</h2>
                <p class="text-sm text-slate-600">Security Center displays keys added here. Existing entries in the account’s key file are preserved.</p>
                <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="account" value="{{ $selectedAccount }}">
                    <label class="block text-sm">Ed25519 public key
                        <input name="public_key" maxlength="1024" required autocomplete="off" spellcheck="false" class="mt-1 block w-full rounded border border-slate-300 px-3 py-2">
                    </label>
                    <button name="operation" value="key-add" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Add key</button>
                </form>
                @foreach ($result['keys'] as $key)
                    <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 py-3">
                        @csrf
                        <input type="hidden" name="account" value="{{ $selectedAccount }}">
                        <input type="hidden" name="key_id" value="{{ $key['id'] }}">
                        <span class="break-all text-sm">{{ $key['fingerprint'] }}</span>
                        <button name="operation" value="key-remove" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Revoke key</button>
                    </form>
                @endforeach
                <h2 class="font-semibold">Server host key fingerprints</h2>
            @elseif (isset($result['scanner']))
                <p class="text-sm text-slate-600">Scanner: {{ $result['scanner'] }} · {{ $result['available'] ? ($result['running'] ? 'Running' : 'Available') : 'Tool unavailable' }}@if($result['result']) · {{ $result['result'] }} @endif</p>
                @if (!empty($result['unavailable_reason']))
                    <p role="status">{{ $result['unavailable_reason'] }}</p>
                @endif
                @if (!empty($result['scan_scope']))
                    <p>{{ $result['scan_scope'] }}</p>
                @endif
                @if (($result['journal_available'] ?? true) === false)
                    <p role="status">Scan output could not be read from the journal.</p>
                @elseif (!empty($result['historical_output']) && !empty($result['output']))
                    <p>Historical journal output. The current scan result is unavailable.</p>
                @endif
                @if ($page === 'malware-scanner' && (string) ($result['exit'] ?? '') === '1')
                    <p role="status">ClamAV reported detections. Review the output.</p>
                @endif
                <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @if ($scoped && !$result['running'])
                        <label class="block text-sm">Hosting account
                            <select name="account" required class="mt-1 block rounded border border-slate-300 px-3 py-2">
                                <option value="">Choose an account</option>
                                @foreach ($accounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->username }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    @if ($result['running'])
                        <button name="operation" value="scan-cancel" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Cancel scan</button>
                    @else
                        <button name="operation" value="scan-start" @disabled(!$result['available'] || ($scoped && $accounts->isEmpty())) class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Start scan</button>
                    @endif
                    <a href="{{ route('admin.security.'.$page) }}" class="text-sm text-blue-700">Refresh results</a>
                </form>
            @elseif ($page === 'ssl-certificates')
                <form method="post" action="{{ route('admin.security.store', ['page' => $page]) }}">
                    @csrf
                    <button name="operation" value="ssl-renew" @disabled(in_array($result['renewal'], ['active', 'activating'], true)) class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Check managed service renewals</button>
                </form>
                @forelse ($result['certificates'] as $certificate)
                    <div class="border-t border-slate-200 py-3">
                        <h2 class="font-semibold">{{ $certificate['name'] }}</h2>
                        <pre class="overflow-auto text-xs">{{ $certificate['details'] }}</pre>
                    </div>
                @empty
                    <p class="text-sm text-slate-600">No ASDesk Let’s Encrypt lineages found.</p>
                @endforelse
            @elseif (in_array($page, ['shell-access', 'user-limits'], true))
                <ul class="asdig-row-dividers">
                    @forelse ($result['accounts'] as $account)
                        <li class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                            <span><strong>{{ $account['username'] }}</strong> · {{ $account['status'] }}
                                @if ($page === 'shell-access')
                                    · Shell {{ $account['ssh'] && $account['status'] !== 'suspended' ? 'enabled' : 'disabled' }}
                                @else
                                    · {{ $account['workers'] }} PHP workers · {{ $account['timeout'] }}s timeout · {{ $account['files'] }} open files
                                @endif
                            </span>
                            <a href="{{ route('admin.hosting-accounts.show', $account['id']) }}" class="text-blue-700">Manage account</a>
                        </li>
                    @empty
                        <li>No hosting accounts found.</li>
                    @endforelse
                </ul>
            @endif

            @if (!empty($result['output']))
                <pre class="overflow-auto rounded border border-slate-200 bg-slate-50 p-3 text-xs">{{ $result['output'] }}</pre>
            @endif
        </section>
    @endif
</div>
@endsection
