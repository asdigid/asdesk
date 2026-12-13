@extends('admin-layout')

@section('title', $engineTabs[$engine].' · Restore Database')
@section('content')
    @php
        $formats = [
            'mysql' => ['.sql,.gz,.zip', 'SQL tables and data, gzip-compressed SQL, or ZIP containing one SQL file.'],
            'postgresql' => ['.sql,.gz,.zip,.dump,.backup', 'Plain SQL or a PostgreSQL custom archive. Gzip and single-file ZIP are supported. Export plain SQL with --no-owner --no-acl and without --create.'],
            'mongodb' => ['.archive,.gz', 'A mongodump archive (.archive or .archive.gz).'],
        ];
        [$accept, $format] = $formats[$engine];
        $control = 'mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2';
    @endphp
    <h1 class="mb-4 text-2xl font-semibold">{{ $engineTabs[$engine] }}</h1>
    <div class="mb-3 flex flex-wrap items-center gap-2 border-b border-slate-200">
        <nav data-workspace-tabs aria-label="{{ $engineTabs[$engine] }} sections" class="flex flex-wrap gap-2" style="border-bottom: 0;">
            @foreach (['databases' => 'Database Manager', 'users' => 'Database Users'] as $tab => $label)
                <a href="{{ route('admin.sql.index', ['engine' => $engine, 'tab' => $tab], absolute: false) }}" class="text-sm">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span></a>
            @endforeach
            <a href="{{ route('admin.database-restore.index', ['engine' => $engine], absolute: false) }}" aria-current="page" class="text-sm">@include('admin-menu-icon', ['iconLabel' => 'Restore Database'])<span>Restore Database</span></a>
        </nav>
    </div>
    <h2 class="mb-3 text-lg font-semibold">Restore Database</h2>

    @if ($errors->any())
        <p role="alert" class="mt-4 rounded-lg bg-red-50 p-4 text-sm text-red-800">{{ $errors->first() }}</p>
    @endif

    @if ($job)
        <section class="mt-4 rounded-xl border border-slate-200 bg-white p-4" data-database-restore-status="{{ route('admin.database-restore.status', ['job' => $job], absolute: false) }}">
            <h2 class="text-sm font-semibold">Latest restore</h2>
            <p role="status" class="mt-1 text-sm text-slate-700">Checking restore status…</p>
            <noscript><a href="{{ route('admin.database-restore.status', ['job' => $job]) }}">View restore status</a></noscript>
        </section>
    @endif

    <form data-database-restore-form method="post" enctype="multipart/form-data" action="{{ route('admin.database-restore.store') }}"
          class="mt-5 space-y-5 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="engine" value="{{ $engine }}">
        <p class="text-sm text-slate-600">Restore into a new database. Assign application users and access after the restore finishes.</p>

        <fieldset class="space-y-3">
            <legend class="text-sm font-semibold">Backup source</legend>
            @if ($backups)
                <label class="block text-sm">Saved server backup
                    <select name="server_backup" class="{{ $control }}">
                        <option value="">Use an uploaded backup</option>
                        @foreach ($backups as $backup)
                            <option value="{{ $backup['key'] }}" @selected(old('server_backup') === $backup['key'])>{{ $backup['label'] }} · {{ gmdate('Y-m-d H:i', $backup['mtime']) }} UTC · {{ number_format($backup['bytes'] / 1048576, 2) }} MB</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <div data-database-restore-upload class="space-y-3">
                <label class="block text-sm">Upload backup
                    <input type="file" name="backup" accept="{{ $accept }}" class="{{ $control }}">
                    <span class="mt-1 block text-xs text-slate-500">{{ $format }} Maximum upload 64 MiB, subject to server limits.</span>
                </label>
                @if ($engine === 'mongodb')
                    <label class="block text-sm">Database name in the archive
                        <input name="source_database" maxlength="63" value="{{ old('source_database') }}" class="{{ $control }}">
                    </label>
                @endif
            </div>
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block text-sm">Hosting account
                <select name="hosting_account_id" required class="{{ $control }}">
                    <option value="">Choose an account</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}" @selected((string) old('hosting_account_id') === (string) $account->id)>{{ $account->username }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm">New database suffix
                <input name="suffix" required maxlength="32" pattern="[a-z][a-z0-9_]{0,31}" value="{{ old('suffix') }}" placeholder="restored" class="{{ $control }}">
                <output data-database-restore-destination class="mt-1 block text-xs text-slate-500"></output>
            </label>
        </div>

        <label class="block text-sm">Type RESTORE to confirm
            <input name="confirmation" required pattern="RESTORE" autocomplete="off" class="{{ $control }}">
        </label>
        <button class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">Queue Database Restore</button>
    </form>

    <script src="{{ asset('asdesk-database-restore.js') }}" defer></script>
@endsection
