<!doctype html>
@php($theme = request()->attributes->get('asdig_client_theme', 'light'))
<html lang="{{ app()->getLocale() }}" data-client-theme="{{ $theme }}">
<head>
@include('asdesk-color-tokens')
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reseller workspace · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
@include('customer-stat-styles')
</head>
<body class="bg-slate-50 text-slate-900" data-customer-role="reseller">
@include('customer-workspace-sidebar', ['workspaceRole' => 'reseller'])
<main id="customer-content" class="customer-content space-y-6 p-6">
    @include('customer-client-header')
    @if(session('status'))<p role="status" class="text-green-800">{{ session('status') }}</p>@endif
    @if($errors->any())<ul role="alert" class="text-red-800">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    @include('reseller-dashboard-cards')
    @include('reseller-dashboard-attention')
    <section id="assigned-accounts" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">{{ \App\AdminAppearance::text('Assigned accounts') }}</h2>
        <p class="mt-2 text-sm">{{ $accounts->total() }} assigned · {{ $remaining === null ? 'Unlimited slots' : $remaining.' slots remaining' }}</p>
        <div class="overflow-x-auto"><table class="mt-3 w-full text-left text-sm">
            <thead><tr><th class="p-2">Account</th><th class="p-2">Domain</th><th class="p-2">Status</th><th class="p-2">Disk (MiB)</th><th class="p-2">Monthly bandwidth (GiB)</th><th class="p-2">Actions</th></tr></thead>
            <tbody class="divide-y">
            @forelse($accounts as $account)
                <tr>
                    <td class="p-2">{{ $account->username }}</td><td class="p-2">{{ $account->primary_domain }}</td><td class="p-2">{{ $account->statusLabel() }}</td>
                    <td class="p-2">{{ $usageReport['disk']['samples']->has($account->id) ? number_format($usageReport['disk']['samples'][$account->id] / 1048576, 2) : 'Unavailable' }}</td>
                    <td class="p-2">{{ $usageReport['bandwidth']['samples']->has($account->id) ? number_format($usageReport['bandwidth']['samples'][$account->id] / 1073741824, 2) : 'Unavailable' }}</td>
                    <td class="space-y-2 p-2">
                        @if ($reseller->allows('dns_view') || $reseller->allows('dns_edit'))
                            <a class="mr-2 underline" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => 'dns']) }}">DNS Zones</a>
                        @endif
                        @if ($reseller->allows('ssl'))
                            <a class="mr-2 underline" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => 'ssl']) }}">SSL / TLS</a>
                        @endif
                        @if ($reseller->allows('backup') && $account->clientBackupEnabled() && in_array($account->status, ['active', 'ssl_pending'], true))
                            <form method="POST" action="{{ route('reseller.hosting.backup.store', $account) }}">@csrf<button>Run backup</button></form>
                        @endif
                        @if($reseller->allows('suspend') && in_array($account->status, ['active', 'ssl_pending', 'suspended'], true))
                            <form method="post" action="{{ route('reseller.accounts.operate', $account->id) }}">
                                @csrf<button class="text-blue-700 underline" name="action" value="{{ $account->status === 'suspended' ? 'resume' : 'suspend' }}">{{ $account->status === 'suspended' ? 'Reactivate' : 'Suspend' }}</button>
                            </form>
                        @endif
                        @if($reseller->allows('package') && $packages->isNotEmpty() && in_array($account->status, ['active', 'ssl_pending'], true))
                            <form method="post" action="{{ route('reseller.accounts.operate', $account->id) }}" class="flex flex-wrap items-center gap-2">
                                @csrf
                                <label>Package <select name="hosting_package_id" required class="rounded border p-1">
                                    <option value="">Choose package</option>
                                    @foreach($packages as $package)<option value="{{ $package->id }}">{{ $package->name }}</option>@endforeach
                                </select></label>
                                <button class="text-blue-700 underline" name="action" value="package">Assign</button>
                            </form>
                        @endif
                        @if($reseller->allows('credentials') && in_array($account->status, ['active', 'ssl_pending'], true))
                            <details><summary class="cursor-pointer text-blue-700">Reset hosting password</summary>
                                <form method="post" action="{{ route('reseller.accounts.operate', $account->id) }}" class="grid gap-2 py-2">
                                    @csrf
                                    <label>New password <input name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required class="rounded border p-1"></label>
                                    <label>Confirm password <input name="password_confirmation" type="password" autocomplete="new-password" required class="rounded border p-1"></label>
                                    <button class="text-left text-blue-700 underline" name="action" value="credentials">Queue password reset</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty<tr><td colspan="6" class="p-2">No assigned accounts.</td></tr>@endforelse
            </tbody>
        </table></div>
        <div class="mt-3">{{ $accounts->links() }}</div>
    </section>
        <section id="create-account" class="rounded-xl border bg-white p-5">
            <h2 class="font-semibold">{{ \App\AdminAppearance::text('Create hosting account') }}</h2>
            @if (! $reseller->allows('create'))
                <p>Ask Admin to enable hosting account creation for this reseller.</p>
            @elseif ($remaining === 0)
                <p>All account slots are in use.</p>
            @else
            <form method="post" action="{{ route('reseller.accounts.store') }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                @csrf
                @foreach(['contact_name' => 'Contact name', 'contact_email' => 'Contact email', 'username' => 'Username', 'primary_domain' => 'Primary domain'] as $name => $label)
                    <label>{{ $label }}<input class="block w-full rounded border p-2" name="{{ $name }}" value="{{ old($name) }}" required></label>
                @endforeach
                <label>Password<input class="block w-full rounded border p-2" name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required></label>
                <label>Confirm password<input class="block w-full rounded border p-2" name="password_confirmation" type="password" autocomplete="new-password" required></label>
                <input type="hidden" name="php_version" value="default">
                <p class="text-sm">Website default PHP {{ $phpDefault }}</p>
                @if($reseller->allows('package'))
                    <label>Hosting package<select class="block w-full rounded border p-2" name="hosting_package_id"><option value="" data-backup-enabled="1">Server defaults</option>
                        @foreach($packages as $package)<option value="{{ $package->id }}" data-backup-enabled="{{ $package->backup_enabled ? 1 : 0 }}" @selected((string) old('hosting_package_id') === (string) $package->id)>{{ $package->name }}</option>@endforeach
                    </select></label>
                @endif
                @if($reseller->allows('backup'))
                <input type="hidden" name="backup_enabled" value="0"><label><input type="checkbox" name="backup_enabled" value="1" data-reseller-backup> Allow client backups</label>
                <script>(()=>{const checkbox=document.querySelector('[data-reseller-backup]');if(!checkbox)return;const form=checkbox.form,packages=form.querySelector('[name="hosting_package_id"]');function sync(){const allowed=!packages||packages.selectedOptions[0]?.dataset.backupEnabled==='1';checkbox.disabled=!allowed;checkbox.checked=allowed;}packages?.addEventListener('change',sync);sync();})();</script>
                @endif
                <label><input type="checkbox" name="ssl_requested" value="1" @checked(old('ssl_requested'))> Request SSL</label>
                <div><button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Queue provisioning</button></div>
            </form>
            @endif
        </section>
    <section id="approved-packages">
        <h2>{{ \App\AdminAppearance::text('Packages') }}</h2>
        @forelse ($packages as $package)
            <p class="mb-2"><strong>{{ $package->name }}</strong> · Disk {{ $package->disk_space_mb ? $package->disk_space_mb.' MiB' : 'Unlimited' }} · Bandwidth {{ $package->bandwidth_gb ? $package->bandwidth_gb.' GiB' : 'Unlimited' }}</p>
        @empty
            <p>No hosting packages have been approved.</p>
        @endforelse
    </section>
    <section id="nameservers">
        <h2>{{ \App\AdminAppearance::text('Nameservers') }}</h2>
        <p class="mb-3">Defaults for new accounts. Register glue records at your registrar if the nameserver is inside the domain it serves.</p>
        @if ($reseller->allows('nameservers'))
            <form method="POST" action="{{ route('reseller.nameservers.save') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <label>Primary <input class="block" name="ns1" maxlength="253" value="{{ old('ns1', $reseller->nameservers[0] ?? '') }}"></label>
                <label>Secondary <input class="block" name="ns2" maxlength="253" value="{{ old('ns2', $reseller->nameservers[1] ?? '') }}"></label>
                <button>Save nameservers</button>
            </form>
        @else
            <p>{{ $reseller->nameservers ? implode(' · ', $reseller->nameservers) : 'Server defaults' }}</p>
        @endif
    </section>
    <section id="ip-assignment">
        <h2>{{ \App\AdminAppearance::text('IP Assignment') }}</h2>
        <p>Shared provisioning IP · {{ $reseller->shared_ip ?? $sharedIp ?? 'Unavailable' }}</p>
        @if (! $reseller->allows('dedicated_ip'))
            <p class="mt-2">Ask Admin to grant permission to assign dedicated IPs.</p>
        @else
            <p class="mt-2">Dedicated IPv4 applies to the account’s primary website. Use the shared IP before adding more websites or transferring the account. For external DNS, set the primary domain’s A record to the selected address after the operation succeeds.</p>
            @php($availableIps = $dedicatedIps->whereNull('hosting_account_id')->whereNull('reserved_by_operation'))
            <p>{{ $availableIps->count() }} available · {{ $dedicatedIps->whereNotNull('reserved_by_operation')->count() }} pending</p>
            @if ($dedicatedIps->isEmpty())
                <p>No dedicated IPv4 addresses have been allocated to this reseller.</p>
            @else
                <ul class="space-y-3">
                    @forelse ($accounts as $account)
                        @php($current = $dedicatedIps->firstWhere('hosting_account_id', $account->id))
                        <li>
                            <strong>{{ $account->username }}</strong> · {{ $account->primary_domain }} · {{ $current?->address ?? 'Shared' }}
                            @if (in_array($account->status, ['active', 'ssl_pending', 'suspended'], true) && ($current || $availableIps->isNotEmpty()))
                                <form method="post" action="{{ route('reseller.hosting.ip.assign', $account) }}" class="mt-1 flex flex-wrap items-center gap-2">
                                    @csrf
                                    <label for="hosting-ip-{{ $account->id }}" class="sr-only">IPv4 address for {{ $account->username }}</label>
                                    <select id="hosting-ip-{{ $account->id }}" name="ip" class="rounded border p-2">
                                        <option value="">Shared IP</option>
                                        @foreach ($availableIps as $address)<option value="{{ $address->id }}">{{ $address->address }}</option>@endforeach
                                    </select>
                                    <button class="rounded border px-3 py-2">Queue IP change</button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li>No assigned accounts.</li>
                    @endforelse
                </ul>
                <div>{{ $accounts->fragment('ip-assignment')->links() }}</div>
            @endif
        @endif
    </section>
    @foreach (['dns' => 'DNS', 'ssl' => 'SSL'] as $tab => $label)
        <section id="{{ $tab }}">
            <h2>{{ $label }}</h2>
            @if (! ($tab === 'dns' ? $reseller->allows('dns_view') || $reseller->allows('dns_edit') : $reseller->allows('ssl')))
                <p>Ask Admin to enable {{ $label }} access for this reseller.</p>
            @elseif ($accounts->isEmpty())
                <p>No assigned accounts.</p>
            @else
                <ul class="space-y-2">
                    @foreach ($accounts as $account)
                        <li><a class="underline" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => $tab], absolute: false) }}">{{ $account->username }} · {{ $account->primary_domain }}</a></li>
                    @endforeach
                </ul>
                <div>{{ $accounts->fragment($tab)->links() }}</div>
            @endif
        </section>
    @endforeach
    <section id="backups">
        <h2>{{ \App\AdminAppearance::text('Backups & Restore') }}</h2>
        @if ($backups === null)
            <p>Ask Admin to enable backups for this reseller.</p>
        @else
            <p class="mb-3">Run a backup from the account list and review its progress here. Contact Admin to request a restore.</p>
            @forelse ($backups as $backup)
                <p>{{ $backup->account_username }} · {{ ucfirst($backup->status) }} · {{ $backup->created_at }} UTC</p>
            @empty
                <p>No backups found.</p>
            @endforelse
            {{ $backups->fragment('backups')->links() }}
        @endif
    </section>
    @unless ($reseller->allows('support'))
        <section id="support">
            <h2>{{ \App\AdminAppearance::text('Support') }}</h2>
            <p>Ask Admin to enable access to customer support tickets.</p>
        </section>
    @endunless
    <section id="operations" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">{{ \App\AdminAppearance::text('My account operations') }}</h2>
        @if ($showFailedOperations)
            <p class="mt-2 text-sm">Failed operations from the last 7 days · <a class="underline" href="{{ route('reseller.dashboard', absolute: false) }}#operations">Show all operations</a></p>
        @endif
        <div class="overflow-x-auto"><table class="mt-3 w-full text-left text-sm">
            <thead><tr><th class="p-2">Account</th><th class="p-2">Action</th><th class="p-2">Status</th><th class="p-2">Requested (UTC)</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($operations as $operation)
                    <tr><td class="p-2">{{ $operation->account_username }}</td><td class="p-2">{{ $operation->actionLabel() }}</td><td class="p-2">{{ ucfirst($operation->status) }} @if ($operation->action === 'dedicated_ip' && $operation->message)<p>{{ $operation->message }}</p>@endif</td><td class="p-2">{{ $operation->created_at->utc()->format('Y-m-d H:i') }}</td></tr>
                @empty
                    <tr><td colspan="4" class="p-2">No operations requested.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        {{ $operations->links() }}
    </section>
    <section id="profile" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">{{ \App\AdminAppearance::text('Account Settings') }}</h2>
        <p class="mb-3 text-sm">Panel sign-in email · {{ request()->user()->email }}</p>
        <h3 class="font-semibold">{{ \App\AdminAppearance::text('Change panel password') }}</h3>
        <form method="post" action="{{ route('reseller.password.update') }}" class="mt-3 grid gap-3 sm:grid-cols-2">
            @csrf
            <label>Current password<input type="password" name="current_password" autocomplete="current-password" required class="block w-full rounded border p-2"></label>
            <label>New password<input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required class="block w-full rounded border p-2"></label>
            <label>Confirm new password<input type="password" name="password_confirmation" autocomplete="new-password" required class="block w-full rounded border p-2"></label>
            <div class="self-end"><button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Update password</button></div>
        </form>
    </section>
</main>
@include('customer-workspace-script')
</body>
</html>
