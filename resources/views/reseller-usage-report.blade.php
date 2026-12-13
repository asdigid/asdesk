<section class="my-5 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="text-base font-semibold">Measured usage</h2>
    <p class="mt-2 text-sm text-slate-600">Readings are current for 24 hours. Disk usage covers allocated bytes under the account home and website directories on their filesystems. Monthly bandwidth uses UTC and follows the accounts currently assigned to this reseller.</p>
    <div class="mt-3 grid gap-3 sm:grid-cols-2">
        @foreach (['disk' => ['Disk usage', 1048576, 'MiB'], 'bandwidth' => ['Monthly bandwidth', 1073741824, 'GiB']] as $metric => [$label, $unit, $suffix])
            @php($reading = $usageReport[$metric])
            <div class="rounded-lg border p-3 text-sm">
                <h3 class="text-sm font-medium">{{ $label }}</h3>
                <p>{{ $reading['samples']->isEmpty() && $reading['total'] ? 'Unavailable' : number_format($reading['used'] / $unit, 2).' '.$suffix }} / {{ $reading['limit'] === null ? 'Unlimited' : number_format($reading['limit'] / $unit).' '.$suffix }}</p>
                @unless ($reading['complete'])<p class="text-slate-600">{{ $reading['samples']->count() }} of {{ $reading['total'] }} accounts measured. Totals are partial.</p>@endunless
                @if ($reading['complete'] && $reading['limit'] !== null)<p>Remaining {{ number_format(max(0, $reading['limit'] - $reading['used']) / $unit, 2) }} {{ $suffix }}</p>@endif
                @if ($reading['warning'])<p class="font-medium text-amber-800">Measured usage reached the {{ $reseller->usage_warning_percent }}% warning threshold.</p>@endif
            </div>
        @endforeach
    </div>
</section>
