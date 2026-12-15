@php
    $navigationId = ($desktopNavigation ?? false) ? 'desktop-menu-search' : 'mobile-menu-search';
@endphp
<div data-asdig-navigation class="contents">
<div class="asdig-sidebar-brand-row flex items-center justify-between pr-3">
<a href="{{ route('admin.dashboard', absolute: false) }}" aria-label="ASDesk home" class="asdig-brand flex items-center min-w-0 flex-1 gap-3 px-4 py-5">
    <img src="{{ asset('asdesk-icon.svg') }}" width="32" height="32" alt="" class="asdig-brand-icon">
    <span class="asdig-nav-label asdig-brand-expanded">
        <img src="{{ asset('asdesk-logo-color.svg') }}" width="443" height="156" alt="" class="asdig-brand-wordmark">
    </span>
</a>
    @if ($desktopNavigation ?? false)
        <button id="desktop-sidebar-toggle" type="button" aria-label="{{ \App\AdminAppearance::text('Collapse sidebar') }}" aria-controls="desktop-sidebar" aria-expanded="true" title="{{ \App\AdminAppearance::text('Collapse sidebar') }}" class="asdig-sidebar-collapse shrink-0 rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-blue-600 inline-flex">
                        <svg class="asdig-collapse-icon h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18m7-13-4 4 4 4"/></svg>
                    </button>
    @endif
</div>
<div class="asdig-sidebar-search asdig-nav-label px-4 pb-3"><label for="{{ $navigationId }}" class="sr-only">{{ \App\AdminAppearance::text('Search menu') }}</label><input id="{{ $navigationId }}" data-menu-search type="search" maxlength="100" placeholder="{{ \App\AdminAppearance::text('Search menu…') }}" autocomplete="off" class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700 focus:border-blue-500 focus:ring-blue-500"><p data-menu-empty hidden role="status" class="pt-3 text-xs text-slate-500">{{ \App\AdminAppearance::text('No matching menu items.') }}</p></div>
<nav aria-label="{{ \App\AdminAppearance::text('Main navigation') }}" class="flex-1 space-y-1 px-3 pb-4">
    <a href="{{ route('admin.dashboard', absolute: false) }}" data-menu-dashboard data-menu-label="Dashboard Home" aria-label="{{ \App\AdminAppearance::text('Dashboard') }}" title="{{ \App\AdminAppearance::text('Dashboard') }}" @if(request()->routeIs('admin.dashboard')) aria-current="page" @endif class="asdig-nav-link flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold {{ request()->routeIs('admin.dashboard') ? 'bg-blue-50 text-blue-700' : 'text-slate-600 hover:bg-slate-50' }}">
        <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
        <span class="asdig-nav-label">{{ \App\AdminAppearance::text('Dashboard') }}</span>
    </a>
    @foreach ($menuGroups as $key => $group)
        @continue(isset($group['sidebar_parent']))
        @php
            $active = $sidebarKey === $key;
            $label = \App\AdminAppearance::text($group['sidebar_label'] ?? $group['label']);
            $searchTerms = [$label, $group['label'], $group['section_label'] ?? $group['label'], ...($group['search'] ?? []), ...array_column($group['items'] ?? [], 'label')];
            $sidebarChildren = ($group['sidebar_self'] ?? true) ? [$key => $group] : [];
            foreach ($menuGroups as $childKey => $childGroup) {
                if (($childGroup['sidebar_parent'] ?? null) === $key) {
                    $sidebarChildren[$childKey] = $childGroup;
                    $searchTerms[] = $childGroup['section_label'] ?? $childGroup['label'];
                    $searchTerms = array_merge($searchTerms, $childGroup['search'] ?? [], array_column($childGroup['items'] ?? [], 'label'));
                }
            }
            if (isset($group['sidebar_order'])) {
                $orderedKeys = array_fill_keys($group['sidebar_order'], null);
                $sidebarChildren = array_replace(array_intersect_key($orderedKeys, $sidebarChildren), $sidebarChildren);
            }
        @endphp
        @if (!empty($group['sidebar_children']))
            <details class="asdig-sidebar-group" data-menu-item data-menu-key="{{ $key }}" data-menu-label="{{ $label }}" data-menu-search-terms="{{ implode(' ', $searchTerms) }}" @if ($active) open @endif>
                <summary aria-label="{{ $label }}" title="{{ $label }}" class="asdig-nav-link flex cursor-pointer items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold {{ $active ? 'bg-blue-50 text-blue-700' : 'text-slate-600 hover:bg-slate-50' }}" onclick="if (this.closest('#desktop-sidebar') &amp;&amp; document.documentElement.dataset.sidebar === 'collapsed') { event.preventDefault(); this.parentElement.open = true; document.getElementById('desktop-sidebar-toggle').click(); }">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="{{ $group['icon'] }}"/></svg>
                    <span class="asdig-nav-label flex-1">{{ $label }}</span>
                    <svg class="asdig-nav-label asdig-sidebar-chevron h-3 w-3 shrink-0" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
                </summary>
                <ul class="asdig-sidebar-children ml-5 space-y-1 border-l border-slate-200 py-2 pl-3">
                    @foreach ($sidebarChildren as $childKey => $childGroup)
                        @php
                            $childLabel = \App\AdminAppearance::text($childGroup['section_label'] ?? $childGroup['label']);
                            $childSearch = implode(' ', [$childLabel, ...($childGroup['search'] ?? []), ...array_column($childGroup['items'] ?? [], 'label')]);
                            $childActive = $workspaceKey === $childKey;
                            $childRoute = isset($childGroup['sidebar_route']) && Route::has($childGroup['sidebar_route'])
                                ? $childGroup['sidebar_route']
                                : ($childGroup['route'] ?? null);
                            $childUrl = $childRoute
                                ? route($childRoute, $childGroup['parameters'] ?? [], absolute: false)
                                : route('admin.planned-workspace', ['workspace' => $childKey], absolute: false);
                        @endphp
                        @if (!empty($childGroup['sidebar_items']))
                            <li>
                                <details class="asdig-sidebar-group" data-sidebar-child="{{ $childKey }}" data-menu-label="{{ $childLabel }}" data-menu-search-terms="{{ $childSearch }}" @if ($childActive) open @endif>
                                    <summary class="flex cursor-pointer items-center gap-2 rounded-lg px-3 py-2 text-sm {{ $childActive ? 'bg-blue-50 font-semibold text-blue-700' : 'text-slate-600 hover:bg-slate-50' }}">
                                        @include('admin-menu-icon', ['iconLabel' => $childLabel])
                                        <span class="flex-1">{{ $childLabel }}</span>
                                        <svg class="asdig-sidebar-chevron h-3 w-3 shrink-0" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
                                    </summary>
                                    <ul class="asdig-sidebar-children ml-3 space-y-1 border-l border-slate-200 pl-2">
                                        @foreach ($childGroup['items'] as $item)
                                            @php
                                                $itemLabel = \App\AdminAppearance::text($item['label']);
                                                $itemActive = request()->routeIs(...$item['matches']);
                                            @endphp
                                            <li><a data-sidebar-child="{{ $item['route'] }}" data-menu-search-terms="{{ $itemLabel }} {{ $item['label'] }}" href="{{ route($item['route'], $item['parameters'] ?? [], absolute: false) }}" @if ($itemActive) aria-current="page" @endif class="block rounded-lg px-3 py-2 text-sm {{ $itemActive ? 'bg-blue-50 font-semibold text-blue-700' : 'text-slate-600 hover:bg-slate-50' }}">{{ $itemLabel }}</a></li>
                                        @endforeach
                                    </ul>
                                </details>
                            </li>
                        @else
                        <li><a data-sidebar-child="{{ $childKey }}" @if (isset($childGroup['email_group'])) data-email-group="{{ $childGroup['email_group'] }}" @endif href="{{ $childUrl }}" @if ($childActive) aria-current="page" @endif class="block rounded-lg px-3 py-2 text-sm {{ $childActive ? 'bg-blue-50 font-semibold text-blue-700' : 'text-slate-600 hover:bg-slate-50' }}" data-menu-search-terms="{{ $childSearch }}">@include('admin-menu-icon', ['iconLabel' => $childLabel])<span>{{ $childLabel }}</span>@if (!empty($childGroup['planned'])) <span class="ml-1 text-xs">{{ \App\AdminAppearance::text('Planned') }}</span>@endif</a></li>
                        @endif
                    @endforeach
                </ul>
            </details>
        @else
        @php
            $sidebarRoute = isset($group['sidebar_route']) && Route::has($group['sidebar_route'])
                ? $group['sidebar_route']
                : ($group['route'] ?? null);
        @endphp
        <a href="{{ $sidebarRoute ? route($sidebarRoute, absolute: false) : route('admin.planned-workspace', ['workspace' => $key], absolute: false) }}" data-menu-item data-menu-key="{{ $key }}" data-menu-label="{{ $label }}" data-menu-search-terms="{{ implode(' ', $searchTerms) }}" title="{{ $label }}" aria-label="{{ $label }}" @if($active) aria-current="page" @endif class="asdig-nav-link flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold {{ $active ? 'bg-blue-50 text-blue-700' : 'text-slate-600 hover:bg-slate-50' }}">
            <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="{{ $group['icon'] }}"/></svg>
            <span class="asdig-nav-label">{{ $label }}</span>
        </a>
        @endif
    @endforeach
</nav>
<div class="asdig-sidebar-footer">
    <p class="asdig-nav-label asdig-sidebar-product">ASDesk Control Panel</p>
    <p class="asdig-nav-label">Product of <a href="https://asdig.id" target="_blank" rel="noopener" class="hover:underline focus-visible:underline">ASDIG</a></p>
    <p class="asdig-sidebar-version">v{{ config('asdesk.version') }}</p>
</div>
</div>
@once
<script src="{{ asset('asdesk-navigation.js') }}?v={{ hash_file('sha256', public_path('asdesk-navigation.js')) }}" defer></script>
@endonce
