<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminApiReadController extends Controller
{
    private const ACCOUNT_COLUMNS = ['id', 'username', 'primary_domain', 'status'];
    private const DOMAIN_COLUMNS = ['id', 'source', 'hosting_account_id', 'name', 'kind', 'status'];

    public function accounts(Request $request): JsonResponse
    {
        return $this->listing($request, HostingAccount::query()->toBase()->orderBy('id'), self::ACCOUNT_COLUMNS);
    }

    public function account(int $id): JsonResponse
    {
        return $this->record(HostingAccount::query()->whereKey($id)->toBase()->first(self::ACCOUNT_COLUMNS));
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
        $rawPage = $request->query('page', '1');
        $page = is_string($rawPage) && preg_match('/\A[1-9][0-9]{0,5}\z/', $rawPage) ? (int) $rawPage : 1;
        $result = $query->simplePaginate(50, $columns, page: $page);

        return response()->json([
            'data' => $result->items(),
            'pagination' => ['page' => $page, 'next_page' => $result->hasMorePages() ? $page + 1 : null],
        ]);
    }

    private function record(?object $record): JsonResponse
    {
        return $record === null
            ? response()->json(['message' => 'Resource not found.'], 404)
            : response()->json(['data' => $record]);
    }
}
