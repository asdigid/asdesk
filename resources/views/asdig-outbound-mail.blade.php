@php
    $field = 'mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2';
    $transport = old('transport', $outboundMail?->transport ?? 'sendmail');
    $savedRelay = $outboundMail?->transport === 'smtp';
@endphp

<style>
    [data-outbound-mail-form]:has(select[name="transport"] option[value="sendmail"]:checked) [data-smtp-relay] {
        display: none;
    }
</style>

<div class="space-y-4 text-sm">
    @if (session('outbound_mail_status'))
        <p role="status" class="rounded-lg bg-green-50 p-4 text-green-800">{{ session('outbound_mail_status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="space-y-1 rounded-lg bg-red-50 p-4 text-red-800">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    @unless ($outboundMail)
        <p class="text-slate-600">The panel uses its environment settings until you save a transport here.</p>
    @endunless

    <form method="post" data-outbound-mail-form action="{{ route('admin.asdig-settings.outbound-mail.save', absolute: false) }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
        @csrf
        <div class="grid gap-4 md:grid-cols-3">
            <label class="block">Transport
                <select name="transport" class="{{ $field }}">
                    <option value="sendmail" @selected($transport === 'sendmail')>Local Postfix (sendmail)</option>
                    <option value="smtp" @selected($transport === 'smtp')>SMTP relay</option>
                </select>
            </label>
            <label class="block">Sender address
                <input type="email" name="from_address" class="{{ $field }}" required maxlength="254" value="{{ old('from_address', $outboundMail?->from_address ?? $administratorContact?->administrator_email) }}">
            </label>
            <label class="block">Sender name
                <input name="from_name" class="{{ $field }}" required maxlength="120" value="{{ old('from_name', $outboundMail?->from_name ?? 'ASDesk') }}">
            </label>
        </div>
        <fieldset data-smtp-relay class="rounded-lg border border-slate-200 p-4">
            <legend class="px-1 font-medium">SMTP relay settings</legend>
            <p class="text-slate-600">Use the server and mailbox login supplied by your SMTP provider. Suggested values are for this server.</p>
            <div class="mt-4 grid gap-4 md:grid-cols-3">
                <label class="block">SMTP host
                    <input name="host" class="{{ $field }}" maxlength="253" value="{{ old('host', $savedRelay ? $outboundMail->host : $smtpHostname) }}">
                </label>
                <label class="block">SMTP port
                    <input type="number" name="port" class="{{ $field }}" min="1" max="65535" value="{{ old('port', $outboundMail?->port ?? 587) }}">
                </label>
                <label class="block">Encryption
                    <select name="scheme" class="{{ $field }}">
                        <option value="smtp" @selected(old('scheme', $outboundMail?->scheme) !== 'smtps')>STARTTLS</option>
                        <option value="smtps" @selected(old('scheme', $outboundMail?->scheme) === 'smtps')>Implicit TLS</option>
                    </select>
                </label>
                <label class="block">SMTP username
                    <input name="username" class="{{ $field }}" maxlength="254" autocomplete="off" value="{{ old('username', $savedRelay ? $outboundMail->username : $smtpUsername) }}">
                    <span class="mt-1 block text-xs text-slate-600">For local SMTP, use the full email address of an active mailbox.</span>
                </label>
                <label class="block">SMTP password
                    <input type="password" name="password" class="{{ $field }}" maxlength="1024" autocomplete="new-password">
                    @if ($outboundMail?->password)
                        <span class="mt-1 block text-xs text-slate-600">Leave blank to keep the saved password for the same relay and username.</span>
                    @endif
                </label>
            </div>
        </fieldset>
        <button class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Save settings</button>
    </form>

    <form method="post" action="{{ route('admin.asdig-settings.outbound-mail.test', absolute: false) }}" class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
        @csrf
        <h2 class="font-semibold">Send a test email</h2>
        <p class="text-slate-600">Send one message using the active transport to an inbox you control.</p>
        <div class="flex flex-wrap items-end gap-3">
            <label class="block w-full sm:w-80">Recipient
                <input type="email" name="recipient" class="{{ $field }}" required maxlength="254" value="{{ old('recipient') }}">
            </label>
            <button class="rounded-lg border border-slate-300 px-4 py-2">Send test email</button>
        </div>
    </form>
</div>

<section class="mt-6 space-y-3 rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="support-email-heading">
    <h2 id="support-email-heading" class="font-semibold">Hosting account support</h2>
    <p class="text-sm text-slate-600">Receive an email when a client opens or replies to a ticket. Leave the field blank to turn off inbox notifications.</p>
    @if (session('support_email_status'))
        <p role="status" class="text-sm text-green-800">{{ session('support_email_status') }}</p>
    @endif
    <form method="POST" action="{{ route('admin.asdig-settings.support-email.update', absolute: false) }}" class="space-y-3">
        @csrf
        <label for="support-email" class="text-sm font-medium">Support email</label>
        <input id="support-email" name="support_email" type="email" maxlength="254"
            class="{{ $field }}" value="{{ old('support_email', $supportEmail) }}">
        @error('support_email', 'supportEmail')
            <p role="alert" class="text-sm text-red-800">{{ $message }}</p>
        @enderror
        <button type="submit" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Save support email</button>
    </form>
</section>
