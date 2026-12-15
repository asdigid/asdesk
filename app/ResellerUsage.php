<?php

namespace App;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\Reseller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResellerUsage
{
    public static function report(Reseller $reseller, ?int $incoming = null, bool $includeQueued = false): array
    {
        $accounts = $includeQueued ? $reseller->reservedAccountIds(true) : $reseller->accounts()->pluck('id');
        if ($incoming !== null) {
            $accounts = $accounts->push($incoming)->unique();
        }
        $period = now('UTC')->format('Y-m');
        $cutoff = now('UTC')->subDay();
        $report = [];
        foreach (['disk' => [$reseller->disk_quota_mb, 1048576, 'current'], 'bandwidth' => [$reseller->bandwidth_limit_gb, 1073741824, $period]] as $metric => [$allowance, $unit, $bucket]) {
            $samples = DB::table('reseller_usage_samples')->whereIn('hosting_account_id', $accounts)
                ->where('metric', $metric)->where('period', $bucket)->where('measured_at', '>=', $cutoff)
                ->pluck('bytes', 'hosting_account_id');
            $used = $samples->sum();
            $limit = $allowance ? $allowance * $unit : null;
            $complete = $samples->count() === $accounts->count();
            $report[$metric] = [
                'samples' => $samples, 'used' => $used, 'limit' => $limit,
                'complete' => $complete, 'total' => $accounts->count(),
                'warning' => $limit !== null && $used / $limit * 100 >= $reseller->usage_warning_percent,
            ];
        }

        return $report;
    }

    /** Run inside the transaction that holds the reseller row lock. */
    public static function checkAllocations(Reseller $reseller, ?array $incoming, ?HostingAccount $account = null): void
    {
        $limits = ['disk_space_mb' => $reseller->disk_quota_mb, 'bandwidth_gb' => $reseller->bandwidth_limit_gb];
        $limits = array_filter($limits);
        if ($limits === [] || PanelFeatureSettings::resellerOversellingEnabled()) {
            return;
        }

        $assigned = $reseller->accounts()->sharedLock()->get(['id', 'package_snapshot'])->keyBy('id')
            ->map(fn (HostingAccount $existing): ?array => $existing->package_snapshot);

        $queued = AccountOperation::query()->where('action', 'edit')->whereIn('status', ['queued', 'running'])
            ->where('payload->changes->reseller_id', $reseller->id)->sharedLock()
            ->get(['hosting_account_id', 'payload']);
        $pending = $queued->keyBy('hosting_account_id')
            ->map(fn (AccountOperation $operation): ?array => $operation->payload['changes']['package_snapshot'] ?? null);
        $reservedIds = $assigned->keys()->merge($pending->keys())->unique()->reject(fn ($id): bool => $id === $account?->id);

        foreach ($limits as $field => $limit) {
            $requested = self::allocation($incoming, $field);
            if ($account?->reseller_id === $reseller->id && $requested <= self::allocation($account->package_snapshot, $field)) {
                continue;
            }

            $allocated = $reservedIds->sum(function (int $id) use ($assigned, $pending, $field): int|float {
                // A queued downgrade does not free its allocation until it succeeds.
                return max(
                    $assigned->has($id) ? self::allocation($assigned->get($id), $field) : 0,
                    $pending->has($id) ? self::allocation($pending->get($id), $field) : 0,
                );
            });
            if ($allocated + $requested > $limit) {
                $metric = $field === 'disk_space_mb' ? 'disk' : 'monthly bandwidth';

                throw ValidationException::withMessages([
                    'hosting_package_id' => 'The package would exceed the reseller’s '.$metric.' allocation. Choose a smaller package or ask Admin to allow overselling.',
                ]);
            }
        }
    }

    private static function allocation(?array $snapshot, string $field): int|float
    {
        $value = (int) ($snapshot[$field] ?? 0);

        return $value > 0 ? $value : INF;
    }

    public static function checkAdmission(Reseller $reseller, ?int $incoming = null): void
    {
        if (! $reseller->usage_admission_guard) {
            return;
        }
        foreach (self::report($reseller, $incoming, true) as $metric => $usage) {
            if ($usage['limit'] !== null && (! $usage['complete'] || $usage['used'] >= $usage['limit'])) {
                throw ValidationException::withMessages([
                    'reseller_id' => 'The reseller '.$metric.' allowance is reached or current measurements are incomplete.',
                ]);
            }
        }
    }
}
