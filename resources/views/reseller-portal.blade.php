<!doctype html>
<html lang="en">
<head>
@include('asdesk-color-tokens')
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reseller workspace · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
</head>
<body class="bg-slate-50 text-slate-900" data-customer-role="reseller">
@include('customer-workspace-sidebar', ['workspaceRole' => 'reseller'])
<main id="customer-content" class="customer-content space-y-6 p-6">
    <header class="customer-header" data-original-class="flex items-center justify-between gap-4">
        <div><h1 class="text-2xl font-semibold">{{ $reseller->name }}</h1><p class="text-sm text-slate-600">Reseller workspace</p></div>
        <div class="flex flex-wrap items-center gap-3">
            <details class="rounded-lg border bg-white px-4 py-2">
                <summary class="cursor-pointer font-medium">Choose workspace login</summary>
                <nav aria-label="Workspace logins" class="mt-2 space-y-2 text-sm">
                    <p aria-current="page">Reseller workspace · {{ request()->user()->email }}</p>
                    <a class="block text-blue-700 underline" href="{{ route($canOpenClient ? 'client.dashboard' : 'client.login') }}">
                        {{ $canOpenClient ? 'Open Client workspace' : 'Sign in to Client' }}
                    </a>
                </nav>
            </details>
            <form method="post" action="{{ route('reseller.logout') }}">
                @csrf
                <button class="rounded-lg border px-4 py-2">Sign out</button>
            </form>
        </div>
    </header>
    @if(session('status'))<p role="status" class="text-green-800">{{ session('status') }}</p>@endif
    @if($errors->any())<ul role="alert" class="text-red-800">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div id="usage">@include('reseller-usage-report')</div>
    <section id="assigned-accounts" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">Assigned accounts</h2>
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
    @if($reseller->allows('create') && $remaining !== 0)
        <section id="create-account" class="rounded-xl border bg-white p-5">
            <h2 class="font-semibold">Create hosting account</h2>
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
        </section>
    @endif
    <section id="operations" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">My account operations</h2>
        <div class="overflow-x-auto"><table class="mt-3 w-full text-left text-sm">
            <thead><tr><th class="p-2">Account</th><th class="p-2">Action</th><th class="p-2">Status</th><th class="p-2">Requested (UTC)</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($operations as $operation)
                    <tr><td class="p-2">{{ $operation->account_username }}</td><td class="p-2">{{ $operation->actionLabel() }}</td><td class="p-2">{{ ucfirst($operation->status) }}</td><td class="p-2">{{ $operation->created_at->utc()->format('Y-m-d H:i') }}</td></tr>
                @empty
                    <tr><td colspan="4" class="p-2">No operations requested.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        {{ $operations->links() }}
    </section>
    <section id="profile" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">Change panel password</h2>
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
