<form data-custom-ssl action="{{ $customSslUrl }}">@csrf
<div class="client-domain-form-grid">
<label>Website<select name="target" required>@foreach($customSslSites as $site)<option value="{{ $site['target'] }}">{{ $site['hostname'] }}</option>@endforeach</select></label>
<label>Certificate type<select name="kind"><option value="csr">CSR for a certificate provider</option><option value="self-signed">Self-signed · 30 days</option></select></label>
</div>
<button type="button" data-ssl-action="ssl_generate">Generate</button>
<label>Certificate / intermediate chain (PEM)<textarea name="certificate" rows="7" maxlength="24576" placeholder="-----BEGIN CERTIFICATE-----" style="width:100%"></textarea></label>
<p>Paste the signed certificate and intermediate chain for this CSR. Self-signed certificates show a browser warning.</p>
<button type="button" data-ssl-action="ssl_preview" disabled>Review certificate</button>
<progress hidden class="w-full" aria-label="Certificate operation progress" data-custom-ssl-progress></progress>
<div role="status" aria-live="polite" data-ssl-status></div>
<label data-ssl-review hidden><input type="checkbox" name="acknowledge"> Replace this website’s certificate with the reviewed certificate.</label>
<button type="button" data-ssl-action="ssl_install" disabled>Install certificate</button>
<label>Generated CSR / public certificate<textarea data-ssl-pem readonly rows="8" style="width:100%"></textarea></label>
</form>
