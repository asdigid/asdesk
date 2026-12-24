<?php

return [
    'security' => [
        'label' => 'Security Tools', 'sidebar_label' => 'Security Center', 'sidebar_children' => true,
        'icon' => 'M12 3 3 7v6c0 5 9 9 9 9s9-4 9-9V7l-9-4M8 12l3 3 5-6',
        'route' => 'admin.security.login-security',
        'matches' => ['admin.security.scan-overview', 'admin.security.login-security', 'admin.security.user-monitoring', 'admin.security.selinux', 'admin.security.process-security', 'admin.security.resource-limits', 'admin.security.user-limits', 'admin.security.malware-scanner', 'admin.security.rkhunter', 'admin.security.lynis', 'admin.security.symlink-scanner'],
        'items' => [
            ['label' => 'Login Security', 'route' => 'admin.security.login-security', 'matches' => ['admin.security.login-security']],
            ['label' => 'User Monitoring', 'route' => 'admin.security.user-monitoring', 'matches' => ['admin.security.user-monitoring']],
            ['label' => 'SELinux', 'route' => 'admin.security.selinux', 'matches' => ['admin.security.selinux']],
            ['label' => 'Process Security', 'route' => 'admin.security.process-security', 'matches' => ['admin.security.process-security']],
            ['label' => 'Limits', 'route' => 'admin.security.resource-limits', 'matches' => ['admin.security.resource-limits', 'admin.security.user-limits']],
            ['label' => 'Scanner', 'route' => 'admin.security.scan-overview', 'matches' => [
                'admin.security.scan-overview', 'admin.security.malware-scanner', 'admin.security.rkhunter',
                'admin.security.lynis', 'admin.security.symlink-scanner',
            ]],
        ],
    ],
    'ssh' => [
        'sidebar_parent' => 'security',
        'label' => 'SSH',
        'route' => 'admin.security.shell-access',
        'matches' => ['admin.security.shell-access', 'admin.security.ssh-configuration', 'admin.security.ssh-keys', 'admin.security.ssh-login-manager'],
        'items' => [
            ['label' => 'Shell Access', 'route' => 'admin.security.shell-access', 'matches' => ['admin.security.shell-access']],
            ['label' => 'SSH Configuration', 'route' => 'admin.security.ssh-configuration', 'matches' => ['admin.security.ssh-configuration']],
            ['label' => 'SSH Keys', 'route' => 'admin.security.ssh-keys', 'matches' => ['admin.security.ssh-keys']],
            ['label' => 'SSH Login Manager', 'route' => 'admin.security.ssh-login-manager', 'matches' => ['admin.security.ssh-login-manager']],
        ],
    ],
    'firewall' => [
        'sidebar_parent' => 'security',
        'label' => 'Firewall Manager',
        'route' => 'admin.security.firewall-overview',
        'matches' => ['admin.security.firewall-overview', 'admin.security.csf-firewall', 'admin.security.firewall-rules', 'admin.security.modsecurity', 'admin.security.access-rules'],
        'items' => [
            ['label' => 'Overview', 'route' => 'admin.security.firewall-overview', 'matches' => ['admin.security.firewall-overview']],
            ['label' => 'CSF Firewall', 'route' => 'admin.security.csf-firewall', 'matches' => ['admin.security.csf-firewall']],
            ['label' => 'Firewall Rules', 'route' => 'admin.security.firewall-rules', 'matches' => ['admin.security.firewall-rules']],
            ['label' => 'ModSecurity', 'route' => 'admin.security.modsecurity', 'matches' => ['admin.security.modsecurity']],
            ['label' => 'Access Rules', 'route' => 'admin.security.access-rules', 'matches' => ['admin.security.access-rules']],
        ],
    ],
    'ssl-certificates' => [
        'sidebar_parent' => 'security',
        'label' => 'SSL Certificates',
        'route' => 'admin.security.ssl-certificates',
        'matches' => ['admin.security.ssl-certificates'],
    ],
];
