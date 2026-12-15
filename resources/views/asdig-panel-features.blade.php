@php
    $features = \App\PanelFeatureSettings::current();
    $availableNextPhaseFields = \App\PanelFeatureSettings::availableNextPhaseFields();
    $resellerSwitchAvailable = \Illuminate\Support\Facades\Schema::hasColumn(\App\PanelFeatureSettings::TABLE, 'resellers_enabled');
    $available = \Illuminate\Support\Facades\Schema::hasTable(\App\PanelFeatureSettings::TABLE);
@endphp
<form method="POST" action="{{ route('admin.asdig-settings.features.save', absolute: false) }}" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
    @csrf
    @if (session('panel_features_status'))
        <p role="status" class="px-5 pt-4 text-sm text-green-700">{{ session('panel_features_status') }}</p>
    @endif
    <fieldset @disabled(! $available) class="border-t border-slate-100 px-5 py-4 text-sm">
        <legend class="sr-only">Optional features</legend>
        <div class="grid gap-2 sm:grid-cols-3 sm:gap-4">
            <p class="font-medium text-slate-700" aria-hidden="true">Optional features</p>
            <div class="space-y-3 sm:col-span-2">
                @unless ($available)
                    <p role="status" class="text-slate-600">Run the ASDesk database migration to enable these controls.</p>
                @endunless
                @foreach ([
                    'mailing_lists_enabled' => ['Mailing List', 'Allow administrators and eligible clients to manage mailing lists in ASDesk. Existing lists continue delivering mail when turned off.'],
                    'sogo_enabled' => ['SOGo', 'Allow browser access to SOGo.'],
                    'webmail_lite_enabled' => ['WebMail Lite', 'Allow browser access to WebMail Lite.'],
                    'snappymail_enabled' => ['SnappyMail', 'Allow browser access to SnappyMail.'],
                    'resellers_enabled' => ['Reseller workspace', 'Allow reseller access and show reseller navigation. Turning this off preserves existing resellers, linked logins, and assigned accounts.'],
                    'apps_enabled' => ['Apps & Plugins overview', 'Show the Apps & Plugins overview in Admin. The switches below control each feature independently.'],
                ] as $name => [$label, $description])
                    @continue($name === 'resellers_enabled' && ! $resellerSwitchAvailable)
                    <div>
                        <input type="hidden" name="{{ $name }}" value="0">
                        <label class="flex items-center gap-2 font-medium text-slate-700">
                            <input type="checkbox" name="{{ $name }}" value="1" aria-describedby="{{ $name }}-help" @checked(old($name, $features[$name]))>
                            {{ $label }}
                        </label>
                        <p id="{{ $name }}-help" class="mt-1 text-slate-500">{{ $description }}</p>
                        @error($name, 'panelFeatures')
                            <p role="alert" class="mt-1 text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                @endforeach
                <fieldset class="space-y-3 border-t border-slate-200 pt-3">
                    <legend class="sr-only">Next-phase features</legend>
                    <p class="font-medium text-slate-700" aria-hidden="true">Next phase</p>
                    @if (count($availableNextPhaseFields) < count(\App\PanelFeatureSettings::NEXT_PHASE))
                        <p role="status" class="text-slate-600">Run the pending feature migrations to enable unavailable switches.</p>
                    @endif
                    @foreach ([
                        'billing_enabled' => ['Billing', 'Show the planned Billing workspace. Billing and WHMCS are deferred.'],
                        'script_installer_enabled' => ['Script Installer', 'Allow access to the WordPress installer and installation history in Admin and Client. Existing sites continue running when switched off.'],
                        'site_builder_enabled' => ['Site Builder', 'Show the planned Site Builder entry in Admin and Client. No builder is available yet.'],
                        'git_manager_enabled' => ['Git Manager', 'Show the planned Git Manager entry in Admin and Client.'],
                        'streaming_services_enabled' => ['Streaming Services', 'Show the planned Streaming Services entry in Admin.'],
                        'plugin_manager_enabled' => ['Plugin Manager', 'Show the planned Plugin Manager entry in Admin.'],
                    ] as $name => [$label, $description])
                        @php($featureAvailable = in_array($name, $availableNextPhaseFields, true))
                        <div>
                            @if ($featureAvailable)
                                <input type="hidden" name="{{ $name }}" value="0">
                            @endif
                            <label class="flex items-center gap-2 font-medium text-slate-700">
                                <input type="checkbox" name="{{ $name }}" value="1" aria-describedby="{{ $name }}-help" @checked(old($name, $features[$name])) @disabled(! $featureAvailable)>
                                {{ $label }}
                            </label>
                            <p id="{{ $name }}-help" class="mt-1 text-slate-500">{{ $description }}</p>
                            @error($name, 'panelFeatures')
                                <p role="alert" class="mt-1 text-red-700">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </fieldset>
            </div>
        </div>
    </fieldset>
    <footer class="flex justify-end border-t border-slate-200 bg-slate-50 px-5 py-4">
        <button type="submit" @disabled(! $available) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ \App\AdminAppearance::text('Save changes') }}</button>
    </footer>
</form>
