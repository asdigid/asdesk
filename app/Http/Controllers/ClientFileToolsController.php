<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ClientFileToolsController extends Controller
{
    private const PAGES = ['lock', 'scan', 'ftp', 'logs', 'repair'];

    private function accounts(Request $request)
    {
        abort_unless($request->user() && ! $request->user()->is_admin && $request->user()->canAccessWorkspace('client'), 403);

        return $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES);
    }

    public function index(Request $request, string $page)
    {
        abort_unless(in_array($page, self::PAGES, true), 404);

        return response()->view('client-file-tools', [
            'page' => $page, 'accounts' => $this->accounts($request)->orderBy('username')->get(['id', 'username', 'primary_domain']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function data(Request $request, string $page)
    {
        abort_unless(in_array($page, self::PAGES, true), 404);
        $creatingFtp = $page === 'ftp' && $request->input('operation') === 'save';
        $input = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'string', 'max:32'],
            'hostname' => ['nullable', 'string', 'max:253'],
            'path' => ['nullable', 'string', 'max:512'],
            'source' => ['nullable', 'in:access,error'],
            'login' => ['nullable', 'string', 'max:64'],
            'password' => $creatingFtp ? ['required', 'string', 'min:12', 'max:128', 'confirmed'] : ['nullable', 'string', 'max:128'],
            'confirmation' => ['nullable', 'string', 'max:16'],
            'job' => ['nullable', 'string', 'regex:/\A[a-f0-9]{32}\z/'],
        ]);
        $this->accounts($request)->findOrFail((int) $input['account']);
        if ($request->isMethod('GET')) {
            abort_unless(in_array($input['operation'], ['read', 'read-log', 'job'], true), 405);
        }
        $input['account'] = (int) $input['account'];
        $body = json_encode($input + ['page' => $page, 'action' => 'client_file_tools', 'actor' => (int) $request->user()->id], JSON_THROW_ON_ERROR)."\n";
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        abort_unless($socket !== false, 503, 'The file tools worker is unavailable.');
        try {
            stream_set_timeout($socket, 40);
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                abort_unless($size, 503, 'Could not reach the file tools worker.');
            }
            $line = '';
            while (strlen($line) < 2 * 1024 * 1024 && ! str_contains($line, "\n")) {
                $chunk = @fread($socket, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $line .= $chunk;
            }
            $result = json_decode($line, true);
            abort_unless(is_array($result) && array_key_exists('ok', $result), 503, 'The file tools worker did not respond.');
        } finally {
            fclose($socket);
        }
        if (! $result['ok']) {
            throw ValidationException::withMessages(['tools' => $result['message'] ?? 'The file operation stopped.']);
        }

        return response()->json($result)->header('Cache-Control','no-store, private');
    }
}
