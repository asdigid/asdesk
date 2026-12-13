@php
    $selected = $dashboard['account'];
    $limits = $selected->package_snapshot ?? [];
    $allowance = static function ($key, $unit = '') use ($limits) {
        $limit = filter_var($limits[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false) {
            return 'Not recorded';
        }

        return $limit === 0 ? 'Unlimited' : number_format($limit).$unit;
    };
    $bandwidth = $dashboard['usage']['bandwidth'];
    $bandwidthPeriod = $dashboard['period'] === 'current' ? 'Current month' : 'Previous month';
    $certificateEnd = $dashboard['certificate']['notAfter'] ?? null;
    $utc = \App\Support\UtcDate::format(...);
    $expiry = \App\Support\UtcDate::parse($certificateEnd);
    $certificateExpiry = $expiry?->getTimestamp();
    $expiryDays = $certificateExpiry === null ? null : (int) ceil(($certificateExpiry - time()) / 86400);
    $expiryTone = $expiryDays === null ? 'neutral' : ($expiryDays <= 7 ? 'danger' : ($expiryDays <= 30 ? 'warning' : 'success'));
    $now = time();
    $certificateAttention = $certificateExpiry !== null && $certificateExpiry <= $now + 14 * 86400
        ? ($certificateExpiry <= $now ? 'The last inventory shows an expired certificate.' : 'The certificate expires within 14 days according to the last inventory.')
        : null;
    $backupFailed = $dashboard['latestBackupStatus'] === 'failed';
    $failedRecent = $dashboard['recentOperations']->where('status', 'failed');
    $otherOperations = $dashboard['recentOperations']->where('status', '!=', 'failed');
    $visibleOtherCount = max(0, 3 - $failedRecent->count());
    $recentOperations = $failedRecent->concat($otherOperations->take($visibleOtherCount));
    $olderOperations = $otherOperations->slice($visibleOtherCount);
    $resourceLimits = [
        'Process limit' => 'process_limit',
        'PHP workers' => 'php_max_children',
        'Request timeout (seconds)' => 'request_timeout',
        'Open files' => 'open_files',
    ];
    $hasResourceLimits = collect($resourceLimits)->contains(static fn ($key) => isset($limits[$key]));
    $operationFilters = ['account' => $selected->id, 'period' => $dashboard['period']];
    $notes = [
        'Disk Usage (MiB)' => 'Measured: '.$utc($dashboard['usage']['disk']['measured_at'] ?? null),
        'Bandwidth Usage (GiB)' => 'Measured: '.$utc($bandwidth['measured_at'] ?? null),
        'Domains' => 'Counts addon domains. See Hosting Information for the main domain.',
    ];
    $categories = [
        'Usage' => [
            ['Disk Usage (MiB)', $dashboard['usage']['disk']['value'] ?? null, $allowance('disk_space_mb', ' MiB'), 'M4 7h16v13H4zM4 7l2-4h12l2 4M7 16h.01M10 16h.01'],
            ['Bandwidth Usage (GiB)', $dashboard['usage']['bandwidth']['value'] ?? null, $allowance('bandwidth_gb', ' GiB'), 'M3 7h17m-4-4 4 4-4 4M21 17H4m4-4-4 4 4 4'],
        ],
        'Email & Databases' => [
            ['Email', $dashboard['mailboxes'], $allowance('mailboxes_limit'), 'M3 5h18v14H3zM3 6l9 7 9-7'],
            ['MySQL', $dashboard['mysql'], $allowance('databases_limit'), 'M4 5c0-4 16-4 16 0s-16 4-16 0v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0'],
        ],
        'Domains & File Access' => [
            ['Domains', $dashboard['domains'], $allowance('domains_limit'), 'M3 12h18M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M12 3c-5 4-5 14 0 18 5-4 5-14 0-18'],
            ['Subdomains', $dashboard['subdomains'], $allowance('subdomains_limit'), 'M9 3h6v5H9zM2 16h6v5H2zM16 16h6v5h-6zM5 16v-4h14v4M12 8v4'],
            ['FTP Accounts', null, $allowance('ftp_accounts_limit'), 'M3 6h7l2 3h9v11H3z'],
        ],
    ];
@endphp
<style>
.customer-dashboard-title{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}.customer-dashboard-title h1{margin:0}.customer-dashboard-title p{margin:5px 0 0;color:var(--customer-muted);font-size:13px}
.customer-dashboard-filters{display:flex;align-items:end;gap:12px;flex-wrap:wrap}.customer-dashboard-filters label{display:grid;gap:4px}.customer-dashboard-filters select{min-width:180px}
.customer-stat-groups{display:grid;gap:18px;margin-top:20px}.customer-content .customer-stat-group{padding:0;margin:0;border:0;background:transparent;box-shadow:none}.customer-stat-group h2{margin:0 0 8px;font-size:14px;font-weight:600}.customer-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:12px}.customer-stat{padding:16px;background:var(--color-surface);border-radius:8px;min-width:0;border:1px solid var(--customer-border)}.customer-stat-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;color:var(--customer-accent);font-size:10px;letter-spacing:.04em;text-transform:uppercase}.customer-stat svg{width:20px;height:20px;opacity:.65;flex-shrink:0}.customer-stat-value{display:flex;align-items:baseline;gap:5px;flex-wrap:wrap;margin-top:8px;color:var(--customer-accent)}.customer-stat-value strong{font-size:23px;line-height:1.2}.customer-stat-value strong.customer-value-missing{font-size:14px}.customer-stat-allowance{margin:6px 0 0;font-size:12px;color:var(--customer-muted)}.customer-stat-allowance strong{color:inherit}.customer-stat-note{margin:10px 0 0;font-size:10px;color:var(--customer-muted)}
.customer-dashboard-panels{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:start;gap:20px}.customer-dashboard-panels section{min-width:0;margin:0}.customer-content .customer-bandwidth{margin-top:18px;padding:0}.customer-bandwidth summary{padding:16px 20px;border-bottom:1px solid var(--customer-border);font-weight:600;cursor:pointer;color:inherit}.customer-bandwidth-reading{min-height:210px;display:grid;place-content:center;text-align:center;padding:24px;color:var(--customer-muted)}.customer-bandwidth-reading strong{font-size:18px;color:inherit}.customer-bandwidth-reading p{font-size:12px;max-width:480px;margin:8px auto 0}.customer-bandwidth-empty{display:flex;flex-wrap:wrap;align-items:baseline;gap:6px 14px;padding:14px 20px}.customer-bandwidth-empty h2,.customer-bandwidth-empty p{margin:0;font-size:13px}.customer-bandwidth-empty p{color:var(--customer-muted)}.customer-dashboard-note{font-size:12px;color:var(--customer-muted)}
.customer-information{margin:0}.customer-information>div{display:flex;justify-content:space-between;gap:14px;padding:12px 0;border-bottom:1px solid var(--customer-border);font-size:12px}.customer-information dt{color:var(--customer-muted)}.customer-information dd{margin:0;text-align:right;overflow-wrap:anywhere;max-width:65%}.customer-disk-details{display:flex;align-items:center;gap:18px;flex-wrap:wrap}.customer-disk-ring{width:112px;height:112px;border:16px solid var(--color-border);border-radius:50%;display:grid;place-content:center;text-align:center;font-size:12px;flex-shrink:0}.customer-disk-ring small{color:var(--customer-muted)}.customer-disk-legend{flex:1;min-width:110px}.customer-disk-legend p{display:flex;justify-content:space-between;gap:12px;margin:0;padding:7px 0;border-bottom:1px solid var(--customer-border);font-size:12px}
@media(max-width:1400px){.customer-dashboard-panels{grid-template-columns:1fr 1fr}.customer-dashboard-panels section:last-child{grid-column:1/-1}}
@media(max-width:640px){.customer-dashboard-panels{grid-template-columns:1fr}.customer-dashboard-panels section:last-child{grid-column:auto}.customer-dashboard-filters{width:100%}.customer-dashboard-filters label{flex:1}.customer-dashboard-filters select{min-width:0;width:100%}}
.customer-details-panels{margin-top:20px;align-items:stretch;grid-template-columns:repeat(2,minmax(0,1fr))}
.customer-details-panels > section:last-child{grid-column:auto}
@media(max-width:640px){.customer-details-panels{grid-template-columns:1fr}}.customer-content .customer-operation-panel,.customer-content .customer-maintenance-panel{margin-top:20px}
.customer-dashboard-overview{align-items:stretch;margin-top:20px}
.customer-dashboard-scroll{max-height:14rem;overflow:auto;overflow-wrap:anywhere}
.customer-dashboard-scroll[hidden]{display:none}
.customer-dashboard-scroll h3{margin:12px 0 0;font-size:13px}
.customer-content .customer-dashboard-attention{margin-top:16px;padding:12px 16px;border-inline-start:3px solid var(--customer-accent)}
.customer-dashboard-attention h2{margin:0 0 6px;font-size:14px}
.customer-dashboard-attention ul{margin:0;padding-inline-start:20px;font-size:13px}
#dashboard-ssl-status,#dashboard-backup-status{scroll-margin-top:100px}
.customer-operation-history summary{cursor:pointer;margin-top:12px;color:var(--customer-accent);font-weight:600}
@media (min-width: 901px) {
    .customer-content .customer-dashboard-overview > section,
    .customer-content .customer-details-panels > section {padding:16px}
    .customer-dashboard-card-body {max-height:16rem;overflow:auto;overflow-wrap:anywhere}
    .customer-dashboard-card-body .customer-information > div {padding:8px 0}
    .customer-dashboard-card-body .customer-dashboard-scroll {max-height:none}
}

.customer-dashboard-panels h2,.customer-operation-panel h2,.customer-maintenance-panel h2{color:inherit;font-size:16px;font-weight:600;line-height:1.4}
.customer-status-card{display:flex;flex-direction:column;align-items:stretch}
.customer-status-card .customer-card-action{margin-top:auto;padding-top:.75rem;align-self:flex-start}
.customer-details-panels > :is([data-limits-empty],[data-service-wide]){grid-column:1/-1}
.customer-content .customer-status-card[data-limits-empty]{flex-direction:row;align-items:baseline;flex-wrap:wrap;gap:4px 12px;padding-block:12px}
.customer-status-card[data-limits-empty] :is(h2,p){margin:0}
.customer-expiry[data-tone=warning]{color:var(--color-amber-800,var(--color-warning))}
.customer-expiry[data-tone=danger]{color:var(--color-red-800,var(--color-danger))}
html[data-client-theme=dark] .customer-expiry[data-tone=warning]{color:var(--color-amber-300,var(--color-warning))}
html[data-client-theme=dark] .customer-expiry[data-tone=danger]{color:var(--color-red-300,var(--color-danger))}
.customer-dashboard-info{display:inline-flex;position:relative;vertical-align:middle}
.customer-content .customer-dashboard-info button{display:grid;place-items:center;min-width:24px;min-height:24px;padding:0;border:0;background:transparent;color:var(--customer-accent)}
.customer-dashboard-info [role=tooltip]{display:none;position:absolute;z-index:2;inset:auto auto calc(100% + 4px) 0;width:min(15rem,65vw);padding:.5rem;border:1px solid var(--customer-border);border-radius:6px;background:var(--customer-soft);color:var(--customer-muted)}
.customer-dashboard-info:is(:hover,:focus-within) [role=tooltip]{display:block}
.customer-dashboard-info button:focus-visible,.customer-operation-panel :is(summary,a):focus-visible{outline:2px solid var(--customer-accent);outline-offset:2px}
@media(max-width:640px){.customer-dashboard-info [role=tooltip]{position:fixed;inset:auto 1rem 1rem;width:auto}}
</style>
<div id="customer-dashboard-content" data-dashboard-content>
    <div class="customer-dashboard-title"><div><h1>Dashboard</h1><p>{{ $selected->username }} · {{ $selected->primary_domain }}</p></div>
        <form method="GET" action="{{ route('client.dashboard', absolute: false) }}" class="customer-dashboard-filters" data-dashboard-filters>
            <label>Hosting account<select name="account">@foreach($dashboard['choices'] as $choice)<option value="{{ $choice->id }}" @selected($choice->id === $selected->id)>{{ $choice->username }} · {{ $choice->primary_domain }}</option>@endforeach</select></label>
            <label>Bandwidth period<select name="period"><option value="current" @selected($dashboard['period'] === 'current')>Current month</option><option value="previous" @selected($dashboard['period'] === 'previous')>Previous month</option></select></label>
            <button type="submit">Refresh</button>
        </form>
    </div>
    @if($certificateAttention || $backupFailed)
        <section class="customer-dashboard-attention" aria-labelledby="dashboard-attention-title">
            <h2 id="dashboard-attention-title">Needs attention</h2>
            <ul>
                @if($certificateAttention)
                    <li>{{ $certificateAttention }} <a href="#dashboard-ssl-status">Review SSL status</a></li>
                @endif
                @if($backupFailed)
                    <li>The most recent backup attempt failed. <a href="#dashboard-backup-status">Review backup status</a></li>
                @endif
            </ul>
        </section>
    @endif
    <div class="customer-stat-groups">
        @foreach($categories as $category => $cards)
            <section class="customer-stat-group">
                <h2>{{ $category }}</h2>
                <div class="customer-stats">
                    @foreach($cards as [$label, $value, $limit, $icon])
                        <div class="customer-stat"><div class="customer-stat-heading"><span>{{ $label }}</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg></div>
                            <div class="customer-stat-value"><strong @class(['customer-value-missing' => $value === null])>{{ $value === null ? 'Not measured' : number_format($value, is_float($value) ? 2 : 0) }}</strong></div>
                            <p class="customer-stat-allowance">Package allowance <strong>{{ $limit }}</strong></p>
                            @if(isset($notes[$label]))
                                <p class="customer-stat-note">{{ $notes[$label] }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
    <section class="customer-bandwidth" aria-label="Bandwidth Consumption">
        @if($bandwidth !== null)
            <details open>
                <summary>Bandwidth Consumption · {{ $bandwidthPeriod }}</summary>
                <div class="customer-bandwidth-reading">
                    <strong>{{ number_format($bandwidth['value'], 2) }} GiB</strong>
                    <p>Monthly cumulative traffic from the configured meter. Last measured: {{ $utc($bandwidth['measured_at']) }}.</p>
                </div>
            </details>
        @else
            <div class="customer-bandwidth-empty">
                <h2>Bandwidth Consumption · {{ $bandwidthPeriod }}</h2>
                <p>No bandwidth reading for this period.</p>
            </div>
        @endif
    </section>
    <div class="customer-dashboard-panels customer-dashboard-overview">
        <section><h2>My Active Sessions</h2>
            <div class="customer-dashboard-card-body" tabindex="0" role="region" aria-label="My Active Sessions details">
                @if($dashboard['sessionsAvailable'])
                <div class="customer-dashboard-scroll" tabindex="0" role="region" aria-label="Active sessions"><table><thead><tr><th>IP address</th><th>Last activity</th></tr></thead><tbody>@forelse($dashboard['sessions'] as $session)<tr><td>{{ $session->ip_address ?: 'Unavailable' }}</td><td>{{ $utc((int) $session->last_activity) }}</td></tr>@empty<tr><td colspan="2">No active sessions recorded.</td></tr>@endforelse</tbody></table></div>
                <p class="customer-dashboard-note">Your login sessions across entitled workspaces. This is not historical sign-in activity.</p>
            @else
                <dl class="customer-information"><div><dt>Current connection</dt><dd>{{ $dashboard['connectionIp'] }}</dd></div></dl><p class="customer-dashboard-note">Session listing is unavailable with the current session storage.</p>
            @endif
            </div>
        </section>
        <section data-home-storage data-url="{{ route('client.management.read', ['page' => 'disk', 'account' => $selected->id], absolute: false) }}">
            <h2>Home Storage</h2>
            <div class="customer-dashboard-card-body" tabindex="0" role="region" aria-label="Home Storage details">
                <dl class="customer-information">
                <div><dt>Allocated storage</dt><dd data-storage-total>{{ isset($dashboard['usage']['disk']['value']) ? number_format($dashboard['usage']['disk']['value'], 2).' MiB' : 'Not measured' }}</dd></div>
                <div><dt>Package allowance</dt><dd>{{ $allowance('disk_space_mb', ' MiB') }}</dd></div>
                <div><dt>Last measured</dt><dd data-storage-time>{{ $utc($dashboard['usage']['disk']['measured_at'] ?? null, '—') }}</dd></div>
            </dl>
            <p class="customer-dashboard-note">Includes readable home files. Database and external mail storage are excluded.</p>
            <button type="button" data-storage-refresh>Measure usage</button>
            <p class="customer-dashboard-note" data-storage-status role="status"></p>
            <div class="customer-dashboard-scroll" data-storage-details tabindex="0" role="region" aria-label="Storage breakdown" hidden></div>
            </div>
        </section>
        <section><h2>Hosting Information</h2>
            <div class="customer-dashboard-card-body" tabindex="0" role="region" aria-label="Hosting Information details">
                <dl class="customer-information">
            @foreach(['Server time' => $utc($dashboard['time']), 'Package' => $limits['name'] ?? 'Server defaults', 'Main domain' => $selected->primary_domain, 'Account' => $selected->username, 'Status' => $selected->statusLabel(), 'PHP version' => $selected->php_version, 'SSL' => $selected->sslLabel()] as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value ?: 'Not recorded' }}</dd></div>@endforeach
        </dl>
            </div>
        </section>
    </div>
    <div class="customer-dashboard-panels customer-details-panels">
        <section id="dashboard-ssl-status" class="customer-status-card">
            <h2>SSL status</h2>
            <dl class="customer-information">
                <div><dt>Domain</dt><dd>{{ $selected->primary_domain }}</dd></div>
                <div><dt>Certificate</dt><dd>@include('status-badge', ['status' => $selected->ssl_requested ? ($selected->ssl_status === 'issued' ? 'issued' : 'pending') : 'unknown', 'badgeText' => $selected->sslLabel(), 'tone' => $expiryDays !== null && $expiryDays <= 30 ? $expiryTone : null])</dd></div>
                <div><dt>Account</dt><dd>@include('status-badge', ['status' => $selected->status, 'badgeText' => $selected->statusLabel()])</dd></div>
                <div><dt>Expires</dt><dd>
                    @if ($expiry)
                        <time datetime="{{ $expiry->toIso8601String() }}" title="{{ $utc($expiry) }}">{{ $expiry->format('Y-m-d') }}</time>
                        · <span class="customer-expiry" data-tone="{{ $expiryTone }}">{{ $certificateExpiry <= $now ? 'Expired' : ($expiryDays === 1 ? 'in 1 day' : 'in '.$expiryDays.' days') }}</span>
                    @else
                        Not collected
                    @endif
                </dd></div>
                <div><dt>Renewal</dt><dd>{{ $dashboard['certificate']['renewal'] ?? 'Unavailable' }}</dd></div>
            </dl>
            <p class="customer-dashboard-note">Based on the last check, not a live test.
                @include('dashboard-info', ['id' => 'ssl-status-info', 'label' => 'About SSL status', 'description' => 'Certificate metadata comes from the last inventory. ASDesk did not make a live HTTPS request for this reading.'])
            </p>
            <a class="customer-card-action" href="{{ route('client.domains.index', ['workspace' => 'ssl'], absolute: false) }}">Review / refresh certificates</a>
        </section>
        <section id="dashboard-backup-status" class="customer-status-card">
            <h2>Backup status</h2>
            <dl class="customer-information">
                <div><dt>Last successful run</dt><dd>{{ $utc($dashboard['lastBackup']['time'] ?? null, 'No successful backup recorded') }}</dd></div>
                <div><dt>Latest attempt</dt><dd>@include('status-badge', ['status' => $dashboard['latestBackupStatus'] ?? 'unknown', 'badgeText' => $dashboard['latestBackupStatus'] ? ucfirst($dashboard['latestBackupStatus']) : 'No attempt recorded'])</dd></div>
                <div><dt>Next scheduled run</dt><dd>{{ $utc($dashboard['nextBackup'], $dashboard['backupScheduleState']) }}</dd></div>
            </dl>
            @if($dashboard['lastBackup']['localDeleted'] ?? false)<p class="customer-dashboard-note">The local archive from the last successful run has been deleted.</p>@elseif($dashboard['lastBackup']['deletionPending'] ?? false)<p class="customer-dashboard-note">Deletion of the last successful backup is pending.</p>@endif
            <p class="customer-dashboard-note">Shows run history. It doesn't confirm that the backup can be restored.
                @include('dashboard-info', ['id' => 'backup-status-info', 'label' => 'About backup status', 'description' => 'Run history does not verify the current availability of the archive or the health of a remote copy.'])
            </p>
            <a class="customer-card-action" href="{{ route('client.management.index', ['page' => 'backup', 'account' => $selected->id], absolute: false) }}">Manage backups</a>
        </section>
        <section class="customer-status-card" @if (!$hasResourceLimits) data-limits-empty @endif>
            <h2>Account resource limits</h2>
            @if ($hasResourceLimits)
                <dl class="customer-information">
                    @foreach($resourceLimits as $label => $key)
                        <div><dt>{{ $label }}</dt><dd>{{ $allowance($key) }}</dd></div>
                    @endforeach
                </dl>
                <p class="customer-dashboard-note">Package limits as saved for your plan.
                    @include('dashboard-info', ['id' => 'resource-limits-info', 'label' => 'About resource limits', 'description' => 'These are saved package settings. Live CPU and memory measurements are unavailable here.'])
                </p>
            @else
                <p class="customer-dashboard-note">Package limits aren't available yet.</p>
            @endif
        </section>
        <section class="customer-status-card" @if (!$hasResourceLimits) data-service-wide @endif>
            <h2>Service status</h2>
            <p class="customer-dashboard-note">Last checked: {{ $utc($dashboard['servicesCheckedAt']) }}</p>
            <dl class="customer-information">
                @forelse($dashboard['services'] as $service)
                    <div><dt>{{ $service['name'] }}</dt><dd>@include('status-badge', ['status' => $service['status']])</dd></div>
                @empty
                    <div><dt>Status</dt><dd>@include('status-badge', ['status' => 'unknown', 'badgeText' => 'Unavailable'])</dd></div>
                @endforelse
            </dl>
            <p class="customer-dashboard-note">Based on the last check, not a live test of your website.
                @include('dashboard-info', ['id' => 'service-status-info', 'label' => 'About service status', 'description' => 'The service inventory reports the last observed server state. It does not verify that your website responds.'])
            </p>
        </section>
    </div>
    <section id="dashboard-operations" class="customer-operation-panel">
        <h2>Recent account operations</h2>
        <p class="customer-dashboard-note">{{ $dashboard['queued'] }} queued · {{ $dashboard['running'] }} running ·
            @if ($dashboard['failedDay'] > 0)
                <a href="{{ route('client.dashboard', $operationFilters + ['operations' => 'failed'], absolute: false) }}#dashboard-operations">{{ $dashboard['failedDay'] }} failed in the last 24 hours</a>
            @else
                0 failed in the last 24 hours
            @endif
        </p>
        @if ($dashboard['failedOperations'])
            <p class="customer-dashboard-note"><a href="{{ route('client.dashboard', $operationFilters, absolute: false) }}#dashboard-operations">Show all recent operations</a></p>
            @include('customer-dashboard-operation-table', ['operations' => $dashboard['failedOperations']])
            {{ $dashboard['failedOperations']->links() }}
        @else
            @include('customer-dashboard-operation-table', ['operations' => $recentOperations])
            @if($olderOperations->isNotEmpty())
                <details class="customer-operation-history" data-dashboard-disclosure>
                    <summary aria-expanded="false">Earlier operations ({{ $olderOperations->count() }})</summary>
                    @include('customer-dashboard-operation-table', ['operations' => $olderOperations])
                </details>
            @endif
        @endif
    </section>
    <section class="customer-maintenance-panel"><h2>Maintenance notices</h2>
        @if(!$dashboard['maintenanceAvailable'])<p class="customer-dashboard-note">Maintenance information is unavailable.</p>
        @else @forelse($dashboard['maintenance'] as $notice)<dl class="customer-information"><div><dt>{{ $notice['active'] ? 'In progress' : 'Scheduled' }} · {{ $notice['services'] }}</dt><dd>{{ $utc($notice['starts']) }} – {{ $utc($notice['ends']) }}</dd></div></dl>@empty<p class="customer-dashboard-note">No active or upcoming service maintenance is announced.</p>@endforelse @endif
    </section>
</div>
