<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class ClientFileManagerController extends Controller
{
    private function authorizeClient(Request $request): void
    {
        abort_unless($request->user() && ! $request->user()->is_admin && $request->user()->canAccessWorkspace('client'), 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeClient($request);
        $accounts = $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->orderBy('username')->get(['id', 'username', 'primary_domain']);
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true) : [];
        $backupRoot = $facts['backup_configuration']['local_directory'] ?? '/backup';

        return response()->view('client-file-manager', [
            'accounts' => $accounts,
            'backupRoot' => $backupRoot,
            'canOpenReseller' => $request->user()->canAccessWorkspace('reseller'),
            'canOpenClient' => true,
            'adminMode' => false,
            'serverModeSeconds' => 0,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function operate(Request $request): JsonResponse|Response
    {
        $this->authorizeClient($request);
        $input = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'scope' => ['prohibited'],
            'storage' => ['sometimes', Rule::in(['home', 'backup'])],
            'action' => ['required', Rule::in(['list', 'read', 'download', 'mkdir', 'upload', 'edit', 'delete', 'rename', 'paste', 'compress', 'extract', 'chmod', 'create', 'trash_list', 'trash_restore', 'trash_purge'])],
            'directory' => ['nullable', 'string', 'max:2048'],
            'name' => ['required_unless:action,list,paste,compress,trash_list,trash_restore,trash_purge', 'nullable', 'string', 'max:255'],
            'new_name' => ['required_if:action,rename,compress,extract', 'nullable', 'string', 'max:255'],
            'data' => ['nullable', 'string', 'max:5592410'],
            'source_directory' => ['exclude_unless:action,paste', 'nullable', 'string', 'max:2048'],
            'names' => ['exclude_unless:action,paste,compress', 'required', 'array', 'list', 'min:1', 'max:20'],
            'names.*' => ['required', 'string', 'distinct', 'max:255'],
            'transfer_mode' => ['required_if:action,paste', 'in:copy,cut'],
            'conflict' => ['required_if:action,paste', 'in:skip,replace,keep'],
            'mode' => ['exclude_unless:action,chmod', 'required', 'string', 'regex:/\A[0-7]{3}\z/'],
            'trash_id' => ['exclude_unless:action,trash_restore,trash_purge', 'required', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'etag' => ['required_if:action,edit', 'nullable', 'string', 'size:64'],
        ]);
        $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->findOrFail((int) $input['account']);
        $input['account'] = (int) $input['account'];
        $input['storage'] ??= 'home';
        $input['scope'] = 'client';
        $input['actor'] = (int) $request->user()->id;
        $input['directory'] ??= '';
        if ($input['action'] === 'paste') {
            $input['source_directory'] ??= '';
        }
        $input['data'] ??= '';
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', $errno, $error, 2);
        abort_if($socket === false, 503, 'The file workspace service is unavailable.');
        stream_set_timeout($socket, 25);
        try {
            $line = json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            for ($sent = 0; $sent < strlen($line); $sent += $size) {
                $size = @fwrite($socket, substr($line, $sent, 65536));
                abort_if($size === false || $size === 0, 503, 'Could not reach the file workspace service.');
            }
            $raw = stream_get_line($socket, 6 * 1024 * 1024, "\n");
            $result = is_string($raw) ? json_decode($raw, true) : null;
            abort_unless(is_array($result) && isset($result['ok']), 503, 'No response from the file workspace service.');
        } finally {
            fclose($socket);
        }
        if (! $result['ok']) {
            throw ValidationException::withMessages(['file' => $result['message']]);
        }
        if ($input['action'] === 'download') {
            return response(base64_decode($result['data'], true), 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($input['name']),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }
}
