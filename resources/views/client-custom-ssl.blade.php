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
<form data-custom-ssl action="{{ route('client.custom-ssl.store',absolute:false) }}">@csrf
<div class="client-domain-form-grid">
<label>Website<select name="target" required>@foreach($sites as $site)<option value="{{ $site->source === 'primary' ? 'account' : 'site' }}-{{ $site->id }}">{{ $site->name }}</option>@endforeach</select></label>
<label>Certificate type<select name="kind"><option value="csr">CSR for a certificate provider</option><option value="self-signed">Self-signed · 30 days</option></select></label>
</div>
<button type="button" data-ssl-action="ssl_generate">Generate</button>
<label>Certificate / intermediate chain (PEM)<textarea name="certificate" rows="7" maxlength="24576" placeholder="-----BEGIN CERTIFICATE-----" style="width:100%"></textarea></label>
<p>Paste the signed certificate and intermediate chain for this CSR. Self-signed certificates show a browser warning.</p>
<button type="button" data-ssl-action="ssl_preview" disabled>Review certificate</button>
<div role="status" aria-live="polite" data-ssl-status></div>
<label data-ssl-review hidden><input type="checkbox" name="acknowledge"> Replace this website’s certificate with the reviewed certificate.</label>
<button type="button" data-ssl-action="ssl_install" disabled>Install certificate</button>
<label>Generated CSR / public certificate<textarea data-ssl-pem readonly rows="8" style="width:100%"></textarea></label>
</form>
<script src="{{ asset('asdesk-client-custom-ssl.js') }}?v={{ hash_file('sha256', public_path('asdesk-client-custom-ssl.js')) }}" defer></script>
</section>
</div>
