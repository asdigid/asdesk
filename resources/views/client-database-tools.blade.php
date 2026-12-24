@php
    $mysqlDatabases = \App\Models\SqlDatabase::query()->whereIn('hosting_account_id', $accounts->modelKeys())->where('present', true)->where('managed', true)->get()->filter(function ($database) use ($accounts) {
        $owner = $accounts->firstWhere('id', $database->hosting_account_id);
        return $owner && str_starts_with($database->name, $owner->username.'_');
    });
@endphp
@php
    $tools = array_merge([
        ['engine' => 'mysql', 'title' => 'phpMyAdmin', 'description' => 'Browse MySQL / MariaDB tables, run queries, and import or export SQL files.', 'url' => '/client/phpmyadmin/', 'allowed' => $mysqlDatabases->isNotEmpty(), 'help' => 'Opens securely using your client session. No additional sign-in is required.', 'unavailable' => 'Create a managed MySQL database to use phpMyAdmin.'],
    ], $paidDatabaseTools ?? []);
@endphp
<div class="client-db-tool-grid">
@foreach($tools as $tool)
@if(isset($engineTabs[$tool['engine']]))
<section style="display:flex;flex-direction:column;gap:10px">
<div style="display:flex;align-items:center;gap:10px;color:var(--customer-accent)">@include('customer-secondary-menu-icon', ['secondaryIconLabel'=>'Databases'])<h2 style="margin:0">{{ $tool['title'] }}</h2></div>
<p style="margin:0">{{ $tool['description'] }}</p>
@if($tool['allowed'])
<p style="margin:0">{{ $tool['help'] }}</p>
@if($tool['engine'] !== 'mysql')
<form method="get" action="{{ $tool['url'] }}" target="_blank" rel="noopener noreferrer" style="margin-top:auto;display:flex;flex-wrap:wrap;gap:10px;align-items:center">
@if($accounts->count() > 1)
<label>Hosting account <select name="hosting_account_id" aria-label="Hosting account for {{ $tool['title'] }}">
@foreach($accounts as $toolAccount)<option value="{{ $toolAccount->id }}">{{ $toolAccount->username }}</option>@endforeach
</select></label>
@else<input type="hidden" name="hosting_account_id" value="{{ $accounts->first()->id }}">@endif
<button type="submit" class="client-db-tool-launch">Open {{ $tool['title'] }} <span aria-hidden="true">↗&#xfe0e;</span></button>
</form>
@else
<a class="client-db-tool-launch" style="align-self:flex-start;margin-top:auto" href="{{ $tool['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open {{ $tool['title'] }} in a new tab">Open {{ $tool['title'] }} <span aria-hidden="true">↗&#xfe0e;</span></a>
@endif
@else
<p style="margin:0">{{ $tool['unavailable'] }}</p><span class="client-db-badge" style="align-self:flex-start">Not configured</span>
@endif
</section>
@endif
@endforeach
</div>
<p class="client-db-note" style="margin-top:16px">Database tools open in a new tab using your client session.</p>
