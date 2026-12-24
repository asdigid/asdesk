<?php

namespace App\Http\Controllers;

use App\Console\ScheduledBackups;
use App\Models\HostingAccount;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ScheduledBackupController extends Controller
{
    public function index(): View
    {
        $schedule = DB::table('asdig_backup_schedule')->find(1);

        return view('scheduled-backups', [
            'schedule' => $schedule,
            'tiers' => DB::table('asdig_backup_schedule_tiers')->get()->keyBy('frequency'),
            'selected' => json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    private const USER_FILTERS = [
        'q' => ['nullable', 'string', 'max:253'],
        'per_page' => ['nullable', 'integer', 'in:10,20,50'],
        'page' => ['nullable', 'integer', 'min:1'],
    ];

    public function users(Request $request): View
    {
        $filters = $request->validate(self::USER_FILTERS);
        $schedule = DB::table('asdig_backup_schedule')->find(1);
        $selected = array_map('intval', json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR));
        $term = trim($filters['q'] ?? '');
        $accounts = HostingAccount::query()->orderBy('username');
        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $accounts->where(fn ($query) => $query->whereRaw("username LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("primary_domain LIKE ? ESCAPE '!'", [$pattern]));
        }

        return view('backup-user-selection', [
            'accounts' => $accounts->paginate((int) ($filters['per_page'] ?? 10))->withQueryString(),
            'selected' => $selected,
            'filters' => $filters,
            'selectableStates' => ScheduledBackups::SELECTABLE_ACCOUNT_STATES,
            'maxAccounts' => ScheduledBackups::MAX_ACCOUNTS,
        ]);
    }

    public function updateUser(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $input = $request->validate([...self::USER_FILTERS, 'enabled' => ['required', 'boolean']]);
        $enabled = (bool) $input['enabled'];
        DB::transaction(function () use ($hostingAccount, $enabled): void {
            $schedule = DB::table('asdig_backup_schedule')->where('id', 1)->lockForUpdate()->first();
            $account = HostingAccount::query()->whereKey($hostingAccount->id)->lockForUpdate()->firstOrFail();
            $ids = array_map('intval', json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR));
            $id = (int) $account->id;
            if ($enabled && ! in_array($id, $ids, true)) {
                if (! in_array($account->status, ScheduledBackups::SELECTABLE_ACCOUNT_STATES, true)) {
                    throw ValidationException::withMessages(['enabled' => 'This account cannot be enrolled in its current state.']);
                }
                if (count($ids) >= ScheduledBackups::MAX_ACCOUNTS) {
                    throw ValidationException::withMessages(['enabled' => 'The scheduled backup list is full. Disable another account first.']);
                }
                $ids[] = $id;
                sort($ids, SORT_NUMERIC);
            } elseif (! $enabled) {
                $ids = array_values(array_diff($ids, [$id]));
            }
            DB::table('asdig_backup_schedule')->where('id', 1)->update([
                'account_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
            ]);
        });

        unset($input['enabled']);

        return redirect()->route('admin.scheduled-backups.users', $input)
            ->with('status', ($enabled ? 'Scheduled backups enabled for ' : 'Scheduled backups disabled for ').$hostingAccount->username.'.');
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'keep_membership' => ['sometimes', 'boolean'],
            'prune_local' => ['required', 'boolean'],
            'tiers' => ['required', 'array:daily,weekly,monthly', 'required_array_keys:daily,weekly,monthly'],
            'tiers.*' => ['required', 'array:enabled,run_time,day,keep'],
            'tiers.*.enabled' => ['required', 'boolean'],
            'tiers.*.run_time' => ['required', 'date_format:H:i'],
            'tiers.*.keep' => ['required', 'integer', 'between:1,99'],
            'tiers.weekly.day' => ['required', 'integer', 'between:1,7'],
            'tiers.monthly.day' => ['required', 'integer', 'between:0,31'],
            'accounts' => [Rule::requiredIf(fn (): bool => ! $request->boolean('keep_membership') && collect(ScheduledBackups::FREQUENCIES)
                ->contains(fn (string $frequency): bool => $request->boolean("tiers.{$frequency}.enabled"))), 'array', 'max:'.ScheduledBackups::MAX_ACCOUNTS],
            'accounts.*' => ['integer', 'distinct', Rule::exists('hosting_accounts', 'id')->whereIn('status', ScheduledBackups::SELECTABLE_ACCOUNT_STATES)],
        ]);
        $ids = array_map('intval', $input['accounts'] ?? []);
        sort($ids);
        DB::transaction(function () use ($input, $ids, $request): void {
            $schedule = DB::table('asdig_backup_schedule')->where('id', 1)->lockForUpdate()->first();
            $keepMembership = $request->boolean('keep_membership');
            if ($keepMembership && collect(ScheduledBackups::FREQUENCIES)->contains(fn (string $frequency): bool => $request->boolean("tiers.{$frequency}.enabled"))
                && ! HostingAccount::query()->whereKey(json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR))
                    ->whereIn('status', ScheduledBackups::SELECTABLE_ACCOUNT_STATES)->exists()) {
                throw ValidationException::withMessages(['accounts' => 'Enable scheduled backups for at least one account in Backup User Selection.']);
            }
            DB::table('asdig_backup_schedule')->where('id', 1)->update([
                'prune_local' => $request->boolean('prune_local'),
                'saved_by' => $request->user()->id,
                ...($keepMembership ? [] : ['account_ids' => json_encode($ids, JSON_THROW_ON_ERROR)]),
            ]);
            $now = CarbonImmutable::now('UTC');
            foreach (ScheduledBackups::FREQUENCIES as $frequency) {
                $settings = $input['tiers'][$frequency];
                $enabled = $request->boolean("tiers.{$frequency}.enabled");
                $day = $frequency === 'daily' ? 1 : (int) $settings['day'];
                $current = DB::table('asdig_backup_schedule_tiers')->where('frequency', $frequency)->first();
                $sameTiming = $current->enabled && $current->run_time === $settings['run_time'] && (int) $current->day === $day;
                DB::table('asdig_backup_schedule_tiers')->where('frequency', $frequency)->update([
                    'enabled' => $enabled, 'run_time' => $settings['run_time'], 'day' => $day, 'keep' => (int) $settings['keep'],
                    'next_run_at' => $enabled
                        ? ($sameTiming ? $current->next_run_at : ScheduledBackups::nextRun($now, $frequency, $settings['run_time'], $day))
                        : null,
                ]);
            }
        });

        return redirect()->route('admin.scheduled-backups.index')->with('status', 'Backup schedule saved.');
    }
}
