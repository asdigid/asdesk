@php
    $time = is_string($at) ? \Illuminate\Support\Carbon::make($at) : $at;
    $maxAge = $maxAge ?? 60;
@endphp
<p class="text-xs text-slate-600" data-dashboard-checked="{{ $time?->getTimestamp() ?? '' }}" data-max-age="{{ $maxAge }}">
    @if ($time)
        Checked {{ $time->copy()->setTimezone('Asia/Jakarta')->format('d M, H:i:s') }} WIB
        <span class="font-semibold text-amber-800" data-dashboard-stale @unless ($time->getTimestamp() < time() - $maxAge) hidden @endunless> · Stale</span>
    @else
        No reading available
    @endif
</p>
