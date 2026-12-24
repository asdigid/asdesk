<div data-client-domains data-workspace="ssl" data-workspace-title="SSL" data-list-url="{{ route('client.domains.index', absolute:false) }}">
<div class="client-domain-heading">
    <div>
        <h1>SSL Certificates</h1>
        <p>Generate a certificate signing request and install a custom certificate for your website.</p>
    </div>
</div>
@include('client-domain-workspace-tabs')
<section>
<h2>Custom SSL</h2>
<p class="client-domain-note">Generate a CSR, obtain a signed certificate from your provider, then review and install it. Private keys stay on this server. Websites need an existing HTTPS configuration.</p>
@include('custom-ssl-form', [
    'customSslUrl' => route('client.custom-ssl.store', absolute: false),
    'customSslSites' => $sites->map(fn ($site) => [
        'target' => ($site->source === 'primary' ? 'account' : 'site').'-'.$site->id,
        'hostname' => $site->name,
    ]),
])
<script src="{{ asset('asdesk-client-custom-ssl.js') }}?v={{ hash_file('sha256', public_path('asdesk-client-custom-ssl.js')) }}" defer></script>
</section>
</div>
