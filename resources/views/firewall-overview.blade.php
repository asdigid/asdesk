@extends('admin-layout')
@section('title', 'Firewall Manager')
@section('content')
<div class="space-y-5" data-firewall-overview>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Firewall Manager</h1>
            <p class="mt-1 text-sm text-slate-600">Firewalld and ModSecurity</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" data-firewall-refresh class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Refresh status</button>
            <a data-security-tool-link href="{{ route('admin.security.modsecurity') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-blue-700">ModSecurity</a>
        </div>
    </div>
    <p data-firewall-feedback role="status" class="text-sm text-slate-600"></p>
    <p data-firewall-waf class="text-sm text-slate-600"></p>
    <div class="grid items-start gap-6 xl:grid-cols-2">
        <section class="min-w-0 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Open TCP / UDP ports</h2>
            <p class="text-xs text-slate-600">Explicit inbound zone ports and ASDesk port rules. Service definitions and outbound policy are outside this inventory.</p>
            <p class="text-xs text-slate-600" data-firewall-ports-status></p>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['tcp' => 'TCP', 'udp' => 'UDP'] as $protocol => $label)
                    <div class="min-w-0">
                        <h3 class="border-b-2 border-blue-600 pb-2 text-sm font-semibold text-blue-700">{{ $label }} protocol</h3>
                        <ul data-firewall-ports="{{ $protocol }}" class="mt-2 space-y-1 rounded-lg bg-slate-50 p-3 text-sm"></ul>
                    </div>
                @endforeach
            </div>
            <a data-security-tool-link href="{{ route('admin.security.firewall-rules') }}" class="block rounded-lg border border-slate-200 px-4 py-2 text-center text-sm text-blue-700">Manage port rules</a>
        </section>
        <section class="min-w-0 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">IP Access Control</h2>
            <label class="sr-only" for="firewall-access-search">Search IP access rules</label>
            <input id="firewall-access-search" data-firewall-search type="search" placeholder="Search IP address, zone, port, or protocol" class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
            <p class="text-xs text-slate-600" data-firewall-access-status></p>
            @foreach (['saved' => 'Allowlist', 'trial' => 'Temporary allow rules'] as $group => $label)
                <details open class="rounded-lg border border-slate-200">
                    <summary class="cursor-pointer bg-slate-50 px-3 py-2 text-sm font-semibold">{{ $label }}</summary>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead><tr>@foreach (['Source IP / CIDR', 'Zone', 'Port / protocol', 'State'] as $heading)<th scope="col" class="p-2">{{ $heading }}</th>@endforeach</tr></thead>
                            <tbody data-firewall-access="{{ $group }}"></tbody>
                        </table>
                    </div>
                </details>
            @endforeach
            <a data-security-tool-link href="{{ route('admin.security.access-rules') }}" class="block rounded-lg border border-slate-200 px-4 py-2 text-center text-sm text-blue-700">Manage IP access rules</a>
        </section>
    </div>
    @foreach (['firewall-rules', 'modsecurity', 'access-rules'] as $section)
        <span hidden data-firewall-section="{{ $section }}" data-url="{{ route('admin.security.firewall-status', ['section' => $section], absolute: false) }}"></span>
    @endforeach
</div>
<script src="{{ asset('asdesk-firewall-overview.js') }}" defer></script>
@endsection
