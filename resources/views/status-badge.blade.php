@php
    $badgeLabel = $badgeText ?? ucfirst(str_replace('_', ' ', $status));
    $badgeTone = $tone ?? match (str_replace(' ', '_', strtolower($status))) {
        'active', 'issued', 'succeeded', 'authoritative_ready', 'ready' => 'success',
        'failed', 'inactive', 'expired', 'suspended' => 'danger',
        'activating', 'pending', 'expiring', 'renewing', 'warning', 'provisioning', 'dns_pending', 'ssl_pending' => 'warning',
        'running' => 'running',
        default => 'neutral',
    };
@endphp
<span class="asdesk-status-badge" data-tone="{{ $badgeTone }}">{{ $badgeLabel }}</span>
