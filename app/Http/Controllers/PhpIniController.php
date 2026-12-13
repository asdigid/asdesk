<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpIniController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('admin.php-settings.index', ['section' => 'configuration', 'editor' => 'full']);
    }

    public function result(int $operation): JsonResponse
    {
        $row = DB::table('server_settings_operations')->whereIn('action', ['php_ini_read', 'php_ini_write'])->find($operation);
        abort_unless($row && $row->status === 'succeeded', 404);
        $result = json_decode($row->result ?? '{}', true);
        $file = $result['file'] ?? [];
        $data = is_string($file['data'] ?? null) && strlen($file['data']) <= 60000 ? base64_decode($file['data'], true) : false;
        $text = $data === false ? false : @gzuncompress($data, 262144);
        abort_unless(is_string($text), 422, 'File report unavailable. Reopen php.ini.');
        unset($file['data'], $file['encoding']);

        return response()->json(['file' => [...$file, 'content' => $text]])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['php_ini_read', 'php_ini_write'])],
            'version' => ['required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'revision' => ['exclude_unless:action,php_ini_write', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'sha256' => ['exclude_unless:action,php_ini_write', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'content' => ['exclude_unless:action,php_ini_write', 'required', 'string', 'max:262144'],
            'confirmation' => ['exclude_unless:action,php_ini_write', 'required', 'in:SAVE'],
            'acknowledge' => ['accepted_if:action,php_ini_write'],
        ]);
        $id = DB::transaction(function () use ($input, $request): int {
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $payload = ['version' => $input['version']];
            if ($input['action'] === 'php_ini_write') {
                if (strlen($input['content']) > 262144) {
                    throw ValidationException::withMessages(['content' => 'php.ini exceeds the 256 KB limit.']);
                }
                $payload += array_intersect_key($input, array_flip(['revision', 'sha256', 'content']));
            }
            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the advanced php.ini worker.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return response()->json(['operation_id' => $id], 202)->header('Cache-Control', 'no-store, private');
    }
}
