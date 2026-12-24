<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Support\AccountBackupArchive;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AccountBackupController extends Controller
{
    public function index(): View
    {
        $history = $this->historyRows();

        return view('account-backups', [
            'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending', 'suspended'])->orderBy('username')->get(),
            'backups' => $history->take(10),
            'historyAccounts' => AccountOperation::query()->where('action', 'backup')->distinct()->orderBy('account_username')->pluck('account_username'),
            'hasMore' => $history->count() > 10,
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function historyRows(?int $before = null, array $filters = [], ?string $cursor = null): Collection
    {
        $sort = $filters['sort'] ?? 'id';
        $direction = $filters['direction'] ?? 'desc';
        $query = AccountOperation::query()->where('action', 'backup')
            ->when($before !== null, fn (Builder $query): Builder => $query->where('id', '<', $before))
            ->when($filters['account'] ?? null, fn (Builder $query, string $account): Builder => $query->where('account_username', $account))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date));
        if ($cursor !== null) {
            try {
                $position = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($position) || ($position['filters'] ?? null) !== $filters || ! is_int($position['id'] ?? null) || ! is_string($position['value'] ?? null)) {
                    throw new \RuntimeException;
                }
            } catch (\Throwable) {
                throw ValidationException::withMessages(['cursor' => 'The history cursor expired or filters changed. Apply the filters again.']);
            }
            $operator = $direction === 'asc' ? '>' : '<';
            $query->where(function (Builder $query) use ($sort, $operator, $position): void {
                $query->where($sort, $operator, $position['value'])
                    ->orWhere(fn (Builder $query): Builder => $query->where($sort, $position['value'])->where('id', $operator, $position['id']));
            });
        }

        return $query->orderBy($sort, $direction)->when($sort !== 'id', fn (Builder $query): Builder => $query->orderBy('id', $direction))
            ->limit(11)->get(['id', 'account_username', 'status', 'stage', 'message', 'created_at', 'payload']);
    }

    public function history(Request $request): JsonResponse
    {
        $input = $request->validate([
            'before' => ['nullable', 'integer', 'min:1'], 'cursor' => ['nullable', 'string', 'max:4096'],
            'account' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', Rule::in(['queued', 'running', 'succeeded', 'failed'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'sort' => ['nullable', Rule::in(['id', 'account_username', 'created_at', 'status'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $filters = collect($input)->only(['account', 'status', 'from', 'to', 'sort', 'direction'])->filter(fn (mixed $value): bool => $value !== null && $value !== '')->sortKeys()->all();
        $history = $this->historyRows(isset($input['before']) ? (int) $input['before'] : null, $filters, $input['cursor'] ?? null);
        $rows = $history->take(10);
        $last = $rows->last();
        $next = null;
        if ($history->count() > 10) {
            $next = $filters === [] ? $last->id : Crypt::encryptString(json_encode([
                'filters' => $filters, 'id' => $last->id, 'value' => (string) $last->getRawOriginal($filters['sort'] ?? 'id'),
            ], JSON_THROW_ON_ERROR));
        }

        return response()->json([
            'html' => view('account-backup-rows', ['backups' => $rows])->render(),
            'has_more' => $history->count() > 10, 'next_cursor' => $next,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function download(AccountOperation $accountOperation): BinaryFileResponse
    {
        abort_unless($accountOperation->action === 'backup' && $accountOperation->status === 'succeeded' && ! data_get($accountOperation->payload, 'backup_deletion.local_deleted') && ! data_get($accountOperation->payload, 'backup_deletion.pending_operation_id'), 404);
        $path = AccountBackupArchive::path($accountOperation);
        abort_unless(AccountBackupArchive::available($accountOperation) && $path !== null, 404);

        return response()->download($path, $accountOperation->backupFilename(), [
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
