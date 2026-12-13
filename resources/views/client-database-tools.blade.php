@php
    $mysqlDatabases = \App\Models\SqlDatabase::query()->whereIn('hosting_account_id', $accounts->modelKeys())->where('present', true)->where('managed', true)->get()->filter(function ($database) use ($accounts) {
        $owner = $accounts->firstWhere('id', $database->hosting_account_id);
        return $owner && str_starts_with($database->name, $owner->username.'_');
    });
@endphp
<div class="client-db-tool-grid">
@foreach([
    ['engine'=>'mysql', 'title'=>'phpMyAdmin', 'description'=>'Browse MySQL / MariaDB tables, run queries, and import or export SQL files.', 'url'=>'/client/phpmyadmin/', 'allowed'=>$mysqlDatabases->isNotEmpty(), 'help'=>'Opens securely using your client session. No additional sign-in is required.', 'unavailable'=>'Create a managed MySQL database to use phpMyAdmin.'],
    ['engine'=>'postgresql', 'title'=>'pgAdmin', 'description'=>'Browse PostgreSQL databases, manage tables, and run SQL queries.', 'url'=>route('client.databases.workspace.launch', ['engine'=>'postgresql']), 'allowed'=>$accounts->isNotEmpty(), 'help'=>'Opens all managed PostgreSQL databases using your client session.', 'unavailable'=>'An active hosting account is required.'],
    ['engine'=>'mongodb', 'title'=>'Mongonaut', 'description'=>'Browse MongoDB databases, collections, and documents.', 'url'=>route('client.databases.workspace.launch', ['engine'=>'mongodb']), 'allowed'=>$accounts->isNotEmpty(), 'help'=>'Opens your private workspace for managed MongoDB databases.', 'unavailable'=>'An active hosting account is required.'],
] as $tool)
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
