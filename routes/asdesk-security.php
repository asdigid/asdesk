<?php

use App\Http\Controllers\SecurityCenterController;
use App\Http\Controllers\SslCertificatesController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/security')->name('admin.security.')->middleware(['auth', 'can:accessAdmin,'.User::class])->group(function (): void {
    Route::get('/scan-overview', [SecurityCenterController::class, 'overview'])->name('scan-overview');
    Route::get('/scan-overview/{scanner}', [SecurityCenterController::class, 'scannerStatus'])
        ->middleware('throttle:30,1')->name('scan-status');
    Route::get('/firewall-overview', [SecurityCenterController::class, 'firewallOverview'])->name('firewall-overview');
    Route::get('/firewall-overview/status/{section}', [SecurityCenterController::class, 'firewallStatus'])
        ->middleware('throttle:30,1')->name('firewall-status');
    Route::get('/csf-firewall', [SecurityCenterController::class, 'csfOverview'])->name('csf-firewall');
    Route::post('/csf-firewall', [SecurityCenterController::class, 'csfAction'])
        ->middleware('throttle:12,1,security-center:')->name('csf-action');
    Route::get('/ssl-certificates', [SslCertificatesController::class, 'index'])->name('ssl-certificates');
    Route::post('/ssl-certificates/operations', [SslCertificatesController::class, 'store'])->middleware('throttle:10,1')->name('ssl-store');
    Route::get('/ssl-certificates/operations/{operation}', [SslCertificatesController::class, 'operation'])->whereNumber('operation')->name('ssl-operation');
    foreach (SecurityCenterController::TITLES as $page => $title) {
        if ($page === 'ssl-certificates') {
            continue;
        }
        Route::get('/'.$page, [SecurityCenterController::class, 'index'])->defaults('page', $page)->name($page);
    }
    Route::redirect('/', '/admin/security/login-security');
    Route::post('/{page}', [SecurityCenterController::class, 'store'])
        ->middleware('throttle:12,1,security-center:')->name('store');
});
