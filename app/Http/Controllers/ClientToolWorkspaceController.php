<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Models\HostingAccount;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ClientToolWorkspaceController extends Controller
{
    private function selectedAccount(Request $request, string $engine, bool $explicit = false, bool $gateway = false): HostingAccount
    {
        $user = $request->user();
        abort_unless($user?->is_active && ! $user->is_admin && $user->canAccessWorkspace('client')
            && in_array($engine, ['postgresql', 'mongodb'], true)
            && isset(DatabaseEngineSettings::tabs()[$engine])
            && ! DB::table('panel_maintenance_settings')->find(1)?->enabled, 403);
        $accounts = $user->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES);
        $identifier = $gateway ? $request->header('X-Asdig-Workspace-Account')
            : ($explicit ? $request->input('hosting_account_id', $request->session()->get('database_tool_account.'.$engine))
                : $request->session()->get('database_tool_account.'.$engine));
        abort_if($gateway && $identifier === null, 403);
        if ($identifier !== null) {
            abort_unless(ctype_digit((string) $identifier) && (int) $identifier > 0, 403);
            $accounts->whereKey((int) $identifier);
        }

        $account = $accounts->orderBy('id')->first();
        abort_unless($account instanceof HostingAccount, 403);

        return $account;
    }

    public function launch(Request $request, string $engine): View
    {
        $account = $this->selectedAccount($request, $engine, true);
        $request->session()->put('database_tool_account.'.$engine, (int) $account->id);

        return view('client-tool-launch', ['engine' => $engine, 'account' => $account]);
    }

    public function prepare(Request $request, string $engine): JsonResponse
    {
        $account = $this->selectedAccount($request, $engine, true);
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', $errno, $error, 3);
        if ($socket === false) {
            return response()->json(['failed' => true, 'message' => 'The database worker is temporarily unavailable.'], 503);
        }
        try {
            stream_set_timeout($socket, 10);
            $body = json_encode(['action' => 'client_database_tools', 'actor' => (int) $request->user()->id,
                'hosting_account_id' => (int) $account->id, 'engine' => $engine,
                'retry' => $request->boolean('retry')], JSON_THROW_ON_ERROR)."\n";
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                if (! $size) {
                    return response()->json(['failed' => true, 'message' => 'The database worker could not confirm workspace setup.'], 503);
                }
            }
            $line = @stream_get_line($socket, 8192, "\n");
            $result = is_string($line) ? json_decode($line, true) : null;
            if (! is_array($result) || ! ($result['ok'] ?? false)) {
                return response()->json(['failed' => true, 'message' => 'Workspace setup could not be confirmed. Create a managed database and retry, or ask your administrator to review the tool service.'], 503);
            }

            return response()->json(['ready' => ($result['ready'] ?? false) === true,
                'failed' => ($result['failed'] ?? false) === true,
                'message' => ($result['failed'] ?? false) ? 'Workspace setup stopped. Ask your administrator to review the tool service.' : 'Preparing your database workspace.']);
        } finally {
            fclose($socket);
        }
    }

    public function authorizeWorkspace(Request $request, string $engine): Response
    {
        $account = $this->selectedAccount($request, $engine, false, true);
        $instance = ($engine === 'postgresql' ? 'pgadmin-' : 'mongonaut-').$account->id;
        $path = '/run/asdesk-client-tools/'.$instance.'.json';
        $source = @file_get_contents($path);
        $state = is_string($source) ? json_decode($source, true) : null;
        $socket = $engine === 'postgresql' ? 'pgadmin.sock' : 'http.sock';
        $expected = 'http://unix:/run/asdesk-client-tools/'.$instance.'/'.$socket.':';
        if (! is_array($state) || ($state['account'] ?? null) !== (int) $account->id
            || ($state['engine'] ?? null) !== $engine || ($state['upstream'] ?? null) !== $expected
            || ! is_int($state['updated'] ?? null) || $state['updated'] < time() - 90
            || preg_match('/\A[a-f0-9]{64}\z/D', $state['key'] ?? '') !== 1) {
            return response('', 403)->header('Cache-Control', 'no-store, private');
        }

        return response('', 204)->header('Cache-Control', 'no-store, private')
            ->header('X-Asdig-Tool-Upstream', $expected)->header('X-Asdig-Tool-Key', $state['key']);
    }
}
