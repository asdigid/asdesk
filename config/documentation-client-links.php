<?php

return [
    'Overview' => [
        ['Dashboard', 'client.dashboard', []],
        ['Account Settings', 'client.settings.index', []],
    ],
    'Domains & DNS' => [
        ['Domains', 'client.domains.index', ['workspace' => 'domains']],
        ['SSL', 'client.domains.index', ['workspace' => 'ssl', 'tab' => 'autossl']],
        ['DNS', 'client.domains.index', ['workspace' => 'dns', 'tab' => 'dns']],
        ['All Domains', 'client.domains.index', ['workspace' => 'domains', 'tab' => 'all'], 'Domains'],
        ['Addon Domains', 'client.domains.index', ['workspace' => 'domains', 'tab' => 'domains', 'kind' => 'addon'], 'Domains'],
        ['Subdomains', 'client.domains.index', ['workspace' => 'domains', 'tab' => 'subdomains', 'kind' => 'subdomain'], 'Domains'],
        ['Domain Redirects', 'client.domains.index', ['workspace' => 'domains', 'tab' => 'redirects'], 'Domains'],
        ['Custom SSL', 'client.domains.index', ['workspace' => 'ssl', 'tab' => 'custom'], 'SSL'],
    ],
    'Databases' => [
        ['MySQL / MariaDB', 'client.databases.index', ['engine' => 'mysql']],
        ['PostgreSQL', 'client.databases.index', ['engine' => 'postgresql']],
        ['MongoDB', 'client.databases.index', ['engine' => 'mongodb']],
        ['Database Tools', 'client.databases.tools', []],
    ],
    'Email' => [
        ['Mail Accounts', 'client.email.index', ['group' => 'accounts']],
        ['Protection', 'client.email.index', ['group' => 'protection']],
        ['Activity', 'client.email.index', ['group' => 'activity']],
    ],
    'File Management' => [
        ['File System Lock', 'client.file-tools.index', ['page' => 'lock']],
        ['Antivirus Scan', 'client.file-tools.index', ['page' => 'scan']],
        ['FTP Accounts', 'client.file-tools.index', ['page' => 'ftp']],
        ['SFTP Accounts', 'client.file-management.sftp-accounts.index', []],
        ['Disk Usage', 'client.file-management.disk-usage.index', []],
        ['Log Viewer', 'client.file-tools.index', ['page' => 'logs']],
        ['Fix Permissions', 'client.file-tools.index', ['page' => 'repair']],
    ],
    'Backup & Scheduled Tasks' => [
        ['Restore', 'client.backup-restore.restore.index', []],
        ['Scheduled Tasks', 'client.scheduled-tasks.index', []],
    ],
    'Security Center' => [
        ['Directory Protection', 'client.security-center.directory-protection.index', []],
        ['SSH Keys', 'client.security-center.ssh-keys.index', []],
    ],
    'Help & Support' => [
        ['Documentation', 'client.settings.index', ['view' => 'documentation']],
        ['Troubleshooting', 'client.settings.index', ['view' => 'troubleshooting']],
        ['Support', 'client.support.index', []],
        ['About & Version', 'client.settings.index', ['view' => 'about']],
    ],
];
