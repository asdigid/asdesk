<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class MongoBrowserController extends Controller
{
    private function admin(Request $request): bool
    {
        abort_unless(isset(DatabaseEngineSettings::tabs()['mongodb']), 404);
        if ($request->routeIs('admin.*')) {
            Gate::authorize('accessAdmin', User::class);

            return true;
        }
        abort_unless($request->user()->canAccessWorkspace('client'), 403);

        return false;
    }

    private function accounts(Request $request, bool $admin)
    {
        return ($admin ? HostingAccount::query() : $request->user()->clientAccounts())
            ->whereIn('status', ['active', 'ssl_pending']);
    }

    public function index(Request $request): Response
    {
        $admin = $this->admin($request);

        return response()->view('mongo-browser', [
            'admin' => $admin,
            'accounts' => $this->accounts($request, $admin)->orderBy('username')->get(['id', 'username']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function operate(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $data = $request->validate([
            'account' => 'required|integer|min:1',
            'operation' => 'required|in:databases,collections,documents,insert,replace,delete',
            'database' => 'required_unless:operation,databases|nullable|string|max:64',
            'username' => 'required_unless:operation,databases|nullable|string|max:64',
            'password' => 'required_unless:operation,databases|nullable|string|max:128',
            'collection' => 'required_if:operation,documents,insert,replace,delete|nullable|string|max:255',
            'page' => 'nullable|integer|min:1|max:500',
            'field' => 'nullable|string|max:64',
            'value' => 'nullable|string|max:4096',
            'document' => 'required_if:operation,insert,replace|nullable|string|max:60000',
            'original' => 'required_if:operation,replace,delete|nullable|string|max:60000',
            'confirmation' => 'required_if:operation,delete|nullable|in:DELETE',
        ]);
        $account = $this->accounts($request, $admin)->findOrFail($data['account']);
        $data['account'] = (int) $account->id;
        $data['actor'] = (int) $request->user()->id;
        $data['admin'] = $admin;
        $data['action'] = 'mongo_browser';
        $data['page'] = (int) ($data['page'] ?? 1);

        $result = $this->send($data);

        return response()->json($result, ($result['ok'] ?? false) ? 200 : 422)
            ->header('Cache-Control', 'no-store, private');
    }

    private function send(array $data): array
    {
        $unavailable = ['message' => 'The MongoDB browser did not confirm the request. Refresh the collection before retrying a change.'];
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        if ($socket === false) {
            return $unavailable;
        }
        try {
            stream_set_timeout($socket, 25);
            $body = json_encode($data, JSON_THROW_ON_ERROR)."\n";
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                if (! $size) {
                    return $unavailable;
                }
            }
            $line = @stream_get_line($socket, 1024 * 1024, "\n");
            $result = is_string($line) ? json_decode($line, true) : null;

            return is_array($result) ? $result : $unavailable;
        } finally {
            fclose($socket);
        }
    }
}
