<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MongoDbManagerController extends Controller
{
    public function store(Request $request, ServerToolsController $serverTools): JsonResponse
    {
        abort_unless(isset(DatabaseEngineSettings::tabs()['mongodb']), 404);

        $operation = $request->input('operation');
        $connect = $operation === 'connect';
        $job = $operation === 'job';
        $database = in_array($operation, ['create-database', 'create-database-with-user', 'database-user-options', 'set-access', 'revoke-access', 'delete-database', 'backup', 'collections', 'documents'], true);
        $user = in_array($operation, ['user-database-options', 'create-user', 'change-password', 'set-access', 'revoke-access', 'delete-user'], true);
        $password = $connect || in_array($operation, ['create-user', 'create-database-with-user', 'change-password'], true);
        $deletion = in_array($operation, ['delete-user', 'delete-database'], true);
        $data = $request->validate([
            'operation' => ['required', Rule::in(['connect', 'job', 'database-user-options', 'user-database-options', 'create-database', 'create-database-with-user', 'create-user', 'change-password', 'set-access', 'revoke-access', 'delete-database', 'delete-user', 'backup', 'collections', 'documents'])],
            'job' => [Rule::excludeIf(! $job), 'required', 'regex:/\A[a-f0-9]{32}\z/'],
            'username' => [Rule::excludeIf(! $connect), 'required', 'string', 'regex:/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/'],
            'hosting_account_id' => [Rule::excludeIf($connect || $job), 'required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', ['active', 'ssl_pending'])],
            'database_suffix' => [Rule::excludeIf(! $database), 'required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'user_suffix' => [Rule::excludeIf(! $user), 'required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'password' => [Rule::excludeIf(! $password), 'required', 'string', Rule::when(! $connect, ['confirmed']), 'min:12', 'max:128', 'not_regex:/[\x00-\x1f\x7f]/'],
            'collection' => [Rule::excludeIf($operation !== 'documents'), 'required', 'string', 'max:255', 'not_regex:/[\x00]/'],
            'profile' => [Rule::excludeIf($operation !== 'set-access'), 'required', Rule::in(['read', 'readWrite'])],
            'confirmation' => [Rule::excludeIf(! $deletion), 'required', Rule::in(['DELETE'])],
        ]);
        if (isset($data['hosting_account_id'])) {
            $data['hosting_account_id'] = (int) $data['hosting_account_id'];
        }
        $data['operation'] = 'mongodb-'.$operation;
        $result = $serverTools->manageMongoDb($request, $data);

        return response()->json($result ?: ['message' => 'The MongoDB worker is unavailable.'],
            ! ($result['ok'] ?? false) ? 422 : (isset($result['job']) ? 202 : 200))
            ->header('Cache-Control', 'no-store');
    }
}
