<?php

namespace App;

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
