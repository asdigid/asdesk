@php
    $isReseller = $workspaceRole === 'reseller';
    $workspaceName = \App\AdminAppearance::text($isReseller ? 'Reseller Workspace' : 'My Hosting');
@endphp
<a class="customer-skip" href="#customer-content">Skip to content</a>
<button type="button" class="customer-menu-toggle" data-client-menu-icon aria-label="Open navigation" aria-controls="customer-sidebar" aria-expanded="false">
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
</button>
<style>
    :is(.customer-sidebar, .customer-menu-toggle, .customer-sidebar-collapse) {
        --customer-accent: var(--color-link);
        --customer-soft: var(--color-active-bg);
    }

    .customer-menu-toggle[data-client-menu-icon] {
        box-sizing: border-box;
        width: 40px;
        height: 40px;
        padding: 9px;
        border-radius: 8px;
        line-height: 0;
    }
    .customer-menu-toggle[data-client-menu-icon] svg { display: block; }
</style>
<style id="asdig-client-mobile-width">
    @media (max-width: 900px) {
        body[data-customer-role] #customer-sidebar {
            box-sizing: border-box;
            width: min(20rem, 78vw) !important;
            max-width: none !important;
        }
    }
</style>
<style>
.customer-menu-planned{display:inline-block;margin-left:6px;padding:1px 5px;border:1px solid var(--color-border);border-radius:4px;background:var(--color-surface);color:var(--color-text-secondary);font-size:10px;font-weight:400}
/* Override generic header button padding and SVG sizing. */
@media(min-width:901px){
body[data-customer-role] .customer-header-left .customer-sidebar-collapse{display:inline-flex!important;align-items:center!important;justify-content:center!important;box-sizing:border-box!important;width:32px!important;min-width:32px!important;height:32px!important;min-height:32px!important;padding:0!important;line-height:1!important;gap:0!important;}
body[data-customer-role] .customer-header-left .customer-sidebar-collapse>svg{display:block!important;width:18px!important;height:18px!important;flex:none!important;margin:0!important;}
}
.customer-sidebar-collapse{display:none}.customer-menu-icon{width:17px;height:17px;flex-shrink:0;display:block}.customer-sidebar nav>a,.customer-sidebar .customer-menu-group>summary{display:flex;align-items:center;gap:11px}.customer-menu-label{flex:1;min-width:0}.customer-menu-group summary::after{margin-left:auto}.customer-header-left{display:flex;align-items:center;gap:12px;min-width:0}.customer-sidebar .customer-brand{padding-right:6px}.customer-brand-expanded{font-size:12px}
@media(min-width:901px){
.customer-sidebar-collapse{display:grid;place-items:center;position:static;width:32px;height:32px;flex-shrink:0;padding:5px;border:1px solid var(--customer-border);border-radius:6px;background:var(--color-surface);color:var(--customer-accent);cursor:pointer}.customer-sidebar-collapse svg{width:18px;height:18px}
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar{width:80px;transform:none;visibility:visible;pointer-events:auto;padding:16px 8px}
body[data-customer-role][data-sidebar-collapsed] .customer-content{margin-left:80px}
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-brand{padding:0 0 20px;justify-content:center;gap:0}
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-brand-icon{display:block}
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-brand-expanded,
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-menu-label,
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-menu-children,
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-workspace-switch,
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar summary::after{display:none!important}
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar nav>a,
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar .customer-menu-group>summary{justify-content:center;padding:12px;gap:0;min-height:42px}
body[data-customer-role][data-sidebar-collapsed] .customer-sidebar-collapse svg{transform:rotate(180deg)}
body[data-customer-role="client"][data-sidebar-collapsed] .customer-topbar{padding-left:32px}
body[data-customer-role="reseller"][data-sidebar-collapsed] .customer-header{padding-left:0}
}
</style>
<button type="button" class="customer-sidebar-collapse" aria-controls="customer-sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
<aside data-session-isolated="{{ request()->attributes->get('asdig_session_scope') === 'customer' ? '1' : '0' }}" id="customer-sidebar" class="customer-sidebar" aria-label="Workspace navigation">
    <div class="customer-drawer-brand-row">
    <a title="ASDesk" aria-label="ASDesk home" class="customer-brand" href="{{ route($isReseller ? 'reseller.dashboard' : 'client.dashboard') }}">
        <img src="data:image/svg+xml;base64,{{ base64_encode(file_get_contents(public_path('asdesk-icon.svg'))) }}" width="32" height="32" alt="" class="customer-brand-icon">
        <span class="customer-brand-expanded">
            <img src="data:image/svg+xml;base64,{{ base64_encode(file_get_contents(public_path('asdesk-logo-color.svg'))) }}" width="443" height="156" alt="" class="customer-brand-wordmark">
        </span>
    </a>
        <button type="button" class="customer-drawer-close" aria-label="Close navigation"
            onclick="const menu = document.querySelector('.customer-menu-toggle'); if (menu?.getAttribute('aria-expanded') === 'true') { menu.click(); menu.focus(); }">
            <span aria-hidden="true">×</span>
        </button>
    </div>
    <style id="asdig-client-drawer-header">
        .customer-drawer-close { display: none; }
        @media (max-width: 900px) {
            body[data-customer-role]:has(#customer-sidebar[data-open]) .customer-menu-toggle {
                visibility: hidden;
            }
            #customer-sidebar .customer-drawer-brand-row {
                display: flex; align-items: center; justify-content: space-between;
                gap: 8px; margin-bottom: 16px;
            }
            #customer-sidebar .customer-drawer-brand-row .customer-brand {
                flex: 1; min-width: 0; padding-top: 0; padding-bottom: 0;
            }
            #customer-sidebar[data-open] .customer-drawer-close {
                display: grid; place-items: center; flex: 0 0 44px;
                width: 44px; height: 44px; padding: 0; border: 0;
                background: transparent; color: var(--customer-accent);
                font-size: 26px; line-height: 1; cursor: pointer;
            }
        }
    </style>
    <nav aria-label="{{ $workspaceName }}">
        @if($isReseller)
            @php
                $resellerHome = route('reseller.dashboard', absolute: false);
                $resellerNavigation = \App\PanelFeatureSettings::resellerNavigation();
                $workspaceSection = request()->route('section');
                $accountNavActive = request()->routeIs('reseller.accounts.index', 'reseller.accounts.create', 'reseller.accounts.show', 'reseller.accounts.manage', 'reseller.accounts.edit');
                $accountGroupActive = request()->routeIs('reseller.accounts.*');
                $settingsGroupActive = in_array($workspaceSection, ['nameservers', 'ip'], true);
            @endphp
            @if ($resellerNavigation['dashboard'])<a href="{{ $resellerHome }}" data-client-dashboard title="{{ \App\AdminAppearance::text('Dashboard') }}">@include('customer-menu-icon', ['menuIconLabel' => 'Dashboard'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Dashboard') }}</span></a>@endif
            @if ($resellerNavigation['accounts'] || $resellerNavigation['packages'])
            <details class="customer-menu-group" @if($accountGroupActive) open @endif>
                <summary title="{{ \App\AdminAppearance::text('Hosting Accounts') }}">@include('customer-menu-icon', ['menuIconLabel' => 'Hosting Accounts'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Hosting Accounts') }}</span></summary>
                <div class="customer-menu-children">
                    @if ($resellerNavigation['accounts'])<a href="{{ route('reseller.accounts.index', absolute: false) }}" @if($accountNavActive) aria-current="page" @endif>
                        @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Accounts'])
                        {{ \App\AdminAppearance::text('Accounts') }}
                    </a>@endif
                    @if ($resellerNavigation['packages'])<a href="{{ route('reseller.accounts.packages', absolute: false) }}" @if(request()->routeIs('reseller.accounts.packages')) aria-current="page" @endif>
                        @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Packages'])
                        {{ \App\AdminAppearance::text('Packages') }}
                    </a>@endif
                </div>
            </details>
            @endif
            @if ($resellerNavigation['nameservers'] || $resellerNavigation['ip'])
            <details class="customer-menu-group" @if($settingsGroupActive) open @endif>
                <summary title="{{ \App\AdminAppearance::text('Hosting Settings') }}">@include('customer-menu-icon', ['menuIconLabel' => 'Account Settings'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Hosting Settings') }}</span></summary>
                <div class="customer-menu-children">
                    @if ($resellerNavigation['nameservers'])<a href="{{ route('reseller.workspace.show', 'nameservers', absolute: false) }}" @if($workspaceSection === 'nameservers') aria-current="page" @endif>
                        @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Nameservers'])
                        {{ \App\AdminAppearance::text('Nameservers') }}
                    </a>@endif
                    @if ($resellerNavigation['ip'])<a href="{{ route('reseller.workspace.show', 'ip', absolute: false) }}" @if($workspaceSection === 'ip') aria-current="page" @endif>
                        @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'IP Assignment'])
                        {{ \App\AdminAppearance::text('IP Assignment') }}
                    </a>@endif
                </div>
            </details>
            @endif
            @if ($resellerNavigation['dns'] || $reseller->allows('create'))
                @php
                    $domainsMenuActive = $workspaceSection === 'domains' || request()->routeIs('reseller.domains.*');
                    $dnsMenuActive = $workspaceSection === 'dns' || (request()->routeIs('reseller.hosting.show') && request()->query('tab', 'dns') === 'dns');
                @endphp
                <details class="customer-menu-group" @if($domainsMenuActive || $dnsMenuActive) open @endif>
                    <summary title="{{ \App\AdminAppearance::text('Domains and DNS') }}">
                        @include('customer-menu-icon', ['menuIconLabel' => 'Domains & DNS'])
                        <span class="customer-menu-label">{{ \App\AdminAppearance::text('Domains and DNS') }}</span>
                    </summary>
                    <div class="customer-menu-children">
                        <a href="{{ route('reseller.workspace.show', 'domains', absolute: false) }}" @if($domainsMenuActive) aria-current="page" @endif>
                            @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Domains'])
                            {{ \App\AdminAppearance::text('Domains') }}
                        </a>
                        @if ($resellerNavigation['dns'])
                            <a href="{{ route('reseller.workspace.show', 'dns', absolute: false) }}" @if($dnsMenuActive) aria-current="page" @endif>
                                @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'DNS'])
                                {{ \App\AdminAppearance::text('DNS Zone') }}
                            </a>
                        @endif
                    </div>
                </details>
            @endif
            @if ($resellerNavigation['ssl'])<a href="{{ route('reseller.workspace.show', 'ssl', absolute: false) }}" @if($workspaceSection === 'ssl' || (request()->routeIs('reseller.hosting.show') && request()->query('tab', 'dns') === 'ssl')) aria-current="page" @endif>@include('customer-menu-icon', ['menuIconLabel' => 'Security Center'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('SSL') }}</span></a>@endif
            @if ($resellerNavigation['backups'])<a href="{{ route('reseller.workspace.show', 'backups', absolute: false) }}" @if($workspaceSection === 'backups') aria-current="page" @endif>@include('customer-menu-icon', ['menuIconLabel' => 'Backups & Restore'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Backups & Restore') }}</span></a>@endif
            @if ($resellerNavigation['operations'])<a href="{{ route('reseller.workspace.show', 'operations', absolute: false) }}" @if($workspaceSection === 'operations') aria-current="page" @endif>@include('customer-menu-icon', ['menuIconLabel' => 'Operation History'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Operation History') }}</span></a>@endif
            @if ($resellerNavigation['support'])<a href="{{ $reseller->allows('support') ? route('reseller.support.index', absolute: false) : route('reseller.workspace.show', 'support', absolute: false) }}" @if(request()->routeIs('reseller.support.*') || $workspaceSection === 'support') aria-current="page" @endif>@include('customer-menu-icon', ['menuIconLabel' => 'Help & Support'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Support') }}</span></a>@endif
            @if ($resellerNavigation['profile'])<a href="{{ route('reseller.workspace.show', 'profile', absolute: false) }}" @if($workspaceSection === 'profile') aria-current="page" @endif>@include('customer-menu-icon', ['menuIconLabel' => 'Account Settings'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Account Settings') }}</span></a>@endif
        @else
            <a href="{{ route('client.dashboard') }}" data-client-dashboard title="Dashboard" aria-label="Dashboard">@include('customer-menu-icon', ['menuIconLabel' => 'Dashboard'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Dashboard') }}</span></a>
            <details class="customer-menu-group" @if(request()->routeIs('client.domains.*')) open @endif><summary title="Domains &amp; DNS" aria-label="Domains &amp; DNS">@include('customer-menu-icon', ['menuIconLabel' => 'Domains & DNS'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Domains & DNS') }}</span></summary><div class="customer-menu-children">
                <a data-domain-workspace="domains" href="{{ route('client.domains.index', ['workspace'=>'domains'], absolute:false) }}" @if(request()->routeIs('client.domains.*') && request('workspace','domains') === 'domains') aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Domains'])
Domains</a>
                <a data-domain-workspace="ssl" href="{{ route('client.domains.index', ['workspace'=>'ssl','tab'=>'autossl'], absolute:false) }}" @if(request()->routeIs('client.domains.*') && request('workspace') === 'ssl') aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'SSL'])
SSL</a>
                <a data-domain-workspace="dns" href="{{ route('client.domains.index', ['workspace'=>'dns','tab'=>'zones'], absolute:false) }}" @if(request()->routeIs('client.domains.*') && request('workspace') === 'dns') aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'DNS'])
DNS</a>
            </div></details>
            <details class="customer-menu-group" @if(request()->routeIs('client.databases.*')) open @endif><summary title="Databases" aria-label="Databases">@include('customer-menu-icon', ['menuIconLabel' => 'Databases'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Databases') }}</span></summary><div class="customer-menu-children">
                @foreach(\App\DatabaseEngineSettings::tabs() as $databaseEngine=>$databaseLabel)
                    <a data-database-workspace="{{ $databaseEngine }}" href="{{ route('client.databases.index',['engine'=>$databaseEngine],absolute:false) }}" @if(request()->routeIs('client.databases.index') && request('engine','mysql')===$databaseEngine) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => $databaseLabel])
{{ $databaseLabel }}</a>
                @endforeach
                <a data-database-workspace="tools" href="{{ route('client.databases.tools', absolute:false) }}" @if(request()->routeIs('client.databases.tools')) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Database Tools'])
Database Tools</a>
            </div></details>
            <details class="customer-menu-group" @if(request()->routeIs('client.email.*')) open @endif><summary title="Email" aria-label="Email">@include('customer-menu-icon', ['menuIconLabel' => 'Email Accounts'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Email') }}</span></summary><div class="customer-menu-children">
                @foreach(['accounts'=>'Mail Accounts','protection'=>'Protection','activity'=>'Activity'] as $key=>$label)
                    <a data-email-workspace="{{ $key }}" href="{{ route('client.email.index',['group'=>$key],absolute:false) }}" @if(request()->routeIs('client.email.index') && request('group','accounts')===$key) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => $label])
{{ $label }}</a>
                @endforeach
            </div></details>
            <details class="customer-menu-group" @if(request()->routeIs('client.files.*') || request()->routeIs('client.file-tools.*') || (request()->routeIs('client.management.*') && in_array(request()->route('page'),['disk','sftp']))) open @endif><summary title="File Management" aria-label="File Management">@include('customer-menu-icon', ['menuIconLabel' => 'File Management'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('File Management') }}</span></summary><div class="customer-menu-children">
                <a href="{{ route('client.file-tools.index',['page'=>'lock'],absolute:false) }}" @if(request()->routeIs('client.file-tools.*') && request()->route('page')==='lock') aria-current="page" @endif>@include('customer-secondary-menu-icon',['secondaryIconLabel'=>'File System Lock'])File System Lock</a>
                <a href="{{ route('client.file-tools.index',['page'=>'scan'],absolute:false) }}" @if(request()->routeIs('client.file-tools.*') && request()->route('page')==='scan') aria-current="page" @endif>@include('customer-secondary-menu-icon',['secondaryIconLabel'=>'Antivirus Scan'])Antivirus Scan</a>
                <a href="{{ route('client.files.index',absolute:false) }}" @if(request()->routeIs('client.files.*')) aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'File Manager'])
File Manager</a>
                <a href="{{ route('client.file-tools.index',['page'=>'ftp'],absolute:false) }}" @if(request()->routeIs('client.file-tools.*') && request()->route('page')==='ftp') aria-current="page" @endif>@include('customer-secondary-menu-icon',['secondaryIconLabel'=>'FTP Accounts'])FTP Accounts</a>
                <a href="{{ route('client.management.index',['page'=>'sftp'],absolute:false) }}" @if(request()->routeIs('client.management.*') && request()->route('page')==='sftp') aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'SFTP Accounts'])SFTP Accounts</a>
                
                <a href="{{ route('client.management.index',['page'=>'disk'],absolute:false) }}" @if(request()->routeIs('client.management.*') && request()->route('page')==='disk') aria-current="page" @endif>@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Disk Usage'])Disk Usage</a>
                <a href="{{ route('client.file-tools.index',['page'=>'logs'],absolute:false) }}" @if(request()->routeIs('client.file-tools.*') && request()->route('page')==='logs') aria-current="page" @endif>@include('customer-secondary-menu-icon',['secondaryIconLabel'=>'Log Viewer'])Log Viewer</a>
                <a href="{{ route('client.file-tools.index',['page'=>'repair'],absolute:false) }}" @if(request()->routeIs('client.file-tools.*') && request()->route('page')==='repair') aria-current="page" @endif>@include('customer-secondary-menu-icon',['secondaryIconLabel'=>'Fix Permissions'])Fix Permissions</a>
            </div></details>
            <!-- ASDIG CLIENT MANAGEMENT V1 -->
            <a href="{{ route('client.management.index',['page'=>'backup'],absolute:false) }}" @if(request()->routeIs('client.management.*') && in_array(request()->route('page'),['backup','restore'])) aria-current="page" @endif>@include('customer-menu-icon',['menuIconLabel'=>'Backup & Restore'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Backup & Restore') }}</span></a>
            <a href="{{ route('client.management.index',['page'=>'cron'],absolute:false) }}" @if(request()->routeIs('client.management.*') && request()->route('page')==='cron') aria-current="page" @endif>
                @include('customer-menu-icon', ['menuIconLabel' => 'Scheduled Tasks'])
                <span class="customer-menu-label">{{ \App\AdminAppearance::text('Scheduled Tasks') }}</span>
            </a>
            @php($securityPages = ['protection' => 'Directory Protection', 'ssh-keys' => 'SSH Keys', 'shell' => 'Shell Access'])
            <details class="customer-menu-group" @if(request()->routeIs('client.management.*') && isset($securityPages[request()->route('page')])) open @endif><summary title="Security Center" aria-label="Security Center">@include('customer-menu-icon', ['menuIconLabel' => 'Security Center'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Security Center') }}</span></summary><div class="customer-menu-children">
                @foreach($securityPages as $securityPage => $securityLabel)
                    <a href="{{ route('client.management.index',['page'=>$securityPage],absolute:false) }}" @if(request()->routeIs('client.management.*') && request()->route('page')===$securityPage) aria-current="page" @endif>
                        @include('customer-secondary-menu-icon', ['secondaryIconLabel' => $securityLabel]){{ $securityLabel }}
                    </a>
                @endforeach
            </div></details>
            <details class="customer-menu-group"><summary title="Addons" aria-label="Addons">@include('customer-menu-icon', ['menuIconLabel' => 'Addons'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Addons') }}</span></summary><div class="customer-menu-children">
                @php($appFeatures = \App\PanelFeatureSettings::current())
                @if ($appFeatures['script_installer_enabled'])
                    <a href="{{ route('client.scripts.index', absolute: false) }}" @if(request()->routeIs('client.scripts.*')) aria-current="page" @endif>
                        @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Scripts']) Script Installer
                    </a>
                @endif
                @if ($appFeatures['site_builder_enabled'])
                    <span class="customer-planned-item" aria-disabled="true">@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Site.pro Website Builder'])
                    <span>Site Builder</span><small>Next phase</small></span>
                @endif

                @if ($appFeatures['git_manager_enabled'])
                    <span class="customer-planned-item" aria-disabled="true">@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Git Manager'])
                    <span>Git Manager</span><small>Next phase</small></span>
                @endif
                <span class="customer-planned-item" aria-disabled="true">@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Cloudflare'])
<span>Cloudflare</span><small>Planned</small></span>
                <span class="customer-planned-item" aria-disabled="true">@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Node.js Apps'])
<span>Node.js Apps</span><small>Planned</small></span>
                <span class="customer-planned-item" aria-disabled="true">@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Tomcat Manager'])
<span>Tomcat Manager</span><small>Planned</small></span>
            </div></details>
            <a href="{{ route('client.settings.index',absolute:false) }}" @if(request()->routeIs('client.settings.*') && !in_array(request()->query('view'), ['documentation', 'troubleshooting', 'support', 'about'], true)) aria-current="page" @endif>
                @include('customer-menu-icon', ['menuIconLabel' => 'Account Settings'])
                <span class="customer-menu-label">{{ \App\AdminAppearance::text('Account Settings') }}</span>
            </a>
            <details class="customer-menu-group" @if(request()->routeIs('client.support.*') || (request()->routeIs('client.settings.index') && in_array(request()->query('view'), ['documentation', 'troubleshooting', 'support', 'about'], true))) open @endif><summary title="Help & Support" aria-label="Help & Support">@include('customer-menu-icon', ['menuIconLabel' => 'Help & Support'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Help & Support') }}</span></summary><div class="customer-menu-children">
                <a href="{{ route('client.settings.index', ['view' => 'documentation'], absolute: false) }}" @if(request()->routeIs('client.settings.index') && request()->query('view') === 'documentation') aria-current="page" @endif>
                    @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Documentation'])Documentation
                </a>
                <a href="{{ route('client.settings.index', ['view' => 'troubleshooting'], absolute: false) }}" @if(request()->routeIs('client.settings.index') && request()->query('view') === 'troubleshooting') aria-current="page" @endif>
                    @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Troubleshooting & Repair'])Troubleshooting &amp; Repair
                </a>
                <a href="{{ route('client.support.index', absolute: false) }}" @if(request()->routeIs('client.support.*') || (request()->routeIs('client.settings.index') && request()->query('view') === 'support')) aria-current="page" @endif>
                    @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Support'])Support
                </a>
                <a href="{{ route('client.settings.index', ['view' => 'about'], absolute: false) }}" @if(request()->routeIs('client.settings.index') && request()->query('view') === 'about') aria-current="page" @endif>
                    @include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'About & Version'])About &amp; Version
                </a>
            </div></details>
            @if($canOpenReseller)
                <details class="customer-menu-group"><summary title="Reseller" aria-label="Reseller">@include('customer-menu-icon', ['menuIconLabel' => 'Reseller'])<span class="customer-menu-label">{{ \App\AdminAppearance::text('Reseller') }}</span></summary><div class="customer-menu-children">
                    <a href="{{ route('reseller.dashboard') }}">@include('customer-secondary-menu-icon', ['secondaryIconLabel' => 'Manage'])
Manage</a>
                </div></details>
            @endif
        @endif
    </nav>
    @php($workspaceAccounts = $dashboard['choices'] ?? collect())
    @if (!$isReseller && $workspaceAccounts->count() > 1)
        <details class="customer-workspace-switch">
            <summary>
                <strong>Hosting accounts</strong>
                <svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
            </summary>
            @foreach ($workspaceAccounts as $account)
                <a href="{{ route('client.dashboard', ['account' => $account->id, 'period' => $dashboard['period']], absolute: false) }}" @if($account->id === $dashboard['account']->id) aria-current="true" @endif>{{ $account->primary_domain }}</a>
            @endforeach
        </details>
    @endif
        <footer class="customer-sidebar-footer">
            <p class="customer-sidebar-product">{{ $isReseller ? 'ASDesk Reseller Workspace' : 'ASDesk Client Portal' }}</p>
            <p class="customer-sidebar-maker">Product of ASDIG</p>
            <p class="customer-sidebar-version">v{{ config('asdesk.version') }}</p>
        </footer>
</aside>

<!-- ASDIG REMAINING CLIENT FILE TOOLS V1 -->

<style data-client-sidebar-compact>
@media(min-width:901px){
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-sidebar{width:208px;padding:14px 10px 0}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-content{margin-left:208px}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-sidebar nav{gap:2px}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-sidebar nav>a,
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-menu-group>summary{min-height:36px;padding:8px 10px;gap:10px}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-menu-children{gap:1px;margin:2px 5px 5px 15px;padding-left:9px}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-sidebar nav .customer-menu-children>a{min-height:32px;padding:6px 7px}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-sidebar .customer-brand{padding-bottom:16px}
body[data-customer-role]:not([data-sidebar-collapsed]) .customer-workspace-switch{margin-top:20px;padding:12px;gap:6px}
}
</style>

<style data-client-typography-parity>
body[data-customer-role="client"]{
 --client-type-body:14px;
 --client-type-meta:var(--text-xs,.75rem);
 font-family:var(--font-sans,'Instrument Sans',ui-sans-serif,system-ui,sans-serif);
 font-size:var(--client-type-body);line-height:1.25rem;
 -webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale;
}
body[data-customer-role] .customer-sidebar :is(nav>a,.customer-menu-group>summary,.customer-menu-children>a,.customer-planned-item){font-family:var(--font-sans,'Instrument Sans',ui-sans-serif,system-ui,sans-serif);font-size:14px!important;line-height:1.25rem;font-weight:500}
body[data-customer-role] .customer-sidebar :is(a[aria-current],summary[aria-current]){font-weight:600}
body[data-customer-role="client"] .customer-sidebar :is(.customer-brand small,.customer-workspace-switch small){font-size:var(--client-type-meta)!important;line-height:1rem}
body[data-customer-role="client"] :is(.customer-content,dialog){font-family:inherit;font-size:var(--client-type-body);line-height:1.25rem}
body[data-customer-role="client"] .customer-content h1{font-size:20px!important;line-height:1.3;font-weight:600;letter-spacing:-.018em}
body[data-customer-role="client"] :is(.customer-content,dialog) h2{font-size:16px!important;line-height:1.4;font-weight:600}
body[data-customer-role="client"] :is(.customer-content,dialog) :is(h3,h4){font-size:var(--client-type-body)!important;line-height:1.4;font-weight:600}
body[data-customer-role="client"] :is(.customer-content,dialog) :is(label,button,select,input:not([type=checkbox]):not([type=radio]),textarea){font-size:var(--client-type-body)!important;line-height:1.25rem;font-family:inherit}
body[data-customer-role="client"] :is(.client-mail-tabs,.client-db-tabs,.client-domain-tabs,[data-workspace-tabs],[data-customer-tabs])>a{font-size:var(--client-type-body)!important;line-height:1.25rem}
body[data-customer-role="client"] :is(.customer-content,dialog) table :is(td,th){font-size:var(--client-type-body)!important;line-height:1.25rem}
body[data-customer-role="client"] :is(.customer-content,dialog) :is(table th,small,dt,.client-mail-note,.client-domain-note,.client-db-note,.client-mail-pagination,.client-domain-pagination){font-size:var(--client-type-meta)!important;line-height:1.25rem}
body[data-customer-role="client"] :is(pre,code,textarea[data-advanced-editor],textarea[name=zone_text]){font-family:ui-monospace,SFMono-Regular,Consolas,monospace!important}
@media(max-width:700px){
body[data-customer-role="client"] :is(.customer-content,dialog) :is(input:not([type=checkbox]):not([type=radio]),select,textarea){font-size:1rem!important}
}
body[data-customer-role="client"] :is(.customer-content,dialog) table :is(strong,b){font-weight:500}
body[data-customer-role="client"] :is(.customer-content,dialog) button{font-size:13px!important;line-height:18px;font-weight:600!important}
body[data-customer-role="client"] .customer-content :is(.client-mail-heading,.client-domain-heading,.client-db-heading)>div>p{font-size:12px;line-height:18px}
</style>
