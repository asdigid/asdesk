<?php

return [
    'website-logs' => ['label' => 'Website Logs'],
    'mail-logs' => [
        'label' => 'Mail Logs',
        'description' => 'Inspect recent mail delivery, authentication, and spam filtering activity.',
        'sources' => ['mail-services' => 'Mail service journal', 'mail-file' => 'Mail log file'],
    ],
    'system-logs' => [
        'label' => 'System Logs',
        'description' => 'Inspect the system journal for the current boot.',
        'sources' => ['system' => 'System journal', 'kernel' => 'Kernel journal', 'ssh' => 'SSH journal', 'nginx' => 'NGINX journal'],
    ],
    'panel-logs' => [
        'label' => 'Panel Logs',
        'description' => 'Inspect Laravel application logs, PHP-FPM activity, and ASDesk worker output.',
        'sources' => ['panel-application' => 'Laravel application log', 'panel-workers' => 'ASDesk worker journal', 'panel-php' => 'Panel PHP-FPM journal'],
    ],
    'logrotate' => [
        'label' => 'Logrotate',
        'description' => 'Inspect rotation service activity and the installed website log rotation policy.',
        'sources' => ['rotation-journal' => 'Logrotate service journal', 'rotation-policy' => 'Website log rotation policy'],
    ],
];
