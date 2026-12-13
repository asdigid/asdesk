@extends('admin-layout')
@section('title', 'MySQL / MariaDB')
@section('content')
<header class="mb-4">
    <h1 class="text-2xl font-semibold">MySQL / MariaDB</h1>
</header>
<div class="mb-3 flex flex-wrap items-center gap-2 border-b border-slate-200">
    <nav data-sql-navigation aria-label="MySQL / MariaDB sections" class="flex flex-wrap gap-2" style="border-bottom: 0;">
        @foreach (['databases' => 'Database Manager', 'users' => 'Database Users'] as $tabKey => $tabLabel)
            <a data-workspace-tab data-sql-tab="{{ $tabKey }}" href="{{ route('admin.sql.index', ['tab' => $tabKey], absolute: false) }}" @if ($userTab === ($tabKey === 'users')) aria-current="page" @endif class="text-sm">@include('admin-menu-icon', ['iconLabel' => $tabLabel])<span>{{ $tabLabel }}</span></a>
        @endforeach
        <a href="{{ route('admin.database-restore.index', ['engine' => 'mysql'], absolute: false) }}" class="text-sm">@include('admin-menu-icon', ['iconLabel' => 'Restore Database'])<span>Restore Database</span></a>
    </nav>
    <div class="ml-auto flex flex-wrap gap-2">
        <button type="button" data-sql-create="create_database" data-sql-create-tab="databases" @if ($userTab) hidden @endif class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-700">Create Database</button>
        <button type="button" data-sql-create="create_user" data-sql-create-tab="users" @if (! $userTab) hidden @endif class="rounded-lg border border-blue-200 bg-white px-3 py-1.5 text-xs font-semibold text-blue-700">Create SQL User</button>
    </div>
</div>
<div data-database-tab-loader></div>
<h2 data-sql-tab-heading class="mb-3 text-lg font-semibold">{{ $userTab ? 'Database Users' : 'Database Manager' }}</h2>
<form data-sql-filter method="get" class="mb-3 flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-3 lg:flex-row"><input type="hidden" name="tab" value="{{ $userTab?'users':'databases' }}"><input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}"><input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
<label class="min-w-0 flex-1 text-sm" style="flex-grow: 4;">Search name<input name="q" value="{{ $filters['q'] ?? '' }}" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5"></label>
<label class="min-w-0 flex-1 text-sm">Owner<select name="account" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5"><option value="">All owners</option>@foreach($accounts as $account)<option value="{{ $account->id }}" @selected((string)($filters['account'] ?? '')===(string)$account->id)>{{ $account->username }}</option>@endforeach</select></label>
<label class="min-w-0 flex-1 text-sm">Availability<select name="state" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5"><option value="">All present resources</option><option value="managed" @selected(($filters['state'] ?? '')==='managed')>Managed</option><option value="observed" @selected(($filters['state'] ?? '')==='observed')>Existing / Read-only</option><option value="missing" @selected(($filters['state'] ?? '')==='missing')>Missing from server</option></select></label>
<div class="flex items-center justify-end gap-2 self-end">
    <noscript><button type="submit" class="text-sm text-blue-700">Search</button></noscript>
    <a aria-label="Reset filters" data-sql-link href="{{ route('admin.sql.index', absolute: false) }}" class="inline-flex items-center justify-center whitespace-nowrap rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-blue-700">Reset</a>
</div>
</form>
<div data-sql-bulk-toolbar data-preview-url="{{ route('admin.sql.bulk.preview',absolute:false) }}" data-queue-url="{{ route('admin.sql.bulk',absolute:false) }}" data-progress-url="{{ route('admin.sql.bulk.progress',absolute:false) }}" class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white p-3">
<div class="flex flex-wrap items-center gap-2 text-sm"><span data-sql-selected>0 selected</span><select data-sql-bulk-action class="rounded-lg border border-slate-300 px-3 py-1.5"><option value="delete_database" data-kind="databases">Delete Databases & Save Backups</option><option value="revoke_all" data-kind="users">Revoke All Access & Disconnect</option><option value="delete_user" data-kind="users">Delete SQL Users (Auto Revoke)</option></select><button data-sql-bulk-review disabled class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 font-semibold text-blue-700 disabled:opacity-50">Review Action</button><button data-sql-clear class="text-blue-700">Clear Selection</button><span class="text-xs text-slate-500">Select all applies to this page only.</span></div>
<details class="relative">
                <summary data-sql-export-label class="cursor-pointer rounded-lg border border-blue-200 px-3 py-1.5 text-sm text-blue-700">{{ $userTab ? 'Export Database User' : 'Export Database' }}</summary>
                <div class="absolute right-0 z-10 mt-1 whitespace-nowrap rounded-lg border border-slate-200 bg-white p-1 shadow-sm">
                    @foreach (['csv' => 'CSV (.csv)', 'xlsx' => 'Excel (.xlsx)'] as $format => $label)
                        <a download data-sql-export="{{ $format }}"
                            href="{{ route('admin.sql.export', ['format' => $format] + request()->except(['page', 'format']), absolute: false) }}"
                            class="block rounded px-3 py-1.5 text-sm text-blue-700 hover:bg-blue-50">{{ $label }}</a>
                    @endforeach
                </div>
            </details>
</div>
<p data-sql-feedback role="status" aria-live="polite" class="mb-3 text-sm text-slate-500">Inventory is refreshed by the root worker. Access and connection counts are snapshots; operations recheck live MariaDB state.</p>
<div data-sql-results data-current-tab="{{ $userTab?'users':'databases' }}">
<div class="overflow-x-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-3 py-2"><input type="checkbox" data-sql-select-all aria-label="Select eligible resources on this page"></th>
@php
$columns=array_merge($userTab?['name'=>'SQL User','host'=>'Host']:['name'=>'Database','bytes_used'=>'Storage','table_count'=>'Tables'],['owner'=>'Owner','access'=>$userTab?'Databases / Access':'SQL Users / Access'],$userTab?['connections'=>'Connections']:[],['availability'=>'Availability']);
@endphp
@foreach($columns as $key=>$label)
<th class="px-3 py-2" aria-sort="{{ ($filters['sort'] ?? 'name')===$key ? (($filters['direction'] ?? 'asc')==='asc'?'ascending':'descending'):'none' }}"><a data-sql-link href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>($filters['sort'] ?? 'name')===$key && ($filters['direction'] ?? 'asc')==='asc'?'desc':'asc','page'=>1]) }}">{{ $label }} ↕</a></th>
@endforeach
<th class="px-3 py-2">Actions</th></tr></thead><tbody>
@forelse($items as $item)
@php
$editable=$item->managed && $item->present && (! $userTab || $item->access_verified);
$assigned=$userTab?collect():collect($item->access_users ?? [])->filter(fn ($entry)=>$entry['role']!=='server_wide');
$canDetach=$assigned->every(fn ($entry)=>($entry['managed'] ?? false) && ($entry['host'] ?? '')==='localhost' && (int)($entry['owner'] ?? 0)===$item->hosting_account_id && isset($sqlUserRows[$entry['name']]) && $sqlUserRows[$entry['name']]['managed']);
$eligible=$editable && ($userTab || $canDetach);
$row=['name'=>$item->name,'kind'=>$userTab?'user':'database','owner'=>$item->hosting_account_id,'owner_name'=>$item->account?->username,'managed'=>$editable,'host'=>$userTab?$item->host:null,'message'=>($userTab?$item->access_warning:null) ?: $item->message,'grants'=>$userTab?($item->grants ?? []):[],'connections'=>$userTab?$item->connections:0,'access_users'=>$userTab?[]:($item->access_users ?? []),'bytes'=>$userTab?null:$item->bytes_used,'tables'=>$userTab?null:$item->table_count];
$roleNames=['read_only'=>'Read only','read_write'=>'Read & Write','full'=>'Full database access','custom'=>'Custom / External','object_level'=>'Object-level','server_wide'=>'Server-wide administrator'];
@endphp
<tr data-sql-record='@json($row)' class="border-t border-slate-100 hover:bg-blue-50"><td class="px-3 py-2"><input type="checkbox" data-sql-select value="{{ $item->id }}" @disabled(! $eligible) aria-label="Select {{ $item->name }}" title="{{ ! $userTab && ! $canDetach?'External access requires administrator review':'Only verified managed resources can be selected' }}"></td><td class="px-3 py-2 font-semibold">{{ $item->name ?: '(anonymous)' }}</td>
@if($userTab)<td class="px-3 py-2">{{ $item->host }}</td>@else<td class="px-3 py-2">{{ number_format($item->bytes_used/1048576,2) }} MB</td><td class="px-3 py-2">{{ $item->table_count }}</td>@endif
<td class="px-3 py-2">{{ $item->account?->username ?? 'Unassigned / System' }}</td>
<td class="min-w-0 px-3 py-2 text-xs">
@if($userTab)
@forelse(($item->grants ?? []) as $database=>$role)<div class="mb-1 break-all">{{ $database }} · {{ $roleNames[$role] ?? $role }}</div>@empty<span class="text-slate-500">No assigned databases</span>@endforelse
@else
@forelse($assigned as $access)
@php
$userRow=$sqlUserRows[$access['name']] ?? null;
@endphp
<div class="mb-1 break-all">@if($access['managed'] && $userRow && $userRow['owner']===$item->hosting_account_id)<button data-sql-user-access='@json($userRow)' data-access-database="{{ $item->name }}" class="font-semibold text-blue-700">{{ $access['name'] }}<span>@</span>{{ $access['host'] }}</button>@else<span>{{ $access['name'] }}<span>@</span>{{ $access['host'] }}</span>@endif<span class="block text-slate-500">{{ $roleNames[$access['role']] ?? $access['role'] }}</span></div>
@empty<span class="text-slate-500">No assigned SQL users</span>@endforelse
@php
$serverUsers=collect($item->access_users ?? [])->where('role','server_wide');
@endphp
@if($serverUsers->isNotEmpty())<details class="mt-1 text-slate-500"><summary>Server-wide administrators ({{ $serverUsers->count() }})</summary>@foreach($serverUsers as $serverUser)<div>{{ $serverUser['name'] }}<span>@</span>{{ $serverUser['host'] }}</div>@endforeach</details>@endif
@endif
</td>
@if($userTab)<td class="px-3 py-2">{{ $item->connections }}</td>@endif
<td class="px-3 py-2">{{ ! $item->present?'Missing':($item->managed?($userTab && ! $item->access_verified?'Needs Review':'Managed'):'Read-only') }}</td><td class="px-3 py-2"><button class="text-blue-700">Details{{ $editable?' / Manage':'' }}</button></td></tr>
@empty<tr><td colspan="10" class="p-6 text-slate-500">No matching resources. Initial inventory may still be waiting for the root SQL worker.</td></tr>@endforelse
</tbody></table></div><div data-sql-pagination class="mt-4">{{ $items->links() }}</div>
</div>
<style>
[data-sql-dialog] [hidden]{display:none!important}
[data-sql-dialog] [data-sql-controls]>label:has(select[name="action"]){grid-column:1/-1}
.asdig-sql-compact-details h3{font-size:14px;font-weight:600;color:var(--color-text);margin:0 0 12px;overflow-wrap:anywhere}
.asdig-sql-compact-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 24px;margin:0 0 16px}.asdig-sql-compact-facts dt{font-size:12px;color:var(--color-text-secondary)}.asdig-sql-compact-facts dd{margin:4px 0 0;font-size:13px;color:var(--color-text);overflow-wrap:anywhere}
.asdig-sql-compact-details h4{font-size:13px;font-weight:600;color:var(--color-text);margin:12px 0 6px}.asdig-sql-compact-details ul{margin:0;padding-left:20px;font-size:13px;line-height:1.7}.asdig-sql-compact-details details{margin-top:8px;font-size:12px}.asdig-sql-compact-details>p{margin-top:10px;font-size:12px}
[data-sql-dialog] [data-sql-controls]{border-top:1px solid var(--color-border);padding-top:16px;margin-top:16px;gap:12px}
[data-sql-dialog] [data-sql-save]{padding:8px 14px;font-size:13px}
</style>
<dialog data-sql-dialog style="--asdig-dialog-max-width: 800px;position:fixed;inset:0;margin:auto;width:min(94vw,960px);max-height:90vh;overflow:auto;border:1px solid var(--color-border);border-radius:12px;padding:24px;" class="bg-white">
<form data-sql-form method="post" action="{{ route('admin.sql.operations.store',absolute:false) }}">@csrf
<div class="flex items-start justify-between gap-4"><h2 data-sql-title class="text-lg font-semibold">Database</h2><button type="button" data-sql-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></div>
<div data-sql-details class="mt-4 text-sm text-slate-600"></div>
<fieldset data-sql-controls class="asdig-sql-form-wide mt-5 grid gap-4 sm:grid-cols-2">
<label class="text-sm">Owner<select name="hosting_account_id" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select account</option>@foreach($accounts as $account)<option value="{{ $account->id }}" data-username="{{ $account->username }}">{{ $account->username }}</option>@endforeach</select></label>
<label class="text-sm">Action<select name="action" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">@foreach(['create_database'=>'Create Database','create_user'=>'Create SQL User','password'=>'Change SQL Password','grant'=>'Grant Database Access','change_access'=>'Change Database Access','revoke'=>'Revoke Database Access','revoke_all'=>'Revoke All Access & Disconnect','backup_database'=>'Back Up Database','delete_database'=>'Delete Database (with Backup)','delete_user'=>'Delete SQL User'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
<label data-sql-field="creation_mode" class="text-sm sm:col-span-2">Create<select name="creation_mode" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="with_user" selected>Database and matching SQL user (recommended)</option><option value="database_only">Database only</option></select><span class="mt-2 block text-xs text-slate-500">The matching SQL user receives full access only to this database. Existing SQL users are never overwritten.</span></label>
<label data-sql-field="suffix" class="text-sm">Name suffix<input name="suffix" maxlength="32" pattern="[a-z][a-z0-9_]{0,31}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="shop"><span data-sql-name-preview class="mt-2 block text-xs text-slate-500"></span></label>
<label data-sql-field="existing_sql_user" class="text-sm">Existing SQL user (optional)<select name="existing_sql_user" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">None — create database only</option>@foreach($sqlUsers as $sqlUser)@if($sqlUser->access_verified)<option value="{{ $sqlUser->name }}" data-owner="{{ $sqlUser->hosting_account_id }}">{{ $sqlUser->name }}@localhost</option>@endif @endforeach</select><span class="mt-2 block text-xs text-slate-500">Grants full access to this new database only. Existing password and other grants stay unchanged.</span></label>
<label data-sql-field="database" class="text-sm">Database<select name="database" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select database</option>@foreach($databases as $database)<option value="{{ $database->name }}" data-owner="{{ $database->hosting_account_id }}">{{ $database->name }}</option>@endforeach</select></label>
<label data-sql-field="sql_user" class="text-sm">SQL User<select name="sql_user" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select SQL user</option>@foreach($sqlUsers as $sqlUser)<option value="{{ $sqlUser->name }}" data-owner="{{ $sqlUser->hosting_account_id }}" data-grants='@json($sqlUser->grants ?? [])' data-verified="{{ $sqlUser->access_verified?'true':'false' }}" data-connections="{{ $sqlUser->connections }}">{{ $sqlUser->name }}@localhost</option>@endforeach</select></label>
<label data-sql-field="role" class="text-sm">Database access<select name="role" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="read_only">Read only</option><option value="read_write">Read & Write (no schema changes)</option><option value="full">Full Database Access (no grant authority)</option></select></label>
<label data-sql-field="password" class="text-sm">Password (12–128 characters)<input type="password" name="password" minlength="12" maxlength="128" autocomplete="new-password" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label data-sql-field="password_confirmation" class="text-sm">Confirm password<span class="admin-sql-confirm-password mt-2 block"><input type="password" name="password_confirmation" minlength="12" maxlength="128" autocomplete="new-password" aria-describedby="admin-sql-password-status" class="block w-full rounded-lg border border-slate-300 px-3 py-2"><span data-sql-password-mark aria-hidden="true" hidden></span></span><span id="admin-sql-password-status" data-sql-password-status role="status" class="sr-only"></span></label>
<div data-sql-field="password" class="sm:col-span-2"><button type="button" data-sql-generate class="mt-2 text-xs text-blue-600">Generate Password</button><button type="button" data-sql-reveal class="ml-3 mt-2 text-xs text-blue-600">Show</button></div>
<label data-sql-field="confirmation" class="text-sm sm:col-span-2">Type DELETE to confirm deletion<input name="confirmation" autocomplete="off" pattern="DELETE" placeholder="DELETE" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
</fieldset>
<p data-sql-warning class="mt-4 text-sm text-amber-800"></p><p data-sql-error role="alert" hidden class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900"></p>
<button data-sql-save class="mt-5 rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">Queue Operation</button>
</form></dialog>
<dialog data-sql-bulk-dialog style="position:fixed;inset:0;margin:auto;width:min(94vw,1440px);max-height:90vh;overflow:auto;border:1px solid var(--color-border);border-radius:12px;padding:24px;" class="bg-white">
<div class="flex items-center justify-between gap-4"><h2 class="text-lg font-semibold">Review Bulk SQL Action</h2><button data-sql-bulk-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></div>
<p data-sql-bulk-message role="status" aria-live="polite" class="mt-4 text-sm text-slate-600"></p><ul data-sql-bulk-items class="my-4 space-y-2 text-sm"></ul>
<label data-sql-bulk-confirm-label hidden class="block text-sm">Type DELETE to confirm<input data-sql-bulk-confirm autocomplete="off" placeholder="DELETE" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<p data-sql-bulk-error role="alert" hidden class="mt-4 text-sm text-red-700"></p><button data-sql-bulk-submit disabled class="mt-5 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Confirm and Queue</button>
</dialog>
<style>[data-sql-bulk-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}[data-sql-bulk-dialog] [hidden]{display:none!important}</style>
<style>[data-sql-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}[data-sql-dialog] [hidden]{display:none!important}
[data-sql-dialog] [data-sql-controls]>label:has(select[name="action"]){grid-column:1/-1}
.admin-sql-confirm-password { position: relative; }
.admin-sql-confirm-password input { padding-inline-end: 2.5rem; }
.admin-sql-confirm-password [data-sql-password-mark] {
    position: absolute;
    inset-inline-end: .875rem;
    top: 50%;
    transform: translateY(-50%);
    font-weight: 700;
    pointer-events: none;
}
[data-sql-password-mark][data-match="true"] { color: var(--color-text-green); }
[data-sql-password-mark][data-match="false"] { color: var(--color-danger); }
[data-sql-dialog] input[aria-invalid="true"][name="password_confirmation"] { border-color: var(--color-danger); }
</style>
<script src="/asdesk-sql-workspace-navigation.js?v=sql-password-match-3" defer></script>
<script src="{{ asset('asdesk-sql-bulk.js') }}?v=modal-results-1" defer></script>
@endsection
