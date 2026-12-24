@php
    $history = $setup->getRawOriginal('setup_stage_times');
    $history = is_string($history) ? json_decode($history, true) : $history;
    $key = $stageKey === 'ssl_skipped' ? 'ssl' : $stageKey;
    $entry = is_array($history) ? ($history[$key] ?? null) : null;
    $running = $entry && ($history['_current'] ?? null) === $key && ($history['_running'] ?? false);
@endphp
<span data-setup-time data-setup-stage="{{ $key }}" data-time-mode="stage" data-time-known="{{ $entry ? 'true' : 'false' }}" data-time-start="{{ $entry['start'] ?? '' }}" data-time-base="{{ $entry['elapsed'] ?? 0 }}" data-time-state="{{ $running ? 'provisioning' : 'active' }}" data-time-now="{{ now()->getTimestamp() }}" @if(! $entry) hidden @endif class="mt-2 block text-xs text-slate-500"><span data-time-label>{{ $running ? 'Elapsed' : 'Time' }}</span>: <span data-time-value style="font-variant-numeric:tabular-nums">…</span></span>
