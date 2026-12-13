@extends('admin-layout')
@php($extensionsOnly = $extensionsOnly ?? false)
@section('title', $extensionsOnly ? 'PHP Extensions' : 'PHP Versions & Builds')
@section('content')
<div data-php-page data-php-module="versions">
@include('php-tabs')
<div id="versions-workspace" data-releases-store="{{ route('admin.php-releases.store',absolute:false) }}" data-unified-extensions="{{ $extensionsOnly ? 'true' : 'false' }}" data-extensions-store="{{ route('admin.php-extensions.store',absolute:false) }}" data-refresh="{{ route('admin.php-settings.store',absolute:false) }}" data-status="{{ route('admin.php-versions.status',absolute:false) }}" data-store="{{ route('admin.php-versions.store',absolute:false) }}" data-csrf="{{ csrf_token() }}">
<h1 class="text-2xl font-bold">{{ $extensionsOnly ? 'PHP Extensions' : 'PHP Versions & Builds' }}</h1>
@if (!$extensionsOnly)<p class="mt-3 text-sm text-slate-600">Install a parallel PHP runtime from existing trusted AlmaLinux 9 repositories. Review exact packages first. New runtime installation and reviewed patch upgrades/downgrades use separate plans. Unrelated package changes and removals are refused. This does not select the server default or switch website PHP versions.</p>
@endif
<p id="versions-error" role="alert" class="mt-4 text-sm text-red-800" hidden></p><p id="versions-status" role="status" class="mt-4 text-sm text-slate-600">Loading runtime inventory…</p>
@if (!$extensionsOnly)
<div id="php-releases">
@include('php-releases')
<div class="mt-5 overflow-auto rounded-xl border border-slate-200 bg-white" style="max-height:420px"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-slate-500"><tr><th class="p-4">Version</th><th class="p-4">Local state</th><th class="p-4">Release / Action</th></tr></thead><tbody id="versions-rows"></tbody></table></div>
</div>
<p class="mt-4 text-sm"><a data-php-tab class="text-blue-700 underline" href="{{ route('admin.php-settings.index',['section'=>'extensions'],absolute:false) }}">Install extensions and test ionCube Loader in PHP Extensions</a></p>
@else
<section class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
<h2 class="font-semibold">PHP &amp; PECL extensions</h2>
<p class="mt-2 text-sm text-slate-600">Use green ON and red OFF switches to select changes. Nothing is applied until you click Review Changes and confirm. Missing packages are installed through a package review; installed modules can be enabled or disabled together. Changes apply to every website using the selected PHP version.</p>
<label class="mt-4 block text-sm">PHP runtime<select id="extensions-version" required class="mt-1 block rounded-lg border border-slate-200 p-2"></select></label>
@include('php-extension-controls')
<p class="mt-3 text-xs text-slate-500">PECL modules use signed Remi packages. Installation reviews exact packages and dependencies; upgrades and removals are refused. Redis and Memcached extensions are clients. Built-in modules and unsupported/custom INI layouts show their reason and remain read-only.</p>
</section>
@include('php-ioncube')

@endif
<button id="versions-open-plan" type="button" class="mt-4 rounded-lg border border-slate-200 px-4 py-2 text-sm" hidden>View Latest Installation Plan</button>
<p class="mt-5 text-sm text-slate-600">If a repository, dependency or signing key needs attention, the operation stops with a private diagnostic journal. Partial installations are retained for administrator review; automatic package removal is not attempted. No repository or signing key is added automatically. Custom source compilation and package removal remain planned.</p>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Recent PHP installation operations</h2><div id="versions-history" class="mt-3 space-y-3 overflow-auto" style="max-height:320px"></div></section>
<dialog id="versions-dialog" style="margin:auto" class="w-full max-w-4xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800" aria-labelledby="versions-title"><form id="versions-confirm" class="space-y-4"><h2 id="versions-title" class="text-lg font-semibold">Review PHP installation</h2><p id="versions-impact" class="text-sm"></p><div class="overflow-auto" style="max-height:300px"><table class="w-full text-left text-sm"><thead class="bg-slate-50"><tr><th class="p-3">Exact package</th><th class="p-3">Repository</th></tr></thead><tbody id="versions-packages"></tbody></table></div><p class="text-sm text-amber-800">Packages must match this review and pass signature checks. Existing website and default PHP selections stay unchanged. RPM package scripts run as part of installation.</p><label class="block text-sm">Type INSTALL<input id="versions-confirmation" pattern="INSTALL" required autocomplete="off" class="mt-2 block rounded-lg border border-slate-200 p-2"></label><label class="flex gap-2 text-sm"><input id="versions-ack" type="checkbox" required>I authorize installation of these additional packages and their dependencies.</label><div class="flex justify-end gap-3"><button id="versions-cancel" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">{{ $extensionsOnly ? 'Back to Extensions' : 'Back to Versions' }}</button><button id="versions-apply" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Install Reviewed Packages</button></div></form></dialog>
</div>
</div>
<script src="{{ asset('asdesk-php-versions.js') }}?v=live-inventory-1" defer></script>
@endsection
