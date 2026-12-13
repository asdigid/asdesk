<div data-client-databases data-database-engine="{{ $engine }}" data-page-title="{{ $tools ? 'Database Tools' : $engineTabs[$engine] }}" class="client-db">
<div class="client-db-heading"><div><h1>{{ $tools ? 'Database Tools' : $engineTabs[$engine] }}</h1><p>{{ $tools ? 'Open the database utilities available to your hosting account.' : 'Manage databases, SQL users and access for your hosting accounts.' }}</p></div>
@if(!$tools && $account && $available && $tab !== 'processes')<button type="button" class="customer-primary" data-db-open>Manage {{ $tab === 'users' ? 'User' : 'Database' }}</button>@endif</div>
@if($tools)
@include('client-database-tools')
@else

<nav class="client-db-tabs" aria-label="Database sections">@foreach(['databases'=>'Databases','users'=>'Database Users'] + ($engine==='mysql' ? ['processes'=>'Processes'] : []) as $key=>$label)<a data-db-page href="{{ route('client.databases.index', ['engine'=>$engine,'tab'=>$key,'account'=>$account?->id], absolute:false) }}" @if($tab===$key) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => $label])
{{ $label }}</a>@endforeach</nav>
<form data-db-filter method="GET" action="{{ route('client.databases.index', absolute:false) }}" class="client-db-filters">
<input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
<input type="hidden" name="engine" value="{{ $engine }}"><input type="hidden" name="tab" value="{{ $tab }}">
<label>Search<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Database or user name"></label>
<label>Hosting account<select name="account">@foreach($accounts as $item)<option value="{{ $item->id }}" @selected($account?->id===$item->id)>{{ $item->username }} · {{ $item->primary_domain }}</option>@endforeach</select></label>
<label>Entries per page<select name="per_page">@foreach([10,20,50] as $size)<option value="{{ $size }}" @selected($perPage===$size)>{{ $size }}</option>@endforeach</select></label>
<a data-db-page class="client-db-reset" href="{{ route('client.databases.index', ['engine'=>$engine,'tab'=>$tab,'account'=>$account?->id], absolute:false) }}">Reset</a>
</form>
@if(!$account)<p role="status">No active hosting accounts are available.</p>@endif
@if($statusMessage)<p role="status" class="client-db-note">{{ $statusMessage }}</p>@endif
@if($engine === 'mysql' && $tab !== 'processes')
@include('client-database-mysql-table')
@else
<section class="client-db-table"><div><table><thead><tr><th>{{ $tab==='processes' ? 'SQL User' : 'Name' }}</th>
@if($tab==='processes')<th>Connection</th><th>Command</th><th>Seconds</th>
@elseif($tab==='users')<th>Access</th><th>Connections</th>
@else<th>Size</th><th>Hosting account</th>@endif</tr></thead><tbody>
@forelse($rows as $row)<tr><td>{{ $row['name'] }}</td>
@if($tab==='processes')<td>{{ $row['id'] }}</td><td>{{ $row['command'] }}</td><td>{{ $row['seconds'] }}</td>
@elseif($tab==='users')<td>{{ implode(', ', $row['access'] ?? []) ?: 'No recorded grants' }}</td><td>{{ $row['connections'] ?? '—' }}</td>
@else<td>{{ $row['size'] ?? (isset($row['bytes_used']) ? number_format($row['bytes_used']/1048576,2).' MiB' : 'Not measured') }}</td><td>{{ $account->username }}</td>@endif</tr>
@empty<tr><td colspan="4">{{ $available ? 'No matching resources.' : 'Inventory unavailable.' }}</td></tr>@endforelse
</tbody></table></div><footer><span>Showing {{ $total ? ($page-1)*$perPage+1 : 0 }}–{{ min($page*$perPage,$total) }} of {{ $total }}</span><div>
@if($page>1)<a data-db-page href="{{ route('client.databases.index',array_merge($filters,['page'=>$page-1]),absolute:false) }}">Previous</a>@endif
@if($page*$perPage<$total)<a data-db-page href="{{ route('client.databases.index',array_merge($filters,['page'=>$page+1]),absolute:false) }}">Next</a>@endif</div></footer></section>
@endif
@if($account && $tab!=='processes')
<template data-db-form-template><form data-db-operation data-access-users='@json($accessUsers ?? [])' data-account-prefix="{{ $account->username }}_" method="POST" action="{{ route($engine==='mysql' ? 'client.databases.mysql' : 'client.databases.engine',absolute:false) }}" data-engine="{{ $engine }}" data-initial-action="{{ $tab === 'users' ? (['mysql'=>'create_user','postgresql'=>'create-postgresql-user','mongodb'=>'create-user'][$engine]) : '' }}">
@csrf<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><input type="hidden" name="engine" value="{{ $engine }}">
<p>Hosting account: <strong>{{ $account->username }}</strong>. Names use the prefix <strong>{{ $account->username }}_</strong>.</p>
<label>Operation<select data-db-action name="{{ $engine==='mysql' ? 'action' : 'operation' }}">
@if($engine==='mysql')
@foreach(['create_database'=>'Create Database','create_user'=>'Create Database User','password'=>'Change Password','grant'=>'Grant Access','change_access'=>'Change Access','revoke'=>'Revoke Access','revoke_all'=>'Revoke All User Access','backup_database'=>'Back Up Database','delete_database'=>'Delete Database','delete_user'=>'Delete User'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
@elseif($engine==='postgresql')
@foreach(['create-postgresql-database'=>'Create Database','create-postgresql-user'=>'Create Database User','change-postgresql-password'=>'Change Password','grant-postgresql-connect'=>'Grant CONNECT','revoke-postgresql-connect'=>'Revoke CONNECT','backup-postgresql-database'=>'Back Up Database','delete-postgresql-database'=>'Delete Database','delete-postgresql-user'=>'Delete User'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
@else
@foreach(['create-database-with-user'=>'Create Database and User','create-database'=>'Create Database','create-user'=>'Create Database User','change-password'=>'Change Password','set-access'=>'Set Access','revoke-access'=>'Revoke Access','backup'=>'Back Up Database','delete-database'=>'Delete Database','delete-user'=>'Delete User'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
@endif</select></label>
<div class="client-db-form-grid">
<label data-db-field="suffix">Name suffix<input name="suffix" pattern="[a-z][a-z0-9_]{0,31}" maxlength="32" placeholder="app"></label>
<label data-db-field="database_suffix">Database suffix<input name="database_suffix" pattern="[a-z][a-z0-9_]{0,31}" maxlength="32" placeholder="app"></label>
<label data-db-field="user_suffix">User suffix<input name="user_suffix" pattern="[a-z][a-z0-9_]{0,31}" maxlength="32" placeholder="app"></label>
<label data-db-field="creation_mode">Create with<select name="creation_mode"><option value="with_user">Matching user and full database access</option><option value="database_only">Database only</option></select></label>
<label data-db-field="database">Database<select name="database"><option value="">Choose database</option>@foreach($databases->where('managed',true) as $item)<option value="{{ $item->name }}">{{ $item->name }}</option>@endforeach</select></label>
<label data-db-field="sql_user">SQL user
@if($engine==='mysql')<select name="sql_user"><option value="">Choose SQL user</option>@foreach($sqlUsers->where('managed',true)->where('access_verified',true) as $item)<option value="{{ $item->name }}" data-database-grants='@json(array_values(array_filter(array_keys($item->grants ?? []), fn($name) => str_starts_with($name, $account->username.'_'))))'>{{ $item->name }}</option>@endforeach</select>
@else<input name="sql_user" placeholder="{{ $account->username }}_app">@endif</label>
<label data-db-field="role">Access level<select name="role"><option value="read_only">Read only</option><option value="read_write">Read and write</option><option value="full">Full access to this database</option></select></label>
<label data-db-field="profile">Access level<select name="profile"><option value="read">Read only</option><option value="readWrite">Read and write</option></select></label>
<label data-db-field="password">New password<input name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password"></label>
<label data-db-field="password_confirmation">Confirm password<input name="password_confirmation" type="password" minlength="12" maxlength="128" autocomplete="new-password"></label>
<div data-db-password-tools class="client-db-password-tools" hidden><button type="button" data-db-generate-password>Generate Password</button><label><input type="checkbox" data-db-show-password>Show Password</label></div>
<label data-db-field="confirmation">Type DELETE<input name="confirmation" autocomplete="off" pattern="DELETE"></label>
</div><p class="client-db-note" data-db-operation-help>Changes apply only to resources registered to this account. Backups remain private on the server. Ask your administrator for restore assistance.</p>
<div class="client-db-form-actions"><button type="submit" class="customer-primary">Apply Operation</button><button type="button" data-db-close>Cancel</button></div>
</form></template>
@endif
@endif
</div>
