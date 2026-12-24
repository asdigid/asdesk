@extends('admin-layout')
@php
    $sections = ['general' => 'General Settings', 'features' => 'Features', 'outbound-mail' => 'Outbound Mail', 'security' => 'Security', 'ip-nat' => 'IP & NAT', 'ip-manager' => 'IP Manager', 'api-manager' => 'API Manager', 'themes-languages' => 'Themes & Languages'];
    $plannedSections = [];
    $planned = in_array($section, $plannedSections, true);
    $title = \App\AdminAppearance::text($sections[$section]);
    $appearanceSection = $section === 'themes-languages';
    $networkTabs = ['ip-manager' => $sections['ip-manager'], 'ip-nat' => $sections['ip-nat']];
    $networking = isset($networkTabs[$section]);
    $navigationTabs = $networking ? $networkTabs : array_diff_key($sections, $networkTabs);
    $extraTabs = $networking
        ? config('admin-navigation.networking.planned_tabs', [])
        : config('admin-navigation.settings.planned_tabs', []);
@endphp
@section('title', $title)
@section('content')
<section data-asdig-settings>
    <header class="mb-6"><p class="text-2xl font-semibold">{{ $networking ? 'Networking' : 'ASDesk Settings' }}</p><p class="mt-2 text-sm text-slate-500">{{ $networking ? 'Manage server IP addresses and network settings.' : 'Manage panel-wide settings.' }}</p></header>
    <nav aria-label="{{ \App\AdminAppearance::text($networking ? 'Networking tabs' : 'ASDesk settings tabs') }}" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4">
        @foreach($navigationTabs as $key => $label)
            <a href="{{ route('admin.asdig-settings.index', ['section' => $key], absolute: false) }}" @if($section === $key) aria-current="page" @endif class="rounded-lg border px-3 py-2 text-sm {{ $section === $key ? 'border-blue-600 bg-blue-50 text-blue-700' : 'border-slate-200 bg-white text-slate-600' }}">@include('admin-menu-icon', ['iconLabel' => $label])<span>{{ \App\AdminAppearance::text($label) }}</span>@if(in_array($key, $plannedSections, true))<span class="ml-2 text-xs">{{ \App\AdminAppearance::text('Planned') }}</span>@endif</a>
        @endforeach
        @if($networking)
            <a href="{{ route('admin.network-configuration.index', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-600">@include('admin-menu-icon', ['iconLabel' => 'Network Configuration'])<span>{{ \App\AdminAppearance::text('Network Configuration') }}</span></a>
        @endif
        @foreach ($extraTabs as $label)
            @include('admin-planned-tab', ['label' => $label, 'showMenuIcon' => true])
        @endforeach
    </nav>
    <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ $title }}</h1>
            @unless($planned || in_array($section, ['features', 'outbound-mail', 'security'], true))
            <p class="mt-2 text-sm text-slate-500">{{ \App\AdminAppearance::text('Server snapshot') }}: {{ $checkedAt ? $checkedAt.' UTC' : \App\AdminAppearance::text('Awaiting first check') }}</p>
            @endunless
        </div>
        @unless($planned || in_array($section, ['features', 'outbound-mail', 'security'], true))
        <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}">
            @csrf
            <input type="hidden" name="action" value="check">
            <button type="submit" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-blue-700 disabled:opacity-50">{{ \App\AdminAppearance::text('Check Server') }}</button>
        </form>
        @endunless
    </div>

    <p data-asdig-check-message role="status" class="mb-4 text-sm text-slate-600" hidden></p>
    @if($planned)
        <p class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">This feature is planned for a future release.</p>
    @elseif($appearanceSection)
        @include('asdig-admin-appearance')
    @elseif($section === 'general')
        @include('asdig-general-settings')
    @elseif($section === 'features')
        @include('asdig-panel-features')
    @elseif($section === 'security')
        @include('asdig-security-settings')
    @elseif($section === 'outbound-mail')
        @include('asdig-outbound-mail')
    @elseif($section === 'ip-nat')
        <div class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">{{ \App\AdminAppearance::text('Configured hosting IP') }}</h2>
            <p class="mt-2">{{ $primaryIp ?? 'Unavailable' }}</p>
            @if($network === null)
                <p class="mt-3 text-sm text-slate-600">Awaiting the next server check for local interface information.</p>
            @elseif($network['primary_is_local'])
                <p class="mt-3 text-sm text-slate-600">The configured address is assigned to a local interface.</p>
            @else
                <p class="mt-3 text-sm text-amber-800">The configured address is absent from local interfaces. Check whether your provider uses NAT or routed addresses.</p>
            @endif
            <p class="mt-3 text-sm text-slate-500">This comparison describes local address assignment. Confirm NAT and public reachability with your provider.</p>
        </div>
    @else
        @if($network === null)
            <p class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">Awaiting the next server check for the IP inventory.</p>
        @else
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-500"><tr>
                        @foreach(['Interface', 'Address / prefix', 'Family', 'Scope', 'Hosting role'] as $label)
                            <th scope="col" class="p-4">{{ \App\AdminAppearance::text($label) }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @forelse($network['addresses'] as $address)
                            <tr class="border-t border-slate-100">
                                <td class="p-4">{{ $address['interface'] }}</td>
                                <td class="p-4">{{ $address['address'] }}/{{ $address['prefix'] }}</td>
                                <td class="p-4">{{ $address['family'] }}</td>
                                <td class="p-4">{{ $address['scope'] }}</td>
                                <td class="p-4">{{ $address['configured'] ? 'Configured hosting IP' : 'Local address' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-4 text-slate-500">No assigned addresses in the snapshot.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($network['truncated'])
                <p class="mt-3 text-sm text-amber-800">Showing the first 48 addresses. Use SSH for the complete inventory.</p>
            @endif
        @endif
    @endif
</section>
<script src="{{ asset('asdesk-settings-check.js') }}?v={{ hash_file('sha256', public_path('asdesk-settings-check.js')) }}" defer></script>
@endsection
