@php($usePhpDefaults = (bool) old('php_ini_reset', $account->php_ini === null))
<fieldset data-account-php-limits class="rounded-xl border border-slate-200 p-4" @disabled($account->status === 'suspended')>
<legend class="px-2 text-sm font-semibold">Account PHP limits</legend>
<label class="flex items-center gap-2 text-sm"><input type="hidden" name="php_ini_reset" value="0"><input data-php-defaults type="checkbox" name="php_ini_reset" value="1" @checked($usePhpDefaults)>Use standard account defaults</label>
<p class="mt-2 text-xs leading-6 text-slate-500">Uncheck to apply the values below to this account only. Custom memory must be at least 64 MB. Memory must cover POST size, and POST size must cover upload size. Shared website pools require administrator review. Reactivate suspended accounts before editing.</p>
<div class="mt-3 grid gap-3 md:grid-cols-3">
@foreach (['memory_limit' => ['Memory (MB)', 128, 64, 2048], 'post_max_size' => ['POST size (MB)', 8, 1, 1024], 'upload_max_filesize' => ['Upload size (MB)', 2, 1, 1024]] as $key => [$label, $default, $minimum, $maximum])
<label class="text-sm">{{ $label }}<input data-php-limit data-standard-value="{{ $default }}" @disabled($usePhpDefaults || $account->status === 'suspended') name="php_ini[{{ $key }}]" type="number" min="{{ $minimum }}" max="{{ $maximum }}" required value="{{ old('php_ini.'.$key, $account->php_ini[$key] ?? $default) }}" class="mt-1 block w-full rounded-lg border border-slate-300 p-2"></label>
@endforeach
</div>
<p class="mt-2 text-xs text-slate-500">Standard defaults preserve the existing 128 MB account memory limit and shared upload/POST defaults. Per-account overrides persist when switching PHP versions.</p>
</fieldset>
