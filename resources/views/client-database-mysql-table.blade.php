<section class="client-db-bulk" data-db-bulk-tools data-endpoint="{{ route('client.databases.engine', absolute:false) }}" data-account="{{ $account?->id }}" data-kind="{{ $tab }}">
<div><span data-db-selected-count>0 selected</span><select data-db-bulk-action aria-label="Bulk action">
@if($tab === 'users')<option value="delete_user">Delete SQL Users</option><option value="revoke_all">Revoke All User Access</option>
@else<option value="delete_database">Delete Databases &amp; Save Backups</option>@endif</select>
<button type="button" data-db-bulk-review class="customer-primary" disabled>Review Action</button><button type="button" data-db-clear-selection>Clear Selection</button><small>Select all applies to this page only.</small></div>
<details><summary>Export {{ $tab === 'users' ? 'Users' : 'Database' }}</summary><div class="client-db-export-options">
@foreach(['csv'=>'CSV','xlsx'=>'Excel'] as $format=>$label)<a data-db-export href="{{ route('client.databases.index', array_merge($filters,['account'=>$account?->id,'engine'=>'mysql','tab'=>$tab,'download'=>$format,'detail'=>null,'page'=>1]), absolute:false) }}">{{ $label }}</a>@endforeach
</div></details>
</section>
<p class="client-db-note">Inventory is refreshed by the worker. Operations recheck live database state.</p>
<section class="client-db-table"><div><table><thead><tr><th><input type="checkbox" data-db-select-page aria-label="Select eligible resources on this page"></th>
@php($columns = $tab === 'users' ? ['name'=>'SQL User','host'=>'Host','owner'=>'Owner','access'=>'Database Access','connections'=>'Connections','managed'=>'Availability'] : ['name'=>'Database','bytes_used'=>'Storage','table_count'=>'Tables','owner'=>'Owner','access_users'=>'SQL Users / Access','managed'=>'Availability'])
@foreach($columns as $key=>$label)<th @if(($filters['sort'] ?? 'name')===$key) aria-sort="{{ ($filters['direction'] ?? 'asc') === 'asc' ? 'ascending' : 'descending' }}" @endif>
@if(!in_array($key,['access','access_users'],true))<a data-db-page href="{{ route('client.databases.index',array_merge($filters,['sort'=>$key,'direction'=>(($filters['sort'] ?? 'name')===$key&&($filters['direction'] ?? 'asc')==='asc')?'desc':'asc','page'=>1]),absolute:false) }}">{{ $label }} ↕</a>@else{{ $label }}@endif
</th>@endforeach<th>Actions</th></tr></thead><tbody>
@forelse($rows as $row)
@php($detailUrl = route('client.databases.index', array_merge($filters,['engine'=>'mysql','tab'=>$tab,'account'=>$account->id,'detail'=>$row['id'],'download'=>null]), absolute:false))
<tr tabindex="0" data-db-row-detail="{{ $detailUrl }}" aria-label="Open details for {{ $row['name'] }}">
<td><input type="checkbox" data-db-select value="{{ $row['id'] }}" data-name="{{ $row['name'] }}" @disabled(!$row['eligible']) aria-label="Select {{ $row['name'] }}"></td>
<td><button type="button" data-db-record="{{ $detailUrl }}">{{ $row['name'] }}</button></td>
@if($tab === 'users')<td>{{ $row['host'] }}</td><td>{{ $row['owner'] }}</td><td>@forelse($row['access'] as $name=>$role)<div>{{ $name }}<small>{{ $role }}</small></div>@empty<span>No recorded grants</span>@endforelse</td><td>{{ $row['connections'] ?? '—' }}</td>
@else<td>{{ $row['bytes_used'] !== null ? number_format($row['bytes_used']/1048576,2).' MB' : 'Not measured' }}</td><td>{{ $row['table_count'] ?? '—' }}</td><td>{{ $row['owner'] }}</td><td>@forelse($row['access_users'] as $user)<div>{{ $user['name'].'@'.$user['host'] }}<small>{{ $user['role'] }}</small></div>@empty<span>No assigned SQL users</span>@endforelse</td>@endif
<td>{{ $row['managed'] ? 'Managed' : 'Read-only' }}</td><td><button type="button" data-db-record="{{ $detailUrl }}">{{ $row['eligible'] ? 'Details / Manage' : 'Details' }}</button></td></tr>
@empty<tr><td colspan="8">No matching resources.</td></tr>@endforelse
</tbody></table></div><footer><span>Showing {{ $total ? ($page-1)*$perPage+1 : 0 }}–{{ min($page*$perPage,$total) }} of {{ $total }}</span><div>
@if($page>1)<a data-db-page href="{{ route('client.databases.index',array_merge($filters,['page'=>$page-1]),absolute:false) }}">Previous</a>@endif
@if($page*$perPage<$total)<a data-db-page href="{{ route('client.databases.index',array_merge($filters,['page'=>$page+1]),absolute:false) }}">Next</a>@endif
</div></footer></section>
