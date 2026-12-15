@php
    $features = \App\PanelFeatureSettings::current();
    $availableNextPhaseFields = \App\PanelFeatureSettings::availableNextPhaseFields();
    $resellerSwitchAvailable = \Illuminate\Support\Facades\Schema::hasColumn(\App\PanelFeatureSettings::TABLE, 'resellers_enabled');
    $available = \Illuminate\Support\Facades\Schema::hasTable(\App\PanelFeatureSettings::TABLE);
    $featureGroups = [
        'Optional features' => [
            'mailing_lists_enabled' => ['Mailing List', 'Allow administrators and eligible clients to manage mailing lists in ASDesk. Existing lists continue delivering mail when turned off.'],
            'sogo_enabled' => ['SOGo', 'Allow browser access to SOGo.'],
            'webmail_lite_enabled' => ['WebMail Lite', 'Allow browser access to WebMail Lite.'],
            'snappymail_enabled' => ['SnappyMail', 'Allow browser access to SnappyMail.'],
            'resellers_enabled' => ['Reseller workspace', 'Allow reseller access and show reseller navigation. Turning this off preserves existing resellers, linked logins, and assigned accounts.'],
            'apps_enabled' => ['Apps & Plugins overview', 'Show the Apps & Plugins overview in Admin. The switches below control each feature independently.'],
        ],
        'Next phase' => [
            'billing_enabled' => ['Billing', 'Show the planned Billing workspace. Billing and WHMCS are deferred.'],
            'script_installer_enabled' => ['Script Installer', 'Allow access to the WordPress installer and installation history in Admin and Client. Existing sites continue running when switched off.'],
            'site_builder_enabled' => ['Site Builder', 'Show the planned Site Builder entry in Admin and Client. No builder is available yet.'],
            'git_manager_enabled' => ['Git Manager', 'Show the planned Git Manager entry in Admin and Client.'],
            'streaming_services_enabled' => ['Streaming Services', 'Show the planned Streaming Services entry in Admin.'],
            'plugin_manager_enabled' => ['Plugin Manager', 'Show the planned Plugin Manager entry in Admin.'],
        ],
    ];
@endphp
<style>
    .asdesk-feature-confirmation {
        position: fixed;
        inset: 0;
        z-index: 50;
        display: grid;
        place-items: center;
        padding: 1rem;
        pointer-events: none;
        animation: asdesk-feature-confirmation-dismiss 4s steps(1, end) forwards;
    }
    .asdesk-feature-confirmation p {
        margin: 0;
        padding: .875rem 1.25rem;
        border: 1px solid var(--color-border, #cbd5e1);
        border-radius: .75rem;
        background: var(--color-surface, #fff);
        color: var(--color-text, #0f172a);
        box-shadow: 0 12px 32px rgb(15 23 42 / .2);
        text-align: center;
        font-weight: 600;
    }
    .asdesk-feature-confirmation p > span {
        margin-inline-end: .5rem;
        color: #047857;
    }
    @keyframes asdesk-feature-confirmation-dismiss {
        to { visibility: hidden; }
    }
    .asdesk-feature-switch {
        display: inline-flex;
        align-items: center;
        gap: .625rem;
        min-height: 1.5rem;
        cursor: pointer;
    }
    .asdesk-feature-track {
        position: relative;
        display: inline-block;
        width: 2.625rem;
        height: 1.5rem;
        border-radius: 999px;
        background: #64748b;
    }
    .asdesk-feature-track::after {
        position: absolute;
        top: .1875rem;
        left: .1875rem;
        width: 1.125rem;
        height: 1.125rem;
        border-radius: 50%;
        background: #fff;
        content: '';
    }
    .asdesk-feature-switch input:checked + .asdesk-feature-track { background: #047857; }
    .asdesk-feature-switch input:checked + .asdesk-feature-track::after { transform: translateX(1.125rem); }
    .asdesk-feature-switch input:focus-visible + .asdesk-feature-track { outline: 2px solid var(--color-focus-ring, #2563eb); outline-offset: 3px; }
    .asdesk-feature-switch .asdesk-feature-on { display: none; }
    .asdesk-feature-switch input:checked ~ .asdesk-feature-on { display: inline; }
    .asdesk-feature-switch input:checked ~ .asdesk-feature-off { display: none; }
    .asdesk-feature-switch:has(input:disabled) { cursor: not-allowed; opacity: .6; }
    @media (forced-colors: active) {
        .asdesk-feature-track { border: 1px solid ButtonText; }
        .asdesk-feature-track::after { background: ButtonText; }
    }
</style>
@if (session('panel_features_status'))
    <div class="asdesk-feature-confirmation" role="status">
        <p><span aria-hidden="true">✓</span>{{ session('panel_features_status') }}</p>
    </div>
@endif
<form method="POST" action="{{ route('admin.asdig-settings.features.save', absolute: false) }}" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
    @csrf
    @foreach ($featureGroups as $group => $items)
        <fieldset @disabled(! $available) class="text-sm">
            <legend class="sr-only">{{ $group }}</legend>
            <div class="border-t border-slate-200 bg-slate-50 px-5 py-2 font-semibold" aria-hidden="true">{{ $group }}</div>
            @if ($loop->first && ! $available)
                <p role="status" class="px-5 py-4 text-slate-600">Run the ASDesk database migration to enable these controls.</p>
            @elseif (! $loop->first && count($availableNextPhaseFields) < count(\App\PanelFeatureSettings::NEXT_PHASE))
                <p role="status" class="px-5 py-4 text-slate-600">Run the pending feature migrations to enable unavailable switches.</p>
            @endif
            @foreach ($items as $name => [$label, $description])
                @continue($name === 'resellers_enabled' && ! $resellerSwitchAvailable)
                @php($featureAvailable = $available && ($loop->parent->first || in_array($name, $availableNextPhaseFields, true)))
                <div class="grid gap-1 border-t border-slate-100 px-5 py-2 sm:grid-cols-3 sm:gap-4">
                    <label id="{{ $name }}-label" for="{{ $name }}" class="font-medium text-slate-700 sm:pt-1">{{ $label }}</label>
                    <div class="sm:col-span-2">
                        @if ($featureAvailable)
                            <input type="hidden" name="{{ $name }}" value="0">
                        @endif
                        <label class="asdesk-feature-switch">
                            <input id="{{ $name }}" class="sr-only" type="checkbox" role="switch" name="{{ $name }}" value="1"
                                aria-labelledby="{{ $name }}-label" aria-describedby="{{ $name }}-help"
                                @checked($featureAvailable && old($name, $features[$name])) @disabled(! $featureAvailable)>
                            <span class="asdesk-feature-track" aria-hidden="true"></span>
                            @if ($featureAvailable)
                                <span class="asdesk-feature-on" aria-hidden="true">Enabled</span>
                                <span class="asdesk-feature-off" aria-hidden="true">Disabled</span>
                            @else
                                <span>Unavailable</span>
                            @endif
                        </label>
                        <p id="{{ $name }}-help" class="text-slate-500">{{ $description }}</p>
                        @error($name, 'panelFeatures')
                            <p role="alert" class="mt-1 text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            @endforeach
        </fieldset>
    @endforeach
    <footer class="flex justify-end border-t border-slate-200 bg-slate-50 px-5 py-2">
        <button type="submit" @disabled(! $available) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ \App\AdminAppearance::text('Save changes') }}</button>
    </footer>
</form>
