@php
    $menuGroups = \App\PanelFeatureSettings::adminGroups();
    $emailGroup = 'accounts';
    $emailTab = request()->query('tab', config('email-navigation.groups.accounts.default'));
    foreach (\App\PanelFeatureSettings::emailGroups() as $key => $definition) {
        if (is_string($emailTab) && isset($definition['tabs'][$emailTab])) {
            $emailGroup = $key;
        }
        $menuGroups['email-'.$key] = [
            'sidebar_parent' => 'email',
            'label' => $definition['label'],
            'route' => 'admin.email.index',
            'parameters' => ['tab' => $definition['default']],
            'search' => array_values($definition['tabs']),
            'email_group' => $key,
        ];
    }
    $enabledDatabaseEngines = $engineTabs ?? $databaseEngineTabs ?? null;
    foreach ($enabledDatabaseEngines ?: \App\DatabaseEngineSettings::tabs() as $key => $label) {
        $menuGroups['sql-'.$key] = [
            'sidebar_parent' => 'sql',
            'label' => $label,
            'route' => 'admin.sql.index',
            'parameters' => $key === 'mysql' ? [] : ['engine' => $key],
            'search' => ['Databases', 'Database Manager', 'Database Users', 'Restore Database'],
        ];
    }
    $workspaceKey = request()->routeIs('admin.planned-workspace') ? request()->route('workspace') : null;
    foreach ($menuGroups as $key => $group) {
        if (isset($group['matches']) && request()->routeIs(...$group['matches'])) {
            $workspaceKey = $key;
            break;
        }
    }
    if ($workspaceKey === 'sql') {
        $requestedEngine = request()->routeIs('admin.sql.index', 'admin.database-restore.index') ? request()->query('engine', 'mysql') : 'mysql';
        if (is_string($requestedEngine) && isset($menuGroups['sql-'.$requestedEngine])) {
            $workspaceKey = 'sql-'.$requestedEngine;
        }
    }
    if ($workspaceKey === 'email') {
        $workspaceKey = 'email-'.$emailGroup;
    }
    if ($workspaceKey === 'settings' && in_array(request()->route('section'), ['ip-manager', 'ip-nat'], true)) {
        $workspaceKey = 'networking';
    }
    $workspace = $menuGroups[$workspaceKey] ?? null;
    $sidebarKey = $workspace['sidebar_parent'] ?? $workspaceKey;
    $workspaceSections = [];
    if ($sidebarKey !== null) {
        foreach ($menuGroups as $sectionKey => $sectionGroup) {
            if (($sectionGroup['sidebar_parent'] ?? $sectionKey) === $sidebarKey) {
                $workspaceSections[$sectionKey] = $sectionGroup;
            }
        }
    }
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" data-asdig-theme="{{ request()->attributes->get('asdig_admin_theme', 'light') }}" class="h-full">
<head>
@include('asdesk-color-tokens')
    @include('asdesk-favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>@yield('title', 'Overview') · ASDesk</title>
    @include('admin-sidebar-controls')
    <style>
        [data-menu-item][hidden], [data-menu-dashboard][hidden] { display: none; }
        .asdig-sidebar-group > summary { list-style: none; }
        .asdig-sidebar-group > summary::-webkit-details-marker { display: none; }
        .asdig-sidebar-group[open] > summary .asdig-sidebar-chevron { transform: rotate(90deg); }
        @media (min-width: 1024px) {
            html[data-sidebar="collapsed"] .asdig-sidebar .asdig-sidebar-children { display: none; }
        }
        [data-workspace-tab][aria-current="page"] { background:var(--asdig-accent-soft); border-color:var(--color-blue-300); color:var(--asdig-accent); }
    </style>
    <link rel="stylesheet" href="{{ asset('asdesk-compact-admin.css') }}?v={{ hash_file('sha256', public_path('asdesk-compact-admin.css')) }}">
    <script src="{{ asset('asdesk-active-tab.js') }}?v=workspace-heading-1" defer></script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @php
        $adminTheme = request()->attributes->get('asdig_admin_theme', 'light');
    @endphp
    @if ($adminTheme !== 'light')
        <link rel="stylesheet" href="{{ asset('asdesk-admin-dark.css') }}?v={{ hash_file('sha256', public_path('asdesk-admin-dark.css')) }}" media="{{ $adminTheme === 'system' ? '(prefers-color-scheme: dark)' : 'all' }}">
    @endif
    <link rel="stylesheet" href="{{ asset('asdesk-soft-progress-navigation.css') }}?v={{ hash_file('sha256', public_path('asdesk-soft-progress-navigation.css')) }}">
    <script src="{{ asset('asdesk-server-file-verification.js') }}?v={{ hash_file('sha256', public_path('asdesk-server-file-verification.js')) }}" defer></script>
    <script src="/asdesk-workspace-tabs.js?v=backup-scheduled-ajax-2" defer></script>
    <script src="/asdesk-dns-zone-search.js?v=editor-boot-1" defer></script>
    @if ($workspaceKey === 'resellers')
        <script src="{{ asset('asdesk-reseller-list.js') }}?v=filtered-tables-1" defer></script>
        <link rel="stylesheet" href="{{ asset('asdesk-reseller-manage.css') }}?v=reseller-single-login-3">
        <script src="{{ asset('asdesk-reseller-modals.js') }}?v=reseller-single-login-3" defer></script>
        <script src="{{ asset('asdesk-reseller-ownership.js') }}?v=filtered-tables-1" defer></script>
    @endif
    {{-- ASDIG admin blue light palette v1 --}}
    @if (($adminTheme ?? request()->attributes->get('asdig_admin_theme', 'light')) !== 'dark')
        <link rel="stylesheet" href="{{ asset('asdesk-admin-blue-v1.css') }}?v={{ hash_file('sha256', public_path('asdesk-admin-blue-v1.css')) }}" media="{{ $adminTheme === 'system' ? '(prefers-color-scheme: light)' : 'all' }}">
    @endif
    @include('asdesk-theme-styles')
</head>
<body class="asdig-admin-panel min-h-screen bg-slate-50 text-slate-900 antialiased">
    <a href="#main-content" class="sr-only z-50 rounded-lg bg-blue-600 px-4 py-3 text-white focus:not-sr-only focus:fixed focus:top-3 focus:left-3">{{ \App\AdminAppearance::text('Skip to content') }}</a>
    <aside id="desktop-sidebar" class="asdig-sidebar fixed inset-y-0 left-0 z-30 hidden w-64 flex-col overflow-hidden border-r border-slate-200 bg-white lg:flex">
        @include('admin-navigation', ['desktopNavigation' => true])
    </aside>

    <dialog id="mobile-navigation" aria-label="{{ \App\AdminAppearance::text('Navigation') }}" class="fixed inset-y-0 left-0 m-0 h-dvh max-h-none w-72 max-w-[85vw] border-0 bg-white p-0 text-slate-900 shadow-xl backdrop:bg-slate-900/40 lg:hidden">
        <div class="asdig-mobile-sidebar flex min-h-full flex-col">
            <form method="dialog" class="absolute top-3 right-3"><button aria-label="{{ \App\AdminAppearance::text('Close navigation') }}" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-blue-600">✕</button></form>
            @include('admin-navigation', ['desktopNavigation' => false])
        </div>
    </dialog>

    <div id="admin-workspace-top" class="asdig-workspace flex min-h-screen flex-col lg:pl-64" tabindex="-1">
        <header class="sticky top-0 z-20 border-b border-slate-200 bg-white">
            <div class="flex min-h-20 items-center justify-between gap-4 px-5 sm:px-8 xl:px-10">
                <div class="flex items-center gap-3">
                    <button type="button" onclick="document.getElementById('mobile-navigation').showModal()" aria-label="{{ \App\AdminAppearance::text('Open navigation') }}" aria-controls="mobile-navigation" class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-blue-600 lg:hidden">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                    <div class="asdig-breadcrumb flex min-w-0 items-center gap-2 text-sm text-slate-500">
                        <a href="{{ route('admin.dashboard', absolute: false) }}" class="asdig-dashboard-shortcut"
                            aria-label="Go to Dashboard" title="Dashboard">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                <path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z"/>
                            </svg>
                        </a>
                        <span class="hidden sm:inline">Workspace <span class="mx-2 text-slate-300">/</span></span>
                        <span data-workspace-breadcrumb class="truncate font-medium text-slate-800">@yield('title', 'Overview')</span>
                    </div>
                </div>
                <div class="flex items-center gap-3 sm:gap-5">
                    <div class="hidden text-right sm:block"><p class="max-w-64 truncate text-sm font-semibold">{{ auth()->user()->name }}</p><p class="mt-0.5 text-xs text-slate-500">{{ \App\AdminAppearance::text('Administrator') }}</p></div>
                    @include('asdig-appearance-switcher')
                    <form method="POST" action="{{ route('admin.logout', absolute: false) }}">
                        @csrf
                        <button class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-600 hover:border-blue-200 hover:bg-blue-50 hover:text-blue-700 focus-visible:outline-2 focus-visible:outline-blue-600 sm:px-4">{{ \App\AdminAppearance::text('Sign out') }}</button>
                    </form>
                </div>
            </div>
        </header>

        <main id="main-content" class="w-full flex-1 px-5 py-8 sm:px-8 xl:px-10 xl:py-10">
            @php
                $showWorkspaceSections = count($workspaceSections) > 1 && empty($menuGroups[$sidebarKey]['sidebar_children']);
                $showWorkspaceTabs = !empty($workspace['items']) && empty($workspace['sidebar_items'])
                    && !request()->routeIs('admin.web-server.index', 'admin.sql.index')
                    && !$__env->hasSection('account-workspace-navigation');
                $workspaceHeading = $showWorkspaceSections ? $menuGroups[$sidebarKey] : $workspace;
                $workspaceDescription = match ($showWorkspaceSections ? $sidebarKey : $workspaceKey) {
                    'accounts' => 'Manage hosting accounts and provisioning.',
                    'packages' => 'Manage hosting packages and review account limits.',
                    'resellers' => 'Manage reseller accounts, packages, and hosting ownership.',
                    'sql', 'database-server' => 'Manage databases, database users, and server settings.',
                    'migration' => 'Review and manage hosting account migrations.',
                    'server-backups' => 'Manage server-level backups and recovery.',
                    'asdig-server-migration' => 'Verify and stage account backups for ASDesk server migration.',
                    'apps' => 'Manage application installers and plugins.',
                    'billing' => 'Manage billing settings and integrations.',
                    'help' => 'Find panel documentation and troubleshooting tools.',
                    'dns' => 'Manage DNS zones, nameservers, and replication.',
                    'account-backups' => 'Schedule account backups, create manual backups and review backup history.',
                    'restore-recovery' => 'Restore account backups and recover hosting accounts.',
                    'server' => 'Manage server identity and system settings.',
                    'security', 'ssh', 'firewall' => 'Review and manage server security controls.',
                    'services', 'monitoring' => 'Monitor server activity and manage services.',
                    'scheduled-tasks' => 'Manage root and user cron jobs.',
                    'server-maintenance' => 'Manage panel maintenance and server reboots.',
                    default => null,
                };
            @endphp
            @if (($showWorkspaceSections || $showWorkspaceTabs) && !$__env->hasSection('workspace-heading-hidden'))
                <header class="mb-6">
                    <p data-workspace-heading class="text-2xl font-semibold">{{ $workspaceHeading['sidebar_label'] ?? $workspaceHeading['label'] }}</p>
                    @if ($workspaceDescription !== null)
                        <p class="mt-2 text-sm text-slate-500">{{ $workspaceDescription }}</p>
                    @endif
                </header>
            @endif
            @if ($showWorkspaceSections)
                @include('admin-merged-workspaces')
            @endif
            @if ($showWorkspaceTabs)
                @include('admin-workspace-tabs')
            @endif
            @yield('content')
        </main>
        <footer class="asdig-workspace-footer z-20 border-t">
            <span>© {{ now()->year }} PT Asah Digital Indonesia</span>
            <div class="flex items-center gap-2">
                <a class="hover:underline focus-visible:underline" href="{{ route('admin.documentation.index', absolute: false) }}">{{ \App\AdminAppearance::text('Documentation') }}</a>
                <span aria-hidden="true">·</span>
                <a class="hover:underline focus-visible:underline" href="{{ route('admin.support.index', absolute: false) }}">{{ \App\AdminAppearance::text('Support') }}</a>
            </div>
        </footer>
        <a href="#admin-workspace-top" class="asdig-back-to-top z-20 inline-flex items-center justify-center rounded-md border focus-visible:outline-2" aria-label="{{ \App\AdminAppearance::text('Back to top') }}" title="{{ \App\AdminAppearance::text('Back to top') }}" hidden><span aria-hidden="true">↑</span></a>
    </div>
    @stack('scripts')
<link rel="stylesheet" href="{{ asset('asdesk-account-workspace.css') }}?v={{ hash_file('sha256', public_path('asdesk-account-workspace.css')) }}">
<link rel="stylesheet" href="{{ asset('asdesk-creation-flow.css') }}?v={{ hash_file('sha256', public_path('asdesk-creation-flow.css')) }}">
<script src="{{ asset('asdesk-creation-flow.js') }}?v={{ hash_file('sha256', public_path('asdesk-creation-flow.js')) }}" defer></script>
<script src="{{ asset('asdesk-password-fields.js') }}?v={{ hash_file('sha256', public_path('asdesk-password-fields.js')) }}" defer></script>
<script src="{{ asset('asdesk-discard-confirm.js') }}?v=stacked-discard-3" defer></script>
<script src="{{ asset('asdesk-content-loader.js') }}?v={{ hash_file('sha256', public_path('asdesk-content-loader.js')) }}" data-centered-tabs="{{ config('app.centered_tab_loader') ? 'true' : 'false' }}" defer></script>
<script src="{{ asset('asdesk-php-ini.js') }}?v=1" defer></script>
<script src="{{ asset('asdesk-php-workspace.js') }}?v=centered-tab-loader-1" defer></script>
<script src="{{ asset('asdesk-account-php-limits.js') }}?v=2" defer></script>
<script src="{{ asset('asdesk-account-actions.js') }}?v={{ hash_file('sha256', public_path('asdesk-account-actions.js')) }}" defer></script>

<style id="asdig-modal-size">
#restore-dialog {--asdig-dialog-max-width:960px;padding:16px!important}
#restore-dialog > .flex {gap:10px;margin-bottom:10px}
#restore-dialog #restore-dialog-title {font-size:16px;line-height:1.4}
#restore-dialog-content [data-restore-report] {margin-top:0;padding:0;border:0;border-radius:0}
#restore-dialog-content :is(h2,h3) {font-size:14px;line-height:1.4;margin-bottom:6px}
#restore-dialog-content p {font-size:12px;line-height:1.5;margin-top:5px}
#restore-dialog-content table {font-size:12px;line-height:1.4}
#restore-dialog-content :is(th,td) {padding:6px 10px;vertical-align:top}
#restore-dialog-content th {white-space:nowrap}
#restore-dialog-content td:first-child {overflow-wrap:anywhere}
#restore-dialog-content .mt-4 {margin-top:10px}
#restore-dialog-content .mt-6 {margin-top:12px}
#restore-dialog-content .border-t {padding-top:12px}
#restore-dialog-content label {font-size:12px;line-height:1.5}
#restore-dialog-content :is(input:not([type=checkbox]):not([type=hidden]),select) {box-sizing:border-box;min-height:34px;padding:6px 9px;font-size:13px}
#restore-dialog-content .grid {gap:10px 14px}
#restore-dialog-content form > * + * {margin-top:10px}

dialog[data-account-action-create] {
    --asdig-dialog-max-width: 960px;
}
dialog[data-account-action-create] > header {padding:12px 18px;gap:12px}
dialog[data-account-action-create] #asdig-action-title {font-size:18px;line-height:1.4}
dialog[data-account-action-create] #asdig-action-description {font-size:13px;margin-top:3px}
dialog[data-account-action-create] [data-action-body] {padding:16px 18px}
dialog[data-account-action-create] [data-action-message]:empty {display:none}
:is(dialog[data-account-action-create],[data-create-account-form]) section {padding:16px;border-radius:10px}
:is(dialog[data-account-action-create],[data-create-account-form]) form > * + * {margin-top:14px}
:is(dialog[data-account-action-create],[data-create-account-form]) .grid {gap:12px 16px}
:is(dialog[data-account-action-create],[data-create-account-form]) label {font-size:13px;line-height:1.4;margin-bottom:4px}
:is(dialog[data-account-action-create],[data-create-account-form]) input:not([type=checkbox]):not([type=hidden]),
:is(dialog[data-account-action-create],[data-create-account-form]) select {box-sizing:border-box;min-height:36px;height:36px;padding:6px 10px;font-size:13px;margin-top:4px}
:is(dialog[data-account-action-create],[data-create-account-form]) fieldset {padding:12px;border-radius:8px}
:is(dialog[data-account-action-create],[data-create-account-form]) legend {font-size:13px}
:is(dialog[data-account-action-create],[data-create-account-form]) h2 {font-size:14px;line-height:1.4}
:is(dialog[data-account-action-create],[data-create-account-form]) p {font-size:12px;line-height:1.5;margin-top:5px}
:is(dialog[data-account-action-create],[data-create-account-form]) .border-t {padding-top:12px}
:is(dialog[data-account-action-create],[data-create-account-form]) button {font-size:13px;padding:7px 12px}
:is(dialog[data-account-action-create],[data-create-account-form]) fieldset .mt-4 {margin-top:10px;gap:10px}
:is(dialog[data-account-action-create],[data-create-account-form]) .grid > .rounded-xl {padding:10px;border-radius:8px}
[data-create-account-form] > p {padding:10px 12px;margin:0 0 12px}

dialog:is(.asdig-creation-dialog, #web-site-progress, #csf-install-progress, [data-fix-account-dialog], #asdig-account-dialog) {
    --asdig-dialog-max-width: 960px;
}
dialog:is(#asdig-bulk-dialog, #asdig-domain-bulk-dialog, [data-sql-bulk-dialog], #sending-limit-bulk, [data-ownership-dialog], [data-review-dialog], [data-retired-confirm]) {
    --asdig-dialog-max-width: 640px;
}
dialog:is([aria-labelledby="dns-advanced-title"], [data-conf-dialog], [data-file-dialog]) {
    --asdig-dialog-max-width: 960px;
}
dialog.asdig-discard-dialog {
    width:min(94vw,var(--asdig-dialog-max-width,440px))!important;
    max-width:var(--asdig-dialog-max-width,440px)!important;
}
dialog {
    position:fixed!important;
    inset:0!important;
    transform:none!important;
    margin:auto!important;
    box-sizing:border-box!important;
    width:94vw!important;
    max-width:var(--asdig-dialog-max-width,800px)!important;
    min-width:0!important;
    height:fit-content!important;
    max-height:90vh!important;
    max-height:90dvh!important;
    overflow-y:auto!important;
}
@media(max-width:640px) {
    dialog {
        width:96vw!important;
        max-height:94vh!important;
        max-height:94dvh!important;
    }
}
</style>
</body>
</html>
