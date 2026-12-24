@extends('admin-layout')
@section('title', 'Server Default PHP')
@section('content')
<div data-php-page data-php-module="runtime">
@include('php-tabs')
<div id="cli-workspace" data-status="{{ route('admin.php-runtime.status', absolute: false) }}" data-store="{{ route('admin.php-runtime.store', absolute: false) }}" data-csrf="{{ csrf_token() }}">
<div class="flex flex-wrap items-center justify-between gap-3"><h1 class="text-2xl font-bold">Server Default PHP</h1><button id="cli-refresh" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Refresh Inventory</button></div>
<p class="mt-4 text-sm text-slate-600">Sets the managed terminal command at /usr/local/bin/php. Website PHP-FPM versions and the panel runtime are managed separately. Absolute PHP paths, aliases and custom PATH settings take precedence. Already running PHP processes keep their runtime.</p>
<p id="cli-error" role="alert" class="mt-4 text-sm text-red-800" hidden></p><p id="cli-status" role="status" class="mt-4 text-sm text-slate-600">Loading CLI runtimes…</p>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="font-semibold">Default PHP for new websites</h2>
    <p class="mt-2 text-sm text-slate-600">New primary accounts start with PHP {{ $websitePhpDefault }} unless you choose another version. Addon domains and subdomains inherit their hosting account’s PHP version.</p>
    @if (session('websitePhpStatus'))<p role="status" class="mt-3 text-sm text-green-700">{{ session('websitePhpStatus') }}</p>@endif
    @error('website_php_version')<p role="alert" class="mt-3 text-sm text-red-700">{{ $message }}</p>@enderror
    @if ($websitePhpVersions)
        <form method="POST" action="{{ route('admin.php-runtime.website-default', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
            @csrf
            <label class="block text-sm">PHP-FPM version
                <select name="website_php_version" required class="mt-2 block rounded-lg border border-slate-200 p-2">
                    <option value="">Choose an active PHP-FPM version</option>
                    @foreach ($websitePhpVersions as $version)
                        <option value="{{ $version }}" @selected(old('website_php_version', $websitePhpDefault) === $version)>PHP {{ $version }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save Website Default</button>
        </form>
    @else
        <p class="mt-3 text-sm text-amber-800">Open Versions &amp; Builds to refresh the PHP-FPM inventory, then return here.</p>
    @endif
</section>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><p id="cli-current" class="font-semibold"></p><form id="cli-form" class="mt-4 space-y-4"><label class="block text-sm">New default<select id="cli-version" class="mt-2 block rounded-lg border border-slate-200 p-2" required></select></label><button id="cli-review" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white" disabled>Review Default Change</button></form></section>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Version installation and custom builds</h2><p class="mt-3 text-sm text-slate-600">This selector uses installed, verified runtimes. Use Versions &amp; Builds to review and install additional packaged runtimes. Custom source compilation remains planned. Extension inventory is available under Extensions &amp; Addons.</p></section>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Recent CLI operations</h2><div id="cli-history" class="mt-3 space-y-3 overflow-auto" style="max-height:320px"></div></section>
<dialog id="cli-dialog" style="margin:auto" class="w-full max-w-xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800" aria-labelledby="cli-title"><form id="cli-confirm" class="space-y-4"><h2 id="cli-title" class="text-lg font-semibold">Review server CLI default</h2><p id="cli-impact" class="text-sm"></p><label class="flex gap-2 text-sm"><input id="cli-ack" type="checkbox" required>I understand that scripts using the default php command may use this runtime.</label><div class="flex justify-end gap-3"><button id="cli-cancel" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Back to Edit</button><button id="cli-apply" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Apply Default</button></div></form></dialog>
</div></div>
<script src="{{ asset('asdesk-php-runtime.js') }}?v=live-inventory-1" defer></script>
@endsection
