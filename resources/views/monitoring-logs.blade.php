@extends('admin-layout')
@section('title', $logSection['label'].' · Logs')
@section('content')
<div data-web-log-workspace class="space-y-4">
    <h1 class="sr-only">{{ $logSection['label'] }}</h1>
    @if ($logTab === 'website-logs')
        @include('web-site-logs')
    @else
        <section class="rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="monitoring-log-title">
            <h2 id="monitoring-log-title" class="text-lg font-semibold">{{ $logSection['label'] }}</h2>
            <p class="mt-2 text-sm text-slate-600">{{ $logSection['description'] }} Each snapshot contains up to 16 KiB.</p>
            <form data-web-site-operation method="post" action="{{ route('admin.monitoring.snapshot.store', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-xs font-medium text-slate-600">
                    Source
                    <select name="source" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @foreach ($logSection['sources'] as $key => $label)
                            <option value="{{ $key }}" @selected(old('source') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">View snapshot</button>
            </form>
            @error('source')
                <p role="alert" class="mt-2 text-sm text-red-800">{{ $message }}</p>
            @enderror
        </section>
    @endif
    <section data-monitoring-result hidden class="space-y-3 rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="monitoring-result-title">
        <h2 id="monitoring-result-title" data-monitoring-heading class="text-base font-semibold">Latest result</h2>
        <p data-web-log-summary role="status" class="text-sm text-slate-600"></p>
        <div data-monitoring-snapshot class="space-y-3"></div>
    </section>
    @include('web-site-progress')
</div>
<script src="{{ asset('asdesk-web-site-progress.js') }}?v=monitoring-logs-1" defer></script>
@endsection
