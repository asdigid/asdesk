<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\HostingPackage;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminApiReadController extends Controller
{
    private const ACCOUNT_COLUMNS = ['id', 'username', 'primary_domain', 'status', 'hosting_package_id', 'package_snapshot', 'php_version', 'created_at', 'updated_at'];

    private const DOMAIN_COLUMNS = ['id', 'source', 'hosting_account_id', 'name', 'kind', 'status'];

    public function accounts(Request $request): JsonResponse
    {
        $page = $this->page($request);
        $result = HostingAccount::query()->orderBy('id')->simplePaginate(50, self::ACCOUNT_COLUMNS, page: $page);

        return response()->json([
            'data' => collect($result->items())->map(fn (HostingAccount $account): array => $account->only(self::ACCOUNT_COLUMNS))->all(),
            'pagination' => ['page' => $page, 'next_page' => $result->hasMorePages() ? $page + 1 : null],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function account(int $id): JsonResponse
    {
        return $this->record(HostingAccount::query()->whereKey($id)->first(self::ACCOUNT_COLUMNS));
    }

    public function packages(Request $request): JsonResponse
    {
        return $this->listing(
            $request,
            HostingPackage::query()->where('is_active', true)->toBase()->orderBy('id'),
            ['id', 'name', 'description', 'revision', 'disk_space_mb', 'bandwidth_gb', 'domains_limit', 'databases_limit', 'mailboxes_limit', 'ftp_accounts_limit', 'backup_enabled'],
        );
    }

    public function domains(Request $request): JsonResponse
    {
        return $this->listing(
            $request,
            $this->domainInventory()->orderBy('source')->orderBy('id'),
            self::DOMAIN_COLUMNS,
        );
    }

    public function domain(string $source, int $id): JsonResponse
    {
        return $this->record(
            $this->domainInventory()->where('source', $source)->where('id', $id)->first(self::DOMAIN_COLUMNS),
        );
    }

    private function domainInventory(): Builder
    {
        $primary = DB::table('hosting_accounts')
            ->selectRaw("id, 'primary' AS source, id AS hosting_account_id, primary_domain AS name, 'primary' AS kind, status");
        $additional = DB::table('hosting_domains')
            ->selectRaw("id, 'site' AS source, hosting_account_id, name, kind, status");

        return DB::query()->fromSub($primary->unionAll($additional), 'domains');
    }

    public function operation(string $module, int $id): JsonResponse
    {
        [$table] = OperationReviewController::MODULES[$module];
        $operation = DB::table($table)->where('id', $id)->first(['id', 'action', 'status', 'updated_at']);
        if ($operation !== null) {
            $operation->module = $module;
        }

        return $this->record($operation);
    }

    private function listing(Request $request, Builder $query, array $columns): JsonResponse
    {
        $page = $this->page($request);
        $result = $query->simplePaginate(50, $columns, page: $page);

        return response()->json([
            'data' => $result->items(),
            'pagination' => ['page' => $page, 'next_page' => $result->hasMorePages() ? $page + 1 : null],
        ]);
    }

    private function page(Request $request): int
    {
        $rawPage = $request->query('page', '1');

        return is_string($rawPage) && preg_match('/\A[1-9][0-9]{0,5}\z/', $rawPage) ? (int) $rawPage : 1;
    }

    private function record(?object $record): JsonResponse
    {
        return $record === null
            ? response()->json(['message' => 'Resource not found.'], 404)
            : response()->json(['data' => $record]);
    }
}
