<section id="usage" class="customer-stat-group" aria-labelledby="reseller-dashboard-heading">
    <h1 id="reseller-dashboard-heading" class="mb-3">{{ \App\AdminAppearance::text('Dashboard') }}</h1>
    <div class="customer-stats">
        @include('customer-stat-card', [
            'label' => \App\AdminAppearance::text('Hosting Accounts'),
            'value' => $accounts->total(),
            'limit' => $reseller->account_limit ? number_format($reseller->account_limit) : \App\AdminAppearance::text('Unlimited'),
            'icon' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-3',
            'allowanceLabel' => \App\AdminAppearance::text('Account limit'),
            'note' => $remaining === null ? null : __(':count slots available after queued assignments.', ['count' => number_format($remaining)]),
            'warning' => null,
        ])
        @foreach ([
            'disk' => ['Disk usage', 1048576, 'MiB', 'M4 7h16v13H4zM4 7l2-4h12l2 4M7 16h.01M10 16h.01'],
            'bandwidth' => ['Monthly bandwidth', 1073741824, 'GiB', 'M3 7h17m-4-4 4 4-4 4M21 17H4m4-4-4 4 4 4'],
        ] as $metric => [$label, $unit, $suffix, $icon])
            @php
                $reading = $usageReport[$metric];
                $measured = $reading['samples']->count();
                $note = $reading['complete'] ? null : __(':measured of :total accounts measured.', ['measured' => $measured, 'total' => $reading['total']]);
                if ($metric === 'bandwidth') {
                    $note = trim(__('Current month (UTC).').' '.$note);
                }
            @endphp
            @include('customer-stat-card', [
                'label' => \App\AdminAppearance::text($label).' ('.$suffix.')',
                'value' => $reading['total'] > 0 && $measured === 0 ? null : (float) ($reading['used'] / $unit),
                'limit' => $reading['limit'] === null ? \App\AdminAppearance::text('Unlimited') : number_format($reading['limit'] / $unit).' '.$suffix,
                'icon' => $icon,
                'allowanceLabel' => \App\AdminAppearance::text('Reseller allowance'),
                'note' => $note,
                'warning' => $reading['warning'] ? __('Usage reached the :percent% warning threshold.', ['percent' => $reseller->usage_warning_percent]) : null,
            ])
        @endforeach
    </div>
</section>
