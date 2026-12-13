@php
    $secondaryName = strtolower(trim(preg_replace('/\bPlanned\b/i', '', $secondaryIconLabel ?? '')));
    $secondaryShapes = [
        'database' => 'M4 5c0-4 16-4 16 0s-16 4-16 0v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0',
        'users' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-3',
        'mail' => 'M3 5h18v14H3zM3 6l9 7 9-7',
        'globe' => 'M3 12h18M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M12 3c-5 4-5 14 0 18 5-4 5-14 0-18',
        'shield' => 'M12 3 3 7v5c0 5 9 9 9 9s9-4 9-9V7zM8 12l3 3 5-6',
        'lock' => 'M6 10h12v11H6zM8 10V7a4 4 0 0 1 8 0v3',
        'key' => 'M14 5a5 5 0 1 0 0 10 5 5 0 0 0 0-10M10 14l-7 7m0-4 4 4',
        'arrows' => 'M3 7h17m-4-4 4 4-4 4M21 17H4m4-4-4 4 4 4',
        'chart' => 'M4 3v18h17M8 16v-5m5 5V7m5 9v-8',
        'clock' => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M12 7v5l3 2',
        'folder' => 'M3 6h7l2 3h9v11H3z',
        'search' => 'M10 3a7 7 0 1 0 0 14 7 7 0 0 0 0-14M15 15l6 6',
        'branch' => 'M6 3v12a5 5 0 0 0 10 0V9M6 3a2 2 0 1 0 0 4 2 2 0 0 0 0-4M16 5a2 2 0 1 0 0 4 2 2 0 0 0 0-4',
        'tree' => 'M9 3h6v5H9zM3 16h6v5H3zM15 16h6v5h-6zM12 8v4M6 16v-4h12v4',
        'backup' => 'M4 3h13l4 4v14H4zM8 3v6h8V3M8 21v-7h9v7',
        'code' => 'M8 6l-6 6 6 6m8-12 6 6-6 6M14 3l-4 18',
        'document' => 'M5 3h10l4 4v14H5zM9 11h6m-6 4h6',
        'tools' => 'M14 4a6 6 0 0 0-7 7L2 16l6 6 5-5a6 6 0 0 0 7-7l-4 4-5-5z',
    ];
    $secondaryKey = match (true) {
        preg_match('~database users|reseller|^manage$~', $secondaryName) === 1 => 'users',
        preg_match('~subdomain~', $secondaryName) === 1 => 'tree',
        preg_match('~redirect|forward|routing|ftp|import~', $secondaryName) === 1 => 'arrows',
        preg_match('~autoresponder|auto responder|scheduled|cron~', $secondaryName) === 1 => 'clock',
        preg_match('~dkim|credentials|password~', $secondaryName) === 1 => 'key',
        preg_match('~ssl|system lock|directory protection~', $secondaryName) === 1 => 'lock',
        preg_match('~spam|protection|antivirus|security|spf|dmarc~', $secondaryName) === 1 => 'shield',
        preg_match('~statistic|usage|process|activity|bandwidth~', $secondaryName) === 1 => 'chart',
        preg_match('~dns|domain|cloudflare~', $secondaryName) === 1 => 'globe',
        preg_match('~mail accounts|mailbox|email|webmail|aliases|mailing list~', $secondaryName) === 1 => 'mail',
        preg_match('~explorer|tracker~', $secondaryName) === 1 => 'search',
        preg_match('~backup|restore~', $secondaryName) === 1 => 'backup',
        preg_match('~git~', $secondaryName) === 1 => 'branch',
        preg_match('~file manager|file management|scripts|installed~', $secondaryName) === 1 => 'folder',
        preg_match('~node|tomcat|wordpress|builder~', $secondaryName) === 1 => 'code',
        preg_match('~tools|fix account~', $secondaryName) === 1 => 'tools',
        preg_match('~mysql|mariadb|postgres|mongodb|databases~', $secondaryName) === 1 => 'database',
        default => 'document',
    };
@endphp
<svg class="customer-secondary-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="{{ $secondaryShapes[$secondaryKey] }}"/></svg>
