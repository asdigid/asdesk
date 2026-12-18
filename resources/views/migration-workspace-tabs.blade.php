<nav class="mb-4 flex flex-wrap gap-1 border-b border-slate-200" aria-label="Migration tools">
    @foreach (['overview' => ['admin.migration.index', 'Overview'], 'cwp' => ['admin.migration.cwp', 'CWP Migration'], 'cpanel' => ['admin.migration.cpanel', 'cPanel Migration']] as $key => [$route, $label])
        <a href="{{ route($route, absolute: false) }}" @if ($selectedMigration === $key) aria-current="page" @endif
            @class(['border-b-2 px-4 py-2 text-sm', 'border-blue-700 font-semibold text-blue-700' => $selectedMigration === $key, 'border-transparent' => $selectedMigration !== $key])>{{ $label }}</a>
    @endforeach
</nav>
