@php
    $start = $setup->created_at?->getTimestamp();
    $finished = $setup->getRawOriginal('setup_finished_at');
    $stopped = $setup->getRawOriginal('setup_stopped_at');
    $end = $finished ?: ($setup->status === 'failed' ? $stopped : null);
    $end = $end ? \Illuminate\Support\Carbon::parse($end, 'UTC')->getTimestamp() : null;
    $label = $finished ? 'Total time' : ($setup->status === 'failed' ? 'Stopped after' : 'Elapsed');
    $unknown = ! $start || (! $end && in_array($setup->status, ['active', 'failed', 'suspended', 'observed'], true));
    $seconds = $start && $end ? max(0, $end - $start) : 0;
    $formatted = sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
@endphp
<div data-setup-time data-time-start="{{ $start }}" data-time-end="{{ $end }}" data-time-state="{{ $setup->status }}" data-time-now="{{ now()->getTimestamp() }}" class="mt-3 border-t border-blue-100 pt-2 text-xs text-slate-600" title="From request submission, including queue, setup, DNS and SSL waiting.">
    <span data-time-label>{{ $unknown ? 'Total time' : $label }}</span>: <span data-time-value class="font-semibold tabular-nums">{{ $unknown ? 'Not recorded' : ($end ? $formatted : '…') }}</span>
</div>
