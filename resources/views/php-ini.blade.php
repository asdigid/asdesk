@extends('admin-layout')
@section('title', 'PHP Configuration Editor')
@section('content')
<div data-php-page data-php-module="ini">
@include('php-tabs')
<div id="php-ini-workspace" data-csrf="{{ csrf_token() }}" data-status="{{ route('admin.php-settings.status',absolute:false) }}" data-store="{{ route('admin.php-ini.store',absolute:false) }}">
<h1 class="text-2xl font-bold">PHP Configuration Editor</h1>
<p class="mt-2 text-sm text-slate-500">Manage PHP runtime settings and edit vendor configuration files.</p>
<nav aria-label="Configuration editor modes" class="mt-4 flex flex-wrap gap-3"><a data-php-tab href="{{ route('admin.php-settings.index',['section'=>'configuration'],absolute:false) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Managed Settings</a><a data-php-tab aria-current="page" href="{{ route('admin.php-settings.index',['section'=>'configuration','editor'=>'full'],absolute:false) }}" class="rounded-lg border border-blue-600 bg-blue-50 px-4 py-2 text-sm text-blue-700">Advanced php.ini</a></nav>
<h2 class="mt-5 text-lg font-semibold">Advanced php.ini Editor</h2>
<p class="mt-3 text-sm text-slate-600">Edit the complete vendor php.ini for an installed, active PHP runtime. Comments and formatting are preserved. This affects all websites using the runtime; php.d files and pool overrides can take precedence. PHP 8.4 may also serve this panel.</p>
<p class="mt-3 text-sm text-amber-800">Extension and preload directives are protected. Change code-loading settings through trusted package management. Saving creates a private recovery backup, tests PHP-FPM configuration, reloads FPM and verifies runtime health. These checks do not prove application compatibility.</p>
<p id="ini-error" role="alert" class="mt-4 text-sm text-red-800" hidden></p>
<p id="ini-status" role="status" class="mt-4 text-sm text-slate-600">Loading PHP runtimes…</p>
<div class="mt-4 flex flex-wrap items-end gap-3"><label class="text-sm">PHP runtime<select id="ini-version" class="mt-1 block rounded-lg border border-slate-200 p-2"></select></label><button id="ini-open" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-blue-700">Open Complete php.ini</button><a data-php-tab href="{{ route('admin.php-settings.index',['section'=>'configuration'],absolute:false) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Managed Editor</a></div>
<section id="ini-editor-panel" class="mt-5 rounded-xl border border-slate-200 bg-white p-5" hidden>
<p id="ini-path" class="mb-3 break-words font-mono text-xs text-slate-500"></p>
<label for="ini-content" class="mb-2 block text-sm font-medium">Complete php.ini content</label>
<div class="mb-3 flex flex-wrap items-end gap-3"><label for="ini-search" class="text-sm">Find in php.ini<input id="ini-search" type="search" placeholder="e.g. upload_max_filesize" autocomplete="off" class="mt-1 block rounded-lg border border-slate-300 p-2"></label><label class="flex items-center gap-2 py-2 text-sm"><input id="ini-search-case" type="checkbox">Match case</label><button id="ini-search-prev" type="button" class="rounded-lg border px-3 py-2 text-sm">Previous</button><button id="ini-search-next" type="button" class="rounded-lg border px-3 py-2 text-sm">Next</button><button id="ini-search-clear" type="button" class="rounded-lg border px-3 py-2 text-sm">Clear Search</button><span id="ini-search-count" role="status" class="py-2 text-xs text-slate-500"></span></div>
<textarea id="ini-content" wrap="off" spellcheck="false" maxlength="262144" class="w-full rounded-lg border border-slate-300 p-3 font-mono text-sm leading-6" style="min-height:480px;max-height:65vh;overflow:auto"></textarea>
<p id="ini-size" class="mt-2 text-xs text-slate-500"></p>
<div class="mt-4 flex gap-3"><button id="ini-review" type="button" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Review File Changes</button><button id="ini-discard" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Discard Changes</button></div>
</section>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Recent PHP configuration operations</h2><div id="ini-history" class="mt-3 space-y-3 overflow-auto" style="max-height:300px"></div></section>
<dialog id="ini-dialog" style="margin:auto" class="w-full max-w-4xl rounded-xl bg-white p-6" aria-labelledby="ini-title"><form id="ini-confirm">
<h2 id="ini-title" class="text-lg font-semibold">Review complete php.ini replacement</h2>
<p id="ini-impact" class="my-3 text-sm text-amber-800"></p>
<div class="grid gap-3 md:grid-cols-2"><div><h3 class="text-sm font-semibold">Current file</h3><pre id="ini-before" class="mt-2 overflow-auto whitespace-pre rounded-lg border p-3 font-mono text-xs" style="max-height:280px"></pre></div><div><h3 class="text-sm font-semibold">Proposed file</h3><pre id="ini-after" class="mt-2 overflow-auto whitespace-pre rounded-lg border p-3 font-mono text-xs" style="max-height:280px"></pre></div></div>
<label class="mt-4 block text-sm">Type SAVE<input id="ini-confirmation" required pattern="SAVE" autocomplete="off" class="mt-1 block rounded-lg border p-2"></label>
<label class="mt-3 flex gap-2 text-sm"><input id="ini-ack" type="checkbox" required>I authorize replacing this php.ini and reloading its FPM service.</label>
<div class="mt-4 flex justify-end gap-3"><button id="ini-cancel" type="button" class="rounded-lg border px-4 py-2 text-sm">Back to Edit</button><button id="ini-apply" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save php.ini and Reload FPM</button></div>
</form></dialog>
</div></div>
<script src="{{ asset('asdesk-php-ini-editor.js') }}?v={{ hash_file('sha256', public_path('asdesk-php-ini-editor.js')) }}" defer></script>
@endsection
