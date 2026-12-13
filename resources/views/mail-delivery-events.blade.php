<section aria-labelledby="mail-delivery-title" class="rounded-xl border border-slate-200 bg-white p-5">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h2 id="mail-delivery-title" class="text-lg font-semibold">Postfix Delivery Events</h2>
            <p class="mt-2 text-sm text-slate-600">Search the latest 250 recognized events collected from the last 24 hours. Journal retention and logging affect coverage.</p>
        </div>
        <button type="button" data-mail-create="check" class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700">Refresh Logs</button>
    </div>
    <form method="get" action="{{ route('admin.email.index', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
        <input type="hidden" name="tab" value="logs">
        <label class="text-sm">Exact queue ID <input name="log_queue_id" maxlength="32" value="{{ $filters['log_queue_id'] ?? '' }}" class="mt-1 block rounded-lg border border-slate-300 p-2"></label>
        <label class="text-sm">Outcome
            <select name="log_outcome" class="mt-1 block rounded-lg border border-slate-300 p-2">
                <option value="">All outcomes</option>
                @foreach (['received', 'sent', 'deferred', 'bounced', 'rejected'] as $outcome)
                    <option value="{{ $outcome }}" @selected(($filters['log_outcome'] ?? '') === $outcome)>{{ ucfirst($outcome) }}</option>
                @endforeach
            </select>
        </label>
        <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Filter</button>
        <a data-mail-link class="px-2 py-2 text-sm text-blue-700" href="{{ route('admin.email.index', ['tab' => 'logs'], absolute: false) }}">Reset</a>
    </form>
    @if ($deliveryEvents === null)
        <p class="mt-4 text-sm text-slate-600">No delivery-event snapshot is available. Refresh Logs to collect one.</p>
    @else
        <p class="mt-4 text-sm text-slate-600">Collected {{ $facts['statistics']['collected_at'] ?? 'at an unknown time' }}.@if ($facts['statistics']['delivery_events_limited'] ?? false) Older events were omitted.@endif</p>
        <div class="mt-4 asdig-mail-log-scroll" role="region" aria-label="Postfix delivery event table" tabindex="0">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50"><tr><th class="p-3">Time</th><th class="p-3">Queue ID</th><th class="p-3">Transport</th><th class="p-3">Outcome</th><th class="p-3">Recipient domain</th><th class="p-3">Delivery status code</th></tr></thead>
                <tbody>
                    @forelse ($deliveryEvents as $event)
                        <tr class="border-t border-slate-200">
                            <td class="p-3">{{ $event['time'] }}</td><td class="p-3">{{ $event['queue_id'] ?? '—' }}</td><td class="p-3">{{ $event['transport'] }}</td>
                            <td class="p-3">{{ ucfirst($event['outcome']) }}</td><td class="p-3">{{ $event['domain'] ?? '—' }}</td><td class="p-3">{{ $event['dsn'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-3 text-slate-600">No recorded delivery events match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif
</section>
<style>
    .asdig-mail-log-scroll {
        max-height: min(28rem, 55vh);
        overflow: auto;
        border: 1px solid var(--asdig-border, var(--color-border));
        border-radius: .5rem;
    }
    [data-mail-cli-logs] .asdig-mail-log-scroll { max-height: min(22rem, 48vh); }
    .asdig-mail-log-scroll thead th {
        position: sticky;
        top: 0;
        background: var(--asdig-surface, var(--color-surface-subtle));
        box-shadow: inset 0 -1px var(--asdig-border, var(--color-shadow));
    }
    .asdig-mail-log-scroll:focus-visible {
        outline: 2px solid var(--asdig-accent, var(--color-focus-ring));
        outline-offset: 2px;
    }
</style>
