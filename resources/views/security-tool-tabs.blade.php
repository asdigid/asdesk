@php
    $limits = ['resource-limits' => 'Resource Limits & Cgroups', 'user-limits' => 'User Limits'];
    $scannerTabs = [
        'scan-overview' => 'Overview',
        'malware-scanner' => 'Malware Scanner',
        'rkhunter' => 'RKHunter',
        'lynis' => 'Lynis',
        'symlink-scanner' => 'Symlink Scanner',
    ];
    $isLimits = request()->routeIs('admin.security.resource-limits', 'admin.security.user-limits');
    $isScanner = request()->routeIs(...array_map(fn (string $key): string => 'admin.security.'.$key, array_keys($scannerTabs)));
@endphp
@if ($isLimits || $isScanner)
    <nav data-workspace-tabs aria-label="{{ $isLimits ? 'Limits' : 'Scanner' }} tabs" class="mb-5 flex flex-wrap gap-2">
        @foreach ($isLimits ? $limits : $scannerTabs as $key => $label)
            <a data-workspace-tab href="{{ route('admin.security.'.$key, absolute: false) }}"
                @if (request()->routeIs('admin.security.'.$key)) aria-current="page" @endif
                class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-600">{{ $label }}</a>
        @endforeach
    </nav>
@endif
