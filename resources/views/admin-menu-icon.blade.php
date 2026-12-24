@php
    $menuIconPath = match (true) {
        $iconLabel === 'Email All Users' => 'M3 5h18v14H3zM3 6l9 7 9-7',
        preg_match('/create|add account/i', $iconLabel) === 1 => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m18-13v6m-3-3h6M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z',
        preg_match('/logs?|history|audit/i', $iconLabel) === 1 => 'M5 3h10l4 4v14H5zM14 3v5h5M8 12h8m-8 4h8',
        preg_match('/ownership|delegat/i', $iconLabel) === 1 => 'M12 3v5m0 0H5v6m7-6h7v6M2 14h6v6H2zm14 0h6v6h-6zM9 2h6v3H9z',
        preg_match('/feature sets?/i', $iconLabel) === 1 => 'M4 6l1 1 2-2m-3 7 1 1 2-2m-3 7 1 1 2-2M10 6h10m-10 6h10m-10 6h10',
        preg_match('/\bdns\b|nameserver/i', $iconLabel) === 1 => 'M12 3a3 3 0 1 0 0 6 3 3 0 0 0 0-6Zm-7 12a3 3 0 1 0 0 6 3 3 0 0 0 0-6Zm14 0a3 3 0 1 0 0 6 3 3 0 0 0 0-6ZM12 9v3H5v3m7-3h7v3',
        preg_match('/shell|\bssh\b/i', $iconLabel) === 1 => 'M3 4h18v16H3zm4 5 3 3-3 3m6 0h4',
        preg_match('/ssl|certificate/i', $iconLabel) === 1 => 'M6 3h12v13H6zM9 16v5l3-2 3 2v-5m-6-9h6m-6 4h6',
        preg_match('/aliases?|forwarding/i', $iconLabel) === 1 => 'M4 19v-4a5 5 0 0 1 5-5h10m-5-5 5 5-5 5',
        preg_match('/mailboxes/i', $iconLabel) === 1 => 'M3 12l3-7h12l3 7v7H3zm0 0h5l2 3h4l2-3h5',
        preg_match('/api/i', $iconLabel) === 1 => 'M8 8h8v8H8zM3 10h5m-5 4h5m8-4h5m-5 4h5M10 3v5m4-5v5m-4 8v5m4-5v5',
        preg_match('/themes?|language/i', $iconLabel) === 1 => 'M12 3a9 9 0 1 0 0 18h1a2 2 0 0 0 0-4 2 2 0 0 1 0-4h4a4 4 0 0 0 0-8 9 9 0 0 0-5-2ZM7 10h.01M10 7h.01M15 7h.01',
        preg_match('/account|users?/i', $iconLabel) === 1 => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.87M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Zm3-4a4 4 0 0 1 0 8',
        preg_match('/firewall|security|modsecurity|access/i', $iconLabel) === 1 => 'M12 22s7-3 7-10V5l-7-3-7 3v7c0 7 7 10 7 10Zm-3-10 2 2 4-4',
        preg_match('/domains?|network|ipv[46]|\bip\b|sites?/i', $iconLabel) === 1 => 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM2 12h20m-10-10a16 16 0 0 1 0 20 16 16 0 0 1 0-20Z',
        preg_match('/mail|spam|sender|postfix|dovecot/i', $iconLabel) === 1 => 'M3 5h18v14H3zM3 6l9 7 9-7',
        preg_match('/database|mysql|mariadb|sql/i', $iconLabel) === 1 => 'M20 5c0 2-3.6 3-8 3S4 7 4 5s3.6-3 8-3 8 1 8 3Zm0 0v14c0 2-3.6 3-8 3s-8-1-8-3V5m16 7c0 2-3.6 3-8 3s-8-1-8-3',
        preg_match('/backup|archive|restore|package/i', $iconLabel) === 1 => 'M4 7h16v14H4zM3 3h18v4H3zm6 9h6',
        preg_match('/migration|transfer|redirect|forward/i', $iconLabel) === 1 => 'M4 7h16m-4-4 4 4-4 4m4 6H4m4-4-4 4 4 4',
        preg_match('/configuration|settings|general|default|preferences/i', $iconLabel) === 1 => 'M10 3h4l.5 2.4 1.8 1 2.3-.8 2 3.4-1.8 1.6v2.8l1.8 1.6-2 3.4-2.3-.8-1.8 1L14 21h-4l-.5-2.4-1.8-1-2.3.8-2-3.4 1.8-1.6v-2.8L3.4 9l2-3.4 2.3.8 1.8-1L10 3Zm5 9a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
        preg_match('/server|services|process|system|pools/i', $iconLabel) === 1 => 'M3 4h18v6H3zm0 10h18v6H3zm4-7h.01M7 17h.01',
        preg_match('/overview|summary|statistics|activity|monitor/i', $iconLabel) === 1 => 'M3 3v18h18M7 15l4-4 3 2 5-6',
        preg_match('/php|script|extension|versions|tools/i', $iconLabel) === 1 => 'm8 6-6 6 6 6m8-12 6 6-6 6m-2-15-4 18',
        default => 'M4 6h2m-2 6h2m-2 6h2M10 6h10m-10 6h10m-10 6h10',
    };
@endphp
<svg class="asdig-tab-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $menuIconPath }}"/></svg>
