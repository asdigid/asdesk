<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebSiteLogController extends Controller
{
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->validateWithBag('webLogs', [
            'website' => ['required', 'string', 'max:253', 'regex:'.WebSiteDiagnosticsController::HOST],
            'task' => ['required', 'in:read,enable'],
            'log' => ['required', 'in:access,error'],
            'path' => ['prohibited'],
        ]);

        try {
            $id = DB::transaction(function () use ($request, $input): int {
                $this->ensureWorkerAvailable('website');
                $site = WebSiteDiagnosticsController::resolveSite($input['website']);
                $id = DB::table('server_settings_operations')->insertGetId([
                    'requested_by' => $request->user()->id,
                    'action' => $input['task'] === 'enable' ? 'web_log_enable' : 'web_log_read',
                    'status' => 'queued',
                    'stage' => 'queued',
                    'message' => 'Waiting for the web log worker.',
                    'payload' => json_encode($site + ['log' => $input['log']], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                WorkerWake::afterCommit('server-settings');

                return $id;
            });
        } catch (ValidationException $error) {
            throw $error->errorBag('webLogs');
        }

        return $this->queuedResponse($request, $id);
    }

    public function storeSnapshot(Request $request): RedirectResponse|JsonResponse
    {
        $sources = collect(config('monitoring-logs'))->flatMap(fn (array $tab): array => $tab['sources'] ?? []);
        $input = $request->validate([
            'source' => ['required', 'string', Rule::in($sources->keys()->all())],
            'path' => ['prohibited'], 'command' => ['prohibited'], 'payload' => ['prohibited'],
        ]);

        $id = DB::transaction(function () use ($request, $input): int {
            $this->ensureWorkerAvailable('source');
            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id,
                'action' => 'monitoring_log_read',
                'status' => 'queued',
                'stage' => 'queued',
                'message' => 'Waiting for the server log worker.',
                'payload' => json_encode(['source' => $input['source']], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return $this->queuedResponse($request, $id);
    }

    private function ensureWorkerAvailable(string $field): void
    {
        $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
        if ($state === null || DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
            throw ValidationException::withMessages([$field => 'Wait for the current server operation to finish.']);
        }
    }

    private function queuedResponse(Request $request, int $id): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'progress_url' => route('admin.web-server.site-log.show', ['operation' => $id, 'progress' => 1], absolute: false),
            ], 202);
        }

        return to_route('admin.web-server.site-log.show', $id);
    }

    public function show(Request $request, int $operation): Response|JsonResponse
    {
        $row = DB::table('server_settings_operations')->where('requested_by', $request->user()->id)
            ->whereIn('action', ['web_log_read', 'web_log_enable', 'monitoring_log_read'])
            ->whereRaw('COALESCE(finished_at, created_at) >= ?', [now()->subMinutes(15)])->find($operation);
        abort_if($row === null, 404);

        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $snapshot = $row->status === 'succeeded' && $row->result
            ? (json_decode($row->result, true, flags: JSON_THROW_ON_ERROR)[$row->action === 'monitoring_log_read' ? 'monitoring_log' : 'web_log'] ?? null) : null;
        $source = $payload['source'] ?? null;
        $tab = collect(config('monitoring-logs'))->search(fn (array $section): bool => isset($section['sources'][$source]));
        abort_if($row->action === 'monitoring_log_read' && $tab === false, 404);
        $heading = $tab === false
            ? $payload['site_domain'].' · NGINX '.$payload['log'].' log'
            : config('monitoring-logs.'.$tab.'.sources.'.$source);
        $fileName = $tab === false ? 'nginx-'.$payload['log'] : $source;

        if ($request->boolean('download')) {
            abort_if($snapshot === null, 404);

            return response($snapshot['text'], headers: [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$fileName.'-'.$operation.'.log"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        $view = view('web-site-log-result', [
            'operation' => $row, 'heading' => $heading, 'snapshot' => $snapshot,
            'logTab' => $tab === false ? 'website-logs' : $tab,
        ]);

        if ($request->boolean('progress')) {
            return response()->json([
                'busy' => in_array($row->status, ['queued', 'running'], true),
                'failed' => $row->status === 'failed',
                'message' => $row->message,
                'heading' => $heading,
                'html' => $snapshot === null ? null : $view->fragment('snapshot'),
            ])->header('Cache-Control', 'no-store, private');
        }

        return response($view)->header('Cache-Control', 'no-store, private');
    }
}
