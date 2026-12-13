<?php

use App\Http\Controllers\LoginLandingController;
use Illuminate\Support\Facades\Route;

Route::get('/', LoginLandingController::class)->name('panel.entry');

require __DIR__.'/asdesk-admin.php';
require __DIR__.'/asdesk-service-health-maintenance.php';
require __DIR__.'/asdesk-creation-progress.php';

require __DIR__.'/asdesk-dns.php';

require __DIR__.'/asdesk-sql.php';

require __DIR__.'/asdesk-phpmyadmin.php';

require __DIR__.'/asdesk-mail.php';
require __DIR__.'/asdesk-domain-action-progress.php';

require __DIR__.'/asdesk-server-settings.php';

require __DIR__.'/asdesk-account-packages.php';

require __DIR__.'/asdesk-recovery.php';

require __DIR__.'/asdesk-sftp.php';

require __DIR__.'/asdesk-server-tools.php';

require __DIR__.'/asdesk-security.php';

require __DIR__.'/asdesk-mongoadmin.php';

require __DIR__.'/asdesk-pgadmin-client.php';

require __DIR__.'/asdesk-server-migration.php';

require __DIR__.'/asdesk-client-domains.php';

require __DIR__.'/asdesk-client-databases.php';

require __DIR__.'/asdesk-client-email.php';

require __DIR__.'/asdesk-client-files.php';

// ASDIG CLIENT MANAGEMENT V1
require __DIR__.'/asdesk-client-management.php';

// ASDIG REMAINING CLIENT FILE TOOLS V1
require __DIR__.'/asdesk-client-file-tools.php';

require __DIR__.'/asdesk-client-settings.php';

require __DIR__.'/asdesk-script-installer.php';
