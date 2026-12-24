@php
    $workspace = $filters['workspace'] ?? 'domains';
    $workspaceTabs = match($workspace) {
        'ssl' => ['autossl'=>'Auto SSL','custom'=>'Custom SSL'],
        default => ['all'=>'All Domains','domains'=>'Addon Domains','subdomains'=>'Subdomains','aliases'=>'Domain Aliases','redirects'=>'Domain Redirects'],
    };
@endphp
<nav class="client-domain-tabs" aria-label="{{ ucfirst($workspace) }} tabs">
@foreach($workspaceTabs as $tab=>$label)
    <a data-domain-page href="{{ route('client.domains.index',array_merge($filters,['workspace'=>$workspace,'tab'=>$tab,'kind'=>match($tab) {'domains'=>'addon','subdomains'=>'subdomain','aliases'=>'alias',default=>''}, 'page'=>1]),absolute:false) }}" @if(($filters['tab'] ?? array_key_first($workspaceTabs)) === $tab) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => $label])
{{ $label }}</a>
@endforeach
</nav>
