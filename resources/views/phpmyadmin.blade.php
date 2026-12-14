@extends('admin-layout')

@section('title', 'Database Tools')

@section('content')
    @php
        $tools = [
            [
                'name' => 'phpMyAdmin',
                'open_label' => 'Open phpMyAdmin',
                'description' => 'Browse MySQL and MariaDB tables, run SQL, and import or export data.',
                'scope' => gethostname() === 'jkt.asdesk.web.id' ? 'Administrator access · MariaDB permissions' : 'Administrator access · All databases',
                'access' => gethostname() === 'jkt.asdesk.web.id'
                    ? 'Sign in with your MariaDB user after opening phpMyAdmin from ASDesk.'
                    : 'Uses your ASDesk administrator session. No separate database sign-in is required.',
                'url' => '/phpmyadmin/',
                'manager' => route('admin.sql.index', absolute: false),
                'manager_label' => 'MySQL Database Manager',
            ],
        ];

        $engines = \App\DatabaseEngineSettings::tabs();
        if (isset($engines['postgresql'])) {
            $tools[] = [
                'name' => 'pgAdmin 4',
                'open_label' => 'Open pgAdmin',
                'description' => 'Browse PostgreSQL schemas and tables, run SQL, and inspect database objects.',
                'scope' => 'Administrator access · PostgreSQL role permissions',
                'access' => 'Uses your ASDesk administrator session. Connect to a database with your PostgreSQL credentials.',
                'url' => '/pgadmin/',
                'manager' => route('admin.sql.index', ['engine' => 'postgresql'], absolute: false),
                'manager_label' => 'PostgreSQL Database Manager',
            ];
        }
        if (isset($engines['mongodb'])) {
            $legacyMongonaut = gethostname() === 'medina.xkar.web.id';
            $tools[] = [
                'name' => $legacyMongonaut ? 'Mongonaut' : 'MongoDB Browser',
                'open_label' => $legacyMongonaut ? 'Open Mongonaut' : 'Open MongoDB Browser',
                'description' => 'Browse MongoDB collections and query documents.',
                'scope' => $legacyMongonaut ? 'Administrator access · Read only' : 'Administrator access · MongoDB user permissions',
                'access' => $legacyMongonaut ? 'Requires your ASDesk administrator session and Mongonaut password.'
                    : 'Uses your ASDesk administrator session and the selected database user’s credentials.',
                'url' => $legacyMongonaut ? '/mongoadmin/' : route('admin.mongo-browser.index', absolute: false),
                'manager' => route('admin.sql.index', ['engine' => 'mongodb'], absolute: false),
                'manager_label' => 'MongoDB Manager',
            ];
        }
    @endphp

    <h1 class="mb-4 text-2xl font-semibold">Database Tools</h1>

    <div data-admin-database-tools-grid @class(['grid gap-4', 'lg:grid-cols-2' => count($tools) === 2, 'lg:grid-cols-3' => count($tools) === 3])>
        @foreach ($tools as $tool)
            <section data-admin-database-tool class="flex flex-col gap-4 rounded-xl border border-slate-200 bg-white p-6">
                <div>
                    <h2 class="text-lg font-semibold">{{ $tool['name'] }}</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-600">{{ $tool['description'] }}</p>
                </div>
                <div data-admin-tool-access class="rounded-lg border border-blue-100 bg-blue-50 p-4 text-sm">
                    <p class="font-semibold">{{ $tool['scope'] }}</p>
                    <p class="mt-1 leading-6 text-slate-600">{{ $tool['access'] }}</p>
                </div>
                <div data-admin-tool-actions class="flex flex-wrap gap-2">
                    <a href="{{ $tool['url'] }}" @if (isset($tool['manager'])) target="_blank" rel="noopener noreferrer" @endif class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ $tool['open_label'] }}</a>
                    @if (isset($tool['manager']))
                    <a href="{{ $tool['manager'] }}" class="rounded-lg border border-blue-200 px-4 py-2 text-sm text-blue-700">{{ $tool['manager_label'] }}</a>
                    @endif
                </div>
            </section>
        @endforeach
    </div>

    <aside class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900">
        <p><strong>Before running SQL</strong></p>
        <p>Export a backup before making changes. Use the database managers to create or delete ASDesk-managed databases and update user access.</p>
    </aside>
    <p class="mt-3 text-xs leading-6 text-slate-500">Maximum upload size: 64 MB. Sign in to ASDesk again if your administrator session expires.</p>
@endsection
