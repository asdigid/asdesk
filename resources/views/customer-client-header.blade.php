@php
    $workspaceExtensions = collect(app()->tagged(\App\Contracts\CustomerWorkspaceSidebarExtension::class));
    $activeWorkspaceExtension = $workspaceExtensions->first(fn ($extension) => $extension->matchesRequest(request()));
    $headerWorkspace = $activeWorkspaceExtension?->workspaceKey() ?? 'client';
    $headerWorkspaceName = $activeWorkspaceExtension?->workspaceName() ?? 'Client Portal';
    $headerAccountName = $activeWorkspaceExtension?->displayName(auth()->user()) ?? auth()->user()->name;
    $availableWorkspaceOptions = collect(app()->tagged(\App\Contracts\WorkspaceLoginOption::class))
        ->filter(fn ($option) => $option->isAvailable())
        ->values();
    $showWorkspaceSwitcher = $availableWorkspaceOptions->isNotEmpty();
@endphp
<style>
body[data-customer-role] .customer-topbar{position:sticky;top:0;z-index:20;display:flex;align-items:center;justify-content:space-between;gap:20px;min-height:64px;margin:0 -32px;padding:12px 32px;background:var(--color-surface);border-bottom:1px solid var(--customer-border);font-size:13px}
.customer-breadcrumb{display:flex;align-items:center;gap:14px;min-width:0;color:var(--customer-muted)}
.customer-breadcrumb a{display:flex;align-items:center;text-decoration:none}.customer-breadcrumb svg{width:16px;height:16px;flex-shrink:0}.customer-breadcrumb strong{font-weight:600;color:var(--color-text)}.customer-breadcrumb .customer-breadcrumb-separator{color:var(--color-text-muted)}
.customer-topbar-actions{display:flex;align-items:center;gap:20px;flex-shrink:0}.customer-topbar-user{text-align:right;max-width:220px}.customer-topbar-user strong{display:block;font-size:13px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.customer-topbar-user small{display:block;font-size:11px;color:var(--customer-muted)}
.customer-topbar-actions form{margin:0}.customer-content .customer-topbar-actions button{padding:7px 14px;font-size:13px;color:var(--color-text-secondary);font-weight:500;background:var(--color-surface)}
.customer-header-switch{position:relative}
.customer-header-switch summary{display:flex;align-items:center;gap:6px;padding:7px 10px;border:1px solid var(--customer-border);border-radius:6px;background:var(--color-surface);color:var(--color-text-secondary);font-weight:500;cursor:pointer;list-style:none;white-space:nowrap}
.customer-header-switch summary::-webkit-details-marker{display:none}
.customer-header-switch summary svg{width:12px;height:12px}
.customer-header-switch[open] summary svg{transform:rotate(180deg)}
.customer-header-switch-menu{position:absolute;inset:calc(100% + 6px) 0 auto auto;min-width:9rem;padding:4px;border:1px solid var(--customer-border);border-radius:6px;background:var(--color-surface);color:var(--color-text)}
.customer-header-switch-menu :is(a,span){display:block;padding:6px 10px;border-radius:4px}
.customer-header-switch-menu span{background:var(--customer-soft)}
.customer-header-switch-menu a:hover{background:var(--customer-soft)}
@media(max-width:480px){.customer-topbar{flex-wrap:wrap}.customer-topbar-actions{margin-left:auto;flex-wrap:wrap;justify-content:flex-end;flex-shrink:1}}
.customer-page-heading h1{margin:0;font-size:20px;font-weight:600}.customer-page-heading p{margin:6px 0 0;color:var(--customer-muted);font-size:13px}
@media(max-width:900px){body[data-customer-role] .customer-content{padding-top:0}body[data-customer-role] .customer-topbar{margin:0 -16px;padding:12px 16px 12px 112px;min-height:64px}.customer-topbar-user{display:none}.customer-breadcrumb .customer-workspace-word,.customer-breadcrumb .customer-breadcrumb-separator{display:none}.customer-topbar-actions{gap:8px}.customer-breadcrumb{gap:10px}}
@media(max-width:420px){.customer-breadcrumb strong{max-width:90px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.customer-breadcrumb a{display:none}}
</style>
<style id="asdig-client-mobile-home">
    @media (max-width: 900px) {
        body[data-customer-role]:has([data-client-menu-icon]) .customer-topbar {
            padding-left: 64px;
            column-gap: 10px;
        }
        .customer-topbar .customer-breadcrumb > a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 32px;
            min-height: 40px;
            color: var(--customer-accent);
        }
        .customer-topbar .customer-breadcrumb > a svg { width: 18px; height: 18px; }
        .customer-topbar .customer-breadcrumb strong {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
    }
</style>
<header class="customer-topbar">
    <nav class="customer-breadcrumb" aria-label="Breadcrumb">
        <a href="{{ route($headerWorkspace.'.dashboard', absolute: false) }}" aria-label="Go to Dashboard" title="Dashboard">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z"/></svg>
        </a>
        <span class="customer-workspace-word">{{ \App\AdminAppearance::text($headerWorkspaceName) }}</span><span class="customer-breadcrumb-separator">/</span><strong aria-current="page">{{ \App\AdminAppearance::text($clientPageTitle ?? 'Dashboard') }}</strong>
    </nav>
    <div class="customer-topbar-actions">
        @if(request()->attributes->has('asdig_client_theme'))
            @include('client-appearance-controls', ['quick' => true])
        @endif
        <div class="customer-topbar-user"><strong>{{ $headerAccountName }}</strong></div>
        @if ($showWorkspaceSwitcher)
            <details class="customer-header-switch">
                <summary aria-label="{{ 'Workspace: '.ucfirst($headerWorkspace) }}">
                    {{ ucfirst($headerWorkspace) }}
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m3 6 5 5 5-5"/></svg>
                </summary>
                <nav class="customer-header-switch-menu" aria-label="Workspaces">
                    @if ($headerWorkspace !== 'client')
                        <a href="{{ route('client.dashboard', absolute: false) }}">Client</a>
                    @else
                        <span aria-current="page">Client</span>
                    @endif
                    @foreach ($availableWorkspaceOptions as $workspaceOption)
                        @php
                            $workspaceExtension = $workspaceExtensions->first(fn ($extension) => $extension->workspaceKey() === $workspaceOption->workspaceKey());
                            $canAccessWorkspace = auth()->user()->canAccessWorkspace($workspaceOption->workspaceKey());
                        @endphp
                        @if ($workspaceOption->workspaceKey() === $headerWorkspace)
                            <span aria-current="page">{{ $workspaceOption->label() }}</span>
                        @else
                            <a href="{{ route($canAccessWorkspace && $workspaceExtension ? $workspaceExtension->homeRoute() : $workspaceOption->routeName(), absolute: false) }}">{{ $workspaceOption->label() }}{{ $canAccessWorkspace ? '' : ' sign-in' }}</a>
                        @endif
                    @endforeach
                </nav>
            </details>
        @endif
        <form method="POST" action="{{ route($headerWorkspace.'.logout', absolute: false) }}">@csrf<button type="submit">{{ \App\AdminAppearance::text('Sign out') }}</button></form>
    </div>
</header>
