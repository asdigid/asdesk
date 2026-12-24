<h3 class="text-lg font-semibold">{{ $row['name'] }}</h3>
<dl class="client-db-record-facts">
@foreach(($tab === 'users' ? ['host'=>'Host','owner'=>'Owner','connections'=>'Connections'] : ['owner'=>'Owner','table_count'=>'Tables','bytes_used'=>'Storage']) as $key=>$label)
<div><dt>{{ $label }}</dt><dd>{{ $key === 'bytes_used' ? ($row[$key] !== null ? number_format($row[$key]/1048576,2).' MB' : 'Not measured') : ($row[$key] ?? 'Not measured') }}</dd></div>
@endforeach
<div><dt>Availability</dt><dd>{{ $row['managed'] ? 'Managed' : 'Read-only' }}</dd></div>
</dl>
<h4 class="font-semibold">{{ $tab === 'users' ? 'Database access' : 'SQL users / access' }}</h4>
<ul class="client-db-access-list">
@if($tab === 'users')
@forelse($row['access'] as $name=>$role)<li>{{ $name }} — {{ $role }}</li>@empty<li>No recorded grants.</li>@endforelse
@else
@forelse($row['access_users'] as $user)<li>{{ $user['name'].'@'.$user['host'] }} — {{ $user['role'] }}</li>@empty<li>No assigned SQL users.</li>@endforelse
@endif
</ul>
<div data-db-inline-target data-resource-name="{{ $row['name'] }}" data-resource-kind="{{ $tab }}" data-eligible="{{ $row['eligible'] ? 'true' : 'false' }}"></div>
