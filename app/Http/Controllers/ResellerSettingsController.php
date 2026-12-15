<?php

namespace App\Http\Controllers;

use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\ResellerPackage;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResellerSettingsController extends Controller
{
    private const LIMITS = ['account_limit', 'disk_quota_mb', 'bandwidth_limit_gb'];

    private const HOST = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i';

    private function sharedIp(): ?string
    {
        $state = DB::table('server_settings_states')->find(1);
        $ip = $state ? (json_decode($state->facts, true)['primary_ip'] ?? null) : null;

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null;
    }

    public function edit(Reseller $reseller): View
    {
        return view('reseller-settings', [
            'reseller' => $reseller,
            'login' => User::find($reseller->login_user_id) ?? $reseller->hostingAccount?->loginUser,
            'presets' => DB::table('reseller_presets')->orderBy('name')->get(),
            'packages' => HostingPackage::query()->where(fn ($query) => $query->where('owner_reseller_id', $reseller->id)->orWhere(fn ($shared) => $shared->whereNull('owner_reseller_id')->where('is_active', true)))->orderBy('name')->get(),
            'serverIp' => $this->sharedIp(),
        ]);
    }

    public function save(Request $request, Reseller $reseller): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['profile', 'login', 'save_preset', 'apply_preset'])],
            'account_limit' => 'required_if:mode,profile|nullable|integer|min:0|max:1000000',
            'disk_quota_mb' => 'required_if:mode,profile|nullable|integer|min:0|max:2147483647',
            'bandwidth_limit_gb' => 'required_if:mode,profile|nullable|integer|min:0|max:2147483647',
            'privileges' => ['sometimes', 'array', 'list', 'max:'.count(Reseller::PRIVILEGES)],
            'privileges.*' => ['required', 'distinct', Rule::in(array_keys(Reseller::PRIVILEGES))],
            'approved_packages' => 'sometimes|array|list|max:100',
            'approved_packages.*' => ['required', 'integer', 'distinct', Rule::exists('hosting_packages', 'id')->where(fn ($query) => $query->where('owner_reseller_id', $reseller->id)->orWhere(fn ($shared) => $shared->whereNull('owner_reseller_id')->where('is_active', true)))],
            'ns1' => ['required_with:ns2', 'nullable', 'string', 'max:253', 'regex:'.self::HOST],
            'ns2' => ['required_with:ns1', 'nullable', 'string', 'max:253', 'regex:'.self::HOST],
            'shared_ip' => ['nullable', 'ipv4', Rule::in(array_filter([$this->sharedIp(), $reseller->shared_ip]))],
            'email' => ['required_if:mode,login', 'nullable', 'email', 'max:254'],
            'password' => ['nullable', 'string', 'min:12', 'max:72', 'confirmed'],
            'login_active' => 'sometimes|boolean',
            'link_existing_login' => 'sometimes|boolean',
            'preset_name' => ['required_if:mode,save_preset', 'nullable', 'string', 'max:120', 'unique:reseller_presets,name'],
            'preset_id' => 'required_if:mode,apply_preset|nullable|integer|exists:reseller_presets,id',
        ]);
        DB::transaction(function () use ($request, $reseller, $data): void {
            $current = Reseller::query()->lockForUpdate()->findOrFail($reseller->id);
            if ($current->archived_at !== null) {
                throw ValidationException::withMessages(['mode' => 'Archived reseller settings are read-only.']);
            }
            $actor = $request->user()->id;
            switch ($data['mode']) {
                case 'login':
                    $user = User::query()->lockForUpdate()->find($current->login_user_id);
                    abort_if($user?->is_admin, 403);
                    $email = strtolower($data['email']);
                    if ($user === null && ($inherited = $current->hostingAccount?->loginUser)) {
                        if ($email !== strtolower($inherited->email) || ! empty($data['password']) || $request->boolean('link_existing_login')) {
                            throw ValidationException::withMessages(['email' => 'This reseller uses the panel login of its linked hosting account.']);
                        }
                        $current->login_enabled = $request->boolean('login_active');
                        $current->save();
                        $current->record($actor, 'Inherited reseller access updated');

                        break;
                    }
                    if ($request->boolean('link_existing_login')) {
                        if ($user !== null) {
                            throw ValidationException::withMessages(['email' => 'This reseller already has a panel login. Reload the settings to review it.']);
                        }
                        $existing = Reseller::linkableLogin($email);
                        if ($existing === null) {
                            throw ValidationException::withMessages(['email' => 'Choose an active customer panel login without a reseller workspace.']);
                        }
                        $current->login_user_id = $existing->id;
                        $current->login_enabled = $request->boolean('login_active');
                        $current->save();
                        $current->record($actor, 'Existing panel login linked to reseller');

                        break;
                    }
                    if (User::query()->where('email', $email)->where('id', '!=', $user?->id ?? 0)->exists()) {
                        throw ValidationException::withMessages(['email' => 'This email is already used by a panel login.']);
                    }
                    if ($user === null && empty($data['password'])) {
                        throw ValidationException::withMessages(['password' => 'Set an initial password for the reseller login.']);
                    }
                    $user ??= new User;
                    $user->name = $current->name;
                    $user->email = $email;
                    $user->is_admin = false;
                    if (! $user->exists || $request->boolean('login_active')) {
                        $user->is_active = true;
                    }
                    if (! empty($data['password'])) {
                        if (strlen($data['password']) > 72 || str_contains($data['password'], chr(0))) {
                            throw ValidationException::withMessages(['password' => 'Use a password of up to 72 bytes without null characters.']);
                        }
                        $user->password = $data['password'];
                    }
                    $user->save();
                    $current->login_user_id = $user->id;
                    $current->login_enabled = $request->boolean('login_active');
                    $current->save();
                    $current->record($actor, 'Reseller login settings updated');
                    break;
                case 'save_preset':
                    $settings = $current->only(self::LIMITS);
                    $settings['privileges'] = $current->privileges ?? [];
                    DB::table('reseller_presets')->insert(['name' => $data['preset_name'], 'settings' => json_encode($settings, JSON_THROW_ON_ERROR)]);
                    $current->record($actor, 'Saved reseller preset '.$data['preset_name']);
                    break;
                case 'apply_preset':
                    $preset = ResellerPackage::query()->sharedLock()->findOrFail($data['preset_id']);
                    $settings = $preset->settings;
                    $current->ensureAccountCapacity((int) $settings['account_limit'], 0);
                    $current->resellerPackage()->associate($preset);
                    $current->package_limits = $preset->limits();
                    $current->forceFill($settings)->save();
                    $current->record($actor, 'Applied reseller preset '.$preset->name);
                    break;
                case 'profile':
                    $nameservers = isset($data['ns1']) ? [strtolower($data['ns1']), strtolower($data['ns2'])] : null;
                    if ($nameservers && $nameservers[0] === $nameservers[1]) {
                        throw ValidationException::withMessages(['ns2' => 'Use two distinct nameservers.']);
                    }
                    $current->ensureAccountCapacity((int) $data['account_limit'], 0);
                    $settings = array_intersect_key($data, array_flip(self::LIMITS));
                    $current->forceFill($settings + [
                        'privileges' => $data['privileges'] ?? [],
                        'approved_packages' => array_map('intval', $data['approved_packages'] ?? []),
                        'nameservers' => $nameservers,
                        'shared_ip' => $data['shared_ip'] ?? null,
                    ])->save();
                    $current->record($actor, 'Limits, privileges and provisioning defaults updated');
                    break;
            }
        }, 3);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Reseller settings saved.']);
        }

        return to_route('admin.resellers.settings', $reseller)->with('status', 'Reseller settings saved.');
    }
}
