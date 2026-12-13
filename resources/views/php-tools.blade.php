@extends('admin-layout')
@section('title', 'PHP Media Tools')
@section('content')
<div data-php-page data-php-module="tools">
@include('php-tabs')
<div id="tools-workspace" data-status="{{ route('admin.php-tools.status', absolute:false) }}" data-store="{{ route('admin.php-tools.store', absolute:false) }}" data-csrf="{{ csrf_token() }}">
<h1 class="text-2xl font-bold">Media Tools</h1>
<p class="mt-3 text-sm text-slate-600">FFmpeg and FFprobe are server command-line tools used by media applications. They are shared by all PHP versions; installing them does not enable PHP process functions or change website settings.</p>
<p id="tools-error" hidden role="alert" class="mt-4 text-sm text-red-800"></p>
<section class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
<h2 class="font-semibold">FFmpeg</h2><p id="tools-status" role="status" class="mt-3 text-sm text-slate-600">Loading FFmpeg inventory…</p>
<p class="mt-3 text-sm text-slate-600">Install the EPEL ffmpeg-free package from existing trusted AlmaLinux 9 repositories. The review shows exact packages and dependencies. Codec availability depends on this distribution build. Repository setup, replacement of other FFmpeg builds, upgrades and package removals are not performed.</p>
<div class="mt-4 flex flex-wrap gap-3"><button id="tools-refresh" class="rounded-lg border border-slate-200 px-4 py-2 text-sm" type="button">Refresh Status</button><button id="tools-review" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white" type="button">Review FFmpeg Installation</button><button id="tools-open-plan" hidden class="rounded-lg border border-slate-200 px-4 py-2 text-sm" type="button">View Latest Plan</button></div>
</section>
<section class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
<h2 class="font-semibold">Available codecs</h2><label class="mt-3 block text-sm">Search codecs<input id="tools-search" type="search" placeholder="Codec name or description…" class="mt-1 block w-full rounded-lg border border-slate-200 p-2 sm:max-w-md"></label><p id="tools-count" role="status" class="mt-2 text-xs text-slate-500"></p><pre id="tools-codecs" class="mt-3 overflow-auto rounded-lg border border-slate-200 p-3 text-xs" style="max-height:400px;white-space:pre" tabindex="0" aria-label="FFmpeg codec inventory"></pre>
</section>
<section class="mt-5 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Recent media tool operations</h2><div id="tools-history" class="mt-3 space-y-3 overflow-auto" style="max-height:320px"></div></section>
<dialog id="tools-dialog" style="margin:auto" class="w-full max-w-4xl rounded-xl bg-white p-6" aria-labelledby="tools-title"><form id="tools-confirm" class="space-y-4"><h2 id="tools-title" class="text-lg font-semibold">Review FFmpeg installation</h2><p id="tools-impact" class="text-sm"></p><div class="overflow-auto" style="max-height:300px"><table class="w-full text-left text-sm"><thead class="bg-slate-50"><tr><th class="p-3">Exact package</th><th class="p-3">Repository</th></tr></thead><tbody id="tools-packages"></tbody></table></div><p class="text-sm text-amber-800">Every package must match this review and pass signature checks. RPM package scripts run during installation. A failed installation retains partial packages for review.</p><label class="block text-sm">Type INSTALL<input id="tools-confirmation" required pattern="INSTALL" autocomplete="off" class="mt-1 block rounded-lg border border-slate-200 p-2"></label><label class="flex gap-2 text-sm"><input id="tools-ack" type="checkbox" required>I authorize installation of these additional packages and dependencies.</label><div class="flex justify-end gap-3"><button id="tools-cancel" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button><button id="tools-install" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Install Reviewed Packages</button></div></form></dialog>
</div></div>
<script src="{{ asset('asdesk-php-tools.js') }}?v=live-inventory-1" defer></script>
@endsection
