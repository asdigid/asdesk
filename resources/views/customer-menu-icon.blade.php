@php
$menuIconPaths = match($menuIconLabel ?? '') {
    'Dashboard', 'Overview & usage' => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
    'Domains & DNS' => 'M3 12h18M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M12 3c-5 4-5 14 0 18 5-4 5-14 0-18',
    'DNS' => 'M4 5h16v5H4zM4 14h16v5H4zM7 7.5h.01M7 16.5h.01M11 7.5h6M11 16.5h6',
    'Databases' => 'M4 5c0-4 16-4 16 0s-16 4-16 0v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0',
    'Email Accounts' => 'M3 5h18v14H3zM3 6l9 7 9-7',
    'File Management' => 'M3 6h7l2 3h9v11H3z',
    'Addons' => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 17h7M17.5 14v7',
    'Scheduled Tasks' => 'M8 2v4m8-4v4M3 8h18M3 4h18v17H3zM8 12h3v3H8z',
    'Security Center' => 'M12 3 3 7v5c0 5 9 9 9 9s9-4 9-9V7zM8 12l3 3 5-6',
    'Account Settings' => 'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M5 19l2-2M17 7l2-2',
    'Help & Support' => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M9 8c0-3 6-3 6 0 0 2-3 2-3 5m0 3h.01',
    'Reseller', 'Hosting Accounts' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-3M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
    'Create Account' => 'M8 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8M1 21v-3a5 5 0 0 1 5-5h4m8-4v12m-6-6h12',
    'Backups & Restore' => 'M4 3h13l4 4v14H4zM8 3v6h8V3M8 21v-7h9v7',
    'Operation History' => 'M4 4h16v16H4zM8 8h8M8 12h8M8 16h5',
    default => 'M4 4h16v16H4zM8 8h8M8 12h8M8 16h5',
};
@endphp
<svg class="customer-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="{{ $menuIconPaths }}"/></svg>
