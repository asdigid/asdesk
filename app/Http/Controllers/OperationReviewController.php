<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OperationReviewController extends Controller
{
    private const PAGE_SIZES = [10, 20, 25, 50];

    private const DEFAULT_PAGE_SIZE = 20;

    public const MODULES = [
        'accounts' => ['account_operations', 'Accounts & Backups', 'admin.account-operations.show'],
        'domains' => ['domain_operations', 'Domains', 'admin.domain-operations.show'],
        'dns' => ['dns_operations', 'DNS', 'admin.dns.operations.show'],
        'database' => ['sql_operations', 'Database', 'admin.sql.operations.show'],
        'email' => ['mail_operations', 'Email', 'admin.email.operations.show'],
        'server' => ['server_settings_operations', 'Server Settings', 'admin.operation-review.server-detail'],
    ];

    public function index(Request $request, string $module): Response
    {
        abort_unless($module === 'all' || isset(self::MODULES[$module]), 404);

        $resolved = $request->query('status') === 'resolved';
        $recentOnly = ! $resolved && $request->query('period') === '24h';
        $since = $recentOnly ? now()->subDay() : null;
        $oldestFirst = $request->query('sort') === 'oldest';
        $direction = $oldestFirst ? 'asc' : 'desc';
        $search = self::searchTerm($request->query('q'));
        $columns = ['operation.id', 'operation.action', 'operation.message', 'operation.updated_at'];
        if ($resolved) {
            $columns = array_merge($columns, ['resolution.resolved_at', 'resolution.resolved_by', 'resolution.note', 'resolver.name as resolver_name']);
        }

        $moduleCounts = [];
        $queries = [];
        foreach (self::MODULES as $key => [$table]) {
            $query = self::failures($table, $key);
            $resolved ? $query->whereNotNull('resolution.operation_id') : $query->whereNull('resolution.operation_id');
            if ($since !== null) {
                $query->where('operation.updated_at', '>=', $since);
            }
            self::applySearch($query, $search);
            $moduleCounts[$key] = $query->count();
            if ($resolved) {
                $query->leftJoin('users as resolver', 'resolver.id', '=', 'resolution.resolved_by');
            }
            $queries[$key] = $query->select($columns)->selectRaw('? as operation_module', [$key]);
        }
        $moduleCounts['all'] = array_sum($moduleCounts);
        if ($module === 'all') {
            $query = array_shift($queries);
            foreach ($queries as $other) {
                $query->unionAll($other);
            }
        } else {
            $query = $queries[$module];
        }

        $pageSize = self::pageSize($request->query('per_page'));
        $operations = DB::query()->fromSub($query, 'review_rows')
            ->orderBy($resolved ? 'resolved_at' : 'updated_at', $direction)
            ->orderBy('id', $direction)->orderBy('operation_module', $direction)
            ->simplePaginate($pageSize);
        if ($pageSize !== self::DEFAULT_PAGE_SIZE) {
            $operations->appends(['per_page' => $pageSize]);
        }

        if ($search !== '') {
            $operations->appends(['q' => $search]);
        }
        if ($resolved) {
            $operations->appends(['status' => 'resolved']);
        }

        if ($oldestFirst) {
            $operations->appends(['sort' => 'oldest']);
        }

        if ($recentOnly) {
            $operations->appends(['period' => '24h']);
        }

        $view = view('operation-review', [
            'module' => $module,
            'modules' => ['all' => [null, 'All']] + self::MODULES,
            'moduleCounts' => $moduleCounts,
            'resolved' => $resolved,
            'search' => $search,
            'recentOnly' => $recentOnly,
            'oldestFirst' => $oldestFirst,
            'label' => self::MODULES[$module][1] ?? 'All',
            'operations' => $operations,
            'pageSizes' => self::PAGE_SIZES,
            'pageSizeFilter' => $pageSize === self::DEFAULT_PAGE_SIZE ? null : $pageSize,
            'displayTime' => static fn (string $value): string => Carbon::parse($value, 'UTC')
                ->setTimezone('Asia/Jakarta')->format('d M, H:i').' WIB',
        ]);

        return response($request->header('X-Operation-Review') === 'results' ? $view->fragment('results') : $view)
            ->header('Cache-Control', 'no-store, private')
            ->header('Vary', 'X-Operation-Review');
    }

    public function serverDetail(Request $request, int $operation): Response
    {
        return $this->renderDetail($request, 'server', $operation, false);
    }

    public function detail(Request $request, string $module, int $operation): Response
    {
        return $this->renderDetail($request, $module, $operation, true);
    }

    private function renderDetail(Request $request, string $module, int $operation, bool $fragment): Response
    {
        abort_unless(isset(self::MODULES[$module]), 404);
        [$table, $label] = self::MODULES[$module];
        $columns = ['id', 'action', 'status', 'stage', 'message', 'created_at', 'updated_at'];
        if ($module !== 'domains') {
            $columns[] = 'finished_at';
        }
        $entry = DB::table($table)->where('id', $operation)->first($columns);
        abort_if($entry === null, 404);

        $view = view('server-operation-review-detail', [
            'operation' => $entry,
            'label' => $label,
            'reviewUrl' => route('admin.operation-review.index', ['module' => $module] + $request->only([
                'status', 'q', 'sort', 'period', 'per_page', 'page',
            ]), absolute: false),
            'displayTime' => static fn (string $value): string => Carbon::parse($value, 'UTC')
                ->setTimezone('Asia/Jakarta')->format('d M Y, H:i').' WIB',
        ]);

        return response($fragment ? $view->fragment('detail') : $view)
            ->header('Cache-Control', 'no-store, private');
    }

    public static function failures(string $table, string $module): Builder
    {
        return DB::table($table.' as operation')
            ->leftJoin('operation_resolutions as resolution', function ($join) use ($module): void {
                $join->on('operation.id', '=', 'resolution.operation_id')->where('resolution.module', $module);
            })
            ->where('operation.status', 'failed');
    }

    public function resolve(Request $request, string $module, int $operation): RedirectResponse
    {
        abort_unless(isset(self::MODULES[$module]), 404);
        [$table] = self::MODULES[$module];

        $validated = $request->validate(['resolution_note' => ['nullable', 'string', 'max:1000']]);
        $note = trim($validated['resolution_note'] ?? '');

        DB::transaction(function () use ($table, $module, $operation, $note): void {
            $failure = DB::table($table)->where('id', $operation)->where('status', 'failed')
                ->lockForUpdate()->first(['id']);
            abort_if($failure === null, 404);

            DB::table('operation_resolutions')->insertOrIgnore([
                'module' => $module,
                'operation_id' => $operation,
                'resolved_by' => auth()->id(),
                'note' => $note === '' ? null : $note,
                'resolved_at' => now(),
            ]);
        });

        return to_route('admin.operation-review.index', self::returnParameters($request, $module))->with('operation-review-status', 'Operation marked resolved.');
    }

    public function reopen(Request $request, string $module, int $operation): RedirectResponse
    {
        abort_unless(isset(self::MODULES[$module]), 404);
        [$table] = self::MODULES[$module];
        $validated = $request->validate(['resolved_at' => ['required', 'date_format:Y-m-d H:i:s']]);

        $reopened = DB::transaction(function () use ($table, $module, $operation, $validated): bool {
            $failure = DB::table($table)->where('id', $operation)->where('status', 'failed')
                ->lockForUpdate()->first(['id']);
            abort_if($failure === null, 404);

            return DB::table('operation_resolutions')->where('module', $module)
                ->where('operation_id', $operation)->where('resolved_at', $validated['resolved_at'])
                ->delete() > 0;
        });

        if (! $reopened) {
            return to_route('admin.operation-review.index', self::returnParameters($request, $module) + ['status' => 'resolved'])
                ->with('operation-review-status', 'The resolution has changed. Review the current list.');
        }

        return to_route('admin.operation-review.index', self::returnParameters($request, $module))
            ->with('operation-review-status', 'Operation reopened for review.');
    }

    public function bulk(Request $request, string $module): JsonResponse
    {
        abort_unless($module === 'all' || isset(self::MODULES[$module]), 404);
        $validated = $request->validate([
            'action' => ['required', 'in:resolve,reopen'],
            'operations' => ['required', 'array', 'list', 'min:1', 'max:'.max(self::PAGE_SIZES)],
            'operations.*' => ['required', $module === 'all' ? 'array:id,module,resolved_at' : 'array:id,resolved_at'],
            'operations.*.id' => ['required', 'integer', 'min:1'],
            'operations.*.module' => $module === 'all' ? ['required', 'string', Rule::in(array_keys(self::MODULES))] : ['prohibited'],
            'operations.*.resolved_at' => ['required_if:action,reopen', 'nullable', 'date_format:Y-m-d H:i:s'],
            'resolution_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $operations = collect($validated['operations'])->map(fn (array $operation): array => [
            ...$operation, 'id' => (int) $operation['id'], 'module' => $operation['module'] ?? $module,
        ])->sortBy(['module', 'id']);
        if ($operations->unique(fn (array $operation): string => $operation['module'].':'.$operation['id'])->count() !== $operations->count()) {
            throw ValidationException::withMessages(['operations' => 'Select each operation only once.']);
        }
        $note = trim($validated['resolution_note'] ?? '');
        $reopen = $validated['action'] === 'reopen';

        $changed = DB::transaction(function () use ($request, $operations, $note, $reopen): int {
            $changed = 0;
            foreach ($operations as $operation) {
                $module = $operation['module'];
                [$table] = self::MODULES[$module];
                $failure = DB::table($table)->where('id', $operation['id'])->where('status', 'failed')
                    ->lockForUpdate()->first(['id']);
                abort_if($failure === null, 409, 'An operation is no longer available for review.');

                if ($reopen) {
                    $deleted = DB::table('operation_resolutions')->where('module', $module)
                        ->where('operation_id', $operation['id'])->where('resolved_at', $operation['resolved_at'])->delete();
                    abort_if($deleted === 0, 409, 'A resolution has changed. Review the current list and try again.');
                    $changed += $deleted;
                } else {
                    $changed += DB::table('operation_resolutions')->insertOrIgnore([
                        'module' => $module,
                        'operation_id' => $operation['id'],
                        'resolved_by' => $request->user()->id,
                        'note' => $note === '' ? null : $note,
                        'resolved_at' => now(),
                    ]);
                }
            }

            return $changed;
        }, attempts: 3);

        return response()->json([
            'message' => $changed === 0 ? 'The selected operations are already resolved.'
                : $changed.' '.str('operation')->plural($changed).' '.($reopen ? 'reopened.' : 'marked resolved.'),
        ]);
    }

    private static function applySearch(Builder $query, string $search): void
    {
        if ($search !== '') {
            $literal = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $pattern = '%'.$literal.'%';
            $query->where(function (Builder $matches) use ($search, $pattern): void {
                $matches->whereRaw("operation.message LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("REPLACE(operation.action, '_', ' ') LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("operation.action LIKE ? ESCAPE '!'", [$pattern]);
                $id = ltrim($search, '#');
                if (ctype_digit($id) && strlen($id) <= 19 && (string) (int) $id === ltrim($id, '0')) {
                    $matches->orWhere('operation.id', (int) $id);
                }
            });
        }
    }

    private static function searchTerm(mixed $input): string
    {
        return is_string($input) ? mb_substr(trim($input), 0, 120) : '';
    }

    private static function pageSize(mixed $value): int
    {
        foreach (self::PAGE_SIZES as $size) {
            if ($value === (string) $size || $value === $size) {
                return $size;
            }
        }

        return self::DEFAULT_PAGE_SIZE;
    }

    private static function returnParameters(Request $request, string $module): array
    {
        $search = self::searchTerm($request->input('q'));
        $pageSize = self::pageSize($request->input('per_page'));

        return ['module' => $module]
            + ($search === '' ? [] : ['q' => $search])
            + ($request->input('sort') === 'oldest' ? ['sort' => 'oldest'] : [])
            + ($request->input('period') === '24h' ? ['period' => '24h'] : [])
            + ($pageSize === self::DEFAULT_PAGE_SIZE ? [] : ['per_page' => $pageSize]);
    }
}
