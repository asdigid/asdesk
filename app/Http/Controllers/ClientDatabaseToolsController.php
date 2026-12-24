<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Models\HostingAccount;
use App\Models\SqlDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ClientDatabaseToolsController extends Controller
{
    public function authorizePhpMyAdmin(Request $request): Response
    {
        $user = $request->user();
        if (! $user?->is_active || $user->is_admin || ! $user->canAccessWorkspace('client')
            || ! isset(DatabaseEngineSettings::tabs()['mysql'])
            || DB::table('panel_maintenance_settings')->find(1)?->enabled) {
            return response('', 403)->header('Cache-Control', 'no-store, private');
        }

        $accounts = $user->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->get();
        $available = SqlDatabase::query()->whereIn('hosting_account_id', $accounts->modelKeys())
            ->where('managed', true)->where('present', true)->get()->contains(function (SqlDatabase $database) use ($accounts): bool {
                $owner = $accounts->firstWhere('id', $database->hosting_account_id);

                return $owner !== null && str_starts_with($database->name, $owner->username.'_');
            });
        if (! $available || $accounts->count() > 100 || ! $request->hasSession()) {
            return response('', 403)->header('Cache-Control', 'no-store, private');
        }

        $key = @file_get_contents('/etc/asdesk-client-pma-sso/key');
        if (! is_string($key) || strlen($key) !== 32) {
            return response('', 403)->header('Cache-Control', 'no-store, private');
        }
        $payload = base64_encode(json_encode([
            'actor' => (int) $user->id,
            'accounts' => array_map('intval', $accounts->modelKeys()),
            'session' => hash('sha256', $request->session()->getId()),
            'expires' => time() + 120,
        ], JSON_THROW_ON_ERROR));
        $token = $payload.'.'.hash_hmac('sha256', $payload, $key);

        return response('', 204)->header('Cache-Control', 'no-store, private')
            ->header('X-Asdig-Client-Pma-Token', $token);
    }
}
