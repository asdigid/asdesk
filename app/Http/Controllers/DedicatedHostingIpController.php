<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\Reseller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DedicatedHostingIpController extends Controller
{
    public function index(): View
    {
        return view('dedicated-hosting-ips', [
            'candidates' => $this->availableAddresses(),
            'resellers' => Reseller::query()->where('is_active', true)->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'pool' => DB::table('dedicated_hosting_ips as ip')->join('resellers as r', 'r.id', '=', 'ip.reseller_id')
                ->leftJoin('hosting_accounts as a', 'a.id', '=', 'ip.hosting_account_id')
                ->select('ip.*', 'r.name as reseller_name', 'a.username')->orderBy('ip.address')->get(),
        ]);
    }

    public function allocate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'address' => ['required', 'ipv4', Rule::in($this->availableAddresses())],
            'reseller_id' => ['required', 'integer'],
        ]);

        DB::transaction(function () use ($request, $data): void {
            $reseller = Reseller::query()->whereKey($data['reseller_id'])->where('is_active', true)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            $inserted = DB::table('dedicated_hosting_ips')->insertOrIgnore([
                'address' => $data['address'],
                'reseller_id' => $reseller->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted !== 1) {
                throw ValidationException::withMessages(['address' => 'This address is already allocated.']);
            }
            $reseller->record($request->user()->id, 'Allocated dedicated hosting IP '.$data['address']);
        }, 3);

        return back()->with('status', 'Dedicated IP allocated.');
    }

    public function release(Request $request, int $ip): RedirectResponse
    {
        DB::transaction(function () use ($request, $ip): void {
            $address = DB::table('dedicated_hosting_ips')->lockForUpdate()->find($ip);
            abort_if($address === null, 404);
            if ($address->hosting_account_id !== null || $address->reserved_by_operation !== null) {
                throw ValidationException::withMessages(['address' => 'Wait for pending work or return the account to the shared IP before releasing this address.']);
            }
            DB::table('dedicated_hosting_ips')->delete($ip);
            Reseller::query()->findOrFail($address->reseller_id)->record($request->user()->id, 'Released dedicated hosting IP '.$address->address);
        }, 3);

        return back()->with('status', 'Dedicated IP returned to the server inventory.');
    }

    public function assign(Request $request, int $account, AccountOperationController $operations): RedirectResponse
    {
        $admin = $request->routeIs('admin.resellers.ips.restore');
        $data = $request->validate(['ip' => [$admin ? 'prohibited' : 'nullable', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $account, $operations, $data, $admin): void {
            $target = HostingAccount::query()->lockForUpdate()->findOrFail($account);
            $reseller = $admin ? Reseller::query()->findOrFail($target->reseller_id) : Reseller::forLogin($request->user(), true);
            abort_unless($target->reseller_id === $reseller->id, 404);
            abort_unless($admin || $reseller->allows('dedicated_ip'), 403);
            $current = DB::table('dedicated_hosting_ips')->where('hosting_account_id', $target->id)->lockForUpdate()->first();
            $available = isset($data['ip']) ? DB::table('dedicated_hosting_ips')->where('reseller_id', $reseller->id)->lockForUpdate()->find($data['ip']) : null;
            abort_if(isset($data['ip']) && ! $available, 404);
            if ($available?->id === $current?->id || ($available && ($available->hosting_account_id !== null || $available->reserved_by_operation !== null))) {
                throw ValidationException::withMessages(['ip' => 'Choose a different, available address.']);
            }
            if ($available && DB::table('hosting_domains')->where('hosting_account_id', $target->id)->exists()) {
                throw ValidationException::withMessages(['ip' => 'Dedicated IPv4 is available for primary-only hosting accounts.']);
            }
            $operation = $operations->enqueueDedicatedIp($target, $current?->id, $available?->id, $request->user()->id);
            if ($available) {
                DB::table('dedicated_hosting_ips')->where('id', $available->id)->update(['reserved_by_operation' => $operation->id, 'updated_at' => now()]);
            }
            $reseller->record($request->user()->id, 'Hosting IP change queued for '.$target->username.' (operation #'.$operation->id.')');
        }, 3);

        return redirect()->to($admin ? route('admin.resellers.ips.index') : route('reseller.dashboard').'#ip-assignment')
            ->with('status', 'Hosting IP change queued.');
    }

    /** @return list<string> */
    private function availableAddresses(): array
    {
        $facts = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
        if (! filter_var($facts['primary_ip'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [];
        }

        $allocated = DB::table('dedicated_hosting_ips')->pluck('address')->all();

        return collect($facts['network']['addresses'] ?? [])
            ->filter(fn (array $entry): bool => ($entry['scope'] ?? null) === 'global'
                && ($entry['address'] ?? null) !== $facts['primary_ip']
                && filter_var($entry['address'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
            ->pluck('address')->unique()->diff($allocated)->sort()->values()->all();
    }
}
