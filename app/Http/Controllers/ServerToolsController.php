<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ServerToolsController extends Controller
{
    private const PAGES = [
        'network-configuration' => 'Network Configuration',
        'root-crontab' => 'Root Crontab',
        'user-crontabs' => 'User Crontabs',
        'database-server' => 'Database Server',
        'dnf-packages' => 'DNF Package Manager',
        'reboot-server' => 'Reboot Server',
    ];

    private const ACTIONS = [
        'network-configuration' => ['network-trial', 'network-confirm', 'network-rollback'],
        'root-crontab' => ['save'],
        'user-crontabs' => ['save'],
        'database-server' => ['setup-postgresql', 'setup-mongodb', 'install-postgresql', 'install-mongodb', 'preview-uninstall-postgresql', 'preview-uninstall-mongodb', 'uninstall-postgresql', 'uninstall-mongodb'],
        'dnf-packages' => ['check', 'upgrade', 'lookup', 'preview-install', 'preview-remove', 'install', 'remove', 'automatic-enable', 'automatic-disable'],
        'reboot-server' => ['schedule', 'cancel'],
    ];

    public function index(Request $request): Response|JsonResponse
    {
        $page = $this->page($request);
        if ($page === 'dnf-packages' && $request->expectsJson()) {
            $result = $this->agent($request, $page, ['operation' => 'read']);

            return response()->json($result, ($result['ok'] ?? false) ? 200 : 503)
                ->header('Cache-Control', 'no-store, private');
        }
        $accounts = $page === 'user-crontabs'
            ? HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get(['id', 'username'])
            : collect();
        $account = $page === 'user-crontabs' ? $request->integer('account') : null;
        $read = $page !== 'user-crontabs' || ($account && $accounts->contains('id', $account));
        $readOptions = $page === 'dnf-packages' ? $request->validate([
            'view' => ['sometimes', 'in:updates,installed,packages,repositories,automatic,history,log'],
            'history_id' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        ]) : [];
        if ($page === 'database-server') {
            $readOptions = $request->validate(['view' => ['sometimes', 'in:processes,configuration,remote,engines']]);
        }
        if ($page === 'dnf-packages') {
            $readOptions['include_kernel'] = true;
        }
        if (isset($readOptions['history_id'])) {
            $readOptions['history_id'] = (int) $readOptions['history_id'];
        }

        return response()->view('server-tools', [
            'title' => self::PAGES[$page],
            'page' => $page,
            'accounts' => $accounts,
            'account' => $account,
            'result' => $read ? $this->agent($request, $page, ['operation' => 'read', 'account' => $account]
                + $readOptions) : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $page = $this->page($request);
        $input = $request->validate([
            'operation' => ['required', Rule::in(self::ACTIONS[$page])],
            'account' => ['exclude_unless:operation,save', $page === 'user-crontabs' ? 'required' : 'prohibited', 'integer', 'min:1'],
            'crontab' => ['exclude_unless:operation,save', 'present', 'nullable', 'string', 'max:65536'],
            'revision' => ['exclude_unless:operation,save', 'required', 'regex:/\A[0-9a-f]{64}\z/'],
            'confirmation' => ['required_if:operation,upgrade,schedule,install,remove,automatic-enable,automatic-disable,install-postgresql,install-mongodb,uninstall-postgresql,uninstall-mongodb', 'nullable', 'string', 'max:16'],
            'mongodb_username' => ['exclude_unless:operation,setup-mongodb', 'required', 'regex:/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/'],
            'password' => ['exclude_unless:operation,setup-mongodb', 'required', 'string', 'confirmed', 'min:12', 'max:128', 'not_regex:/[\x00-\x1F\x7F]/'],
            'uninstall_preview' => ['exclude_unless:operation,uninstall-postgresql,uninstall-mongodb', 'required', 'regex:/\A[0-9a-f]{64}\z/'],
            'timer' => ['exclude_unless:operation,automatic-enable,automatic-disable', 'required', 'in:notify,download,install,configured'],
            'transaction' => ['sometimes', 'uuid'],
            'package' => ['exclude_unless:operation,lookup,preview-install,preview-remove,install,remove', 'required',
                'regex:/\A[A-Za-z0-9][A-Za-z0-9+_.-]{0,127}\z/', 'not_regex:/\.rpm\z/i'],
            'profile' => ['exclude_unless:operation,network-trial', 'required', 'uuid'],
            'dns_mode4' => ['exclude_unless:operation,network-trial', 'sometimes', 'in:keep,automatic,override'],
            'dns_mode6' => ['exclude_unless:operation,network-trial', 'sometimes', 'in:keep,automatic,override'],
            'dns4' => ['exclude_unless:operation,network-trial', 'nullable', 'string', 'max:200'],
            'dns6' => ['exclude_unless:operation,network-trial', 'nullable', 'string', 'max:200'],
            'address4' => ['exclude_unless:operation,network-trial', 'nullable', 'string', 'max:18'],
            'gateway4' => ['exclude_unless:operation,network-trial', 'nullable', 'ipv4'],
            'trial_token' => ['exclude_unless:operation,network-confirm,network-rollback', 'required', 'regex:/\A[0-9a-f]{32}\z/'],
        ]);
        if (isset($input['account'])) {
            $input['account'] = (int) $input['account'];
        }
        $preview = $page === 'database-server' && str_starts_with($input['operation'], 'preview-uninstall-');
        if ($page === 'database-server' && ! $preview && ! str_starts_with($input['operation'], 'setup-')) {
            $keyword = str_starts_with($input['operation'], 'uninstall-') ? 'UNINSTALL' : 'INSTALL';
            if ($input['confirmation'] !== $keyword) {
                throw ValidationException::withMessages(['confirmation' => 'Type '.$keyword.' to confirm the database engine operation.']);
            }
        }
        $result = $this->agent($request, $page, $input);
        if (($result['ok'] ?? false) !== true) {
            throw ValidationException::withMessages(['server_tool' => $result['message'] ?? 'The server maintenance service is unavailable.']);
        }

        if ($preview) {
            return response()->json(['packages' => $result['packages'], 'preview' => $result['preview']])
                ->header('Cache-Control', 'no-store, private');
        }

        Log::notice('Server maintenance action accepted.', [
            'administrator' => $request->user()->getAuthIdentifier(),
            'page' => $page,
            'operation' => $input['operation'],
            'hosting_account' => $input['account'] ?? null,
        ]);

        if (in_array($page, ['dnf-packages', 'database-server'], true) && $request->expectsJson()) {
            return response()->json(['message' => $result['message'], 'transaction' => $result['transaction'] ?? null], 202)
                ->header('Cache-Control', 'no-store, private');
        }

        $parameters = $page === 'database-server'
            ? ['view' => 'engines']
            : array_intersect_key($input, ['account' => true, 'package' => true]);

        return to_route('admin.'.$page.'.index', $parameters)
            ->with('server_tool_status', $result['message']);
    }

    public function databaseInventory(Request $request, string $engine, string $tab, string $search): array
    {
        return $this->agent($request, 'database-server', [
            'operation' => 'read',
            'view' => 'inventory',
            'engine' => $engine,
            'tab' => $tab,
            'search' => $search,
            'filters' => (object) $request->only(['account', 'state', 'sort', 'direction']),
        ]);
    }

    /** @param array<string, string|int|null> $input */
    public function createPostgresqlResource(Request $request, array $input): array
    {
        return $this->agent($request, 'database-server', $input);
    }

    /** @param array<string, mixed> $input */
    public function manageMongoDb(Request $request, array $input): array
    {
        return $this->agent($request, 'database-server', $input);
    }

    /** @param array<string, mixed> $input */
    public function manageDatabaseRestore(Request $request, array $input): array
    {
        return $this->agent($request, 'database-server', $input);
    }

    /** @param array<string, mixed> $input */
    public function manageServerMigration(Request $request, array $input): array
    {
        return $this->agent($request, 'asdig-server-migration', $input);
    }

    /** @param array<string, mixed> $input */
    public function manageCpanelMigration(Request $request, array $input): array
    {
        return $this->agent($request, 'cpanel-migration', $input);
    }

    /** @param array<string, mixed> $input */
    public function manageNativeRecovery(Request $request, array $input): array
    {
        return $this->agent($request, 'native-account-recovery', $input);
    }

    private function page(Request $request): string
    {
        return explode('.', $request->route()->getName())[1];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function agent(Request $request, string $page, array $input): array
    {
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        if ($socket === false) {
            return [];
        }
        try {
            stream_set_timeout($socket, 25);
            $data = $input + ['action' => 'server_tools', 'page' => $page, 'actor' => (int) $request->user()->getAuthIdentifier()];
            $body = json_encode($data, JSON_THROW_ON_ERROR)."\n";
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
