<?php

use App\Console\ScheduledBackups;
use App\Http\Controllers\AccountOperationController;
use App\Http\Controllers\BackupDeletionController;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('asdig:scheduled-backups', function (): void {
    $backups = app(ScheduledBackups::class);
    $backups->run(app(AccountOperationController::class));
    $backups->prune(app(BackupDeletionController::class));
    $backups->pruneDeletedAccountRecovery(app(BackupDeletionController::class));
})->purpose('Queue due scheduled account backups');
