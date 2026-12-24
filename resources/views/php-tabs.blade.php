@php
$phpTabs = [
    ['Overview', 'admin.php-settings.index', ['section'=>'summary']],
    ['Versions & Builds', 'admin.php-versions.index', []],
    ['Server Default', 'admin.php-runtime.index', []],
    ['Extensions', 'admin.php-settings.index', ['section'=>'extensions']],
    ['Configuration', 'admin.php-settings.index', ['section'=>'configuration']],
    ['FPM Pools', 'admin.php-settings.index', ['section'=>'pools']],
    ['Media Tools', 'admin.php-tools.index', []],
    ['Information', 'admin.php-settings.index', ['section'=>'information']],
];
@endphp
<header class="mb-6"><p class="text-2xl font-semibold">PHP Management</p><p class="mt-2 text-sm text-slate-500">Manage PHP runtimes, extensions, and configuration.</p></header>
<nav aria-label="PHP settings tabs" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4">
@foreach($phpTabs as [$label,$route,$parameters])
@php($selected = ($route === 'admin.php-settings.index' && ($parameters['section'] ?? '') === 'configuration' && request()->routeIs('admin.php-ini.*')) || request()->routeIs($route) && (!isset($parameters['section']) || request('section','summary') === $parameters['section']))
<a data-php-tab href="{{ route($route,$parameters,absolute:false) }}" @if($selected) aria-current="page" @endif class="rounded-lg border px-3 py-2 text-sm {{ $selected ? 'border-blue-600 bg-blue-50 text-blue-700' : 'border-slate-200 bg-white text-slate-600' }}">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ $label }}</span></a>
@endforeach
</nav>

<div data-content-loader-slot></div>
