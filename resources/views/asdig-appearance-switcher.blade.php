<form method="POST" action="{{ route('admin.asdig-settings.appearance.update', absolute: false) }}"
    data-asdig-appearance-switcher
    data-error="{{ app()->getLocale() === 'id' ? 'Preferensi gagal disimpan. Coba lagi.' : 'Preferences could not be saved. Try again.' }}"
    class="flex min-w-0 flex-wrap items-center gap-2">
    @csrf
    <button type="button" data-appearance-lamp hidden
        aria-label="{{ app()->getLocale() === 'id' ? 'Mode gelap' : 'Dark mode' }}"
        data-title-dark="{{ app()->getLocale() === 'id' ? 'Beralih ke mode gelap' : 'Switch to dark mode' }}"
        data-title-light="{{ app()->getLocale() === 'id' ? 'Beralih ke mode terang' : 'Switch to light mode' }}"
        class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-blue-600">
        <span data-lamp-on hidden>
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="var(--color-text-muted)" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                <path d="M10 17v-1c0-1-3-2.5-3-5a5 5 0 0 1 10 0c0 2.5-3 4-3 5v1z" fill="var(--color-text)"/>
                <path d="M10 20h4"/>
            </svg>
        </span>
        <span data-lamp-off hidden>
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                <path d="M10 17v-1c0-1-3-2.5-3-5a5 5 0 0 1 10 0c0 2.5-3 4-3 5v1zM10 20h4"/>
            </svg>
        </span>
    </button>

    <label for="asdig-header-language" class="sr-only">{{ \App\AdminAppearance::text('Language') }}</label>
    <select id="asdig-header-language" name="admin_language" data-appearance-language
        title="{{ \App\AdminAppearance::text('Language') }}"
        class="rounded-lg border border-slate-200 bg-white px-2 py-2 text-sm">
        <option value="en" lang="en" @selected(app()->getLocale() === 'en')>EN</option>
        <option value="id" lang="id" @selected(app()->getLocale() === 'id')>ID</option>
    </select>
    <p role="alert" data-appearance-error hidden class="basis-full text-xs text-red-700"></p>
    <noscript><input type="hidden" name="admin_theme" value="{{ request()->attributes->get('asdig_admin_theme', 'light') }}"><button type="submit" class="rounded border border-slate-200 px-2 py-1 text-sm">{{ \App\AdminAppearance::text('Save') }}</button></noscript>
</form>
<script src="{{ asset('asdesk-appearance-switcher.js') }}?v=3" defer></script>
