<nav data-workspace-sections aria-label="{{ $menuGroups[$sidebarKey]['sidebar_label'] ?? $menuGroups[$sidebarKey]['label'] }} workspaces" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4">
    @foreach ($workspaceSections as $sectionKey => $sectionGroup)
        @php
            $sectionUrl = isset($sectionGroup['route'])
                ? route($sectionGroup['route'], absolute: false)
                : route('admin.planned-workspace', ['workspace' => $sectionKey], absolute: false);
        @endphp
        <a data-workspace-tab href="{{ $sectionUrl }}" @if ($sectionKey === $workspaceKey) aria-current="page" @endif class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-600">@include('admin-menu-icon', ['iconLabel' => $sectionGroup['section_label'] ?? $sectionGroup['label']])<span>{{ $sectionGroup['section_label'] ?? $sectionGroup['label'] }}</span></a>
    @endforeach
</nav>
