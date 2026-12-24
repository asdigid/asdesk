@extends('admin-layout')
@section('title', 'Scanner')
@section('content')
    @include('security-tool-tabs')
<div class="space-y-4" data-security-scan-overview>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-semibold">Scanner</h1>
        <button type="button" data-scan-refresh class="rounded-lg border border-slate-300 px-4 py-2 text-sm text-blue-700">Refresh status</button>
    </div>
    <p class="text-sm text-slate-600">Open a scanner to review its output or run a scan. Account-scoped tools show the most recent run across accounts.</p>

    <p data-scan-feedback role="status" class="text-sm text-slate-600"></p>
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-slate-600">
                <tr><th scope="col" class="p-3">Scanner</th><th scope="col" class="p-3">Reported status</th></tr>
            </thead>
            <tbody>
                @foreach ($scanners as $key => $label)
                    <tr class="border-t border-slate-100">
                        <td class="p-3"><a class="text-blue-700" data-security-tool-link href="{{ route('admin.security.'.$key) }}">{{ $label }}</a></td>
                        <td class="p-3" data-scan-status="{{ route('admin.security.scan-status', ['scanner' => $key], absolute: false) }}">Open scanner for status</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
<script src="{{ asset('asdesk-security-scan-overview.js') }}" defer></script>
@endsection
