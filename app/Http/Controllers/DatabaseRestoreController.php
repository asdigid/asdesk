<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Models\HostingAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DatabaseRestoreController extends Controller
{
    public function index(Request $request, ServerToolsController $worker): View
    {
        $engines = DatabaseEngineSettings::tabs();
        $data = $request->validate([
            'engine' => ['sometimes', Rule::in(array_keys($engines))],
        ]);
        $engine = $data['engine'] ?? 'mysql';

        $engineProvider = DatabaseEngineSettings::provider($engine);

        return view('database-restore', [
            'uploadAccept' => $engineProvider?->restoreUploadAccept() ?? '.sql,.gz,.zip',
            'formatDescription' => $engineProvider?->restoreFormatDescription() ?? 'SQL tables and data, gzip-compressed SQL, or ZIP containing one SQL file.',
            'requiresSourceDatabase' => $engineProvider?->requiresSourceDatabase() ?? false,
            'engineTabs' => $engines,
            'engine' => $engine,
            'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get(['id', 'username']),
            'backups' => $worker->manageDatabaseRestore($request, ['operation' => 'database-restore-list', 'engine' => $engine])['backups'] ?? [],
            'job' => $request->session()->get('database_restore_jobs.'.$engine),
        ]);
    }

    public function store(Request $request, ServerToolsController $worker): RedirectResponse
    {
        $engines = DatabaseEngineSettings::tabs();
        $data = $request->validate([
            'engine' => ['required', Rule::in(array_keys($engines))],
            'hosting_account_id' => ['required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', ['active', 'ssl_pending'])],
            'suffix' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'confirmation' => ['required', Rule::in(['RESTORE'])],
            'server_backup' => ['nullable', 'string', 'max:115', 'required_without:backup', 'prohibits:backup'],
            'backup' => ['nullable', 'file', 'max:65536', 'required_without:server_backup'],
            'source_database' => ['exclude_with:server_backup', 'nullable', Rule::requiredIf(DatabaseEngineSettings::provider($data['engine'])?->requiresSourceDatabase() ?? false), 'string', 'regex:/\A[a-zA-Z0-9_-]{1,63}\z/'],
        ]);

        $token = bin2hex(random_bytes(16));
        $filename = null;
        $path = null;
        try {
            if ($file = $request->file('backup')) {
                $directory = storage_path('app/database-restore-staging');
                if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
                    throw ValidationException::withMessages(['backup' => 'Restore upload staging is unavailable.']);
                }
                $filename = $file->getClientOriginalName();
                $path = $file->move($directory, $token)->getPathname();
                if (! chmod($path, 0600)) {
                    throw ValidationException::withMessages(['backup' => 'Could not secure the staged upload.']);
                }
            }
            $result = $worker->manageDatabaseRestore($request, [
                'operation' => 'database-restore-queue',
                'token' => $token,
                'engine' => $data['engine'],
                'hosting_account_id' => (int) $data['hosting_account_id'],
                'suffix' => $data['suffix'],
                'confirmation' => $data['confirmation'],
                'filename' => $filename,
                'source_database' => $data['source_database'] ?? '',
                'server_backup' => $data['server_backup'] ?? null,
            ]);
        } finally {
            if ($path !== null) {
                unlink($path);
            }
        }

        if (! ($result['ok'] ?? false) || ($result['job'] ?? null) !== $token) {
            throw ValidationException::withMessages(['backup' => $result['message'] ?? 'The restore worker did not accept the request.']);
        }

        $request->session()->put('database_restore_jobs.'.$data['engine'], $token);

        return redirect()->route('admin.database-restore.index', ['engine' => $data['engine']]);
    }

    public function status(Request $request, string $job, ServerToolsController $worker): JsonResponse
    {
        $result = $worker->manageDatabaseRestore($request, ['operation' => 'database-restore-status', 'token' => $job]);

        return response()->json($result ?: ['message' => 'The restore worker did not respond.'], ($result['ok'] ?? false) ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
