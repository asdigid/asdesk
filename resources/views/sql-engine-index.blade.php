@extends('admin-layout')
@php
    $engineName = $engineTabs[$engine];
    $canCreate = $engine === 'postgresql' && ($inventory['ok'] ?? false)
        && ($inventory['service'] ?? null) === 'active' && !isset($inventory['read_error']);
    $createActions = ['create-postgresql-database' => 'Create Database', 'create-postgresql-user' => 'Create SQL User'];
@endphp
@section('title', $engineName)
@section('content')
<h1 class="mb-4 text-2xl font-semibold">{{ $engineName }}</h1>
<div class="mb-3 flex flex-wrap items-center gap-2 border-b border-slate-200">
    <nav data-workspace-tabs aria-label="{{ $engineName }} sections" class="flex flex-wrap gap-2" style="border-bottom: 0;">
        @foreach (['databases' => 'Database Manager', 'users' => 'Database Users'] as $key => $label)
            <a href="{{ route('admin.sql.index', ['engine' => $engine, 'tab' => $key], absolute: false) }}"
                @if ($tab === $key) aria-current="page" @endif
                class="text-sm">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span></a>
        @endforeach
        <a href="{{ route('admin.database-restore.index', ['engine' => 'postgresql'], absolute: false) }}" class="text-sm">@include('admin-menu-icon', ['iconLabel' => 'Restore Database'])<span>Restore Database</span></a>
    </nav>
    @if ($canCreate)
        <div class="ml-auto flex flex-wrap gap-2">
            @foreach (array_intersect_key($createActions, [$tab === 'users' ? 'create-postgresql-user' : 'create-postgresql-database' => true]) as $operation => $creationLabel)
                <button type="button" aria-haspopup="dialog" aria-controls="{{ $operation }}"
                    class="rounded-lg px-3 py-1.5 text-xs font-semibold {{ $loop->first ? 'bg-blue-600 text-white' : 'border border-blue-200 bg-white text-blue-700' }}"
                    onclick="document.getElementById(this.getAttribute('aria-controls')).showModal()">{{ $creationLabel }}</button>
            @endforeach
        </div>
    @endif
</div>
@if (session('postgresql_status') || $errors->postgresql->any())
    <dialog aria-labelledby="postgresql-result-title" class="rounded-xl border border-slate-200 bg-white p-5"
        style="--asdig-dialog-max-width: 640px;">
        <h2 id="postgresql-result-title" class="text-lg font-semibold">PostgreSQL operation result</h2>
        @if (session('postgresql_status'))
            <p role="status" class="mt-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-black">{{ session('postgresql_status') }}</p>
        @endif
        @foreach ($errors->postgresql->all() as $message)
            <p role="alert" class="mt-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-black">{{ $message }}</p>
        @endforeach
        <form method="dialog" class="mt-4">
            <button class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Done</button>
        </form>
    </dialog>
    <script>document.getElementById('postgresql-result-title').closest('dialog').showModal();</script>
@endif
@if ($canCreate)
    @foreach ($createActions as $operation => $creationLabel)
        @php
            $isDatabase = $operation === 'create-postgresql-database';
            $restore = $errors->postgresql->any() && old('operation') === $operation;
            $accountId = $restore ? old('hosting_account_id') : null;
            $databaseOnly = $isDatabase && $restore && old('creation_mode') === 'database_only';
        @endphp
        <dialog id="{{ $operation }}" aria-labelledby="{{ $operation }}-title" style="--asdig-dialog-max-width: 800px; position: fixed; inset: 0; margin: auto; width: min(94vw, 800px); max-height: 90vh; overflow: auto; padding: 24px;"
            class="rounded-xl border border-slate-200 bg-white backdrop:bg-slate-900/40"
            onclose="
                const form = this.querySelector('form');
                form.elements.password.value = form.elements.password_confirmation.value = '';
                form.elements.password.type = 'password';
                form.querySelector('[data-postgresql-reveal]').textContent = 'Show';">
            <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4"
                oninput="
                    const fields = this.elements;
                    const account = fields.hosting_account_id;
                    const prefix = account.selectedOptions[0]?.dataset.username;
                    this.querySelector('output').textContent = prefix ? prefix + '_' + (fields.suffix.value || 'suffix') : 'Select a hosting account to preview the full name.';
                    const databaseOnly = fields.creation_mode?.value === 'database_only';
                    const credentials = this.querySelector('[data-postgresql-password]');
                    credentials.hidden = credentials.disabled = databaseOnly;
                    if (fields.creation_mode) {
                        this.querySelector('[data-postgresql-save]').textContent = databaseOnly ? 'Create Database' : 'Create Database &amp; SQL User';
                        this.querySelector('[data-postgresql-password-note]').hidden = databaseOnly;
                        this.querySelector('[data-postgresql-suffix]').classList.toggle('sm:col-span-2', !databaseOnly);
                    }
                    const existing = this.querySelector('[data-postgresql-existing]');
                    if (existing) {
                        existing.hidden = existing.disabled = !databaseOnly;
                        const roles = fields.existing_sql_user;
                        for (const option of roles.options) {
                            if (option.value) option.hidden = option.disabled = option.dataset.owner !== account.value;
                        }
                        if (roles.selectedOptions[0]?.disabled) roles.value = '';
                    }">
                @csrf
                <div class="flex items-start justify-between gap-4">
                    <h2 id="{{ $operation }}-title" class="text-lg font-semibold">{{ $creationLabel }}</h2>
                    <button type="button" onclick="this.closest('dialog').close();" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button>
                </div>
                <p class="text-sm text-slate-600">New resources use the selected hosting account prefix.</p>
                <input type="hidden" name="operation" value="{{ $operation }}">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block text-sm">Owner
                        <select name="hosting_account_id" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                            <option value="">Select account</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" data-username="{{ $account->username }}"
                                    @selected((string) $accountId === (string) $account->id)>{{ $account->username }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm">Action
                        <select class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"
                            onchange="
                                const current = this.closest('dialog');
                                const next = document.getElementById(this.value);
                                if (next === current) return;
                                this.value = current.id;
                                const fields = next.querySelector('form').elements;
                                fields.hosting_account_id.value = this.form.elements.hosting_account_id.value;
                                fields.suffix.value = this.form.elements.suffix.value;
                                fields.suffix.dispatchEvent(new Event('input', {bubbles: true}));
                                current.close();
                                next.showModal();">
                            @foreach ($createActions as $action => $label)
                                <option value="{{ $action }}" @selected($action === $operation)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if ($isDatabase)
                        <label class="block text-sm sm:col-span-2">Create
                            <select name="creation_mode" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                <option value="with_user">Database and matching SQL user (recommended)</option>
                                <option value="database_only" @selected($databaseOnly)>Database only</option>
                            </select>
                            <span class="mt-2 block text-xs text-slate-500">The matching SQL user owns the new database. A duplicate username stops creation.</span>
                        </label>
                    @endif
                    <label data-postgresql-suffix @class(['block text-sm', 'sm:col-span-2' => ! $databaseOnly])>Name suffix
                        <input name="suffix" required maxlength="32" pattern="[a-z][a-z0-9_]{0,31}"
                            value="{{ $restore ? old('suffix') : '' }}" placeholder="shop" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        <output class="mt-2 block text-xs text-slate-500">{{ $accountId && $accounts->firstWhere('id', $accountId) ? $accounts->firstWhere('id', $accountId)->username.'_'.old('suffix') : 'Select a hosting account to preview the full name.' }}</output>
                    </label>
                    @if ($isDatabase)
                        <fieldset data-postgresql-existing @disabled(! $databaseOnly) @if (! $databaseOnly) hidden @endif>
                            <label class="block text-sm">Existing SQL user (optional)
                                <select name="existing_sql_user" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                    <option value="">None · Create database only</option>
                                    @foreach ($inventory['role_choices'] ?? [] as $role)
                                        <option value="{{ $role['name'] }}" data-owner="{{ $role['account_id'] }}"
                                            @selected($databaseOnly && old('existing_sql_user') === $role['name'])
                                            @if ((string) $accountId !== (string) $role['account_id']) disabled hidden @endif>{{ $role['name'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </fieldset>
                    @endif
                </div>
                <fieldset data-postgresql-password @disabled($databaseOnly) @if ($databaseOnly) hidden @endif>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm">Password (12–128 characters)
                            <input type="password" name="password" required minlength="12" maxlength="128" autocomplete="new-password" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                            <button type="button" class="mt-2 text-xs text-blue-600" onclick="
                                const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%+-';
                                const bytes = crypto.getRandomValues(new Uint8Array(24));
                                const password = Array.from(bytes, byte => alphabet[byte % alphabet.length]).join('');
                                this.form.elements.password.value = this.form.elements.password_confirmation.value = password;
                                const reveal = this.form.querySelector('[data-postgresql-reveal]');
                                if (this.form.elements.password.type === 'password') reveal.click();">Generate Password</button>
                            <button type="button" data-postgresql-reveal class="ml-3 mt-2 text-xs text-blue-600" onclick="
                                const password = this.form.elements.password;
                                const show = password.type === 'password';
                                password.type = show ? 'text' : 'password';
                                this.textContent = show ? 'Hide' : 'Show';">Show</button>
                        </label>
                        <label class="block text-sm">Confirm password
                            <input type="password" name="password_confirmation" required minlength="12" maxlength="128" autocomplete="new-password" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        </label>
                    </div>
                    <p class="mt-1 text-xs text-slate-600">Use 12–128 printable ASCII characters without spaces.</p>
                </fieldset>
                @if ($isDatabase)
                    <p data-postgresql-password-note @if ($databaseOnly) hidden @endif class="text-sm text-amber-800">Save the matching SQL user password before continuing. If the username already exists, choose another suffix or select Database only to use an existing user.</p>
                @endif
                <button type="submit" data-postgresql-save class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">{{ $isDatabase && ! $databaseOnly ? 'Create Database & SQL User' : $creationLabel }}</button>
            </form>
        </dialog>
    @endforeach
@endif
@if ($canCreate && $tab === 'users')
    <template id="postgresql-loopback-auth-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="operation">
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2"></div>
            <p class="text-sm text-slate-600">Applies to this login over localhost TCP. The SQL user keeps its current password and database privileges.</p>
            <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white" data-postgresql-auth-submit></button>
        </form>
    </template>
    <template id="postgresql-password-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="operation" value="change-postgresql-password">
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm">New password
                    <input type="password" name="password" required minlength="12" maxlength="128" autocomplete="new-password" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                </label>
                <label class="block text-sm">Confirm password
                    <input type="password" name="password_confirmation" required minlength="12" maxlength="128" autocomplete="new-password" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                </label>
            </div>
            <p class="text-xs text-slate-600">Use 12–128 printable ASCII characters without spaces. Update any application that connects using this login.</p>
            <div class="flex justify-start">
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Change Password</button>
            </div>
        </form>
    </template>
@endif
@if ($canCreate && $tab === 'databases')
    <template id="postgresql-connect-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4"
            onchange="
                const revoke = this.elements.operation.value === 'revoke-postgresql-connect';
                const select = this.elements.sql_user;
                const access = JSON.parse(this.dataset.access);
                for (const option of select.options) {
                    if (!option.value) continue;
                    option.hidden = option.disabled = option.dataset.account !== this.elements.hosting_account_id.value
                        || option.value === this.dataset.owner || access.includes(option.value) !== revoke;
                }
                if (select.selectedOptions[0]?.disabled) select.value = '';
                const hasChoices = Array.from(select.options).some(option => option.value &amp;&amp; !option.disabled);
                select.disabled = !hasChoices;
                this.querySelector('[data-postgresql-connect-empty]').textContent = hasChoices ? '' : revoke
                    ? 'No eligible SQL users have a direct CONNECT grant to revoke.'
                    : 'No eligible SQL users are available. Create a separate SQL user for this hosting account first.';
                this.querySelector('[data-postgresql-connect-apply]').disabled = !select.value;">
            @csrf
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <input type="hidden" name="operation">
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm">SQL User
                    <select name="sql_user" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                        <option value="">Select SQL user</option>
                        @foreach ($inventory['role_choices'] ?? [] as $role)
                            @if ($role['connect_eligible'] ?? false)
                                <option value="{{ $role['name'] }}" data-account="{{ $role['account_id'] }}">{{ $role['name'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
            </div>
            <p data-postgresql-connect-empty role="status" class="text-sm text-slate-600 empty:hidden"></p>
            <p class="text-xs text-slate-600">Changes the direct CONNECT grant for new sessions. Existing sessions, schema and table privileges, and access through other grants are unaffected.</p>
            <div class="flex justify-start">
                <button type="submit" data-postgresql-connect-apply disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Apply</button>
            </div>
        </form>
    </template>
    <template id="postgresql-schema-access-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}"
            data-postgresql-schema-preview="{{ route('admin.sql.postgresql.schema-preview', absolute: false) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="operation">
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <input type="hidden" name="preview_token">
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm">SQL User
                    <select name="sql_user" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                        <option value="">Select SQL user</option>
                        @foreach ($inventory['role_choices'] ?? [] as $role)
                            @if ($role['connect_eligible'] ?? false)
                                <option value="{{ $role['name'] }}" data-account="{{ $role['account_id'] }}">{{ $role['name'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">Schema
                    <select name="schema" required disabled class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                        <option value="">Select schema</option>
                    </select>
                </label>
                <label class="block text-sm">Access to apply
                    <select name="access_profile" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                        <option value="read_only">Read only</option>
                        <option value="read_write">Read &amp; Write</option>
                    </select>
                </label>
            </div>
            <p data-postgresql-schema-status role="status" class="text-sm text-slate-600">Choose a SQL user to load schemas.</p>
            <div data-postgresql-schema-permissions hidden class="max-h-40 overflow-auto rounded-lg border border-slate-200">
                <table class="w-full text-left text-sm">
                    <caption class="px-3 py-2 text-left font-semibold">Current table privileges</caption>
                    <thead class="bg-slate-50">
                        <tr>
                            @foreach (['Table', 'Read', 'Insert', 'Update', 'Delete'] as $heading)
                                <th scope="col" class="px-3 py-2">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <p class="text-sm text-slate-600">Changes direct SELECT, INSERT, UPDATE and DELETE grants on existing tables and USAGE on their owned sequences. Grants database CONNECT and schema USAGE. Other grants, ownership, and default privileges still apply.</p>
            <button type="submit" disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Apply Database Access</button>
        </form>
    </template>
    <template id="postgresql-ownership-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="operation" value="transfer-postgresql-ownership">
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <input type="hidden" name="current_owner">
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm">New Owner
                    <select name="sql_user" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        onchange="this.form.querySelector('[data-postgresql-ownership-submit]').disabled = !this.value;">
                        <option value="">Select SQL user</option>
                        @foreach ($inventory['role_choices'] ?? [] as $role)
                            @if ($role['connect_eligible'] ?? false)
                                <option value="{{ $role['name'] }}" data-account="{{ $role['account_id'] }}">{{ $role['name'] }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
            </div>
            <p class="text-sm text-slate-600">Current owner <strong data-postgresql-ownership-current></strong></p>
            <p data-postgresql-ownership-empty hidden class="text-sm text-slate-600">Create another SQL user under this hosting account to transfer ownership.</p>
            <p class="text-sm text-slate-600">This transfers ownership of the database itself. Existing schemas and tables keep their owners. The current login may lose its owner-derived database access.</p>
            <div class="flex justify-start">
                <button type="submit" data-postgresql-ownership-submit disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Transfer Ownership</button>
            </div>
        </form>
    </template>
@endif
@if ($canCreate && $tab === 'databases')
    <template id="postgresql-backup-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="operation" value="backup-postgresql-database">
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2"></div>
            <p class="text-sm text-slate-600">Creates a verified archive under Saved server backup in Restore Database. You can keep using the database while it runs.</p>
            <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Back Up Database</button>
        </form>
    </template>
@endif
@if ($canCreate)
    @php
        $deleteUser = $tab === 'users';
        $deleteLabel = $deleteUser ? 'Delete SQL User' : 'Delete Database';
    @endphp
    <template id="postgresql-delete-form">
        <form data-postgresql-operation method="post" action="{{ route('admin.sql.postgresql.store', absolute: false) }}" class="space-y-4"
            onsubmit="if (this.elements.confirmation.value !== 'DELETE') return false; this.querySelector('[type=submit]').disabled = true;">
            @csrf
            <input type="hidden" name="operation" value="{{ $deleteUser ? 'delete-postgresql-user' : 'delete-postgresql-database' }}">
            <input type="hidden" name="hosting_account_id">
            <input type="hidden" name="suffix">
            <p class="text-sm text-slate-600">
                @if ($deleteUser)
                    PostgreSQL checks for ownership, grants, and active sessions before deleting the login.
                @else
                    Close all connections first. ASDesk creates and verifies a backup before deleting the database.
                @endif
            </p>
            <div data-postgresql-field-grid class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm">Type <strong>DELETE</strong> to confirm
                    <input name="confirmation" required pattern="DELETE" maxlength="6" autocomplete="off" spellcheck="false"
                        class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        oninput="this.form.querySelector('[type=submit]').disabled = this.value !== 'DELETE';">
                </label>
            </div>
            <div class="flex justify-start">
                <button type="submit" disabled class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ $deleteLabel }}</button>
            </div>
        </form>
    </template>
@endif
<section class="space-y-4 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-semibold">{{ $engineName }} {{ $tab }}</h2>
        <div class="flex flex-wrap items-center gap-3">
            @if ($engine === 'postgresql')
                <a href="{{ route('admin.phpmyadmin.index', absolute: false) }}" class="text-blue-700 underline">Database Tools</a>
            @endif
            <a href="{{ route('admin.database-server.index', ['view' => 'engines'], absolute: false) }}" class="text-blue-700 underline">Engine setup and status</a>
        </div>
    </div>

    @if (!($inventory['ok'] ?? false))
        <p role="status">{{ $inventory['message'] ?? 'The database inventory service is unavailable.' }}</p>
    @elseif (!($inventory['installed'] ?? false))
        <p role="status">Install {{ $engineName }} in Database Server to continue.</p>
    @elseif (($inventory['service'] ?? null) !== 'active')
        <p role="status">The {{ $engineName }} service is inactive. Finish engine setup and start the service to continue.</p>
    @elseif (isset($inventory['read_error']))
        <p role="alert">{{ $inventory['read_error'] }}</p>
    @else
        @php
            $users = $tab === 'users';
            $base = ['engine' => 'postgresql', 'tab' => $tab];
            $columns = ['name' => $users ? 'SQL User' : 'Database', 'owner' => 'Hosting Account',
                ($users ? 'connections' : 'bytes_used') => $users ? 'Connections' : 'Storage',
                'access' => 'Direct CONNECT', 'availability' => 'Availability'];
        @endphp
        <form data-postgresql-filter method="get" action="{{ route('admin.sql.index', absolute: false) }}" class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-3 lg:flex-row">
            <input type="hidden" name="engine" value="postgresql">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <input type="hidden" name="sort" value="{{ $filters['sort'] ?? 'name' }}">
            <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
            <label class="min-w-0 flex-1" style="flex-grow: 4;">Search name
                <input type="search" name="q" value="{{ $search }}" maxlength="253" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
            </label>
            <label class="min-w-0 flex-1">Owner
                <select name="account" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                    <option value="">All owners</option>
                    @foreach ($inventoryOwners as $id => $username)
                        <option value="{{ $id }}" @selected((string) ($filters['account'] ?? '') === (string) $id)>{{ $username }}</option>
                    @endforeach
                </select>
            </label>
            <label class="min-w-0 flex-1">Availability
                <select name="state" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                    <option value="">All present resources</option>
                    <option value="managed" @selected(($filters['state'] ?? '') === 'managed')>Account-scoped</option>
                    <option value="observed" @selected(($filters['state'] ?? '') === 'observed')>Existing / Read-only</option>
                </select>
            </label>
            <div class="flex items-center justify-end gap-2 self-end">
                <noscript><button type="submit">Search</button></noscript>
                <a aria-label="Reset filters" data-postgresql-reset href="{{ route('admin.sql.index', $base, absolute: false) }}" class="inline-flex items-center justify-center whitespace-nowrap rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-blue-700">Reset</a>
            </div>
        </form>
        <p data-postgresql-feedback role="status" class="empty:hidden text-slate-600"></p>
        <div data-postgresql-results class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white p-3">
            <div class="flex flex-wrap items-center gap-3">
                <span data-postgresql-selected>0 selected</span>
                <button type="button" data-postgresql-bulk-review disabled class="rounded-lg border border-red-200 px-3 py-1.5 text-red-700 disabled:opacity-50">{{ $users ? 'Delete Selected SQL Users' : 'Delete Selected Databases' }}</button>
                <button type="button" data-postgresql-clear disabled class="text-blue-700 disabled:opacity-50">Clear selection</button>
            </div>
            <details class="relative">
                <summary class="cursor-pointer rounded-lg border border-blue-200 px-3 py-1.5 text-sm text-blue-700">{{ $users ? 'Export Database User' : 'Export Database' }}</summary>
                <div class="absolute right-0 z-10 mt-1 whitespace-nowrap rounded-lg border border-slate-200 bg-white p-1 shadow-sm">
                    @foreach (['csv' => 'CSV (.csv)', 'xlsx' => 'Excel (.xlsx)'] as $format => $label)
                        <a download data-postgresql-export="{{ $format }}"
                            href="{{ route('admin.sql.export', ['format' => $format] + $base + $filters, absolute: false) }}"
                            class="block rounded px-3 py-1.5 text-sm text-blue-700 hover:bg-blue-50">{{ $label }}</a>
                    @endforeach
                </div>
            </details>
        </div>
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr>
                        <th scope="col" class="px-3 py-2"><input type="checkbox" data-postgresql-select-all aria-label="Select all eligible rows"></th>
                        @foreach ($columns as $key => $label)
                            @php
                                $sorted = ($filters['sort'] ?? 'name') === $key;
                                $descending = ($filters['direction'] ?? 'asc') === 'desc';
                                $sort = ['sort' => $key, 'direction' => $sorted && ! $descending ? 'desc' : 'asc'];
                            @endphp
                            <th scope="col" class="p-4" aria-sort="{{ $sorted ? ($descending ? 'descending' : 'ascending') : 'none' }}">
                                <a data-postgresql-sort href="{{ route('admin.sql.index', $base + $sort + $filters, absolute: false) }}">{{ $label }} ↕</a>
                            </th>
                        @endforeach
                        <th scope="col" class="p-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($inventory['rows'] ?? [] as $row)
                        @php
                            $activeOwner = ($users ? ($row['password_eligible'] ?? false) : $canCreate)
                                ? $accounts->firstWhere('id', $row['account_id'] ?? null) : null;
                            $prefix = $activeOwner ? $activeOwner->username.'_' : '';
                            $suffix = $prefix && str_starts_with($row['name'], $prefix) ? substr($row['name'], strlen($prefix)) : '';
                            $selectable = preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $suffix);
                        @endphp
                        <tr data-postgresql-row class="cursor-pointer border-t border-slate-100 hover:bg-blue-50">
                            <td class="px-3 py-2">
                                <input type="checkbox" data-postgresql-select data-account="{{ $activeOwner?->id }}" data-suffix="{{ $suffix }}"
                                    value="{{ $row['name'] }}" aria-label="Select {{ $row['name'] }}" @disabled(! $selectable)>
                            </td>
                            <th scope="row" class="p-4">{{ $row['name'] }}</th>
                            <td class="p-4">{{ $inventoryOwners[$row['account_id'] ?? ''] ?? 'Unassigned / System' }}</td>
                            <td class="p-4">{{ $users ? ($row['connections'] ?? '—') : $row['size'] }}</td>
                            <td class="p-4">
                                @forelse ($row['access'] ?? [] as $grantee)
                                    {{ $grantee }}@if (! $users && $grantee === $row['owner']) <span class="text-xs text-slate-500">(database owner)</span>@endif{{ $loop->last ? '' : ', ' }}
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td class="p-4">{{ empty($row['account_id']) ? 'Read-only' : 'Account-scoped' }}</td>
                            <td class="p-4">
                                <button type="button" data-postgresql-open-details data-name="{{ $row['name'] }}"
                                    data-account="{{ $activeOwner?->id }}" data-suffix="{{ $suffix }}"
                                    data-owner="{{ $row['owner'] ?? '' }}" data-access="{{ json_encode($row['access'] ?? [], JSON_THROW_ON_ERROR) }}"
                                    aria-haspopup="dialog" aria-controls="postgresql-details-dialog" class="text-blue-700">
                                    {{ $selectable ? 'Details / Manage' : 'Details' }}
                                </button>
                                <template data-postgresql-details-template>
                                    <div class="space-y-1 text-slate-600">
                                        <p>Hosting account {{ $inventoryOwners[$row['account_id'] ?? ''] ?? 'Unassigned / System' }}</p>
                                        <p>{{ $users ? 'Connections' : 'Storage' }} {{ $users ? ($row['connections'] ?? '—') : $row['size'] }}</p>
                                        @if ($users)
                                            <p>{{ $row['administrator'] ? 'Superuser' : 'Login role' }}</p>
                                        @else
                                            <p>PostgreSQL owner {{ $row['owner'] }}</p>
                                            @if (isset($row['accepts_connections']))
                                                <p>{{ $row['accepts_connections'] ? 'Accepting connections' : 'Connections disabled' }}</p>
                                            @endif
                                        @endif
                                    </div>
                                    @if ($selectable)
                                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                            <label class="block text-sm">Owner
                                                <input readonly value="{{ $activeOwner->username }}" class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-1.5">
                                            </label>
                                            <label class="block text-sm">Action
                                                <select data-postgresql-manage-action class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5">
                                                    @if ($users)
                                                        <option value="change-postgresql-password" data-form="postgresql-password-form">Change Password</option>
                                                        <option value="enable-postgresql-loopback-auth" data-form="postgresql-loopback-auth-form">Enable Localhost Password Login</option>
                                                        <option value="disable-postgresql-loopback-auth" data-form="postgresql-loopback-auth-form">Disable Localhost Password Login</option>
                                                        <option value="delete-postgresql-user" data-form="postgresql-delete-form">Delete SQL User</option>
                                                    @else
                                                        <option value="grant-postgresql-connect" data-form="postgresql-connect-form">Grant CONNECT</option>
                                                        <option value="revoke-postgresql-connect" data-form="postgresql-connect-form">Revoke CONNECT</option>
                                                        <option value="change-postgresql-schema-access" data-form="postgresql-schema-access-form">Change Database Access</option>
                                                        <option value="transfer-postgresql-ownership" data-form="postgresql-ownership-form">Transfer Ownership</option>
                                                        <option value="backup-postgresql-database" data-form="postgresql-backup-form">Back Up Database</option>
                                                        <option value="delete-postgresql-database" data-form="postgresql-delete-form">Delete Database (with Backup)</option>
                                                    @endif
                                                </select>
                                            </label>
                                        </div>
                                    @endif
                                </template>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-6 text-slate-500">No matching {{ $tab }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($inventory['limited'] ?? false)
            <p class="text-slate-600">Showing the first 200 matches. Refine your filters before exporting.</p>
        @endif
        </div>
        <dialog id="postgresql-details-dialog" aria-labelledby="postgresql-details-title"
            style="--asdig-dialog-max-width: 960px;" class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="mb-4 flex items-center justify-between gap-4">
                <h2 id="postgresql-details-title" class="text-lg font-semibold"></h2>
                <button type="button" autofocus onclick="this.closest('dialog').close()" class="rounded-lg border border-slate-300 px-3 py-1.5">Close</button>
            </div>
            <div data-postgresql-details-content></div>
            <template data-postgresql-resource-field>
                <label class="block text-sm">{{ $users ? 'SQL User' : 'Database' }}
                    <input readonly class="mt-1 block w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-1.5">
                </label>
            </template>
            <div data-postgresql-manage-fields class="mt-4"></div>
        </dialog>
        <dialog data-postgresql-bulk-dialog aria-labelledby="postgresql-bulk-title"
            style="--asdig-dialog-max-width: 640px;" class="rounded-xl border border-slate-200 bg-white p-5">
            <form method="post" action="{{ route('admin.sql.postgresql.bulk-delete', absolute: false) }}" class="space-y-3">
                @csrf
                <input type="hidden" name="operation" value="{{ $users ? 'delete-postgresql-user' : 'delete-postgresql-database' }}">
                <h2 id="postgresql-bulk-title" class="text-lg font-semibold">{{ $users ? 'Delete Selected SQL Users' : 'Delete Selected Databases' }}</h2>
                <p>{{ $users ? 'A login with active sessions or dependencies will be kept.' : 'Each database requires closed connections and a verified backup before deletion.' }}</p>
                <ul data-postgresql-bulk-items class="max-h-40 list-disc overflow-auto pl-5"></ul>
                <p data-postgresql-bulk-status role="status"></p>
                <label data-postgresql-bulk-confirmation class="block">Type DELETE to confirm
                    <input name="confirm_bulk" autocomplete="off" required pattern="DELETE" class="mt-1 block rounded-lg border border-slate-300 px-3 py-1.5">
                </label>
                <div class="flex justify-end gap-2">
                    <button type="button" data-postgresql-bulk-close class="rounded-lg border border-slate-300 px-3 py-1.5">Cancel</button>
                    <button type="submit" class="rounded-lg bg-red-700 px-3 py-1.5 text-white disabled:opacity-50">Delete selected</button>
                </div>
            </form>
        </dialog>
        <template data-postgresql-operation-result>
            <div class="mt-4 space-y-3">
                <p data-postgresql-result-message role="status" tabindex="-1" class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-black"></p>
                <button type="button" hidden data-postgresql-result-done class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Done</button>
            </div>
        </template>
        <script src="{{ asset('asdesk-postgresql-workspace.js') }}?v=current-privileges-1" defer></script>
    @endif
</section>
@endsection
