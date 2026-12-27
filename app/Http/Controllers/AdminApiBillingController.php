<?php

namespace App\Http\Controllers;

use App\AccountOperationQueue;
use App\Contracts\AccountOperationQueuePolicy;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminApiBillingController extends Controller
{
    public function suspend(Request $request, HostingAccount $hostingAccount, AccountOperationQueue $queue): JsonResponse
    {
        return $this->queued($queue->enqueue($hostingAccount, 'suspend', [], '', (int) $request->user()->id));
    }

    public function resume(Request $request, HostingAccount $hostingAccount, AccountOperationQueue $queue): JsonResponse
    {
        return $this->queued($queue->enqueue($hostingAccount, 'resume', [], '', (int) $request->user()->id));
    }

    public function package(Request $request, HostingAccount $hostingAccount, AccountOperationQueue $queue): JsonResponse
    {
        $input = $request->validate(['hosting_package_id' => ['required', 'integer', 'min:1']]);
        $package = HostingPackage::query()->whereKey($input['hosting_package_id'])->where('is_active', true)->first();
        if ($package === null) {
            throw ValidationException::withMessages(['hosting_package_id' => 'The selected package is not available.']);
        }

        $changes = $this->editableSettings($hostingAccount);
        $changes['hosting_package_id'] = $package->id;

        return $this->queued($queue->enqueue($hostingAccount, 'edit', $changes, '', (int) $request->user()->id));
    }

    public function password(Request $request, HostingAccount $hostingAccount, AccountOperationQueue $queue): JsonResponse
    {
        $input = $request->validate([
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        $changes = [
            'ssh_enabled' => (bool) $hostingAccount->ssh_enabled,
            'password_hash' => HostingAccount::linuxPasswordHash($input['password']),
        ];

        return $this->queued($queue->enqueue($hostingAccount, 'credentials', $changes, '', (int) $request->user()->id));
    }

    public function destroy(Request $request, HostingAccount $hostingAccount, AccountOperationQueue $queue): JsonResponse
    {
        $input = $request->validate([
            'confirmation' => ['required', 'string', 'in:'.$hostingAccount->username],
        ]);
        $operation = $queue->enqueue(
            $hostingAccount,
            'delete',
            [],
            $input['confirmation'],
            (int) $request->user()->id,
        );

        return $this->queued($operation);
    }

    public function usage(HostingAccount $hostingAccount): JsonResponse
    {
        $package = $hostingAccount->package_snapshot ?? [];
        $period = now('UTC')->format('Y-m');
        $result = [];
        foreach (['disk' => ['disk_space_mb', 1048576, 'current'], 'bandwidth' => ['bandwidth_gb', 1073741824, $period]] as $metric => [$limitKey, $unit, $samplePeriod]) {
            $limit = (int) ($package[$limitKey] ?? 0);
            $result[$metric] = [
                'used_bytes' => null,
                'limit_bytes' => $limit > 0 ? $limit * $unit : null,
                'period' => $samplePeriod,
                'measured_at' => null,
            ];
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, mixed> */
    private function editableSettings(HostingAccount $account): array
    {
        $settings = $account->only([
            'contact_name', 'contact_email', 'php_version', 'php_ini', 'document_root',
            'ssl_requested', 'ssh_enabled', 'hosting_package_id',
        ]);
        foreach (app()->tagged(AccountOperationQueuePolicy::class) as $policy) {
            $settings = array_replace($settings, $policy->editableSettings($account));
        }

        return $settings;
    }

    private function queued(AccountOperation $operation): JsonResponse
    {
        return response()->json([
            'data' => [
                'operation_id' => $operation->id,
                'account_id' => $operation->hosting_account_id,
                'status' => $operation->status,
                'status_url' => route('asdig-api.v1.operations.show', ['module' => 'accounts', 'id' => $operation->id], absolute: false),
            ],
        ], 202)->header('Cache-Control', 'no-store, private');
    }
}
