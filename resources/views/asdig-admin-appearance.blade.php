@php($appearanceText = \App\AdminAppearance::text(...))

@if (session('asdig_appearance_saved'))
    <p role="status" class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">{{ $appearanceText('Preferences saved.') }}</p>
@endif

@if ($errors->adminAppearance->any())
    <ul role="alert" class="mb-4 list-inside list-disc rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-900">
        @foreach ($errors->adminAppearance->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
@endif

<form method="POST" action="{{ route('admin.asdig-settings.appearance.update', absolute: false) }}" class="space-y-5">
    @csrf
    <div class="grid gap-4 md:grid-cols-2">
        <fieldset class="rounded-xl border border-slate-200 bg-white p-5">
            <legend class="px-1 text-base font-semibold">{{ $appearanceText('Theme') }}</legend>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach (['light' => 'Light', 'dark' => 'Dark', 'system' => 'System'] as $value => $label)
                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-3 text-sm has-checked:border-blue-600">
                        <input type="radio" name="admin_theme" value="{{ $value }}" required
                            @checked(old('admin_theme', request()->attributes->get('asdig_admin_theme', 'light')) === $value)>
                        {{ $appearanceText($label) }}
                    </label>
                @endforeach
            </div>
            <p class="mt-3 text-sm text-slate-500">{{ $appearanceText('System follows your device appearance.') }}</p>
        </fieldset>

        <div class="rounded-xl border border-slate-200 bg-white p-5">
            <label for="admin-language" class="block text-base font-semibold">{{ $appearanceText('Language') }}</label>
            <select id="admin-language" name="admin_language" class="mt-3 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm sm:w-auto">
                <option value="en" lang="en" @selected(old('admin_language', app()->getLocale()) === 'en')>English</option>
                <option value="id" lang="id" @selected(old('admin_language', app()->getLocale()) === 'id')>Bahasa Indonesia</option>
            </select>
            <p class="mt-3 text-sm text-slate-500">{{ $appearanceText('Labels that are still being translated appear in English.') }}</p>
        </div>
    </div>
    <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ $appearanceText('Save preferences') }}</button>
</form>
