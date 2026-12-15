<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\User;
use App\ResellerUsage;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResellerPortalController extends Controller
{
    public function index(Request $request): View
    {
        $reseller = Reseller::forLogin($request->user());

        return view('reseller-portal', [
            'reseller' => $reseller,
            'canOpenClient' => $request->user()->canAccessWorkspace('client'),
            'sharedIp' => (json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true)['primary_ip'] ?? null),
            'backups' => $reseller->allows('backup') ? AccountOperation::query()->whereIn('hosting_account_id', $reseller->accounts()->select('id'))
                ->where('action', 'backup')->latest('id')->paginate(15, ['id', 'account_username', 'status', 'created_at'], 'backups')->withQueryString() : null,
            'dedicatedIps' => DB::table('dedicated_hosting_ips')->where('reseller_id', $reseller->id)->orderBy('address')->get(),
            'usageReport' => ResellerUsage::report($reseller),
            'operations' => AccountOperation::query()->where('requested_by', $request->user()->id)
                ->whereIn('hosting_account_id', $reseller->accounts()->select('id'))
                ->latest('id')->paginate(15, ['id', 'account_username', 'action', 'status', 'message', 'created_at'], 'operations')->withQueryString(),
            'accounts' => $reseller->accounts()->orderBy('username')->paginate(20)->withQueryString(),
            'packages' => HostingPackage::query()->whereIn('id', $reseller->approved_packages ?? [])
                ->where('is_active', true)->orderBy('name')->get(),
            'remaining' => $reseller->account_limit ? max(0, $reseller->account_limit - $reseller->reservedAccountCount()) : null,
            'phpDefault' => WebsitePhpDefault::version(),
        ]);
    }

    public function changePassword(Request $request): RedirectResponse
    {
        Reseller::forLogin($request->user());
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], chr(0))) {
            throw ValidationException::withMessages(['password' => 'Use a password of up to 72 bytes without null characters.']);
        }
        DB::transaction(function () use ($request, $data): void {
            $reseller = Reseller::forLogin($request->user(), true);
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! $user->is_active || $user->is_admin || ! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $user->password = $data['password'];
            $user->setRememberToken(null);
            $user->save();
            $request->user()->setRawAttributes($user->getAttributes(), true);
            $reseller->record($user->id, 'Reseller changed their panel password');
        }, 3);
        $request->session()->regenerate();

        return to_route('reseller.dashboard')->with('status', 'Password updated.');
    }

    public function operate(Request $request, int $account, AccountOperationController $operations): RedirectResponse
    {
        Reseller::forLogin($request->user());
        $data = $request->validate([
            'action' => ['required', Rule::in(['credentials', 'suspend', 'resume', 'package'])],
            'hosting_package_id' => ['exclude_unless:action,package', 'required', 'integer', Rule::exists('hosting_packages', 'id')->where('is_active', true)],
            'password' => ['exclude_unless:action,credentials', 'required', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        DB::transaction(function () use ($request, $account, $operations, $data): void {
            $target = HostingAccount::query()->whereKey($account)->lockForUpdate()->firstOrFail();
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($target->reseller_id === $reseller->id, 404);
            $privilege = $data['action'] === 'resume' ? 'suspend' : $data['action'];
            abort_unless($reseller->allows($privilege), 403);
            $actor = $request->user()->id;
            if ($privilege === 'package') {
                $package = (int) $data['hosting_package_id'];
                abort_unless(in_array($package, $reseller->approved_packages ?? [], true), 403);
                $operations->enqueueDelegatedPackage($target, $package, $actor);
            } else {
                $operations->enqueueDelegatedOperation($target, $data['action'], $data['password'] ?? null, $actor);
            }
            $reseller->record($actor, ucfirst($data['action']).' queued for '.$target->username);
        }, 3);

        return to_route('reseller.dashboard')->with('status', 'Account operation queued.');
    }
}
