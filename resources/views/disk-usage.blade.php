@extends('admin-layout')
@section('title', request()->has('details') ? 'Disk Details' : 'Disk Usage')
@section('workspace-heading-hidden', '1')
@section('content')
<div id="disk-workspace" data-details="{{ request()->has('details') ? 'true' : 'false' }}" data-status="{{ route('admin.disk-usage.status', absolute: false) }}" data-store="{{ route('admin.disk-usage.store', absolute: false) }}" data-csrf="{{ csrf_token() }}">
<div class="mb-6 flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-bold">{{ request()->has('details') ? 'Disk Details' : 'Disk Usage' }}</h1><p class="mt-2 text-sm text-slate-500">Local filesystem space and inode capacity for ASDesk storage paths.</p></div><button id="disk-refresh" type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-blue-700">Refresh Usage</button></div>
<p id="disk-error" role="alert" class="mb-4 text-sm text-red-800" hidden></p><p id="disk-status" role="status" class="mb-4 text-sm text-slate-600">Loading disk capacity…</p>
<p class="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600">These are filesystem totals, not individual directory sizes. Paths on the same filesystem share one capacity reading. Remote filesystems are not probed. Warnings start at 85% usage; 95% is critical.</p>
<label class="mb-4 block text-sm">Filter filesystems<input id="disk-search" type="search" placeholder="Mount point, device or path" class="mt-1 block rounded-lg border border-slate-200 p-2"></label>
<div class="overflow-auto rounded-xl border border-slate-200 bg-white" style="max-height:480px"><table class="w-full text-left text-sm"><thead class="sticky top-0 bg-slate-50 text-slate-500"><tr><th class="p-4">Filesystem / paths</th><th class="p-4">Total</th><th class="p-4">Used</th><th class="p-4">Available</th><th class="p-4">Space usage</th><th class="p-4">Inode usage</th><th class="p-4">Status</th></tr></thead><tbody id="disk-rows"></tbody></table></div>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Paths not checked</h2><div id="disk-unavailable" class="mt-3 space-y-3"></div></section>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Recent capacity checks</h2><div id="disk-history" class="mt-3 space-y-3 overflow-auto" style="max-height:320px"></div></section>
</div><script src="{{ asset('asdesk-disk-usage.js') }}?v=live-inventory-1" defer></script>
@endsection
