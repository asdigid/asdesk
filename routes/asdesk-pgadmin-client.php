<?php

use App\DatabaseEngineSettings;
use App\Models\HostingAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/client/pgadmin/authorize', function (Request $request) {
    $user = $request->user();
    $allowed = $user?->is_active
        && ! $user->is_admin
        && isset(DatabaseEngineSettings::tabs()['postgresql'])
        && ! DB::table('panel_maintenance_settings')->find(1)?->enabled
        && $user->clientAccounts()->where('username', 'kerja')
            ->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->exists();

    return response('', $allowed ? 204 : 403)->header('Cache-Control', 'no-store, private');
})->middleware('auth.session')->name('client.pgadmin.authorize');
