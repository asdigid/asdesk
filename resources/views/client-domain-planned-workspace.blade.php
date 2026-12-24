@php
    $workspaceTitle = match($filters['workspace']) {'ssl'=>'SSL','dns'=>'DNS',default=>'Domains'};
    $tabLabel = match($filters['tab']) {'autossl'=>'Auto SSL','custom'=>'Custom SSL','dns'=>'DNS','editor'=>'DNS Editor',default=>'Domain Redirects'};
@endphp
<div data-client-domains data-workspace="{{ $filters['workspace'] }}" data-workspace-title="{{ $workspaceTitle }}" data-list-url="{{ route('client.domains.index',absolute:false) }}">
    <div class="client-domain-heading"><div><h1>{{ $workspaceTitle }}</h1><p>{{ $workspaceTitle === 'SSL' ? 'Certificates for your hosting domains.' : ($workspaceTitle === 'DNS' ? 'DNS zones and records for your domains.' : 'Manage your hosting domains and redirects.') }}</p></div></div>
    @include('client-domain-workspace-tabs')
    <section><h2>{{ $tabLabel }} <small class="customer-menu-planned">Planned</small></h2><p class="client-domain-note">This client feature is planned. No configuration changes are available in this tab yet.</p></section>
</div>
