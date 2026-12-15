<div class="mb-8"><h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">Create Account</h1><p class="mt-2 text-sm text-slate-500">Configure the domain, account contact, and hosting preferences.</p></div>
<div class="max-w-5xl" data-create-account-form>
    @unless ($isResellerCreate)
    <p class="mb-4 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">Setting up your first account with ASDesk DNS? <a href="{{ route('admin.dns.zones.nameservers', absolute: false) }}" class="font-medium text-blue-700 underline">Set up and verify your nameservers</a> before continuing.</p>
    @endunless
    @php($selectedPackage = $packages->first(fn ($package) => (string) $package->id === (string) old('hosting_package_id')))
    <section class="rounded-2xl border border-slate-200 bg-white p-6 sm:p-8">
        @if (! $isResellerCreate && $errors->any())<div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><ul class="list-inside list-disc space-y-1">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <form method="POST" action="{{ route($isResellerCreate ? 'reseller.accounts.store' : 'admin.hosting-accounts.store', absolute: false) }}" class="space-y-6">
            @csrf
            <h2 class="text-base font-semibold">Account and domain</h2>
            <div class="grid gap-6 md:grid-cols-2">
<div><label for="primary_domain" class="mb-2 block text-sm font-medium text-slate-700">Primary domain</label><input id="primary_domain" name="primary_domain" type="text" required maxlength="253" autocomplete="off" value="{{ old('primary_domain', substr(request()->string('primary_domain')->toString(), 0, 253)) }}" class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-3 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"><p class="mt-2 text-xs leading-5 text-slate-500">For example: example.com. Enter international domains in ASCII / punycode form.</p></div>
<div><label for="username" class="mb-2 block text-sm font-medium text-slate-700">Linux username</label><input id="username" name="username" type="text" required maxlength="16" autocomplete="off" value="{{ old('username') }}" class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-3 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"><p class="mt-2 text-xs leading-5 text-slate-500">Suggested from the domain and editable. Use 3–16 characters: a letter first, then letters, numbers, or underscores.</p></div>
<div><label for="contact_name" class="mb-2 block text-sm font-medium text-slate-700">Contact name</label><input id="contact_name" name="contact_name" type="text" required maxlength="120" autocomplete="name" value="{{ old('contact_name') }}" class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-3 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"></div>
<div><label for="contact_email" class="mb-2 block text-sm font-medium text-slate-700">Contact email</label><input id="contact_email" name="contact_email" type="email" required maxlength="254" autocomplete="email" value="{{ old('contact_email') }}" class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-3 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"></div>
            </div>
            @include('account-password-fields', ['passwordId' => 'account-password', 'passwordRequired' => true])
            <div class="border-t border-slate-100 pt-6"><h2 class="text-base font-semibold">Hosting settings</h2></div>
            <div class="grid gap-6 md:grid-cols-2">
                @unless ($isResellerCreate)
                <div>
                    @isset($ipOptions)
                        @include('account-ip-choice')
                        @if ($ipOptions['available'] === [])
                            <p class="mt-2 text-sm text-slate-600">No dedicated IPs available. Refresh the inventory in IP Manager.</p>
                        @endif
                    @else
                        <label class="block text-sm font-medium text-slate-700">
                            Dedicated IPv4 reservation
                            <select name="dedicated_ip" disabled aria-describedby="dedicated-ip-unavailable" class="mt-2 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2.5">
                                <option>Shared hosting IP · no reservation</option>
                            </select>
                        </label>
                        <p id="dedicated-ip-unavailable" class="mt-2 text-sm text-slate-600">This installation uses the shared IP for new accounts.</p>
                    @endisset
                </div>
                @endunless
                @if (! $isResellerCreate || $reseller->allows('package'))
                    <div>
                        <label for="hosting_package_id" class="mb-2 block text-sm font-medium text-slate-700">Hosting package</label>
                        <select id="hosting_package_id" name="hosting_package_id" class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm">
                            <option value="">Server defaults — no package</option>
                            @foreach ($packages as $package)
                                <option value="{{ $package->id }}" data-scheduled-backup="{{ $package->backup_enabled ? '1' : '0' }}" @selected((string) old('hosting_package_id') === (string) $package->id)>{{ $package->name }} — {{ $package->php_max_children }} PHP workers / {{ $package->process_limit }} total processes configured</option>
                            @endforeach
                        </select>
                        @if ($isResellerCreate)
                            <p class="mt-2 text-xs text-slate-500">Choose a package approved for this reseller. <a class="underline" href="{{ route('reseller.accounts.packages', absolute: false) }}">View packages</a></p>
                        @else
                            <p class="mt-2 text-xs leading-5 text-slate-500">The hosting package supplies resource limits. Reseller permissions are configured under Resellers.</p>
                            <p class="mt-1 text-xs leading-5 text-slate-500">Manage in <a href="{{ route('admin.hosting-packages.index', absolute: false) }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">Packages</a> or <button type="button" data-account-choice-create="package" data-create-url="{{ route('admin.hosting-packages.create', absolute: false) }}" class="text-blue-600 hover:underline">add a hosting package</button>.</p>
                        @endif
                    </div>
                @endif
                @if ($isResellerCreate)
                    <div>
                        <input type="hidden" name="php_version" value="default">
                        <label for="reseller-default-php" class="mb-2 block text-sm font-medium text-slate-700">PHP version</label>
                        <input id="reseller-default-php" value="Website default (PHP {{ $websitePhpDefault }})" class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm" readonly>
                    </div>
                @else
                <div class="md:col-span-2"><label for="document_root" class="mb-2 block text-sm font-medium text-slate-700">Website path <span class="font-normal text-slate-400">(optional)</span></label><input id="document_root" name="document_root" type="text" maxlength="512" autocomplete="off" value="{{ old('document_root') }}" placeholder="/home/username/public_html" aria-describedby="document-root-hint" class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"><p id="document-root-hint" class="mt-2 text-xs leading-5 text-slate-500">Leave blank to use <span id="default-document-root" class="font-mono">/home/USERNAME/public_html</span>. Custom paths must be inside the account directory.</p></div>
                <div><label for="php_version" class="mb-2 block text-sm font-medium text-slate-700">PHP version</label><select id="php_version" name="php_version" required class="w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"><option value="default" @selected(old('php_version', 'default') === 'default')>Website default (PHP {{ $websitePhpDefault }})</option>@foreach ($websitePhpVersions as $version)<option value="{{ $version }}" @selected(old('php_version', 'default') === $version)>PHP {{ $version }}</option>@endforeach</select></div>
                <div><label for="reseller_id" class="block text-sm font-medium text-slate-700">Reseller / account owner</label><select id="reseller_id" name="reseller_id" class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:ring-blue-500"><option value="">Administrator — no reseller</option>@foreach($resellers as $reseller)<option value="{{ $reseller->id }}" @selected((string) old('reseller_id', $account->reseller_id ?? '') === (string) $reseller->id)>{{ $reseller->name }}{{ $reseller->is_active ? '' : ' (inactive — current assignment)' }}</option>@endforeach</select>@if(\App\PanelFeatureSettings::current()['resellers_enabled'])<p class="mt-2 text-xs leading-5 text-slate-500">Manage in <a class="text-blue-600 hover:underline" href="{{ route('admin.resellers.index', absolute: false) }}" target="_blank" rel="noopener">Resellers</a> or <button type="button" data-account-choice-create="reseller" data-create-url="{{ route('admin.resellers.create', absolute: false) }}" class="text-blue-600 hover:underline">add a reseller</button>.</p>@endif</div>
                @endif
            </div>
            <div class="grid gap-6 md:grid-cols-3">
                @unless ($isResellerCreate)
                <div class="rounded-xl border border-slate-200 p-4"><input type="hidden" name="ssh_enabled" value="{{ ($account->status ?? '') === 'suspended' && $account->ssh_enabled ? '1' : '0' }}"><label class="flex items-center gap-3 text-sm font-medium text-slate-700"><input type="checkbox" name="ssh_enabled" value="1" @checked(old('ssh_enabled', $account->ssh_enabled ?? false)) @disabled(($account->status ?? '') === 'suspended') class="rounded border-slate-300 text-blue-600">Enable SSH access</label><p class="mt-2 text-xs leading-5 text-slate-500">Allows SSH and SFTP with this account’s credentials.</p></div>
                @endunless
                <div class="rounded-xl border border-slate-200 p-4"><input type="hidden" name="ssl_requested" value="0"><label class="flex items-start gap-3"><input type="checkbox" name="ssl_requested" value="1" @checked((string) old('ssl_requested', '0') === '1') class="mt-1 h-4 w-4 accent-blue-600"><span><span class="block text-sm font-medium">Generate free SSL after provisioning</span><span class="mt-1 block text-xs leading-5 text-slate-500">Requires public DNS to point to this server. You can request SSL later.</span></span></label></div>
                @if ($isResellerCreate)
                    @if ($reseller->allows('backup'))
                        <div class="rounded-xl border border-slate-200 p-4">
                            <input type="hidden" name="backup_enabled" value="0">
                            <label class="flex items-start gap-3">
                                <input type="checkbox" data-reseller-backup name="backup_enabled" value="1" @checked(old('backup_enabled', $selectedPackage?->backup_enabled ?? true)) @disabled($selectedPackage && ! $selectedPackage->backup_enabled) class="mt-1 h-4 w-4 accent-blue-600">
                                <span class="block text-sm font-medium">Allow client backups</span>
                            </label>
                            <p class="mt-2 text-xs text-slate-500">Allow backups when the selected package permits them.</p>
                        </div>
                    @endif
                @else
                <div class="rounded-xl border border-slate-200 p-4">
                    <input type="hidden" name="scheduled_backup" value="0">
                    <label class="flex items-start gap-3">
                        <input type="checkbox" name="scheduled_backup" value="1" @checked(old('scheduled_backup', $selectedPackage?->backup_enabled ?? false)) class="mt-1 h-4 w-4 accent-blue-600">
                        <span class="block text-sm font-medium">Enable scheduled backups</span>
                    </label>
                    <p class="mt-2 text-xs leading-5 text-slate-500">Include this account in enabled schedules after provisioning. Manage membership in <a href="{{ route('admin.scheduled-backups.index', absolute: false) }}" class="text-blue-700 underline">Scheduled Backups</a>.</p>
                </div>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-4 border-t border-slate-100 pt-6"><button class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Create Account</button><a href="{{ route($isResellerCreate ? 'reseller.accounts.index' : 'admin.hosting-accounts.index', absolute: false) }}" class="text-sm font-medium text-slate-600 hover:text-blue-600">Cancel</a><p class="text-xs text-slate-500">After you submit, you can follow setup progress.</p></div>
        </form>
    </section>
</div>
<script src="{{ asset('asdesk-password-fields.js') }}?v=1" defer></script>

@push('scripts')
<script>
    (() => {
        const domain = document.getElementById('primary_domain');
        const username = document.getElementById('username');
        const path = document.getElementById('document_root');
        const hint = document.getElementById('default-document-root');
        if (!domain || !username) return;

        const reserved = new Set(['root', 'asdig', 'asdesk', 'nginx', 'apache', 'mysql', 'named', 'postfix', 'dovecot', 'vmail', 'mail', 'daemon', 'bin', 'sys', 'sync', 'shutdown', 'halt', 'nobody', 'dbus', 'polkitd', 'rpc', 'sshd', 'chrony', 'systemd', 'ftp', 'operator', 'ntp']);
        const suggestUsername = (value) => {
            const host = value.trim().toLowerCase().replace(/^www\./, '');
            let suggestion = host.split('.')[0].replace(/[^a-z0-9_]/g, '');
            if (!suggestion) return '';
            if (!/^[a-z]/.test(suggestion)) suggestion = 'u' + suggestion;
            if (suggestion.length < 3) suggestion += 'user';
            if (reserved.has(suggestion)) suggestion += 'user';
            return suggestion.slice(0, 16);
        };

        let manuallyEdited = username.value !== '' && username.value !== suggestUsername(domain.value);
        const updatePathHint = () => {
            if (!path || !hint) return;
            const value = username.value.trim().toLowerCase();
            const account = /^[a-z][a-z0-9_]{2,15}$/.test(value) ? value : 'USERNAME';
            const defaultPath = '/home/' + account + '/public_html';
            path.placeholder = defaultPath;
            hint.textContent = defaultPath;
        };
        const updateSuggestion = () => {
            if (!manuallyEdited) username.value = suggestUsername(domain.value);
            updatePathHint();
        };

        domain.addEventListener('input', updateSuggestion);
        username.addEventListener('input', () => {
            manuallyEdited = username.value !== '';
            updatePathHint();
        });
        updateSuggestion();
    })();
</script>

<script id="asdig-account-submit-feedback">
(() => {
    const form = document.querySelector('[data-create-account-form] form');
    if (!form) return;
    const packages = form.elements.hosting_package_id;
    const backups = form.querySelector('[data-reseller-backup]');
    if (packages && backups) {
        packages.addEventListener('change', () => {
            const allowed = packages.selectedOptions[0]?.dataset.scheduledBackup !== '0';
            if (!allowed && !backups.disabled) backups.dataset.previous = String(backups.checked);
            if (allowed && backups.disabled) backups.checked = backups.dataset.previous !== 'false';
            backups.disabled = !allowed;
        });
    }
    form.addEventListener('submit', (event) => {
        if (!form.checkValidity()) return;
        const button = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
        if (button) {
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.textContent = 'Submitting account…';
        }
    });
})();
</script>
@endpush
