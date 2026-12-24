<?php

declare(strict_types=1);

$cfg['PmaAbsoluteUri'] = 'https://manage.asdesk.web.id/client/phpmyadmin/';
$cfg['TempDir'] = '/var/lib/asdesk-phpmyadmin-client/tmp';
$cfg['VersionCheck'] = false;
$cfg['Servers'][1] = [
    'auth_type' => 'signon',
    'host' => 'localhost',
    'AllowNoPassword' => false,
    'SignonScript' => '/etc/asdesk-client-pma-sso/signon.php',
    'SignonURL' => 'https://manage.asdesk.web.id/client/login',
    'LogoutURL' => 'https://manage.asdesk.web.id/client',
];
