<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MongoadminGatewayController extends Controller
{
    public function authorizeGateway(Request $request, string $scope): Response
    {
        $user = $request->user();
        $allowed = $user?->is_active && isset(DatabaseEngineSettings::tabs()['mongodb']) && match ($scope) {
            'admin' => Gate::forUser($user)->allows('accessAdmin', User::class),
            'kerja' => ! $user->is_admin && ! DB::table('panel_maintenance_settings')->find(1)?->enabled
                && $user->clientAccounts()->where('username', 'kerja')
                    ->whereIn('status', ['active', 'ssl_pending'])->exists(),
            default => false,
        };

        return response('', $allowed ? 204 : 403)->header('Cache-Control', 'no-store, private');
    }
}
