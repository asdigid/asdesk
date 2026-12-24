<section aria-labelledby="mail-queue-title" class="rounded-xl border border-slate-200 bg-white p-5">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h2 id="mail-queue-title" class="text-lg font-semibold">Mail Queue</h2>
            <p class="mt-2 text-sm text-slate-600">Last snapshot {{ $server?->checked_at?->utc()->format('Y-m-d H:i:s') ?? 'unavailable' }}{{ $server?->checked_at ? ' UTC' : '' }}.</p>
        </div>
        <div class="flex flex-wrap gap-2">
        <a data-mail-export href="{{ route('admin.email.export', request()->except('page'), absolute: false) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-blue-700">Export Filtered List (CSV)</a>
        <button type="button" data-mail-create="check" class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700">Refresh Queue</button>
        </div>
    </div>
    <form method="get" action="{{ route('admin.email.index', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
        <input type="hidden" name="tab" value="queue">
        <label class="text-sm">Queue ID <input name="q" maxlength="32" value="{{ $filters['q'] ?? '' }}" class="mt-1 block rounded-lg border border-slate-300 p-2"></label>
        <label class="text-sm">Queue
            <select name="queue_state" class="mt-1 block rounded-lg border border-slate-300 p-2">
                <option value="">All queues</option>
                @foreach (['active', 'incoming', 'deferred', 'hold', 'maildrop'] as $queue)
                    <option value="{{ $queue }}" @selected(($filters['queue_state'] ?? '') === $queue)>{{ ucfirst($queue) }}</option>
                @endforeach
            </select>
        </label>
        <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Filter</button>
        <a data-mail-link class="px-2 py-2 text-sm text-blue-700" href="{{ route('admin.email.index', ['tab' => 'queue'], absolute: false) }}">Reset</a>
    </form>
    @if (! $ready)
        <p class="mt-4 text-sm text-amber-800">The snapshot may be stale. Refresh before acting on a message.</p>
    @endif
    <div class="mt-4 overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50"><tr><th class="p-3">Queue ID</th><th class="p-3">Queue</th><th class="p-3">Arrival (UTC)</th><th class="p-3">Sender</th><th class="p-3">Recipients</th><th class="p-3">Last delivery reason</th><th class="p-3">Actions</th></tr></thead>
            <tbody>
                @forelse ($items as $item)
                    @php
                        $details = $item->details ?? [];
                        $row = ['id' => $item->id, 'name' => $item->name, 'kind' => 'queue', 'managed' => $item->managed, 'status' => $item->status, 'details' => $details];
                    @endphp
                    <tr data-mail-record='@json($row)' tabindex="0" class="cursor-pointer border-t border-slate-200 align-top hover:bg-blue-50">
                        <th scope="row" class="p-3 font-semibold">{{ $item->name }}</th>
                        <td class="p-3">{{ ucfirst($item->status) }}</td>
                        <td class="p-3">{{ isset($details['arrival']) ? gmdate('Y-m-d H:i:s', (int) $details['arrival']) : '—' }}</td>
                        <td class="break-all p-3">{{ ($details['sender'] ?? '') ?: 'Empty envelope sender' }}</td>
                        <td class="p-3">{{ count($details['recipients'] ?? []) }}</td>
                        <td class="p-3">{{ $details['delay_reasons'][0] ?? 'No reason recorded' }}</td>
                        <td class="space-y-2 p-3">
                            <button type="button" class="block text-blue-700">Details</button>
                            <a data-mail-link class="block text-blue-700 underline" href="{{ route('admin.email.index', ['tab' => 'logs', 'log_queue_id' => $item->name], absolute: false) }}">Delivery events</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="p-3 text-slate-600">No messages match this snapshot and filter.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-mail-pagination class="mt-4">{{ $items->links() }}</div>
</section>
