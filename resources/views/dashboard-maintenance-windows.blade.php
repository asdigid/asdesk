<section data-dashboard-maintenance aria-labelledby="dashboard-maintenance-heading" class="min-w-0 rounded-xl border border-slate-200 bg-white p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 id="dashboard-maintenance-heading" class="dashboard-icon-heading font-semibold" tabindex="-1"><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20H4V5h16v5M8 3v4m8-4v4M4 9h16M21 16a4 4 0 1 1-8 0 4 4 0 0 1 8 0Zm-4-2v2l1 1"/></svg><span>Maintenance windows</span></h2>
        <button type="button" data-open-maintenance class="rounded-lg bg-blue-600 px-3 py-2 text-sm text-white">Schedule maintenance</button>
    </div>
    <div data-maintenance-windows data-dashboard-update="maintenance" class="dashboard-top-scroll mt-2 text-sm" role="region" aria-labelledby="dashboard-maintenance-heading" tabindex="0">
        @include('dashboard-checked', ['at' => $checkedAt])
        @if (session('service_health_status'))
            <p role="status" class="mt-3 text-sm text-green-800">{{ session('service_health_status') }}</p>
        @endif
        <p data-maintenance-notice role="status" class="mt-2 text-slate-600"></p>
        @forelse ($healthWindows as $window)
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p class="font-medium">{{ $window['reason'] }}</p>
                    <p class="text-xs text-slate-600">
                        {{ $window['starts'] <= time() ? 'Active' : 'Scheduled' }}
                        · {{ $healthTime($window['starts']) }} → {{ $healthTime($window['ends']) }} WIB
                        · {{ implode(', ', array_map(fn (string $key): string => $healthLabels[$key], $window['checks'])) }}
                    </p>
                </div>
                <form method="POST" action="{{ route('admin.service-health.maintenance.destroy', $window['id']) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded border border-slate-200 px-3 py-1">{{ $window['starts'] <= time() ? 'End now' : 'Cancel' }}</button>
                </form>
            </div>
        @empty
            <p class="mt-3 text-sm text-slate-500">No active or upcoming maintenance windows.</p>
        @endforelse
    </div>
    <dialog data-maintenance-dialog aria-labelledby="maintenance-dialog-title" class="rounded-xl border border-slate-200 bg-white p-4">
        <div class="flex items-center justify-between gap-2">
            <h3 id="maintenance-dialog-title" class="font-semibold">Schedule maintenance</h3>
            <button type="button" data-close-maintenance class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button>
        </div>
        <p data-maintenance-notice role="status" class="mt-2 text-sm text-slate-600"></p>
        @foreach ($errors->getMessages() as $field => $messages)
            @if (in_array($field, ['checks', 'starts_at', 'ends_at', 'reason'], true) || str_starts_with($field, 'checks.'))
                @foreach ($messages as $message)
                    <p data-maintenance-error role="alert" class="mt-2 text-sm text-red-800">{{ $message }}</p>
                @endforeach
            @endif
        @endforeach
        <form method="POST" action="{{ route('admin.service-health.maintenance.store') }}" class="mt-3 space-y-3">
            @csrf
            <fieldset>
                <legend class="font-medium">Checks</legend>
                <div class="maintenance-checks mt-2">
                    @foreach ($healthLabels as $key => $label)
                        <label class="maintenance-check">
                            <input type="checkbox" name="checks[]" value="{{ $key }}" @checked(in_array($key, (array) old('checks', []), true))>
                            <span>{{ $label }}</span><span class="maintenance-mark" aria-hidden="true">✓</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <div class="maintenance-fields">
                <div class="maintenance-field-row maintenance-field-row--dates">
                    <label>Starts (WIB)<input name="starts_at" type="datetime-local" required value="{{ old('starts_at') }}" class="block rounded border border-slate-200 px-2 py-1"></label>
                    <label>Ends (WIB)<input name="ends_at" type="datetime-local" required value="{{ old('ends_at') }}" class="block rounded border border-slate-200 px-2 py-1"></label>
                </div>
                <div class="maintenance-field-row maintenance-field-row--submit">
                    <label>Reason<input name="reason" required maxlength="160" value="{{ old('reason') }}" class="block rounded border border-slate-200 px-2 py-1"></label>
                    <button type="submit" class="rounded bg-blue-600 px-3 py-2 text-white">Schedule maintenance</button>
                </div>
            </div>
        </form>
    </dialog>
</section>
