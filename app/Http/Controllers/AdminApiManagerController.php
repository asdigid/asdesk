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
        'accounts:read' => 'Hosting accounts',
        'domains:read' => 'Hosted domains',
        'operations:read' => 'Operation status',
    ];

    public function index(?string $issuedToken = null): Response
    {
        $page = route('admin.asdig-settings.index', ['section' => 'api-manager'], absolute: false);
        $tokens = DB::table('asdig_admin_api_tokens as token')
            ->leftJoin('users as owner', 'owner.id', '=', 'token.created_by')
            ->select('token.id', 'token.name', 'token.prefix', 'token.scopes', 'token.expires_at',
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
            'scopes' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::SCOPES))],
            'expires_in' => ['required', 'integer', Rule::in([7, 30, 90])],
        ]);

        $token = 'asdig_'.bin2hex(random_bytes(32));
        $actorId = $request->user()->getAuthIdentifier();
        DB::transaction(function () use ($request, $data, $token, $actorId): void {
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
                'digest' => hash('sha256', $token),
                'prefix' => substr($token, 0, 16),
                'scopes' => json_encode($data['scopes'], JSON_THROW_ON_ERROR),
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
