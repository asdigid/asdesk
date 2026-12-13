<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RootPasswordController extends Controller
{
    public function index(): Response
    {
        return response()->view('root-password')->header('Cache-Control', 'no-store, private');
    }

    public function apply(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:512', 'not_regex:/[\x00]/'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed', 'different:current_password', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        if (strlen($input['password']) > 128 || strlen($input['current_password']) > 512) {
            throw ValidationException::withMessages(['password' => 'Use a new password of at most 128 bytes and a current password of at most 512 bytes.']);
        }

        $hash = HostingAccount::linuxPasswordHash($input['password']);
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        if ($socket === false) {
            throw ValidationException::withMessages(['password' => 'The root password service is unavailable.']);
        }

        try {
            stream_set_timeout($socket, 25);
            $body = json_encode(['action' => 'root_password', 'current_password' => $input['current_password'], 'hash' => $hash], JSON_THROW_ON_ERROR)."\n";
            for ($sent = 0; $sent < strlen($body); $sent += $written) {
                $written = @fwrite($socket, substr($body, $sent));
                if (! $written) {
                    break;
                }
            }
            $line = $sent === strlen($body) ? @stream_get_line($socket, 4096, "\n") : false;
            $result = is_string($line) ? json_decode($line, true) : null;
        } finally {
            fclose($socket);
        }

        if (! is_array($result) || ($result['ok'] ?? false) !== true || ($result['changed'] ?? false) !== true) {
            $message = match ($result['message'] ?? null) {
                'The current Linux root password is incorrect.' => 'The current Linux root password is incorrect.',
                'Choose a different root password.' => 'Choose a different root password.',
                'Too many root password attempts. Try again in five minutes.' => 'Too many root password attempts. Try again in five minutes.',
                'The root account has no usable password to rotate.' => 'The root account is locked or has no usable password. Review it from the provider console.',
                default => 'The service did not confirm the change. Verify root access before retrying.',
            };

            throw ValidationException::withMessages(['current_password' => $message]);
        }

        Log::notice('Linux root password changed.', ['administrator' => $request->user()->getAuthIdentifier()]);

        return to_route('admin.root-password.index')->with('status', 'Linux root password changed.');
    }
}
