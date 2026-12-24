<?php

namespace App\Http\Controllers;

use App\Contracts\DatabaseEngineProvider;
use App\DatabaseEngineSettings;
use App\Http\Requests\StoreClientSqlOperationRequest;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\SqlDatabase;
use App\Models\SqlOperation;
use App\Models\SqlUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientDatabaseController extends Controller
{
    private function authorizeClient(Request $request): void
    {
        abort_unless($request->user() && ! $request->user()->is_admin && $request->user()->canAccessWorkspace('client'), 403);
    }

    private function account(Request $request, int $identifier): HostingAccount
    {
        $this->authorizeClient($request);

        return $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->findOrFail($identifier);
    }

    private function worker(Request $request, array $input): array
    {
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        abort_if($socket === false, 503, 'The database worker is unavailable.');
        try {
            stream_set_timeout($socket, 25);
            $data = $input + ['action' => 'client_databases', 'actor' => (int) $request->user()->id];
            $body = json_encode($data, JSON_THROW_ON_ERROR)."\n";
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                abort_unless($size, 503, 'The database worker is unavailable.');
            }
            $line = @stream_get_line($socket, 1024 * 1024, "\n");
            $result = is_string($line) ? json_decode($line, true) : null;
            if (! is_array($result) || ! ($result['ok'] ?? false)) {
                $safeWorkerMessages = [
                    'Another database request is running. Please retry.',
                    'An account operation is pending. Try again after it completes.',
                    'The package database allowance requires administrator review.',
                    'The database allowance is reached or could not be verified.',
                    'Enter a valid name suffix.',
                    'This hosting account is not available to your login.',
                    'The database worker could not complete this request. Contact your administrator.',
                ];
                foreach (app()->tagged(DatabaseEngineProvider::class) as $provider) {
                    $safeWorkerMessages = array_merge($safeWorkerMessages, $provider->safeClientWorkerMessages());
                }
                $workerMessage = is_array($result) ? ($result['message'] ?? '') : '';
                $safeWorkerMessage = in_array($workerMessage, $safeWorkerMessages, true)
                    ? $workerMessage
                    : 'The database worker could not confirm this request. Refresh the list before retrying. Contact your administrator if it persists.';

                throw ValidationException::withMessages(['operation' => $safeWorkerMessage]);
            }

            return $result;
        } finally {
            fclose($socket);
        }
    }

    public function index(Request $request): Response|JsonResponse|BinaryFileResponse|StreamedResponse
    {
        $this->authorizeClient($request);
        $filters = $request->validate([
            'detail' => ['nullable', 'integer', 'min:1'],
            'download' => ['nullable', Rule::in(['csv', 'xlsx'])],
            'sort' => ['nullable', Rule::in(['name', 'bytes_used', 'table_count', 'owner', 'host', 'connections', 'managed'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'engine' => ['nullable', Rule::in(array_keys(DatabaseEngineSettings::tabs()))],
            'tab' => ['nullable', Rule::in(['databases', 'users', 'processes'])],
            'account' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', Rule::in([10, 20, 50])],
        ]);
        $accounts = $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->orderBy('username')->get();
        $account = isset($filters['account']) ? $this->account($request, (int) $filters['account']) : $accounts->first();
        $engine = $filters['engine'] ?? 'mysql';
        $tab = $filters['tab'] ?? 'databases';
        abort_if($tab === 'processes' && DatabaseEngineSettings::provider($engine) !== null, 422);
        $tools = $request->routeIs('client.databases.tools');
        $rows = [];
        $available = true;
        $statusMessage = '';
        $databases = collect();
        $sqlUsers = collect();
        if ($account && ! $tools) {
            if ($engine === 'mysql' && $tab !== 'processes') {
                $databases = SqlDatabase::query()->where('hosting_account_id', $account->id)->where('present', true)->orderBy('name')->get();
                $sqlUsers = SqlUser::query()->where('hosting_account_id', $account->id)->where('present', true)->where('host', 'localhost')->orderBy('name')->get();
                $rows = ($tab === 'users' ? $sqlUsers : $databases)->filter(fn ($row) => str_starts_with($row->name, $account->username.'_'))->map(function ($row) use ($account, $tab): array {
                    $access = $tab === 'users' ? array_filter($row->grants ?? [], fn ($role, $name) => str_starts_with($name, $account->username.'_'), ARRAY_FILTER_USE_BOTH) : [];
                    $users = $tab === 'databases' ? array_values(array_filter($row->access_users ?? [], fn ($user) => ($user['role'] ?? '') !== 'server_wide' && (int) ($user['owner'] ?? 0) === $account->id && str_starts_with($user['name'] ?? '', $account->username.'_'))) : [];

                    return ['id' => $row->id, 'name' => $row->name, 'owner' => $account->username, 'host' => $row->host ?? null,
                        'bytes_used' => $row->bytes_used ?? null, 'table_count' => $row->table_count ?? null,
                        'connections' => $row->connections ?? null, 'managed' => $row->managed,
                        'eligible' => $row->managed && ($tab !== 'users' || $row->access_verified),
                        'access' => $access, 'access_users' => $users];
                })->all();
            } else {
                try {
                    $result = $this->worker($request, ['engine' => $engine, 'operation' => $tab === 'processes' ? 'processes' : 'inventory', 'tab' => $tab, 'hosting_account_id' => (int) $account->id, 'search' => $filters['q'] ?? '']);
                    $rows = $result['rows'] ?? [];
                    $available = $result['available'] ?? true;
                    $statusMessage = $result['message'] ?? '';
                    if ($result['limited'] ?? false) {
                        $statusMessage = 'Showing the first 200 results. Narrow your search.';
                    }
                } catch (ValidationException $error) {
                    $available = false;
                    $statusMessage = 'Database inventory is temporarily unavailable. Retry or contact your administrator.';
                }
            }
        }
        $accessUsers = [];
        if ($account && ! $tools && $available && (DatabaseEngineSettings::provider($engine)?->requiresClientAccessInventory() ?? false)) {
            try {
                $accessInventory = $this->worker($request, ['engine' => $engine, 'operation' => 'inventory', 'tab' => 'users', 'hosting_account_id' => (int) $account->id, 'search' => '']);
                if (($accessInventory['available'] ?? false) && ! ($accessInventory['limited'] ?? false)) {
                    $accessUsers = $accessInventory['rows'] ?? [];
                }
            } catch (ValidationException) {
                $accessUsers = [];
            }
        }
        $search = mb_strtolower($filters['q'] ?? '');
        $rows = collect($rows)->filter(fn ($row) => $search === '' || str_contains(mb_strtolower($row['name']), $search))->values();
        if ($engine === 'mysql' && $tab !== 'processes') {
            $sort = $filters['sort'] ?? 'name';
            $rows = $rows->sortBy($sort, SORT_NATURAL | SORT_FLAG_CASE, ($filters['direction'] ?? 'asc') === 'desc')->values();
            if (isset($filters['detail'])) {
                $row = $rows->firstWhere('id', (int) $filters['detail']);
                abort_unless($row, 404);

                return response()->json(['html' => view('client-database-record', compact('row', 'tab', 'account'))->render()])->header('Cache-Control', 'no-store, private');
            }
            if (isset($filters['download'])) {
                $export = [($tab === 'users' ? ['SQL User', 'Host', 'Owner', 'Availability', 'Database Access', 'Connections'] : ['Database', 'Owner', 'Availability', 'Bytes', 'Tables', 'SQL Users / Access'])];
                foreach ($rows as $row) {
                    $access = $tab === 'users' ? collect($row['access'])->map(fn ($role, $name) => $name.': '.$role)->implode('; ') : collect($row['access_users'])->map(fn ($user) => $user['name'].'@'.$user['host'].': '.$user['role'])->implode('; ');
                    $export[] = $tab === 'users' ? [$row['name'], $row['host'], $row['owner'], $row['managed'] ? 'Managed' : 'Read-only', $access, $row['connections']] : [$row['name'], $row['owner'], $row['managed'] ? 'Managed' : 'Read-only', $row['bytes_used'], $row['table_count'], $access];
                }
                $filename = 'asdig-client-mysql-'.$tab.'-'.now()->utc()->format('Ymd-His');
                if ($filters['download'] === 'xlsx') {
                    return $this->downloadWorkbook($export, $filename.'.xlsx');
                }

                return response()->streamDownload(function () use ($export): void {
                    $stream = fopen('php://output', 'wb');
                    foreach ($export as $line) {
                        fputcsv($stream, self::safeCsvRow($line), ',', '"', '');
                    }
                    fclose($stream);
                }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
            }
        }
        $perPage = (int) ($filters['per_page'] ?? 20);
        $total = $rows->count();
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($total / $perPage)));
        $rows = $rows->slice(($page - 1) * $perPage, $perPage);
        $engineTabs = DatabaseEngineSettings::tabs();
        $engineProvider = DatabaseEngineSettings::provider($engine);
        $contentView = $engineProvider?->clientContentView() ?? 'client-databases-content';
        $data = compact('filters', 'accounts', 'account', 'engine', 'tab', 'tools', 'rows', 'available', 'statusMessage', 'databases', 'sqlUsers', 'page', 'perPage', 'total', 'engineTabs', 'accessUsers', 'contentView');
        if ($request->expectsJson()) {
            return response()->json(['html' => view($contentView, $data)->render()])->header('Cache-Control', 'no-store, private');
        }

        return response()->view($engineProvider?->clientWorkspaceView() ?? 'client-databases', $data)->header('Cache-Control', 'no-store, private');
    }

    public function storeMysql(StoreClientSqlOperationRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->account($request, (int) $data['hosting_account_id']);
        $operation = DB::transaction(function () use ($request, $data): SqlOperation {
            $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->lockForUpdate()->findOrFail($data['hosting_account_id']);

            return $this->queue($data, (int) $request->user()->id);
        });

        return response()->json(['progress_url' => route('client.databases.progress', $operation->id, absolute: false)], 202)->header('Cache-Control', 'no-store, private');
    }

    public function progress(Request $request, int $id): JsonResponse
    {
        $this->authorizeClient($request);
        $operation = SqlOperation::query()->whereIn('hosting_account_id', $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->select('id'))->findOrFail($id);
        $done = ! in_array($operation->status, ['queued', 'running'], true);
        $failed = $done && $operation->status !== 'completed';

        return response()->json(['done' => $done, 'failed' => $failed, 'stage' => $done ? 'Finished' : 'Processing',
            'message' => $failed ? 'Operation stopped. Contact your administrator to review its private journal.' : ($done ? 'Operation completed. Refresh the list to verify the result.' : 'Your database operation is queued or running.')])->header('Cache-Control', 'no-store, private');
    }

    public function storeEngine(Request $request): JsonResponse
    {
        if (in_array($request->input('operation'), ['client_bulk_preview', 'client_bulk_apply'], true)) {
            return $this->bulkMysql($request);
        }
        $this->authorizeClient($request);
        $data = $request->validate([
            'engine' => ['required', Rule::in(array_keys(DatabaseEngineSettings::tabs()))],
            'operation' => ['required', 'string', 'max:60'],
            'hosting_account_id' => ['required', 'integer', 'min:1'],
            'suffix' => ['nullable', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'database_suffix' => ['nullable', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'user_suffix' => ['nullable', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'sql_user' => ['nullable', 'regex:/\A[a-z][a-z0-9_]{0,62}\z/'],
            'creation_mode' => ['nullable', Rule::in(['with_user', 'database_only'])],
            'existing_sql_user' => ['nullable', 'regex:/\A[a-z][a-z0-9_]{0,62}\z/'],
            'password' => ['nullable', 'string', 'min:12', 'max:128', 'confirmed', 'regex:/\A[!-~]+\z/'],
            'profile' => ['nullable', Rule::in(['read', 'readWrite'])],
            'confirmation' => ['nullable', Rule::in(['DELETE'])],
            'job' => ['nullable', 'regex:/\A[a-f0-9]{32}\z/'],
        ]);
        $this->account($request, (int) $data['hosting_account_id']);
        $data['hosting_account_id'] = (int) $data['hosting_account_id'];
        abort_unless(DatabaseEngineSettings::provider($data['engine']) !== null, 422);
        $result = $this->worker($request, $data);

        return response()->json($result, isset($result['job']) ? 202 : 200)->header('Cache-Control', 'no-store, private');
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

    private static function safeCsvRow(array $row): array
    {
        return array_map(fn ($value) => preg_match('/\A[\s]*[=+@-]/u', (string) $value) ? "'".$value : $value, $row);
    }

    /** @param iterable<list<int|string|null>> $rows */
    private function downloadWorkbook(iterable $rows, string $filename): BinaryFileResponse
    {
        abort_unless(class_exists(\ZipArchive::class), 503, 'Excel export requires the PHP ZIP extension.');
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
            $zip = new \ZipArchive;
            abort_unless($zip->open($path, \ZipArchive::OVERWRITE) === true, 503, 'Could not open the Excel workbook.');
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

    private function bulkTargets(Request $request, int $accountId, string $kind, string $action, array $ids): array
    {
        $account = $this->account($request, $accountId);
        if (! in_array($action, $kind === 'databases' ? ['delete_database'] : ['delete_user', 'revoke_all'], true)) {
            throw ValidationException::withMessages(['action' => 'Choose an action for the selected resource type.']);
        }
        $query = $kind === 'databases' ? SqlDatabase::query() : SqlUser::query()->where('host', 'localhost')->where('access_verified', true);
        $items = $query->where('hosting_account_id', $account->id)->where('managed', true)->where('present', true)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        abort_unless($items->count() === count($ids), 404);

        return $items->map(function ($item) use ($account, $kind): array {
            abort_unless(str_starts_with($item->name, $account->username.'_'), 404);
            if ($kind === 'databases') {
                $this->detachable($item);
            }

            return ['id' => $item->id, 'name' => $item->name, 'grants' => $kind === 'users' ? ($item->grants ?? []) : ($item->access_users ?? [])];
        })->all();
    }

    private function bulkMysql(Request $request): JsonResponse
    {
        $this->authorizeClient($request);
        $apply = $request->input('operation') === 'client_bulk_apply';
        if (! $apply) {
            $data = $request->validate(['hosting_account_id' => ['required', 'integer', 'min:1'], 'kind' => ['required', Rule::in(['databases', 'users'])], 'action' => ['required', Rule::in(['delete_database', 'delete_user', 'revoke_all'])], 'ids' => ['required', 'array', 'list', 'min:1', 'max:20'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct']]);
            $items = DB::transaction(fn (): array => $this->bulkTargets($request, (int) $data['hosting_account_id'], $data['kind'], $data['action'], array_map('intval', $data['ids'])));
            $sealed = ['actor' => (int) $request->user()->id, 'account' => (int) $data['hosting_account_id'], 'kind' => $data['kind'], 'action' => $data['action'], 'items' => $items, 'expires' => now()->addMinutes(10)->getTimestamp()];

            return response()->json(['token' => Crypt::encryptString(json_encode($sealed, JSON_THROW_ON_ERROR)), 'names' => array_column($items, 'name'), 'action' => $data['action']])->header('Cache-Control', 'no-store, private');
        }
        $data = $request->validate(['token' => ['required', 'string', 'max:65536'], 'confirmation' => ['required', Rule::in(['DELETE', 'REVOKE'])]]);
        try {
            $sealed = json_decode(Crypt::decryptString($data['token']), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['token' => 'Review the selection again.']);
        }
        if (! is_array($sealed) || ($sealed['actor'] ?? null) !== (int) $request->user()->id || ($sealed['expires'] ?? 0) < now()->getTimestamp() || empty($sealed['items']) || count($sealed['items']) > 20 || ! in_array($sealed['kind'] ?? '', ['databases', 'users'], true)) {
            throw ValidationException::withMessages(['token' => 'The review expired. Review the selection again.']);
        }
        $keyword = str_starts_with($sealed['action'], 'delete_') ? 'DELETE' : 'REVOKE';
        if ($data['confirmation'] !== $keyword) {
            throw ValidationException::withMessages(['confirmation' => 'Type '.$keyword.' to confirm.']);
        }
        $operations = DB::transaction(function () use ($sealed, $request): array {
            $account = $this->account($request, $sealed['account']);
            HostingAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (SqlOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['selection' => 'This account has SQL work pending.']);
            }
            $items = $this->bulkTargets($request, $account->id, $sealed['kind'], $sealed['action'], array_column($sealed['items'], 'id'));
            if ($items !== $sealed['items']) {
                throw ValidationException::withMessages(['selection' => 'Resources or access changed. Review the selection again.']);
            }
            $result = [];
            foreach ($items as $item) {
                $operation = $this->queue(['hosting_account_id' => $account->id, 'action' => $sealed['action'], 'database' => $sealed['kind'] === 'databases' ? $item['name'] : null, 'sql_user' => $sealed['kind'] === 'users' ? $item['name'] : null, 'confirmation' => 'DELETE'], (int) $request->user()->id, true);
                $result[] = ['name' => $item['name'], 'progress_url' => route('client.databases.progress', $operation->id, absolute: false)];
            }

            return $result;
        });

        return response()->json(['operations' => $operations], 202)->header('Cache-Control', 'no-store, private');
    }
}
