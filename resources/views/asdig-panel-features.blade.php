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
@include('panel-feature-switch-style')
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
