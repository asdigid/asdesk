@extends('admin-layout')
@section('title', 'File Manager')
@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-semibold">File Manager</h1>
    <p class="mt-2 text-sm text-slate-600">Choose a mode. The explorer opens in a separate tab.</p>
</div>
<div class="grid gap-4 sm:grid-cols-2">
    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Normal mode</h2>
        <p class="text-sm text-slate-600">Choose a hosting account. File Manager starts in its home directory, /home/username.</p>
        <a href="{{ route('admin.file-workspace.explorer', absolute: false) }}" target="_blank" rel="noopener" class="inline-block rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Open Normal mode</a>
    </section>
    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Server mode (root)</h2>
        <p class="text-sm text-slate-600">Browse from / and manage server files as root.</p>
        <a data-file-server-access href="{{ route('admin.file-workspace.server-access', absolute: false) }}" target="_blank" rel="noopener" class="inline-block rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold">Open Server mode (root)</a>
    </section>
</div>
<dialog data-file-server-verification data-qr-script="{{ asset('asdesk-server-file-qr.js') }}" style="--asdig-dialog-max-width: 640px;" aria-labelledby="file-server-verification-title" class="rounded-xl border border-slate-200 bg-white p-5 shadow-lg backdrop:bg-slate-900/40">
    <header class="mb-4 flex items-center justify-between gap-3">
        <h2 id="file-server-verification-title" class="text-lg font-semibold">Verify Server Access</h2>
        <form method="dialog">
            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Close</button>
        </form>
    </header>
    <p data-verification-status role="status" class="text-sm text-slate-600"></p>
    <div data-verification-content></div>
    <div data-file-server-open hidden class="mt-4">
        <a href="{{ route('admin.file-workspace.explorer', ['server' => 1], absolute: false) }}" target="_blank" rel="noopener" class="inline-block rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Open Server Explorer</a>
    </div>
</dialog>
<script src="{{ asset('asdesk-file-server-launcher.js') }}?v=1" defer></script>
@endsection
