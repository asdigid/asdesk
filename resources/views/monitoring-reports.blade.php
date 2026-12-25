@extends('admin-layout')
@section('title', $heading.' · Graphs')
@section('content')
<section data-monitoring-report="{{ $logTab }}" data-csrf="{{ csrf_token() }}" class="space-y-4">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-semibold">{{ $heading }}</h1>
        <form data-report-form class="flex flex-wrap items-center gap-3">
            @if ($logTab !== 'netdata')
                <label class="text-sm">Server date
                    <select name="period" class="rounded-lg border border-slate-300 px-3 py-2">
                        <option value="sar-today">Today</option>
                        <option value="sar-yesterday">Yesterday</option>
                    </select>
                </label>
            @endif
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ $logTab === 'netdata' ? 'Check connection' : 'Load graphs' }}</button>
        </form>
    </header>
    <p data-report-status role="status" class="text-sm text-slate-600">{{ $logTab === 'netdata' ? 'Check whether the local Netdata Agent is available.' : 'Choose a date to load CPU, memory, and network history. Historical data appears after sysstat collection is enabled.' }}</p>
    <div data-report-content class="space-y-4"></div>
    @include('web-site-progress')
</section>
<script src="{{ asset('asdesk-live-inventory.js') }}" defer></script>
<script src="{{ asset('asdesk-monitoring-reports.js') }}?v={{ hash_file('sha256', public_path('asdesk-monitoring-reports.js')) }}" defer></script>
@endsection
