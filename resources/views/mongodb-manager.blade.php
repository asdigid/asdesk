@extends('admin-layout')

@section('title', 'MongoDB')
@section('content')
@php
    $users = $tab === 'users';
    $base = ['engine' => 'mongodb', 'tab' => $tab];
    $ready = ($inventory['ok'] ?? false) && ($inventory['service'] ?? '') === 'active'
        && !isset($inventory['read_error']) && !($inventory['configuration_required'] ?? false);
    $activeAccounts = $accounts->pluck('username', 'id');
    $field = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm';
    $dialogField = 'mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2';
    $button = 'inline-flex items-center justify-center whitespace-nowrap rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-blue-700 disabled:opacity-50';
@endphp
<section data-mongodb-workspace data-operation-url="{{ route('admin.sql.mongodb.store', absolute: false) }}">
    <h1 class="mb-4 text-2xl font-semibold">MongoDB</h1>
    <div class="mb-3 flex flex-wrap items-center gap-2 border-b border-slate-200">
        <nav data-workspace-tabs aria-label="MongoDB sections" class="flex flex-wrap gap-2" style="border-bottom: 0;">
            @foreach (['databases' => 'Database Manager', 'users' => 'Database Users'] as $key => $label)
                <a href="{{ route('admin.sql.index', ['engine' => 'mongodb', 'tab' => $key], absolute: false) }}"
                   @if ($tab === $key) aria-current="page" @endif class="text-sm">
                    @include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span>
                </a>
            @endforeach
            <a href="{{ route('admin.database-restore.index', ['engine' => 'mongodb'], absolute: false) }}" class="text-sm">@include('admin-menu-icon', ['iconLabel' => 'Restore Database'])<span>Restore Database</span></a>
        </nav>
        @if ($ready && $accounts->isNotEmpty())
            <button type="button" data-mongodb-open="{{ $users ? 'create-user' : 'create-database' }}" aria-haspopup="dialog" aria-controls="mongodb-dialog" class="ml-auto rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white">
                {{ $users ? 'Create Database User' : 'Create Database' }}
            </button>
        @endif
    </div>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-semibold">{{ $users ? 'MongoDB users' : 'MongoDB databases' }}</h2>
        <a class="text-sm text-blue-700 underline" href="{{ route('admin.database-server.index', ['view' => 'engines'], absolute: false) }}">Engine setup and status</a>
    </div>

    @if (!($inventory['ok'] ?? false))
        <p role="alert">{{ $inventory['message'] ?? 'The database inventory service is unavailable.' }}</p>
    @elseif (!($inventory['installed'] ?? false))
        <p role="status">Install MongoDB in Database Server to continue.</p>
    @elseif (($inventory['service'] ?? '') !== 'active')
        <p role="status">Finish MongoDB setup and start the service in Database Server.</p>
    @elseif ($inventory['configuration_required'] ?? false)
        <p class="mb-3 text-sm">Connect the panel using the MongoDB administrator account from engine setup.</p>
        <button type="button" data-mongodb-open="connect" class="{{ $button }}">Connect MongoDB Management</button>
    @elseif (isset($inventory['read_error']))
        <p class="mb-3 text-sm" role="alert">{{ $inventory['read_error'] }}</p>
        <button type="button" data-mongodb-open="connect" class="{{ $button }}">Reconnect MongoDB Management</button>
    @else
        <form data-mongodb-filter method="get" action="{{ route('admin.sql.index', absolute: false) }}"
              class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-3 lg:flex-row">
            <input type="hidden" name="engine" value="mongodb">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}">
            <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
            <label class="min-w-0 flex-1" style="flex-grow: 4;">Search name
                <input name="q" type="search" maxlength="253" value="{{ $search }}" class="{{ $field }}">
            </label>
            <label class="min-w-0 flex-1">Owner
                <select name="account" class="{{ $field }}">
                    <option value="">All owners</option>
                    @foreach ($inventoryOwners as $id => $name)
                        <option value="{{ $id }}" @selected((string) ($filters['account'] ?? '') === (string) $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="min-w-0 flex-1">Availability
                <select name="state" class="{{ $field }}">
                    @foreach (['' => 'All present resources', 'managed' => 'Account-scoped', 'observed' => 'Existing / Read-only'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['state'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex items-center justify-end gap-2 self-end">
                <a aria-label="Reset filters" data-mongodb-reset class="{{ $button }}" href="{{ route('admin.sql.index', $base, absolute: false) }}">Reset</a>
                <noscript><button type="submit">Search</button></noscript>
            </div>
        </form>
        <p data-mongodb-feedback role="status" class="empty:hidden text-slate-600"></p>
        <div data-mongodb-results class="mt-3 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white p-3">
                <div class="flex flex-wrap items-center gap-3">
                    <span data-mongodb-count class="text-sm">0 selected</span>
                    @unless ($users)
                        <button type="button" class="{{ $button }}" data-mongodb-bulk="backup" disabled>Back Up Selected</button>
                    @endunless
                    <button type="button" class="rounded-lg border border-red-200 px-3 py-1.5 text-red-700 disabled:opacity-50" data-mongodb-bulk="{{ $users ? 'delete-user' : 'delete-database' }}" disabled>{{ $users ? 'Delete Selected Database Users' : 'Delete Selected Databases' }}</button>
                    <button type="button" class="text-blue-700 disabled:opacity-50" data-mongodb-clear disabled>Clear selection</button>
                </div>
                <details class="relative">
                    <summary class="cursor-pointer rounded-lg border border-blue-200 px-3 py-1.5 text-sm text-blue-700">{{ $users ? 'Export Database User' : 'Export Database' }}</summary>
                    <div class="absolute right-0 z-10 mt-1 whitespace-nowrap rounded-lg border border-slate-200 bg-white p-1 shadow-sm">
                        @foreach (['csv' => 'CSV (.csv)', 'xlsx' => 'Excel (.xlsx)'] as $format => $label)
                            <a download class="block rounded px-3 py-1.5 text-sm text-blue-700 hover:bg-blue-50" href="{{ route('admin.sql.export', ['format' => $format] + $base + $filters, absolute: false) }}">{{ $label }}</a>
                        @endforeach
                    </div>
                </details>
            </div>
            @if ($inventory['limited'] ?? false)
                <p class="my-2 text-sm" role="status">Showing the first 200 resources. Refine the filters to see or export more specific results.</p>
            @endif
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                        <tr>
                            <th scope="col" class="px-3 py-2"><input type="checkbox" data-mongodb-select-all aria-label="Select all manageable resources"></th>
                            @foreach (['name' => $users ? 'Database User' : 'Database', 'owner' => 'Hosting Account'] + ($users ? [] : ['bytes_used' => 'Storage']) + ['access' => 'Direct Roles', 'availability' => 'Availability'] as $column => $label)
                                @php
                                    $sorted = ($filters['sort'] ?? 'name') === $column;
                                    $descending = ($filters['direction'] ?? 'asc') === 'desc';
                                    $direction = $sorted && ! $descending ? 'desc' : 'asc';
                                @endphp
                                <th scope="col" class="px-3 py-2" aria-sort="{{ $sorted ? ($descending ? 'descending' : 'ascending') : 'none' }}"><a data-mongodb-sort href="{{ route('admin.sql.index', $base + ['sort' => $column, 'direction' => $direction] + $filters, absolute: false) }}">{{ $label }} ↕</a></th>
                            @endforeach
                            <th scope="col" class="px-3 py-2">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($inventory['rows'] ?? [] as $item)
                            @php
                                $account = $item['account_id'] ?? null;
                                $owner = $inventoryOwners[$account] ?? null;
                                $prefix = ($activeAccounts[$account] ?? '').'_';
                                $manageable = $account && isset($activeAccounts[$account]) && str_starts_with($item['name'], $prefix);
                                $suffix = $manageable ? substr($item['name'], strlen($prefix)) : '';
                            @endphp
                            <tr data-mongodb-row class="cursor-pointer border-t border-slate-200 hover:bg-blue-50">
                                <td class="px-3 py-2"><input type="checkbox" data-mongodb-select aria-label="Select {{ $item['name'] }}" @disabled(!$manageable)></td>
                                <th scope="row" class="px-3 py-2 font-semibold">{{ $item['name'] }}@if ($users)<span class="font-normal text-slate-500"> {{ '@'.$item['auth_db'] }}</span>@endif</th>
                                <td class="px-3 py-2">{{ $owner ?? 'Unassigned / System' }}</td>
                                @unless ($users)
                                    <td class="px-3 py-2">{{ number_format($item['bytes_used'] / 1048576, 2) }} MB</td>
                                @endunless
                                <td class="px-3 py-2">
                                    @if (count($item['access']) > 2)
                                        <details>
                                            <summary class="cursor-pointer text-blue-700">{{ count($item['access']) }} direct roles</summary>
                                            <ul class="mt-2 space-y-1 break-words">
                                                @foreach ($item['access'] as $role)
                                                    <li>{{ $role }}</li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @else
                                        {{ implode(', ', $item['access']) ?: '—' }}
                                    @endif
                                </td>
                                <td class="px-3 py-2">{{ $manageable ? 'Account-scoped' : 'Read-only' }}</td>
                                <td class="px-3 py-2">
                                    <button type="button" data-mongodb-details data-kind="{{ $users ? 'user' : 'database' }}"
                                            data-name="{{ $item['name'] }}"
                                            @unless ($users)
                                                data-storage="{{ number_format($item['bytes_used'] / 1048576, 2) }} MB"
                                            @endunless
                                            data-owner="{{ $owner }}" data-account="{{ $manageable ? $account : '' }}"
                                            data-suffix="{{ $suffix }}" data-access="{{ implode(', ', $item['access']) }}"
                                            @if ($users)
                                                data-auth-database="{{ $item['auth_db'] }}"
                                                data-user-roles="{{ implode("\n", $item['access']) }}"
                                            @endif
                                            aria-haspopup="dialog" aria-controls="mongodb-dialog"
                                            class="whitespace-nowrap text-blue-700">{{ $manageable ? 'Details / Manage' : 'Details' }}</button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $users ? 6 : 7 }}" class="px-3 py-4">No matching resources.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <dialog id="mongodb-dialog" data-mongodb-dialog aria-labelledby="mongodb-dialog-title" class="rounded-xl border border-slate-200 bg-white p-5" style="--asdig-dialog-max-width: 800px; position: fixed; inset: 0; margin: auto; width: min(94vw, var(--asdig-dialog-max-width)); max-height: 90vh; overflow: auto; padding: 24px;">
        <div class="mb-4 flex items-start justify-between gap-4">
            <h2 id="mongodb-dialog-title" class="text-lg font-semibold"></h2>
            <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm" data-mongodb-close autofocus>Close</button>
        </div>
        <p data-mongodb-summary class="mt-4 whitespace-pre-line break-words text-sm text-slate-600" hidden></p>
        <form data-mongodb-operation class="space-y-4" method="post" action="{{ route('admin.sql.mongodb.store', absolute: false) }}">
            @csrf
            <p data-mongodb-create-intro class="text-sm text-slate-600" hidden>New resources use the selected hosting account prefix.</p>
            <fieldset data-mongodb-controls class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm" data-mongodb-field="hosting_account_id" hidden>Owner
                    <select name="hosting_account_id" class="{{ $dialogField }}" required>
                        <option value="">Select account</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->username }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm" data-mongodb-field="operation">Action
                    <select name="operation" class="{{ $dialogField }}"></select>
                </label>
                <label class="block text-sm sm:col-span-2" data-mongodb-field="creation_mode" hidden>Create
                    <select name="creation_mode" class="{{ $dialogField }}">
                        <option value="matching_user">Database and matching MongoDB user (recommended)</option>
                        <option value="database_only">Database only</option>
                    </select>
                    <span data-mongodb-matching-note class="mt-2 block text-xs text-slate-500">The new user receives read/write access to this database. Existing users keep their passwords and access.</span>
                </label>
                <label class="block text-sm" data-mongodb-field="username" hidden>MongoDB administrator
                    <input name="username" class="{{ $dialogField }}" autocomplete="off" required>
                </label>
                <label class="block text-sm" data-mongodb-field="database_suffix" hidden><span>Name suffix</span>
                    <input name="database_suffix" class="{{ $dialogField }}" placeholder="shop" maxlength="32" pattern="[a-z][a-z0-9_]{0,31}" required>
                </label>
                <label class="block text-sm sm:col-span-2" data-mongodb-field="user_suffix" hidden><span>Name suffix</span>
                    <input name="user_suffix" class="{{ $dialogField }}" placeholder="app" maxlength="32" pattern="[a-z][a-z0-9_]{0,31}" required>
                </label>
                <label class="block text-sm" data-mongodb-field="database_choice" hidden>Database
                    <select name="database_choice" required class="{{ $dialogField }}"></select>
                </label>
                <label class="block text-sm" data-mongodb-field="user_choice" hidden>Database User
                    <select name="user_choice" required class="{{ $dialogField }}"></select>
                </label>
                <output data-mongodb-preview class="mt-2 block text-xs text-slate-500" hidden></output>
                <label class="block text-sm" data-mongodb-field="profile" hidden>Database access
                    <select name="profile" class="{{ $dialogField }}"><option value="read">Read only</option><option value="readWrite">Read and write</option></select>
                </label>
                <div class="text-sm" data-mongodb-field="password" hidden>
                    <label class="block">Password (12–128 characters)
                        <input type="password" name="password" class="{{ $dialogField }}" autocomplete="new-password" minlength="12" maxlength="128" required>
                    </label>
                    <div data-mongodb-password-tools class="mt-2 flex gap-3 text-xs text-blue-700" hidden>
                        <button type="button" data-mongodb-generate-password>Generate Password</button>
                        <button type="button" data-mongodb-show-password aria-pressed="false">Show</button>
                    </div>
                </div>
                <label class="block text-sm" data-mongodb-field="password_confirmation" hidden>Confirm password
                    <input type="password" name="password_confirmation" class="{{ $dialogField }}" autocomplete="new-password" minlength="12" maxlength="128" required>
                </label>
                <label class="block text-sm sm:col-span-2" data-mongodb-field="confirmation" hidden>Type <strong>DELETE</strong> to confirm
                    <input name="confirmation" class="{{ $dialogField }}" placeholder="DELETE" autocomplete="off" pattern="DELETE" required>
                </label>
            </fieldset>
            <p data-mongodb-choice-status role="status" class="text-sm text-slate-600" hidden></p>
            <p data-mongodb-note class="text-sm text-slate-600" hidden></p>
            <button type="submit" class="rounded-lg px-5 py-3 text-sm font-semibold text-white disabled:opacity-50"></button>
        </form>
        <div data-mongodb-result class="mt-3 grid gap-2 text-sm" role="status" aria-live="polite"></div>
        <button type="button" data-mongodb-done class="{{ $button }} mt-3" hidden>Done</button>
    </dialog>
    <style>
        [data-mongodb-workspace] [hidden] { display: none !important; }
        [data-mongodb-dialog]::backdrop { background: color-mix(in srgb, var(--color-overlay) 45%, transparent); }
        [data-mongodb-dialog] select:disabled { color: var(--color-text); opacity: 1; }
    </style>
    <script src="{{ asset('asdesk-mongodb-workspace.js') }}?v={{ hash_file('sha256', public_path('asdesk-mongodb-workspace.js')) }}" defer></script>
</section>
@endsection
