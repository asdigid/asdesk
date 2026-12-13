@php
    $redirectSites = $redirectSites ?? \App\Models\HostingDomain::query()
        ->whereIn('hosting_account_id', $accounts->pluck('id'))
        ->whereIn('kind', ['addon', 'subdomain'])
        ->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
        ->orderBy('name')->get(['id', 'hosting_account_id', 'name']);
@endphp
<div data-client-domains data-workspace="domains" data-workspace-title="Domains" data-list-url="{{ route('client.domains.index', absolute:false) }}">
<div class="client-domain-heading"><div><h1>Domains</h1><p>Manage websites, subdomains and redirects for your hosting accounts.</p></div></div>
@include('client-domain-workspace-tabs')
<section data-client-redirects>
<h2 class="text-lg font-semibold">Domain Redirects</h2>
<p class="client-domain-note">Redirect an exact local path to another path on the same website. Up to eight rules per website.</p>
<div class="client-redirect-picker"><label>Website<select data-redirect-website><option value="">Select a website</option>
@foreach($accounts as $account)
@if(in_array($account->status, ['active','ssl_pending'], true))
<option value="primary-{{ $account->id }}" data-kind="primary" data-operation-url="{{ route('client.domains.operate', $account->id, absolute:false) }}">{{ $account->primary_domain }} — {{ $account->username }} (Primary)</option>
@foreach($redirectSites->where('hosting_account_id', $account->id) as $redirectSite)
<option value="site-{{ $redirectSite->id }}" data-kind="site" data-operation-url="{{ route('client.domains.operate', $redirectSite->id, absolute:false) }}">{{ $redirectSite->name }} — {{ $account->username }}</option>
@endforeach
@endif
@endforeach
</select></label></div>
<p data-redirect-status role="status" aria-live="polite" class="client-domain-note">Select a website to load its current rules.</p>
<template data-redirect-progress-template>
    <p data-redirect-progress-status role="status" aria-live="polite">Submitting redirects…</p>
    <progress data-redirect-progress max="5" aria-label="Redirect save progress"></progress>
</template>
<button type="button" data-redirect-retry hidden>Retry loading</button>
<form data-client-redirect-form><fieldset data-redirect-fields disabled>
<div data-redirect-rows></div>
<div class="client-redirect-actions"><button type="button" data-redirect-add>Add redirect</button><button type="button" data-redirect-reset>Reset draft</button></div>
<p class="client-domain-note">Example: /old-page → /new-page. Query strings, the site root as a source, PHP scripts and reserved ASDesk paths are excluded.</p>
<label class="client-domain-checkbox"><input type="checkbox" data-redirect-ack required> Apply these rules and reload Nginx after validation.</label>
<button type="submit" class="customer-primary">Save redirects</button>
</fieldset></form>
</section>
</div>
