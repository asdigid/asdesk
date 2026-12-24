@php
    $appearanceTheme = request()->attributes->get('asdig_client_theme', 'light');
    $appearanceLanguage = app()->getLocale();
    $appearanceRoute = collect(app()->tagged(\App\Contracts\WorkspaceAppearanceExtension::class))
        ->map(fn ($extension) => $extension->updateRouteName(request()))
        ->first(fn ($routeName) => is_string($routeName) && $routeName !== '')
        ?? 'client.settings.update';
@endphp
<form data-client-appearance-form data-quick="{{ $quick ? 'true' : 'false' }}"
    data-error="{{ __('asdig-client::appearance.failed') }}"
    action="{{ route($appearanceRoute, absolute: false) }}" method="POST">
    @csrf
    <input type="hidden" name="action" value="appearance">
    @if($quick)
        <input type="hidden" name="client_theme" value="{{ $appearanceTheme }}">
        <button type="button" data-client-theme-toggle aria-pressed="false" hidden
            aria-label="{{ \App\AdminAppearance::text('Toggle theme') }}"
            title="{{ \App\AdminAppearance::text('Toggle theme') }}"
            data-title-dark="{{ \App\AdminAppearance::text('Switch to dark mode') }}"
            data-title-light="{{ \App\AdminAppearance::text('Switch to light mode') }}">
        <span data-client-lamp-on hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="var(--color-text-muted)" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                <path d="M10 17v-1c0-1-3-2.5-3-5a5 5 0 0 1 10 0c0 2.5-3 4-3 5v1z" fill="var(--color-text)"/>
                <path d="M10 20h4"/>
            </svg>
        </span>
        <span data-client-lamp-off hidden>
            <svg  viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                <path d="M10 17v-1c0-1-3-2.5-3-5a5 5 0 0 1 10 0c0 2.5-3 4-3 5v1zM10 20h4"/>
            </svg>
        </span>
        <span class="customer-theme-tooltip" role="tooltip">{{ \App\AdminAppearance::text('Toggle theme') }}</span>
        </button>
    @else
    <label>
        <span>{{ __('asdig-client::appearance.theme') }}</span>
        <select name="client_theme" required>
            @foreach(\App\AdminAppearance::THEMES as $choice)
                <option value="{{ $choice }}" @selected($appearanceTheme === $choice)>{{ __('asdig-client::appearance.'.$choice) }}</option>
            @endforeach
        </select>
    </label>
    @endif
    <label @class(['customer-language-select' => $quick])>
        <span @class(['sr-only' => $quick])>{{ __('asdig-client::appearance.language') }}</span>
        <select name="client_language">
            <option value="en" lang="en" @selected($appearanceLanguage === 'en')>{{ $quick ? 'EN' : 'English' }}</option>
            <option value="id" lang="id" @selected($appearanceLanguage === 'id')>{{ $quick ? 'ID' : 'Bahasa Indonesia' }}</option>
        </select>
        @if($quick)
            <svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
        @endif
    </label>
    @if(!$quick)
        <p>{{ __('asdig-client::appearance.coverage') }}</p>
        <button class="cs-primary" type="submit">{{ __('asdig-client::appearance.save') }}</button>
    @endif
    <p role="status" data-client-appearance-status hidden></p>
</form>
