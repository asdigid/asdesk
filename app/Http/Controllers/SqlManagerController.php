<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Http\Requests\BulkSqlRequest;
use App\Http\Requests\StoreSqlOperationRequest;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\SqlDatabase;
use App\Models\SqlOperation;
use App\Models\SqlUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class SqlManagerController extends Controller
{
    private function filters(Request $request): array
    {
        return $request->validate(['tab' => ['nullable', Rule::in(['databases', 'users'])], 'q' => ['nullable', 'string', 'max:253'], 'account' => ['nullable', 'integer', 'min:1'], 'state' => ['nullable', Rule::in(['managed', 'observed', 'missing'])], 'sort' => ['nullable', Rule::in(['name', 'bytes_used', 'table_count', 'host', 'owner', 'availability', 'access', 'connections', 'updated_at'])], 'direction' => ['nullable', Rule::in(['asc', 'desc'])], 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
    }

    private function query(Request $request, array $filters): Builder
    {
        $users = ($filters['tab'] ?? 'databases') === 'users';
        $table = $users ? 'sql_users' : 'sql_databases';
        $query = ($users ? SqlUser::query() : SqlDatabase::query())->select($table.'.*')->with('account')->leftJoin('hosting_accounts as sql_owner', 'sql_owner.id', '=', $table.'.hosting_account_id');
        if ($request->filled('q')) {
            $query->whereRaw($table.".name LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%']);
        }
        if ($request->filled('account')) {
            $query->where($table.'.hosting_account_id', $filters['account']);
        }
        $query->where($table.'.present', ($filters['state'] ?? '') !== 'missing');
        if (in_array($filters['state'] ?? '', ['managed', 'observed'], true)) {
            $query->where($table.'.managed', $filters['state'] === 'managed');
        }
        $columns = ['name' => $table.'.name', 'owner' => 'sql_owner.username', 'availability' => $table.'.managed', 'updated_at' => $table.'.updated_at', 'access' => $table.'.'.($users ? 'database_count' : 'access_count')];
        $columns = array_merge($columns, $users ? ['host' => $table.'.host', 'connections' => $table.'.connections'] : ['bytes_used' => $table.'.bytes_used', 'table_count' => $table.'.table_count']);

        return $query->orderBy($columns[$filters['sort'] ?? 'name'] ?? $table.'.name', $filters['direction'] ?? 'asc')->orderBy($table.'.id');
    }

    public function index(Request $request, ServerToolsController $serverTools): View
    {
        $engine = $request->validate([
            'engine' => ['sometimes', Rule::in(['mysql', 'postgresql', 'mongodb'])],
        ])['engine'] ?? 'mysql';
        $engineTabs = DatabaseEngineSettings::tabs();
        abort_unless(isset($engineTabs[$engine]), 404);
        $filters = $this->filters($request);
        if ($engine !== 'mysql') {
            $tab = $filters['tab'] ?? 'databases';
            $search = $filters['q'] ?? '';

            return view($engine === 'mongodb' ? 'mongodb-manager' : 'sql-engine-index', [
                'engine' => $engine,
                'engineTabs' => $engineTabs,
                'tab' => $tab,
                'search' => $search,
                'filters' => $filters,
                'inventoryOwners' => HostingAccount::query()->orderBy('username')->pluck('username', 'id'),
                'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get(['id', 'username']),
                'inventory' => $serverTools->databaseInventory($request, $engine, $tab, $search),
            ]);
        }
        $users = ($filters['tab'] ?? 'databases') === 'users';
        $sqlUsers = SqlUser::query()->with('account')->where('managed', true)->where('present', true)->where('host', 'localhost')->orderBy('name')->get();

        return view('sql-manager-index', ['engineTabs' => $engineTabs, 'items' => $this->query($request, $filters)->paginate(20)->withQueryString(), 'filters' => $filters, 'userTab' => $users, 'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get(['id', 'username']), 'databases' => SqlDatabase::query()->where('managed', true)->where('present', true)->orderBy('name')->get(), 'sqlUsers' => $sqlUsers, 'sqlUserRows' => $sqlUsers->mapWithKeys(fn ($user) => [$user->name => ['name' => $user->name, 'kind' => 'user', 'owner' => $user->hosting_account_id, 'owner_name' => $user->account?->username, 'managed' => $user->managed && $user->present && $user->access_verified, 'host' => $user->host, 'message' => $user->access_warning ?: $user->message, 'grants' => $user->grants ?? [], 'connections' => $user->connections]])]);
    }

    public function storePostgresql(Request $request, ServerToolsController $serverTools): RedirectResponse|JsonResponse
    {
        abort_unless(isset(DatabaseEngineSettings::tabs()['postgresql']), 404);
        $operation = $request->input('operation');
        $isDatabase = $operation === 'create-postgresql-database';
        $transferOwnership = $operation === 'transfer-postgresql-ownership';
        $previewAccess = $operation === 'preview-postgresql-schema-access';
        abort_unless($previewAccess === $request->routeIs('admin.sql.postgresql.schema-preview'), 422);
        $changeSchemaAccess = $operation === 'change-postgresql-schema-access';
        $backupDatabase = $operation === 'backup-postgresql-database';
        $deleteDatabase = $operation === 'delete-postgresql-database';
        $deleteResource = $deleteDatabase || $operation === 'delete-postgresql-user';
        $loopbackAuth = in_array($operation, ['enable-postgresql-loopback-auth', 'disable-postgresql-loopback-auth'], true);
        $bulk = $request->routeIs('admin.sql.postgresql.bulk-delete');
        abort_if($bulk && ! $deleteResource, 422, 'Choose a PostgreSQL deletion action.');
        $accessChange = $transferOwnership || $previewAccess || $changeSchemaAccess || in_array($operation, ['grant-postgresql-connect', 'revoke-postgresql-connect'], true);
        $databaseOnly = $isDatabase && $request->input('creation_mode') === 'database_only';
        $data = $request->validateWithBag('postgresql', [
            'operation' => ['required', Rule::in(['create-postgresql-database', 'create-postgresql-user', 'change-postgresql-password', 'grant-postgresql-connect', 'revoke-postgresql-connect', 'transfer-postgresql-ownership', 'backup-postgresql-database', 'delete-postgresql-database', 'delete-postgresql-user', 'preview-postgresql-schema-access', 'change-postgresql-schema-access', 'enable-postgresql-loopback-auth', 'disable-postgresql-loopback-auth'])],
            'hosting_account_id' => ['required', 'integer', 'min:1',
                Rule::exists('hosting_accounts', 'id')->whereIn('status', ['active', 'ssl_pending'])],
            'suffix' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'creation_mode' => [Rule::excludeIf(! $isDatabase), 'required', Rule::in(['with_user', 'database_only'])],
            'existing_sql_user' => [Rule::excludeIf(! $databaseOnly), 'nullable', 'string', 'regex:/\A(?!pg_)[a-z][a-z0-9_]{0,62}\z/'],
            'sql_user' => [Rule::excludeIf(! $accessChange), 'required', 'string', 'regex:/\A(?!pg_)[a-z][a-z0-9_]{0,62}\z/'],
            'current_owner' => [Rule::excludeIf(! $transferOwnership), 'required', 'string', 'max:63', 'different:sql_user'],
            'confirmation' => [Rule::excludeIf(! $deleteResource), 'required', 'string', Rule::in(['DELETE'])],
            'schema' => [Rule::excludeIf(! $previewAccess && ! $changeSchemaAccess), $changeSchemaAccess ? 'required' : 'nullable', 'string', 'max:63'],
            'access_profile' => [Rule::excludeIf(! $changeSchemaAccess), 'required', Rule::in(['read_only', 'read_write'])],
            'preview_token' => [Rule::excludeIf(! $changeSchemaAccess), 'required', 'regex:/\A[a-f0-9]{32}\z/'],
            'password' => [Rule::excludeIf($databaseOnly || $accessChange || $backupDatabase || $deleteResource || $loopbackAuth), 'required', 'string', 'confirmed',
                'min:12', 'max:128', 'regex:/\A[\x21-\x7e]+\z/'],
        ]);
        $data['hosting_account_id'] = (int) $data['hosting_account_id'];

        $result = $serverTools->createPostgresqlResource($request, $data);
        if ($previewAccess) {
            return response()->json($result ?: ['message' => 'The PostgreSQL worker is unavailable.'], ($result['ok'] ?? false) ? 200 : 422);
        }
        if ($bulk || $request->expectsJson()) {
            $ok = (bool) ($result['ok'] ?? false);

            return response()->json([
                'message' => $result['message'] ?? 'The PostgreSQL worker did not confirm the outcome. Check the inventory before retrying.',
            ] + ($ok && $changeSchemaAccess ? array_intersect_key($result, array_flip(['table_privileges', 'table_count'])) : []),
                $ok ? 200 : (isset($result['ok']) ? 422 : 503));
        }
        if (! ($result['ok'] ?? false)) {
            throw ValidationException::withMessages([
                ($data['operation'] === 'change-postgresql-password' ? 'password' : 'suffix') => $result['message'] ?? 'The PostgreSQL worker is unavailable.',
            ])->errorBag('postgresql');
        }

        return to_route('admin.sql.index', [
            'engine' => 'postgresql',
            'tab' => $isDatabase || $accessChange || $backupDatabase || $deleteDatabase ? 'databases' : 'users',
        ])->with('postgresql_status', $result['message']);
    }

    private static function safeCsvRow(array $row): array
    {
        return array_map(fn ($value) => preg_match('/\A[\s]*[=+@-]/u', (string) $value) ? "'".$value : $value, $row);
    }

    /** @param iterable<list<int|string|null>> $rows */
    private function downloadWorkbook(iterable $rows, string $filename): BinaryFileResponse
    {
        abort_unless(class_exists(ZipArchive::class), 503, 'Excel export requires the PHP ZIP extension.');
        $path = tempnam(sys_get_temp_dir(), 'asdig-sql-export-');
        abort_if($path === false, 503, 'Could not prepare the Excel download.');

        try {
            $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($rows as $row) {
                $sheet .= '<row>';
                foreach ($row as $value) {
                    $sheet .= is_int($value)
                        ? '<c t="n"><v>'.$value.'</v></c>'
                        : '<c t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars((string) $value, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8').'</t></is></c>';
                }
                $sheet .= '</row>';
            }
            $sheet .= '</sheetData></worksheet>';
            $files = [
                '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
                '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Inventory" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
                'xl/worksheets/sheet1.xml' => $sheet,
            ];
            $zip = new ZipArchive;
            abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 503, 'Could not open the Excel workbook.');
            $written = true;
            foreach ($files as $name => $content) {
                $written = $zip->addFromString($name, $content) && $written;
            }
            abort_unless($zip->close() && $written, 503, 'Could not write the Excel workbook.');
            clearstatcache(true, $path);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, private',
            ])->deleteFileAfterSend();
        } catch (\Throwable $exception) {
            unlink($path);
            throw $exception;
        }
    }

    public function export(Request $request, ServerToolsController $serverTools)
    {
        $filters = $this->filters($request);
        $users = ($filters['tab'] ?? 'databases') === 'users';
        $engine = $request->validate(['engine' => ['sometimes', Rule::in(['mysql', 'postgresql', 'mongodb'])]])['engine'] ?? 'mysql';
        $format = $request->validate(['format' => ['sometimes', Rule::in(['csv', 'xlsx'])]])['format'] ?? 'csv';
        if ($engine !== 'mysql') {
            $engines = DatabaseEngineSettings::tabs();
            abort_unless(isset($engines[$engine]), 404);
            $mongo = $engine === 'mongodb';
            $inventory = $serverTools->databaseInventory($request, $engine, $users ? 'users' : 'databases', $filters['q'] ?? '');
            abort_unless(($inventory['ok'] ?? false) && ($inventory['service'] ?? null) === 'active' && ! isset($inventory['read_error']) && ! ($inventory['configuration_required'] ?? false), 503);
            abort_if($inventory['limited'] ?? false, 422, 'Refine your filters to export 200 or fewer '.$engines[$engine].' resources.');
            $owners = HostingAccount::query()->pluck('username', 'id');
            $filename = 'asdig-'.$engine.'-'.($users ? 'users' : 'databases').'-'.now()->utc()->format('Ymd-His');
            $rows = [[$users ? ($mongo ? 'Database User' : 'SQL User') : 'Database', 'Hosting Account',
                $users ? ($mongo ? 'Authentication database' : 'Connections') : 'Bytes',
                $mongo ? 'Direct roles' : 'Direct CONNECT', 'Availability']];
            foreach ($inventory['rows'] ?? [] as $item) {
                $account = $item['account_id'] ?? null;
                $rows[] = [$item['name'], $owners[$account] ?? 'Unassigned / System',
                    $users && $mongo ? $item['auth_db'] : (int) ($users ? $item['connections'] : $item['bytes_used']), implode(', ', $item['access'] ?? []),
                    $account ? 'Account-scoped' : 'Read-only'];
            }
            if ($format === 'xlsx') {
                return $this->downloadWorkbook($rows, $filename.'.xlsx');
            }

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'wb');
                foreach ($rows as $row) {
                    fputcsv($out, self::safeCsvRow($row), ',', '"', '');
                }
                fclose($out);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
        }
        $query = $this->query($request, $filters);
        $owners = HostingAccount::query()->pluck('username', 'id');

        $rows = (function () use ($query, $users, $owners): \Generator {
            yield $users ? ['SQL User', 'Host', 'Owner', 'Availability', 'Database Access', 'Connections'] : ['Database', 'Owner', 'Availability', 'Bytes', 'Tables', 'SQL Users / Access'];
            foreach ($query->cursor() as $item) {
                $access = $users ? collect($item->grants ?? [])->map(fn ($role, $name) => $name.': '.$role)->implode('; ') : collect($item->access_users ?? [])->map(fn ($user) => $user['name'].'@'.$user['host'].': '.$user['role'])->implode('; ');
                $state = ! $item->present ? 'Missing' : ($item->managed ? 'Managed' : 'Read-only');
                yield $users ? [$item->name, $item->host, $owners[$item->hosting_account_id] ?? 'Unassigned / System', $state, $access, $item->connections] : [$item->name, $owners[$item->hosting_account_id] ?? 'Unassigned / System', $state, $item->bytes_used, $item->table_count, $access];
            }
        })();
        $filename = 'asdig-sql-'.($users ? 'users' : 'databases').'-'.now()->utc()->format('Ymd-His');
        if ($format === 'xlsx') {
            return $this->downloadWorkbook($rows, $filename.'.xlsx');
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            foreach ($rows as $row) {
                fputcsv($out, self::safeCsvRow($row), ',', '"', '');
            }
            fclose($out);
        }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    private function detachable(SqlDatabase $database): void
    {
        foreach ($database->access_users ?? [] as $entry) {
            if (($entry['role'] ?? '') === 'server_wide') {
                continue;
            }
            $user = SqlUser::query()->where('name', $entry['name'] ?? '')->where('host', 'localhost')->where('hosting_account_id', $database->hosting_account_id)->where('managed', true)->where('present', true)->where('access_verified', true)->first();
            if (! ($entry['managed'] ?? false) || ($entry['host'] ?? '') !== 'localhost' || (int) ($entry['owner'] ?? 0) !== $database->hosting_account_id || ! $user || ! array_key_exists($database->name, $user->grants ?? [])) {
                throw ValidationException::withMessages(['database' => 'External or unverified access requires administrator review. Only verified users owned by this account can be detached automatically.']);
            }
        }
    }

    private function queue(array $data, int $actor, bool $batch = false): SqlOperation
    {
        $account = HostingAccount::query()->lockForUpdate()->findOrFail($data['hosting_account_id']);
        if (! in_array($account->status, ['active', 'ssl_pending'], true) || AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists() || (! $batch && SqlOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists())) {
            throw ValidationException::withMessages(['hosting_account_id' => 'This account is inactive or has another operation pending.']);
        }
        if ($data['action'] === 'create_database' && ($data['creation_mode'] ?? 'with_user') === 'with_user') {
            $data['action'] = 'create_database_user';
            $data['role'] = 'full';
        }
        $action = $data['action'];
        $database = $data['database'] ?? null;
        $user = $data['sql_user'] ?? null;
        if (! empty($data['existing_sql_user'])) {
            if ($action !== 'create_database' || ($data['creation_mode'] ?? '') !== 'database_only') {
                throw ValidationException::withMessages(['existing_sql_user' => 'Choose Database only to connect an existing SQL user.']);
            }
            if (! SqlUser::query()->where('hosting_account_id', $account->id)->where('managed', true)->where('present', true)->where('access_verified', true)->where('host', 'localhost')->where('name', $data['existing_sql_user'])->exists()) {
                throw ValidationException::withMessages(['existing_sql_user' => 'Select a verified localhost SQL user owned by this account.']);
            }
            $action = 'create_database_existing_user';
            $user = $data['existing_sql_user'];
            $data['role'] = 'full';
        }
        if (in_array($action, ['grant', 'change_access', 'revoke', 'backup_database', 'delete_database'], true) && ! SqlDatabase::query()->where('hosting_account_id', $account->id)->where('managed', true)->where('present', true)->where('name', $database)->exists()) {
            throw ValidationException::withMessages(['database' => 'Select a managed database owned by this account.']);
        }
        if (in_array($action, ['password', 'grant', 'change_access', 'revoke', 'revoke_all', 'delete_user'], true) && ! SqlUser::query()->where('hosting_account_id', $account->id)->where('managed', true)->where('present', true)->where('host', 'localhost')->where('name', $user)->where('access_verified', true)->exists()) {
            throw ValidationException::withMessages(['sql_user' => 'Select a managed localhost user owned by this account.']);
        }
        if (in_array($action, ['change_access', 'revoke', 'grant'], true)) {
            $access = SqlUser::query()->where('name', $user)->where('host', 'localhost')->firstOrFail()->grants ?? [];
            if (in_array($action, ['change_access', 'revoke'], true) && ! array_key_exists($database, $access)) {
                throw ValidationException::withMessages(['database' => 'Select a database currently granted to this SQL user.']);
            }
            if ($action === 'grant' && array_key_exists($database, $access)) {
                throw ValidationException::withMessages(['database' => 'This SQL user already has access. Use Change Access.']);
            }
        }
        if ($action === 'delete_database') {
            $target = SqlDatabase::query()->where('name', $database)->firstOrFail();
            $this->detachable($target);
        }
        if (str_starts_with($action, 'create_')) {
            $name = $account->username.'_'.$data['suffix'];
            if (strlen($name) > (in_array($action, ['create_user', 'create_database_user'], true) ? 32 : 64)) {
                throw ValidationException::withMessages(['suffix' => 'The account prefix plus suffix is too long.']);
            }
            $exists = $action === 'create_user' ? SqlUser::query()->where('name', $name)->where('present', true)->exists() : SqlDatabase::query()->where('name', $name)->where('present', true)->exists();
            if ($action === 'create_database_user' && SqlUser::query()->where('name', $name)->where('present', true)->exists()) {
                throw ValidationException::withMessages(['suffix' => 'The matching SQL username already exists. Choose another suffix or create the database only. Existing credentials and grants are never overwritten.']);
            }
            if ($exists) {
                throw ValidationException::withMessages(['suffix' => 'That resource already exists.']);
            }
        }
        if (str_starts_with($action, 'delete_') && ($data['confirmation'] ?? '') !== 'DELETE') {
            throw ValidationException::withMessages(['confirmation' => 'Type DELETE to confirm deletion.']);
        }
        $nativeHash = in_array($action, ['create_user', 'password', 'create_database_user'], true) ? '*'.strtoupper(sha1(sha1($data['password'], true))) : null;

        return SqlOperation::query()->create(['hosting_account_id' => $account->id, 'requested_by' => $actor, 'action' => $action, 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the root SQL worker.', 'payload' => ['suffix' => $data['suffix'] ?? null, 'database' => $database, 'user' => $user, 'role' => $data['role'] ?? null, 'password_hash' => $nativeHash, 'confirmation' => $data['confirmation'] ?? null]]);
    }

    public function store(StoreSqlOperationRequest $request): JsonResponse
    {
        $operation = DB::transaction(fn () => $this->queue($request->validated(), $request->user()->id));

        return response()->json(['url' => route('admin.sql.operations.show', $operation, absolute: false)], 202);
    }

    private function targets(string $kind, string $action, array $ids): array
    {
        if (! in_array($kind, ['databases', 'users'], true) || ! in_array($action, $kind === 'databases' ? ['delete_database'] : ['delete_user', 'revoke_all'], true)) {
            throw ValidationException::withMessages(['action' => 'Choose an action valid for this resource type.']);
        }
        $model = $kind === 'databases' ? SqlDatabase::query() : SqlUser::query();
        $items = $model->whereIn('id', $ids)->orderBy('id')->get();
        if ($items->count() !== count($ids)) {
            throw ValidationException::withMessages(['ids' => 'Some resources no longer exist. Refresh the list.']);
        }

        return $items->map(function ($item) use ($kind): array {
            if (! $item->managed || ! $item->present || ! $item->hosting_account_id || ($kind === 'users' && (! $item->access_verified || $item->host !== 'localhost'))) {
                throw ValidationException::withMessages(['ids' => 'Only verified managed resources can be selected.']);
            }
            if ($kind === 'databases') {
                $this->detachable($item);
            }

            return ['id' => $item->id, 'owner' => $item->hosting_account_id, 'name' => $item->name, 'grants' => $kind === 'users' ? ($item->grants ?? []) : ($item->access_users ?? [])];
        })->all();
    }

    public function preview(BulkSqlRequest $request): JsonResponse
    {
        $data = $request->validated();
        $items = $this->targets($data['kind'] ?? '', $data['action'] ?? '', array_map('intval', $data['ids'] ?? []));
        $sealed = ['actor' => $request->user()->id, 'expires' => now()->addMinutes(10)->getTimestamp(), 'kind' => $data['kind'], 'action' => $data['action'], 'items' => $items];

        return response()->json(['token' => Crypt::encryptString(json_encode($sealed)), 'items' => $items, 'action' => $data['action']])->header('Cache-Control', 'no-store, private');
    }

    public function bulk(BulkSqlRequest $request): JsonResponse
    {
        try {
            $sealed = json_decode(Crypt::decryptString($request->validated('token') ?? ''), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['token' => 'Review the selection again before queueing.']);
        }
        if (! is_array($sealed) || ($sealed['actor'] ?? null) !== $request->user()->id || ($sealed['expires'] ?? 0) < now()->getTimestamp() || empty($sealed['items']) || count($sealed['items']) > 20) {
            throw ValidationException::withMessages(['token' => 'The review expired or belongs to a different administrator.']);
        }
        if (str_starts_with($sealed['action'], 'delete_') && $request->validated('confirmation') !== 'DELETE') {
            throw ValidationException::withMessages(['confirmation' => 'Type DELETE to confirm the selected deletions.']);
        }
        $operations = DB::transaction(function () use ($sealed, $request): array {
            $owners = array_values(array_unique(array_column($sealed['items'], 'owner')));
            sort($owners);
            $accounts = HostingAccount::query()->whereIn('id', $owners)->orderBy('id')->lockForUpdate()->get();
            if ($accounts->count() !== count($owners) || SqlOperation::query()->whereIn('hosting_account_id', $owners)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['ids' => 'An owner changed or already has SQL work pending.']);
            }
            $items = $this->targets($sealed['kind'], $sealed['action'], array_column($sealed['items'], 'id'));
            if ($items !== $sealed['items']) {
                throw ValidationException::withMessages(['ids' => 'Resources or grants changed since review. Review again.']);
            }
            $result = [];
            foreach ($items as $item) {
                $operation = $this->queue(['action' => $sealed['action'], 'hosting_account_id' => $item['owner'], 'database' => $sealed['kind'] === 'databases' ? $item['name'] : null, 'sql_user' => $sealed['kind'] === 'users' ? $item['name'] : null, 'confirmation' => 'DELETE'], $request->user()->id, true);
                $result[] = ['id' => $operation->id, 'name' => $item['name'], 'url' => route('admin.sql.operations.show', $operation, absolute: false)];
            }

            return $result;
        });

        return response()->json(['operations' => $operations], 202);
    }

    public function bulkProgress(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:20'], 'ids.*' => ['integer', 'min:1', 'distinct']]);

        return response()->json(['operations' => SqlOperation::query()->whereIn('id', $data['ids'])->get()->map(fn ($operation) => $operation->only(['id', 'status', 'stage', 'message']))])->header('Cache-Control', 'no-store, private');
    }

    public function operation(SqlOperation $sqlOperation): View
    {
        return view('sql-operation', ['operation' => $sqlOperation]);
    }

    public function progress(SqlOperation $sqlOperation): JsonResponse
    {
        return response()->json(array_merge($sqlOperation->only(['id', 'status', 'stage', 'message', 'created_at', 'finished_at']), ['server_now' => now()->getTimestamp()]))->header('Cache-Control', 'no-store, private');
    }
}
