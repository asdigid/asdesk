<?php

return [
    'groups' => [
        'server' => [
            'label' => 'Mail Server',
            'default' => 'overview',
            'tabs' => ['overview' => 'Server Status', 'configuration' => 'Configuration', 'sender_ip' => 'Sender IP'],
        ],
        'accounts' => [
            'label' => 'Mail Accounts',
            'default' => 'domains',
            'tabs' => ['domains' => 'Mail Domains', 'mailboxes' => 'Mailbox', 'webmail' => 'Webmail', 'aliases' => 'Aliases & Forwarders', 'auto_forward' => 'Auto Forward', 'autoresponders' => 'Auto Responder', 'mailing_lists' => 'Mailing List'],
        ],
        'protection' => [
            'label' => 'Protection',
            'default' => 'spam',
            'tabs' => ['spam' => 'Spam Protection', 'dkim' => 'DKIM', 'spf' => 'SPF', 'dmarc' => 'DMARC', 'rdns' => 'rDNS Checker', 'sending_limits' => 'Sending Limits'],
        ],
        'activity' => [
            'label' => 'Activity',
            'default' => 'statistics',
            'tabs' => ['statistics' => 'Mail Statistics', 'queue' => 'Mail Queue', 'logs' => 'Mail Logs', 'explorer' => 'Mail Explorer'],
        ],
    ],
];
