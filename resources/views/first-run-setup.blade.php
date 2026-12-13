@extends('admin-layout')
@section('title', 'Server Setup')
@section('content')
<dialog id="asdesk-first-run-dialog" open aria-labelledby="asdesk-first-run-title"
    data-dashboard-url="{{ route('admin.dashboard', absolute: false) }}"
    class="space-y-5 rounded-xl border border-slate-200 bg-white p-5 text-slate-800 shadow-xl">
    <header>
        <h1 id="asdesk-first-run-title" class="text-2xl font-semibold">Server Setup</h1>
        <p class="mt-1 text-sm text-slate-600">Prepare ASDesk to host your first domain.</p>
    </header>

    <p data-first-run-message role="status" hidden class="text-sm text-slate-600"></p>
    <div data-first-run-content class="space-y-5">
        <ol aria-label="Setup progress" class="grid gap-2 sm:grid-cols-4">
            @foreach ($steps as $label)
                <li @if ($step === $loop->iteration) aria-current="step" @endif
                    @class(['rounded-lg border px-3 py-2 text-sm', 'border-blue-200 bg-blue-50 font-semibold text-blue-700' => $step === $loop->iteration, 'border-slate-200 text-slate-600' => $step !== $loop->iteration])>
                    {{ $loop->iteration }}. {{ $label }}
                </li>
            @endforeach
        </ol>

        @if ($step === 2)
            <section data-asdesk-wizard-nameservers class="space-y-3">
                @if ($nameserverPair)
                    <h2 class="text-lg font-semibold">Saved nameservers</h2>
                    <ul class="space-y-2 text-sm">
                        @foreach ($nameserverPair as $nameserver)
                            <li><strong>{{ $nameserver['name'] }}</strong> · {{ $nameserver['ipv4'] }} @if (!empty($nameserver['ipv6'])) · {{ $nameserver['ipv6'] }} @endif</li>
                        @endforeach
                    </ul>
                    <details class="text-sm">
                        <summary class="cursor-pointer font-semibold text-blue-700">Edit nameserver defaults</summary>
                        <div class="mt-3">
                            @include('nameserver-defaults-form', ['workerReady' => $settingsWorkerReported, 'inWizard' => true])
                        </div>
                    </details>
                @else
                    @include('nameserver-defaults-form', ['workerReady' => $settingsWorkerReported, 'inWizard' => true])
                @endif
                <p data-asdig-check-message role="status" hidden class="text-sm text-slate-600"></p>
            </section>
        @endif

        @if ($step === 3 && gethostname() === 'jkt.asdesk.web.id')
            @include('managed-mail-setup-form')
        @endif

        @if ($step === 1)
            <section data-first-run-hostname class="space-y-3">
                @if ($settingsWorkerReported && $hostname)
                    <form data-first-run-save-hostname method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="action" value="hostname">
                        <input type="hidden" name="expected_hostname" value="{{ $hostname }}">
                        <label for="setup-hostname" class="block text-sm font-semibold">Server hostname</label>
                        <input id="setup-hostname" name="hostname" value="{{ $hostname }}" required maxlength="253" autocomplete="off"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2">
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="acknowledge" value="1" required>
                            <span>Apply this system hostname. Keep the current panel URL, mail identity, MX, and PTR.</span>
                        </label>
                        <button type="submit" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold">Save hostname</button>
                    </form>
                @else
                    <p class="text-sm text-slate-600">Server hostname: {{ $hostname ?: 'Unavailable' }}. Editing requires the server settings worker.</p>
                @endif
                <p data-asdig-check-message role="status" hidden class="text-sm text-slate-600"></p>
            </section>
        @endif

        @if ($step === 1)
            <form data-first-run-navigation method="post" action="{{ route('admin.first-run.update', absolute: false) }}" class="space-y-3">
                @csrf
                <input type="hidden" name="direction" value="save-certificate-email">
                <label for="setup-certificate-email" class="block text-sm font-semibold">TLS certificate contact email</label>
                <input id="setup-certificate-email" name="certificate_email" type="email" required maxlength="254"
                    value="{{ old('certificate_email', $mailSetupContact) }}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2">
                @error('certificate_email') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
                @if (session('mail_setup_operation'))
                    <p role="status" class="text-sm">Mail and webmail setup started. <a href="{{ route('admin.email.operations.show', session('mail_setup_operation')) }}">View progress</a>.</p>
                @endif
                @if (session('certificate_contact_saved')) <p role="status" class="text-sm">Certificate contact saved.</p> @endif
                <button type="submit" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold">Save certificate contact</button>
            </form>
        @endif

        <form data-first-run-navigation method="post" action="{{ route('admin.first-run.update', absolute: false) }}" class="space-y-5">
            @csrf
            @if ($step !== 2)<h2 class="text-lg font-semibold">{{ $steps[$step - 1] }}</h2>@endif

            @if ($step === 1)
                <dl class="grid gap-4 sm:grid-cols-2">
                    <div><dt class="text-sm text-slate-600">Administrator</dt><dd>{{ auth()->user()->name }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Administrator email</dt><dd>{{ auth()->user()->email }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Panel IPv4 address</dt><dd>{{ $ipv4 ?: 'Unavailable' }}</dd></div>
                </dl>
            @elseif ($step === 2)
                <label class="block text-sm" for="setup-domain">Primary domain (optional)</label>
                <input id="setup-domain" name="domain" maxlength="253" value="{{ old('domain', $domain) }}" placeholder="example.com"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2">
                @error('domain')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            @elseif ($step === 3)
                <dl class="space-y-4 text-sm">
                    <div>
                        <dt class="font-semibold">Local DNS</dt>
                        <dd>{{ $dnsCheckedAt ? ($dnsHealthy ? 'Latest BIND check passed' : 'Latest BIND check needs attention') : 'No BIND check recorded' }}</dd>
                        @if ($dnsCheckedAt)<dd class="text-slate-600">Checked {{ \Illuminate\Support\Carbon::parse($dnsCheckedAt, 'UTC')->utc()->format('d M Y H:i') }} UTC</dd>@endif
                    </div>
                    <div>
                        <dt class="font-semibold">Public delegation</dt>
                        @if ($publicReport)
                            <dd>{{ match ($publicReport['status']) {
                                'match' => 'Public NS records match the ASDesk defaults.',
                                'mismatch' => 'Public NS records differ from the ASDesk defaults.',
                                'no_defaults' => 'Public NS records found. Save ASDesk nameserver defaults to compare them.',
                                'empty' => 'No public NS records were returned.',
                                default => 'Public DNS lookup failed or timed out.',
                            } }}</dd>
                            @if (!empty($publicReport['nameservers']))
                                <dd>{{ implode(', ', $publicReport['nameservers']) }}</dd>
                            @endif
                            <dd class="text-slate-600">Checked {{ $publicReport['checked_at'] }}</dd>
                        @else
                            <dd>{{ $domain ? 'Run a DNS lookup for '.$domain.'.' : 'Enter your primary domain in the Nameservers step to check public DNS.' }}</dd>
                        @endif
                        @if ($domain)
                            <dd><button type="submit" name="direction" value="check-dns" class="mt-2 font-semibold text-blue-700 underline">Check Public DNS</button></dd>
                        @endif
                    </div>
                    <div>
                        <dt class="font-semibold">Account provisioning</dt>
                        <dd>{{ $accountWakeAvailable ? 'Account queue signal is available. Check the account worker in Server Operations.' : 'Account queue signal is unavailable. Verify that the hosting workers are installed before creating an account.' }}</dd>
                    </div>
                </dl>
                @include('first-run-provisioning-help')
                <div class="flex flex-wrap gap-4 text-sm font-semibold text-blue-700">
                    <a class="underline" href="{{ route('admin.dns.zones.configuration', absolute: false) }}">Check local DNS</a>
                    <a class="underline" href="{{ route('admin.dns.zones.nameservers', absolute: false) }}">Check nameservers</a>
                    <a class="underline" href="{{ route('admin.service-monitor.index', absolute: false) }}">Open Server Operations</a>
                </div>
            @else
                @if ($domain)<p class="text-sm">Primary domain <strong>{{ $domain }}</strong></p>@endif
                @include('first-run-provisioning-help')
                @error('provisioning')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="text-sm text-slate-600">The account form lets you choose a hosting package, DNS handling, and credentials before you provision the account.</p>
            @endif

            <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-4">
                @if ($step > 1)
                    <button type="submit" name="direction" value="back" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Back</button>
                @endif
                <button type="submit" name="direction" value="later" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Save and exit</button>
                @if ($step < count($steps))
                    <button type="submit" name="direction" value="next" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Continue</button>
                @else
                    <button type="submit" name="direction" value="finish" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Finish setup</button>
                    <button type="submit" name="direction" value="create" @disabled(! $accountWakeAvailable)
                        @unless ($accountWakeAvailable) aria-describedby="account-provisioning-help" @endunless
                        class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Create Hosting Account</button>
                @endif
            </div>
        </form>
    </div>
</dialog>
<script src="{{ asset('asdesk-first-run.js') }}?v=5" defer></script>
@endsection
