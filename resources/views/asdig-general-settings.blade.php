<section aria-labelledby="general-settings-title" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
        <h2 id="general-settings-title" class="font-semibold">{{ \App\AdminAppearance::text('Panel settings') }}</h2>
        <p class="text-sm text-slate-500">Hosting IP <span class="font-medium text-slate-800">{{ $primaryIp ?? 'Unavailable' }}</span></p>
    </header>
    <form method="POST" action="{{ route('admin.asdig-settings.general.save', absolute: false) }}">
        @csrf
        @if (session('general_settings_status'))
            <p role="status" class="px-5 pt-4 text-sm text-green-700">{{ session('general_settings_status') }}</p>
        @endif
        <dl class="divide-y divide-slate-100 text-sm">
            @foreach (['Panel name' => 'ASDesk', 'Panel URL' => config('app.url'), 'Panel timezone' => config('app.timezone'), 'Server hostname' => $hostname, 'Server timezone' => $serverTimezone] as $label => $value)
                <div class="grid gap-1 px-5 py-4 sm:grid-cols-3 sm:gap-4">
                    <dt class="font-medium text-slate-600">{{ \App\AdminAppearance::text($label) }}</dt>
                    <dd class="break-all sm:col-span-2">{{ $value ?? 'Unavailable' }}</dd>
                </div>
            @endforeach
        </dl>
        <div class="grid gap-2 border-t border-slate-100 px-5 py-4 sm:grid-cols-3 sm:gap-4">
            <label for="administrator-email" class="text-sm font-medium text-slate-700 sm:pt-2">{{ \App\AdminAppearance::text('Administrator Email') }}</label>
            <div class="sm:col-span-2">
                <input id="administrator-email" name="administrator_email" type="email" maxlength="254" value="{{ old('administrator_email', $administratorContact?->administrator_email) }}" aria-describedby="administrator-email-help" class="block w-full max-w-md rounded-lg border border-slate-300 px-3 py-2 text-sm">
                <p id="administrator-email-help" class="mt-2 text-sm text-slate-500">Contact for future ASDesk operational alerts. Leave blank to clear it.</p>
                @error('administrator_email', 'generalSettings')
                    <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p>
                @enderror
                @if ($administratorContact)
                    <p class="mt-2 text-xs text-slate-500">Last saved by {{ $administratorContact->saved_by_name ?? 'Removed administrator' }} · {{ $administratorContact->created_at }} UTC</p>
                @endif
            </div>
        </div>
        @php($databaseSetupBusy = in_array($databaseEngineSetup?->status, ['queued', 'running'], true))
        <fieldset data-database-engine-setup class="border-t border-slate-100 px-5 py-4 text-sm" aria-describedby="database-engines-help">
            <legend class="sr-only">Database Management tabs</legend>
            <div class="grid gap-2 sm:grid-cols-3 sm:gap-4">
                <p class="font-medium text-slate-700" aria-hidden="true">Database Management tabs</p>
                <div class="space-y-2 sm:col-span-2">
                    <input type="hidden" name="database_engines_present" value="1" @disabled($databaseSetupBusy)>
                    <label class="flex items-center gap-2"><input type="checkbox" checked disabled> MySQL / MariaDB</label>
                    @php($selected = old('database_engines_present') ? (array) old('database_engines', []) : array_keys($databaseEngineTabs))
                    @foreach ($databaseEngineOptions as $key => $label)
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="database_engines[]" value="{{ $key }}" @checked(in_array($key, $selected, true)) @disabled($databaseSetupBusy)>
                            {{ \App\AdminAppearance::text($label) }}
                        </label>
                    @endforeach
                    <p id="database-engines-help" class="text-slate-500">Select an engine and save to install it in the background. Its database tools appear after verification. To retry a failed setup, select the engine and save again.</p>
                    @if ($databaseEngineSetup)
                        <div @if ($databaseSetupBusy) data-database-setup-url="{{ route('admin.setup-progress.server-operation', $databaseEngineSetup->id, absolute: false) }}" @endif>
                            <p data-database-setup-message role="status" class="text-slate-600">{{ $databaseEngineSetup->message }}</p>
                            @if ($databaseSetupBusy)
                                <progress data-database-setup-indicator aria-label="Database setup in progress" class="w-full"></progress>
                                <noscript><a class="underline" href="{{ route('admin.asdig-settings.index', 'general', absolute: false) }}">Refresh setup status</a></noscript>
                            @endif
                            <a data-database-setup-tools class="underline" href="{{ route('admin.phpmyadmin.index', absolute: false) }}" @if ($databaseEngineSetup->status !== 'succeeded') hidden @endif>Open Database Tools</a>
                        </div>
                    @endif
                    @foreach ($errors->generalSettings->get('database_engines*') as $messages)
                        @foreach ($messages as $message)
                            <p role="alert" class="text-red-700">{{ $message }}</p>
                        @endforeach
                    @endforeach
                </div>
            </div>
        </fieldset>
        @include('asdig-panel-features')
        <footer class="flex justify-end border-t border-slate-200 bg-slate-50 px-5 py-4">
            <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ \App\AdminAppearance::text('Save changes') }}</button>
        </footer>
    </form>
</section>
