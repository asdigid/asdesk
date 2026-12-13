<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHostingAccountRequest;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\WebsitePhpDefault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CpanelMigrationController extends Controller
{
    private const TOKEN = 'regex:/\A[a-f0-9]{32}\z/';

    private const RUN = 'regex:/\A[a-z0-9_]{8}\z/';

    private const STATUSES = ['active', 'ssl_pending', 'suspended'];

    public function __invoke(Request $request, ServerToolsController $worker): Response
    {
        $input = $request->validate([
            'job' => ['nullable', 'string', self::TOKEN],
            'run' => ['nullable', 'string', self::RUN],
            'account' => ['nullable', 'integer', 'min:1'],
            'diff' => ['nullable', 'string', 'regex:/\A(?:100|[1-9][0-9]?)\z/'],
        ]);
        $job = $input['job'] ?? null;
        $status = $job ? $worker->manageCpanelMigration($request, ['operation' => 'status', 'job' => $job]) : null;
        $run = ($status['run'] ?? null) ?: ($input['run'] ?? null);
        $current = $run ? $worker->manageCpanelMigration($request, ['operation' => 'run', 'run' => $run, 'diff' => isset($input['diff']) ? 'dns-result:'.$input['diff'] : null]) : null;
        $path = config('cpanel-migration.summary');
        $contents = is_readable($path) ? @file_get_contents($path, length: 262144) : false;
        $summary = is_string($contents) ? json_decode($contents, true, 16) : null;
        $available = ($summary['version'] ?? null) === 1
            && is_int($summary['generated_at'] ?? null)
            && $summary['generated_at'] >= time() - 180
            && is_array($summary['runs'] ?? null);

        return response()->view('cpanel-migration', [
            'job' => $job,
            'status' => $status,
            'run' => $run,
            'current' => $current['run'] ?? null,
            'selectedAccount' => $input['account'] ?? data_get($status, 'plan.mapping.account'),
            'packages' => HostingPackage::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'phpVersions' => WebsitePhpDefault::VERSIONS,
            'defaultPhp' => WebsitePhpDefault::version(),
            'accounts' => HostingAccount::query()->whereIn('status', self::STATUSES)
                ->orderBy('username')->get(['id', 'username', 'primary_domain']),
            'available' => $available,
            'runs' => $available ? $summary['runs'] : [],
            'skipped' => $available && ($summary['skipped'] ?? 0) > 0,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, ServerToolsController $worker, string $operation): RedirectResponse|JsonResponse
    {
        $input = match ($operation) {
            'plan' => $request->validate([
                'account' => ['nullable', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', self::STATUSES)],
                'archive' => ['nullable', 'required_without:backup', 'prohibits:backup', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,239}\.(?:tar(?:\.gz)?|tgz)\z/'],
                'backup' => ['nullable', 'required_without:archive', 'file', 'max:65536'],
                'prefix' => ['nullable', 'string', 'max:512'],
            ]),
            'initialize' => $request->validate([
                'plan' => ['required', 'string', self::TOKEN],
                'account' => ['sometimes', 'required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', self::STATUSES)],
                'confirmation' => ['accepted'],
                'selections' => ['sometimes', 'array:database,mail,dns'],
                'selections.*' => ['array', 'max:100'],
                'selections.database.*' => ['nullable', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
                'selections.mail.*' => ['nullable', 'email:rfc', 'max:254'],
                'selections.dns.*' => ['nullable', 'string', 'max:253'],
            ]),
            'step' => $request->validate([
                'run' => ['required', 'string', self::RUN],
                'step' => ['required', 'string', 'regex:/\A(?:(?:stage-(?:database|mail|dns)|database|mail|dns-(?:preview|result|apply)):(?:100|[1-9][0-9]?)|publish|rollback|before|after|finish)\z/'],
                'confirmation' => ['nullable', 'string', Rule::in(['IMPORT', 'PUBLISH', 'ROLLBACK', 'RESTORE', 'VERIFIED'])],
                'retry' => ['sometimes', 'accepted'],
            ]),
        };

        if ($operation === 'plan') {
            $input['account'] = isset($input['account']) ? (int) $input['account'] : null;
        } elseif ($operation === 'initialize') {
            if (isset($input['account'])) {
                $input['account'] = (int) $input['account'];
            }
            $selections = $input['selections'] ?? [];
            $input['selections'] = [];
            foreach (['database', 'mail', 'dns'] as $kind) {
                $input['selections'][$kind] = (object) array_filter($selections[$kind] ?? [], fn ($value): bool => $value !== null);
            }
        } else {
            $input['retry'] = isset($input['retry']);
        }

        $path = null;
        try {
            if ($operation === 'plan' && ($file = $request->file('backup'))) {
                $filename = $file->getClientOriginalName();
                if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,239}\.(?:tar(?:\.gz)?|tgz)\z/', $filename)) {
                    throw ValidationException::withMessages(['backup' => 'Choose a .tar, .tar.gz, or .tgz backup with a simple filename.']);
                }
                $directory = storage_path('app/database-restore-staging');
                if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
                    throw ValidationException::withMessages(['backup' => 'Upload staging is unavailable.']);
                }
                $token = bin2hex(random_bytes(16));
                $path = $file->move($directory, $token)->getPathname();
                if (! chmod($path, 0600)) {
                    throw ValidationException::withMessages(['backup' => 'Could not secure the uploaded backup.']);
                }
                unset($input['backup']);
                $input['upload'] = $token;
                $input['archive'] = $filename;
            }
            $result = $worker->manageCpanelMigration($request, ['operation' => $operation] + $input);
        } finally {
            if ($path !== null) {
                unlink($path);
            }
        }
        if (! ($result['ok'] ?? false) || ! is_string($result['job'] ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $result['job'])) {
            throw ValidationException::withMessages(['migration' => $result['message'] ?? 'The migration worker is unavailable.']);
        }

        if ($request->expectsJson()) {
            return response()->json(['job_url' => route('admin.migration.cpanel', ['job' => $result['job']], absolute: false)], 202);
        }

        return redirect()->route('admin.migration.cpanel', ['job' => $result['job']]);
    }

    public function status(Request $request, ServerToolsController $worker, string $job): JsonResponse
    {
        $result = $worker->manageCpanelMigration($request, ['operation' => 'status', 'job' => $job]);

        return response()->json([
            'state' => $result['state'] ?? 'unavailable',
            'message' => $result['message'] ?? null,
        ], ($result['ok'] ?? false) ? 200 : 503)->header('Cache-Control', 'no-store, private');
    }

    public function provision(StoreHostingAccountRequest $request, ServerToolsController $worker, HostingAccountController $accounts): RedirectResponse
    {
        $input = $request->validate(['migration_plan' => ['required', 'string', self::TOKEN]]);
        $status = $worker->manageCpanelMigration($request, ['operation' => 'status', 'job' => $input['migration_plan']]);
        if (($status['state'] ?? null) !== 'complete' || ! isset($status['plan'])) {
            throw ValidationException::withMessages(['migration_plan' => 'Inspect a backup before provisioning the destination.']);
        }
        $accounts->store($request);
        $account = HostingAccount::query()->where('username', $request->validated('username'))->sole();

        return redirect()->route('admin.migration.cpanel', ['job' => $input['migration_plan'], 'account' => $account->id])
            ->with('status', 'Destination account queued for provisioning. When provisioning finishes, select it below and create the migration run.');
    }
}
