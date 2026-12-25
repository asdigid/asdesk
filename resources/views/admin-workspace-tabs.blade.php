@php
    $workspaceItems = collect($workspace['items']);
    $tabGroups = $workspace['tab_groups'] ?? [];
    $activeGroup = $workspaceItems->firstWhere('monitoring_tab', $logTab ?? null)['tab_group'] ?? null;
@endphp
@if ($tabGroups && $activeGroup !== null)
    <nav data-workspace-tabs aria-label="Monitoring and logs categories" class="mb-4 flex flex-wrap border-b border-slate-200">
        @foreach ($tabGroups as $tabGroup)
            @php
                $first = $workspaceItems->firstWhere('tab_group', $tabGroup);
            @endphp
            <a href="{{ route($first['route'], $first['parameters'], absolute: false) }}"
                @if ($activeGroup === $tabGroup) aria-current="true" @endif
                class="text-sm">@include('admin-menu-icon', ['iconLabel' => $tabGroup])<span>{{ $tabGroup }}</span></a>
        @endforeach
    </nav>
    @php
        $workspaceItems = $workspaceItems->where('tab_group', $activeGroup);
    @endphp
@endif
<nav data-workspace-tabs aria-label="{{ $activeGroup ?? $workspace['label'] }} sections" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4">
    @foreach($workspaceItems as $item)
        @if(isset($item['route']))
            @php
                $active = request()->routeIs(...$item['matches'])
                    && (!isset($item['except']) || !request()->routeIs($item['except']))
                    && (!isset($item['sql_tab']) || $item['sql_tab'] === (request()->query('tab') === 'users' ? 'users' : 'databases'))
                    && (!isset($item['disk_details']) || $item['disk_details'] === request()->has('details'))
                    && (!isset($item['monitoring_tab']) || $item['monitoring_tab'] === ($logTab ?? null))
                    && (!isset($item['parameters']['tab']) || $item['parameters']['tab'] === ($logTab ?? request()->query('tab')))
                    && (!isset($item['email_group']) || $item['email_group'] === $emailGroup);
            @endphp
            <a data-workspace-tab
                @if(isset($item['sql_tab'])) data-sql-tab="{{ $item['sql_tab'] }}" @endif
                @if(isset($item['email_group'])) data-email-group="{{ $item['email_group'] }}" @endif
                href="{{ route($item['route'], $item['parameters'] ?? [], absolute: false) }}"
                @if($active) aria-current="page" @endif
                class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-600">@include('admin-menu-icon', ['iconLabel' => $item['label']])<span>{{ $item['label'] }}</span></a>
        @else
            @include('admin-planned-tab', ['label' => $item['label'], 'showMenuIcon' => true])
        @endif
    @endforeach
</nav>
