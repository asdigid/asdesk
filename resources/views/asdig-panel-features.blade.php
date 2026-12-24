@php
    $features = \App\PanelFeatureSettings::current();
    $availableFeatureFields = \App\PanelFeatureSettings::availableFeatureFields();
    $available = \Illuminate\Support\Facades\Schema::hasTable(\App\PanelFeatureSettings::TABLE);
    $featureGroups = \App\PanelFeatureSettings::featureGroups();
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
            @elseif (count($availableFeatureFields) < count(\App\PanelFeatureSettings::settingKeys()))
                <p role="status" class="px-5 py-4 text-slate-600">Run the installed module migrations to enable unavailable switches.</p>
            @endif
            @foreach ($items as $name => [$label, $description])
                @php($featureAvailable = $available && in_array($name, $availableFeatureFields, true))
                <div class="grid gap-1 border-t border-slate-100 px-5 py-2 sm:grid-cols-3 sm:gap-4">
                    <label id="{{ $name }}-label" for="{{ $name }}" class="font-medium text-slate-700 sm:pt-1">{{ $label }}</label>
                    <div class="sm:col-span-2">
                        @if ($featureAvailable)
                            <input type="hidden" name="{{ $name }}" value="0">
                        @endif
                        <label class="asdesk-feature-switch">
                            <input id="{{ $name }}" class="sr-only" type="checkbox" role="switch" name="{{ $name }}" value="1"
                                aria-labelledby="{{ $name }}-label" aria-describedby="{{ $name }}-help"
                                @checked($featureAvailable && old($name, $features[$name] ?? false)) @disabled(! $featureAvailable)>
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
