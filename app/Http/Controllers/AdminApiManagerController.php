<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PanelSecondFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminApiManagerController extends Controller
{
    public const SCOPES = [
        'accounts:read' => 'List and inspect hosting accounts',
        'accounts:create' => 'Provision hosting accounts',
        'accounts:suspend' => 'Suspend hosting accounts',
        'accounts:resume' => 'Resume hosting accounts',
        'accounts:package:update' => 'Change hosting packages',
        'accounts:password:update' => 'Reset hosting account passwords',
        'accounts:delete' => 'Terminate hosting accounts',
        'packages:read' => 'List active hosting packages',
        'sessions:create' => 'Create one-time client login links',
        'migrations:create' => 'Start server migration steps',
        'migrations:read' => 'Read server migration status',
        'domains:read' => 'Hosted domains',
        'usage:read' => 'Account disk and bandwidth usage',
        'operations:read' => 'Operation status',
    ];

    public const WHMCS_SCOPES = [
        'accounts:read', 'accounts:create', 'accounts:suspend', 'accounts:resume',
        'accounts:package:update', 'accounts:password:update', 'accounts:delete',
        'packages:read', 'usage:read', 'sessions:create', 'operations:read',
    ];

    public const ASDESK_MIGRATION_SCOPES = [
        'accounts:read', 'migrations:create', 'migrations:read', 'operations:read',
    ];

    public function index(?string $issuedToken = null): Response
    {
        $page = route('admin.asdig-settings.index', ['section' => 'api-manager'], absolute: false);
        $tokens = DB::table('asdig_admin_api_tokens as token')
            ->leftJoin('users as owner', 'owner.id', '=', 'token.created_by')
            ->select('token.id', 'token.name', 'token.integration_profile', 'token.prefix', 'token.scopes', 'token.allowed_ips', 'token.expires_at',
                'token.revoked_at', 'token.created_at', 'owner.name as owner_name')
            ->latest('token.id')->simplePaginate(20, pageName: 'tokens')->withPath($page);

        $audit = DB::table('asdig_admin_api_audit as audit')
            ->join('asdig_admin_api_tokens as token', 'token.id', '=', 'audit.token_id')
            ->leftJoin('users as actor', 'actor.id', '=', 'audit.actor_id')
            ->select('audit.*', 'token.name as token_name', 'actor.name as actor_name')
            ->latest('audit.id')->simplePaginate(25, pageName: 'audit')->withPath($page);

        return response()->view('asdig-api-manager', [
            'tokens' => $tokens,
            'requireTokenCode' => (bool) PanelSecondFactor::policy()->api_tokens,
            'audit' => $audit,
            'scopeOptions' => self::SCOPES,
            'issuedToken' => $issuedToken,
            'formatTime' => static fn (string $value): string => Carbon::parse($value, config('app.timezone'))
                ->setTimezone('Asia/Jakarta')->format('d M Y H:i').' WIB',
        ])->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request): Response
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'integration_profile' => ['required', Rule::in(['custom', 'whmcs', 'asdesk-migration'])],
            'allowed_ips_text' => ['nullable', 'string', 'max:4096'],
            'scopes' => [Rule::requiredIf($request->input('integration_profile') === 'custom'), 'array', 'list', 'min:1', 'max:14'],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::SCOPES))],
            'expires_in' => ['required', 'integer', Rule::in([7, 30, 90])],
        ]);
        $allowedIps = array_values(array_filter(array_map(
            'trim',
            preg_split('/[\r\n,]+/', $data['allowed_ips_text'] ?? '') ?: [],
        ), static fn (string $ip): bool => $ip !== ''));
        validator(['allowed_ips' => $allowedIps], [
            'allowed_ips' => ['array', 'max:32'],
            'allowed_ips.*' => ['required', 'ip', 'distinct'],
        ])->validate();
        $scopes = match ($data['integration_profile']) {
            'whmcs' => self::WHMCS_SCOPES,
            'asdesk-migration' => self::ASDESK_MIGRATION_SCOPES,
            default => $data['scopes'],
        };

        $token = 'asdig_'.bin2hex(random_bytes(32));
        $actorId = $request->user()->getAuthIdentifier();
        DB::transaction(function () use ($request, $data, $allowedIps, $scopes, $token, $actorId): void {
            $policy = DB::table('asdig_mfa_policy')->lockForUpdate()->find(1);
            abort_unless($policy, 503);
            if ($policy->api_tokens) {
                $code = $request->input('code');
                if (! is_string($code) || $code === '' || strlen($code) > 64) {
                    throw ValidationException::withMessages(['code' => 'Enter a fresh authenticator or recovery code.']);
                }
                $user = User::query()->lockForUpdate()->findOrFail($actorId);
                abort_unless($user->can('accessAdmin', User::class), 403);
                PanelSecondFactor::consumeCode($user, $code);
            }

            $now = now();
            $id = DB::table('asdig_admin_api_tokens')->insertGetId([
                'name' => $data['name'],
                'integration_profile' => $data['integration_profile'],
                'digest' => hash('sha256', $token),
                'prefix' => substr($token, 0, 16),
                'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
                'allowed_ips' => $allowedIps === [] ? null : json_encode($allowedIps, JSON_THROW_ON_ERROR),
                'created_by' => $actorId,
                'created_at' => $now,
                'expires_at' => $now->copy()->addDays((int) $data['expires_in']),
            ]);

            DB::table('asdig_admin_api_audit')->insert([
                'token_id' => $id, 'actor_id' => $actorId, 'event' => 'token.created', 'created_at' => $now,
            ]);
        });

        return $this->index($token);
    }

    public function revoke(Request $request, int $token): RedirectResponse
    {
        DB::transaction(function () use ($request, $token): void {
            $now = now();
            $updated = DB::table('asdig_admin_api_tokens')->where('id', $token)
                ->whereNull('revoked_at')->update(['revoked_at' => $now]);

            if ($updated === 1) {
                DB::table('asdig_admin_api_audit')->insert([
                    'token_id' => $token,
                    'actor_id' => $request->user()->getAuthIdentifier(),
                    'event' => 'token.revoked',
                    'created_at' => $now,
                ]);
            }
        });

        return redirect()->route('admin.asdig-settings.index', ['section' => 'api-manager'])
            ->with('api_manager_status', 'The token is no longer active.');
    }
}
