@php
    $settings = [
        'postfix' => ['Postfix', [
            'myhostname' => 'SMTP server hostname',
            'inet_protocols' => 'Network protocols',
            'message_size_limit' => 'Message size limit (bytes)',
            'smtpd_tls_security_level' => 'Inbound SMTP TLS policy',
            'smtp_tls_security_level' => 'Outbound SMTP TLS policy',
            'smtpd_tls_auth_only' => 'Require TLS for SMTP authentication',
        ]],
        'dovecot' => ['Dovecot', [
            'protocols' => 'Enabled protocols',
            'ssl' => 'TLS policy',
            'ssl_min_protocol' => 'Minimum TLS version',
            'disable_plaintext_auth' => 'Disable plaintext authentication without TLS',
            'mail_max_userip_connections' => 'Maximum connections per user and IP',
            'sieve_max_redirects' => 'Maximum Auto Forward recipients per mailbox',
        ]],
    ];
@endphp
<section aria-labelledby="mail-configuration-title">
    <h2 id="mail-configuration-title" class="text-xl font-semibold">Mail service configuration</h2>
    <p class="mt-2 text-sm text-slate-600">Review the effective global Postfix and Dovecot settings. Select Check Server to refresh the snapshot.</p>
    @if($configuration && $checkedAt)
        <p class="mt-2 text-xs text-slate-500">Checked {{ $checkedAt->utc()->format('Y-m-d H:i:s') }} UTC</p>
    @endif
    <div class="mt-5 grid gap-4 lg:grid-cols-2">
        @foreach($settings as $service => [$name, $labels])
            <section class="rounded-xl border border-slate-200 bg-white p-5">
                <h3 class="font-semibold">{{ $name }}</h3>
                @if(empty($configuration[$service]))
                    <p class="mt-3 text-sm text-slate-500">No configuration snapshot available.</p>
                @else
                    <dl class="mt-3 divide-y divide-slate-200 text-sm">
                        @foreach($labels as $key => $label)
                            <div class="flex flex-wrap justify-between gap-2 py-3">
                                <dt class="text-slate-600">{{ $label }}</dt>
                                <dd class="break-all font-mono">{{ array_key_exists($key, $configuration[$service]) ? ($configuration[$service][$key] === '' ? 'Unset' : $configuration[$service][$key]) : 'Unavailable' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </section>
        @endforeach
    </div>
</section>
