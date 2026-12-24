@if($errors->any())
    <p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() }}</p>
@endif

@if($tab === 'configuration')
    @include('mail-configuration', ['configuration' => $configuration, 'checkedAt' => $checkedAt])
@elseif($tab === 'sender_ip')
    <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Outbound SMTP source addresses</h2>
        <p class="mt-2 text-sm text-slate-600">Choose the global Postfix source address for each enabled IP family. Blank uses automatic address selection. These settings apply server-wide. Check rDNS for the addresses you plan to use.</p>
        <p class="mt-3 text-sm">Current IPv4 · {{ ($configuration['postfix']['smtp_bind_address'] ?? null) === '' ? 'Automatic' : ($configuration['postfix']['smtp_bind_address'] ?? 'Unavailable') }}</p>
        <p class="mt-2 text-sm">Current IPv6 · {{ ($configuration['postfix']['smtp_bind_address6'] ?? null) === '' ? 'Automatic' : ($configuration['postfix']['smtp_bind_address6'] ?? 'Unavailable') }}</p>
        <a href="{{ route('admin.email.index', ['tab' => 'rdns'], absolute: false) }}" class="mt-3 inline-flex text-sm font-semibold text-blue-700">Open rDNS Checker</a>
    </section>
@endif

@if($tab === 'explorer')
    <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Mail Explorer</h2>
        <p class="mt-2 text-sm text-slate-600">Inspect up to 50 matching messages from one active managed mailbox. The report contains headers and sizes and expires after 15 minutes. ASDesk records the administrator and mailbox for each inspection.</p>
        <button type="button" data-mail-explorer-open @disabled(!$ready || $mailboxes->isEmpty()) class="mt-4 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Search Mailbox</button>
        <dialog id="mail-explorer-search" aria-labelledby="mail-explorer-search-title" style="max-width: 800px !important;" class="rounded-xl border border-slate-200 bg-white p-6">
            <h3 id="mail-explorer-search-title" class="text-lg font-semibold">Search Mailbox</h3>
            <form data-mail-explorer-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="action" value="mailbox_explore">
                <div class="grid gap-4 sm:grid-cols-3">
                    <label class="text-sm">Mailbox
                        <select name="resource_id" required autofocus class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                            <option value="">Choose mailbox</option>
                            @foreach($mailboxes as $mailbox)<option value="{{ $mailbox->id }}">{{ $mailbox->name }}</option>@endforeach
                        </select>
                    </label>
                    <label class="text-sm">Folder
                        <select name="search_folder" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option>INBOX</option><option>Sent</option></select>
                    </label>
                    <label class="text-sm">Lookback days<input name="search_days" type="number" required min="1" max="30" value="7" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    @foreach(['sender' => 'From contains', 'recipient' => 'To contains', 'subject' => 'Subject contains'] as $key => $label)
                        <label class="text-sm">{{ $label }}<input name="search_{{ $key }}" maxlength="120" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    @endforeach
                </div>
                <label class="block text-sm">Type INSPECT to authorize this search<input name="confirmation" required pattern="INSPECT" autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <p data-mail-explorer-error role="alert" hidden class="text-sm text-red-700"></p>
                <div class="flex justify-end gap-3">
                    <button type="button" data-mail-explorer-cancel class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
                    <button type="submit" disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Search Mailbox</button>
                </div>
            </form>
        </dialog>
        <p data-mail-explorer-status role="status" class="mt-3 text-sm text-slate-600"></p>
        <div data-mail-explorer-results></div>
    </section>
@elseif($tab === 'configuration' || ($ready && $revision))
    <details @if($tab === 'configuration') open @endif class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
        <summary class="cursor-pointer font-semibold">{{ $tab === 'configuration' ? 'Edit supported limits' : 'Change source addresses' }}</summary>
        @unless($ready && $revision)
            <p class="mt-3 text-sm text-slate-600">Select <strong>Check Server</strong> at the top of this page to unlock editing.</p>
        @endunless
        <form data-mail-settings-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
            @csrf
            <input type="hidden" name="action" value="{{ $tab === 'configuration' ? 'configuration_update' : 'sender_ip_update' }}">
            <input type="hidden" name="configuration_revision" value="{{ $revision }}">
            <fieldset @disabled(! $ready || ! $revision) class="space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    @if($tab === 'configuration')
                        <label class="text-sm">Message size limit (MiB)<input name="message_size_mb" data-mail-setting="Message size limit (MiB)" type="number" required min="1" max="100" value="{{ isset($configuration['postfix']['message_size_limit']) ? ceil((int) $configuration['postfix']['message_size_limit'] / 1048576) : '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="text-sm">IMAP connections per user and IP<input name="imap_connection_limit" data-mail-setting="IMAP connections per user and IP" type="number" required min="1" max="1000" value="{{ $configuration['dovecot']['mail_max_userip_connections'] ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="text-sm">Maximum Auto Forward recipients per mailbox<input name="forward_recipient_limit" data-mail-setting="Maximum Auto Forward recipients per mailbox" type="number" required min="1" max="20" value="{{ old('forward_recipient_limit', $configuration['dovecot']['sieve_max_redirects'] ?? 4) }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    @else
                        <label class="text-sm">Public IPv4<input name="smtp_ipv4" data-mail-setting="Public IPv4" maxlength="15" value="{{ $configuration['postfix']['smtp_bind_address'] ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="text-sm">Public IPv6<input name="smtp_ipv6" data-mail-setting="Public IPv6" maxlength="45" value="{{ $configuration['postfix']['smtp_bind_address6'] ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    @endif
                </div>
                <p class="text-sm text-slate-600">Review the values above. The worker saves recovery copies, validates the configuration, reloads the services, and restores the previous configuration if verification fails.</p>
                <label class="block text-sm">Type APPLY to confirm<input name="confirmation" required pattern="APPLY" autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <pre data-mail-settings-preview role="status" hidden class="whitespace-pre-wrap rounded-lg bg-blue-50 p-3 text-sm"></pre>
                <p data-mail-settings-error role="alert" hidden class="text-sm text-red-800"></p>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Review Changes</button>
            </fieldset>
        </form>
    </details>
@else
    <p class="mt-5 text-sm text-slate-500">Run Check Server to load a verified configuration before editing.</p>
@endif
