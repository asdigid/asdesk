<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SftpAccountController extends Controller
{
    public function index(Request $request): Response
    {
        $result = $this->callAgent($request, ['operation' => 'list']);

        return response()->view('sftp-accounts', [
            'entries' => $result['entries'] ?? [],
            'available' => ($result['ok'] ?? false) === true,
            'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])
                ->where('ssh_enabled', false)->orderBy('username')->get(['id', 'username']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'operation' => ['required', Rule::in(['save', 'enable', 'disable', 'revoke'])],
            'account' => ['required', 'integer', 'min:1'],
            'directory' => ['nullable', 'string', 'max:512'],
            'public_key' => ['required_if:operation,save', 'nullable', 'string', 'max:1024',
                'regex:/\Assh-ed25519 [A-Za-z0-9+\/=]+(?: [^\r\n\x00-\x1f]*)?\z/'],
        ]);
        $data['account'] = (int) $data['account'];
        $result = $this->callAgent($request, $data);
        if (($result['ok'] ?? false) !== true) {
            throw ValidationException::withMessages(['sftp' => $result['message'] ?? 'The SFTP service is unavailable.']);
        }

        return to_route('admin.sftp-accounts.index')->with('sftp_status', 'SFTP access updated.');
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function callAgent(Request $request, array $data): array
    {
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        if ($socket === false) {
            return [];
        }
        try {
            stream_set_timeout($socket, 30);
            $body = json_encode($data + ['action' => 'sftp_access', 'actor' => (int) $request->user()->getAuthIdentifier()], JSON_THROW_ON_ERROR)."\n";
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                if (! $size) {
                    return [];
                }
            }
            $line = @stream_get_line($socket, 1024 * 1024, "\n");
            $result = is_string($line) ? json_decode($line, true) : null;

            return is_array($result) ? $result : [];
        } finally {
            fclose($socket);
        }
    }
}
