@extends('admin-layout')
@section('title', 'PHP Settings')
@section('content')
<div data-php-page data-php-module="settings">
@include('php-tabs')
<div id="php-settings-workspace" data-section="{{ $section }}" data-status-url="{{ route('admin.php-settings.status', absolute: false) }}" data-store-url="{{ route('admin.php-settings.store', absolute: false) }}" data-csrf="{{ csrf_token() }}">
<div class="mb-6 flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-bold">{{ ['summary' => 'PHP Summary', 'information' => 'PHP Information', 'extensions' => 'Extensions & Addons', 'pools' => 'PHP-FPM Pools', 'configuration' => 'PHP Configuration Editor'][$section] }}</h1><p class="mt-2 text-sm text-slate-500">Manage installed PHP runtimes and their shared PHP-FPM defaults.</p></div><button id="php-refresh" type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-blue-700">Refresh Inventory</button></div>
<p id="php-status" role="status" aria-live="polite" class="mb-4 text-sm text-slate-600">Loading PHP inventory…</p>
<p id="php-error" role="alert" class="mb-4 rounded-lg bg-red-50 p-4 text-sm text-red-800" hidden></p>
@if ($section === 'summary')
<section class="overflow-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-left text-sm"><thead class="border-b border-slate-200 bg-slate-50 text-slate-500"><tr><th class="p-4">PHP</th><th class="p-4">Installed version</th><th class="p-4">FPM service</th><th class="p-4">Extensions</th><th class="p-4">Pools</th><th class="p-4">Configuration</th></tr></thead><tbody id="php-runtime-rows"></tbody></table></section>
<p class="mt-3 text-xs text-slate-500">Version installation, PECL installation and per-account version switching are separate operations. Change account PHP versions through Edit Account.</p>
@else
<section class="rounded-xl border border-slate-200 bg-white p-6">
<label class="block text-sm font-medium" for="php-version">PHP runtime</label><select id="php-version" class="mt-2 rounded-lg border border-slate-200 p-2" disabled><option value="">Refresh the inventory first</option></select>
<p id="php-runtime-note" class="mt-3 text-sm text-slate-600"></p>
@if ($section === 'configuration')
<p class="mt-4 rounded-lg bg-blue-50 p-4 text-sm leading-6 text-blue-800">Changes apply to every pool using this PHP version. For account-specific memory, upload and POST limits, use User Accounts → Edit Account. PHP 8.4 may also serve the ASDesk. Pool overrides, .user.ini and application settings can take precedence. The worker saves a rollback copy, tests configuration and verifies the FPM reload.</p>
<form id="php-settings-form" class="mt-5 space-y-4" hidden>
<div class="flex gap-3"><button id="php-mode-form" type="button" aria-pressed="true" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Form</button><button id="php-mode-text" type="button" aria-pressed="false" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">INI Text</button><a data-php-tab href="{{ route('admin.php-settings.index',['section'=>'configuration','editor'=>'full'],absolute:false) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Advanced php.ini</a></div>
<div id="php-form-fields" class="grid gap-4 md:grid-cols-2">
@foreach (['memory_limit' => ['Memory limit', '64M–2048M'], 'upload_max_filesize' => ['Maximum uploaded file', '1M–1024M'], 'post_max_size' => ['Maximum POST size', '1M–2048M'], 'max_execution_time' => ['Maximum execution time', '30–900 seconds'], 'max_input_time' => ['Maximum input time', '30–900 seconds'], 'max_input_vars' => ['Maximum input variables', '1000–20000']] as $key => [$label, $hint])
<label class="block text-sm">{{ $label }}<input name="{{ $key }}" required autocomplete="off" @if(in_array($key, ['memory_limit', 'upload_max_filesize', 'post_max_size'], true)) pattern="[1-9][0-9]{0,3}M" @else type="number" min="{{ $key === 'max_input_vars' ? 1000 : 30 }}" max="{{ $key === 'max_input_vars' ? 20000 : 900 }}" @endif class="mt-1 block w-full rounded-lg border border-slate-200 p-2"><span class="mt-1 block text-xs text-slate-500">{{ $hint }}</span></label>
@endforeach
@foreach (['display_errors' => 'Display errors', 'log_errors' => 'Log errors', 'expose_php' => 'Expose PHP version'] as $key => $label)
<label class="block text-sm">{{ $label }}<select name="{{ $key }}" class="mt-1 block w-full rounded-lg border border-slate-200 p-2"><option value="Off">Off</option><option value="On">On</option></select></label>
@endforeach
</div>
<div id="php-text-panel" hidden><label for="php-ini-text" class="block text-sm font-medium">Managed INI text</label><p id="php-ini-file" class="my-2 break-words text-xs text-slate-500"></p><p class="mb-3 text-sm text-slate-600">Edit the nine supported defaults as INI text. Comments and quoted values are accepted. This edits ASDesk's override file, not the complete vendor php.ini. Other directives, extension paths and INI sections are not accepted. The same bounds and rollback checks apply.</p><textarea id="php-ini-text" spellcheck="false" aria-label="Managed PHP INI text" class="w-full rounded-lg border border-slate-300 p-3 font-mono text-sm" style="min-height:300px;max-height:500px;overflow:auto" maxlength="16384"></textarea></div>
<p class="text-xs text-slate-500">Use M for size values. Memory limit must cover POST size; POST size must cover the upload size.</p>
<div class="flex flex-wrap items-center gap-3"><button id="php-review" type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Review Changes</button><button id="php-discard" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Discard Changes</button></div>
</form>
@elseif ($section === 'information')
<dl id="php-information" class="mt-5 grid gap-3 text-sm md:grid-cols-2"></dl>
<h2 class="mt-6 font-semibold">Detailed PHP information — CLI runtime</h2>
<p class="mt-2 text-xs leading-6 text-slate-500">General build information, configuration directives and module details. This is CLI phpinfo output; FPM and account pool overrides can differ. Environment and request variables are excluded.</p>
<div class="mt-3 flex flex-wrap items-end gap-3"><label class="text-sm">Search information<input id="php-info-search" type="search" placeholder="Directive, module or value…" class="mt-1 block rounded-lg border border-slate-200 p-2"></label><button id="php-info-more" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Load More</button><button id="php-info-all" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Show All</button><button id="php-info-less" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Show Less</button></div>
<p id="php-info-count" role="status" class="my-3 text-xs text-slate-500"></p>
<div class="overflow-auto rounded-lg border border-slate-200 bg-slate-50 p-4" style="max-height:500px"><pre id="php-info-output" class="whitespace-pre-wrap break-words font-mono text-xs leading-6"></pre></div>
@elseif ($section === 'extensions')
@include('php-ioncube')
<h2 class="mt-5 font-semibold">Loaded extensions</h2><p id="php-extensions" class="mt-3 break-words text-sm leading-6 text-slate-600"></p>
<h3 class="mt-5 font-semibold">Common extension checks</h3><div class="mt-3 overflow-auto" style="max-height:320px"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-slate-500"><tr><th class="p-3">Extension</th><th class="p-3">Selected CLI runtime</th></tr></thead><tbody id="php-extension-rows"></tbody></table></div><p class="mt-3 text-xs text-slate-500">Not loaded can mean absent or disabled. This check does not prove repository availability or FPM loading. Package installation and custom compilation are separate upcoming operations.</p><p class="mt-4 text-xs text-slate-500">Install supported repository extensions through Versions & Builds. Extension removal remains planned. This list shows extensions loaded by the CLI runtime.</p>
@elseif ($section === 'pools')
<div class="mt-5 overflow-auto"><table class="w-full text-left text-sm"><thead class="border-b border-slate-200 text-slate-500"><tr><th class="p-3">Pool</th><th class="p-3">User</th><th class="p-3">Process manager</th><th class="p-3">Max children</th><th class="p-3">Request timeout</th><th class="p-3">Overridden directives</th></tr></thead><tbody id="php-pools"></tbody></table></div>
<p class="mt-4 text-xs text-slate-500">Pool limits are managed through account packages and account settings. Pool overrides may differ from shared INI defaults.</p>
@endif
</section>
@endif
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Recent PHP operations</h2><div id="php-history" class="mt-3 space-y-3 overflow-auto" style="max-height:320px"></div></section>
<dialog id="php-review-dialog" style="margin:auto" class="w-full max-w-xl rounded-xl border border-slate-200 bg-white p-6 text-slate-800 backdrop:bg-slate-900/40" aria-labelledby="php-review-title">
<form id="php-confirm-form" class="space-y-4"><h2 id="php-review-title" class="text-lg font-semibold">Review PHP changes</h2><p id="php-review-impact" class="text-sm text-amber-800"></p><ul id="php-review-values" class="space-y-2 overflow-auto text-sm" style="max-height:280px"></ul><label class="flex items-start gap-2 text-sm"><input type="checkbox" id="php-acknowledge" required>I understand that all pools using this PHP version will reload.</label><div class="flex justify-end gap-3"><button id="php-review-cancel" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Back to Edit</button><button id="php-apply" type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Apply Changes</button></div></form>
</dialog>
</div>
</div>
<script src="{{ asset('asdesk-php-settings.js') }}?v={{ hash_file('sha256', public_path('asdesk-php-settings.js')) }}" defer></script>
@endsection
