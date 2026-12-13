<?php

namespace App\Console\Commands;

use App\Models\HostingAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ImportResellerBandwidth extends Command
{
    protected $signature = 'asdig:reseller-bandwidth {file : CSV with username,bytes header} {--month= : UTC month in YYYY-MM format}';

    protected $description = 'Import cumulative monthly bytes from a trusted per-account traffic meter';

    public function handle(): int
    {
        $month = $this->option('month') ?? now('UTC')->format('Y-m');
        if (! preg_match('/\A[0-9]{4}-(?:0[1-9]|1[0-2])\z/', $month) || $month > now('UTC')->format('Y-m')) {
            $this->error('Enter a valid UTC month.');

            return self::FAILURE;
        }
        $file = @fopen($this->argument('file'), 'rb');
        if ($file === false) {
            $this->error('Could not open the bandwidth CSV.');

            return self::FAILURE;
        }
        try {
            DB::transaction(function () use ($file, $month): void {
                if (fgetcsv($file, 0, ',', '"', '') !== ['username', 'bytes']) {
                    throw new RuntimeException('The CSV must begin with username,bytes.');
                }
                $seen = [];
                while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
                    if (count($row) !== 2 || ! preg_match('/\A[a-z][a-z0-9_]{2,15}\z/', $row[0] ?? '')
                        || ! preg_match('/\A[0-9]{1,18}\z/', $row[1] ?? '') || isset($seen[$row[0]])) {
                        throw new RuntimeException('Invalid or duplicate bandwidth entry.');
                    }
                    $id = HostingAccount::query()->where('username', $row[0])->lockForUpdate()->value('id');
                    if ($id === null) {
                        throw new RuntimeException('Unknown hosting account '.$row[0].'.');
                    }
                    $seen[$row[0]] = true;
                    $key = ['hosting_account_id' => $id, 'metric' => 'bandwidth', 'period' => $month];
                    $previous = DB::table('reseller_usage_samples')->where($key)->value('bytes');
                    if ($previous !== null && (int) $row[1] < (int) $previous) {
                        throw new RuntimeException('A cumulative monthly total decreased for '.$row[0].'.');
                    }
                    DB::table('reseller_usage_samples')->updateOrInsert($key, ['bytes' => (int) $row[1], 'measured_at' => now('UTC')]);
                }
                if ($seen === []) {
                    throw new RuntimeException('The bandwidth CSV contains no measurements.');
                }
            });
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            fclose($file);
        }
        $this->info('Bandwidth measurements saved.');

        return self::SUCCESS;
    }
}
