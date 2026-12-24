<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SslCertificatesController extends Controller
{
    public const ACTIONS = ['ssl_inventory', 'ssl_generate', 'ssl_preview', 'ssl_install', 'ssl_delete_preview', 'ssl_delete', 'ssl_website_renew', 'ssl_renew_check'];

    public function index(Request $request): Response
    {
        $tabs = ['installed' => 'Installed Certificates', 'autossl' => 'AutoSSL', 'install' => 'Install Certificate',
            'generate' => 'Generate', 'renewal' => 'Renewal Settings', 'history' => 'Operation History'];
        $tab = $request->query('tab', 'installed');
        abort_unless(is_string($tab) && isset($tabs[$tab]), 404);
        $facts = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
        $inventory = $facts['ssl_workspace'] ?? [];
        $accounts = DB::table('hosting_accounts')->whereIn('status', ['active', 'ssl_pending'])->orderBy('primary_domain')
            ->get(['id', 'username', 'primary_domain', 'ssl_requested', 'ssl_status']);
        $domains = DB::table('hosting_domains as d')->join('hosting_accounts as a', 'a.id', '=', 'd.hosting_account_id')
            ->whereIn('a.status', ['active', 'ssl_pending'])->whereIn('d.status', ['active', 'ssl_pending', 'dns_pending'])
            ->whereIn('d.kind', ['addon', 'subdomain'])->orderBy('d.name')->get(['d.id', 'd.name', 'a.username', 'd.ssl_status']);
        $filters = $request->validate([
            'operation_status' => ['nullable', Rule::in(['queued', 'running', 'succeeded', 'completed', 'failed', 'cancelled'])],
            'operation_action' => ['nullable', Rule::in(self::ACTIONS)],
            'per_page' => ['nullable', Rule::in([10, 20, 50])],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $summary = array_fill_keys(['Valid', 'Expiring soon', 'Expired', 'Unavailable'], 0);
        foreach ($inventory['rows'] ?? [] as $certificate) {
            $status = $certificate['status'] ?? 'Unavailable';
            $summary[array_key_exists($status, $summary) ? $status : 'Unavailable']++;
        }
        $actor = $request->user()->id;
        $generated = DB::table('server_settings_operations')->where('requested_by', $actor)->where('action', 'ssl_generate')
            ->where('status', 'succeeded')->latest('id')->limit(50)->get(['id', 'result'])
            ->map(fn ($row) => ['id' => $row->id] + (json_decode($row->result ?? '{}', true) ?? []));
        $operations = $tab === 'history' ? DB::table('server_settings_operations')
            ->where('requested_by', $actor)->whereIn('action', self::ACTIONS)
            ->when($filters['operation_status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['operation_action'] ?? null, fn ($query, $action) => $query->where('action', $action))
            ->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20), ['id', 'action', 'status', 'stage', 'message', 'created_at', 'finished_at'])->withQueryString() : null;
        $services = $facts['service_ssl'] ?? [];
        $target = $request->query('target');
        $certificateEmail = $tab === 'autossl' ? AsdigSettingsController::administratorContact()?->administrator_email : null;

        return response()->view('ssl-certificates', compact('tabs', 'tab', 'inventory', 'accounts', 'domains', 'generated', 'services', 'target', 'certificateEmail', 'summary', 'operations', 'filters'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, array $delegation = []): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(self::ACTIONS)],
            'hostname' => ['exclude_unless:action,ssl_generate', 'required', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/'],
            'kind' => ['exclude_unless:action,ssl_generate', 'required', Rule::in(['csr', 'self-signed'])],
            'target' => ['exclude_unless:action,ssl_preview,ssl_website_renew', 'required', 'string', 'regex:/\A(?:(?:account|site)-[1-9][0-9]{0,17}|panel|hostname_panel|postfix|dovecot)\z/'],
            'source' => ['exclude_unless:action,ssl_preview', 'required', Rule::in(['generated', 'managed'])],
            'generated' => ['exclude_unless:action,ssl_preview', 'required_if:source,generated', 'nullable', 'integer', 'min:1'],
            'lineage' => ['exclude_unless:action,ssl_preview', 'required_if:source,managed', 'nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/'],
            'certificate' => ['exclude_unless:action,ssl_preview', 'nullable', 'string', 'max:24576', 'prohibited_if:source,managed', 'not_regex:/PRIVATE KEY/i'],
            'lineages' => ['exclude_unless:action,ssl_delete_preview', 'required', 'array', 'list', 'min:1', 'max:20'],
            'lineages.*' => ['required', 'string', 'distinct', 'regex:/\Aasdig-domain-[1-9][0-9]{0,17}\z/'],
            'review' => ['exclude_unless:action,ssl_install,ssl_delete', 'required', 'integer', 'min:1'],
            'acknowledge' => ['accepted_if:action,ssl_install,ssl_delete,ssl_website_renew,ssl_renew_check'],
        ]);
        $actor = $request->user()->id;
        $id = DB::transaction(function () use ($input, $actor, $delegation): int {
            DB::table('server_settings_states')->insertOrIgnore(['id' => 1, 'facts' => '{}', 'checked_at' => now()->subMinutes(5)]);
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'A server operation is in progress. Try again after it finishes.']);
            }

            $action = $input['action'];
            $payload = collect($input)->except(['action', 'acknowledge'])->all();
            foreach (['generated', 'review'] as $key) {
                if (isset($payload[$key])) {
                    $payload[$key] = (int) $payload[$key];
                }
            }
            $reference = match (true) {
                $action === 'ssl_delete' => ['ssl_delete_preview', $input['review']],
                $action === 'ssl_install' => ['ssl_preview', $input['review']],
                $action === 'ssl_preview' && $input['source'] === 'generated' => ['ssl_generate', $input['generated']],
                default => null,
            };
            if ($reference && ! DB::table('server_settings_operations')->where('id', $reference[1])->where('requested_by', $actor)
                ->where('action', $reference[0])->where('status', 'succeeded')
                ->when(in_array($action, ['ssl_install', 'ssl_delete'], true), fn ($query) => $query->where('finished_at', '>=', now()->subMinutes(15)))->exists()) {
                throw ValidationException::withMessages(['action' => 'The selected certificate or installation review is unavailable.']);
            }

            WorkerWake::afterCommit('server-settings');

            return DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $actor, 'action' => $action, 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the certificate worker.', 'payload' => json_encode((object) ($payload + $delegation), JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['progress_url' => route('admin.security.ssl-operation', $id, absolute: false)], 202);
    }

    public function operation(Request $request, int $operation): JsonResponse
    {
        $row = DB::table('server_settings_operations')->where('requested_by', $request->user()->id)->whereIn('action', self::ACTIONS)
            ->where('id', $operation)->first(['id', 'status', 'stage', 'message', 'result']);
        abort_if($row === null, 404);
        $row->result = json_decode($row->result ?? 'null', true);

        return response()->json($row)->header('Cache-Control', 'no-store, private');
    }
}
