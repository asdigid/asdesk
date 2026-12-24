<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class TaskQueueMonitorController extends Controller
{
    public const QUEUES = [
        'accounts' => 'Accounts',
        'domains' => 'Domains',
        'dns' => 'DNS',
        'sql' => 'Databases',
        'mail' => 'Mail',
        'server-settings' => 'Server settings',
    ];

    public function wake(Request $request, string $queue): RedirectResponse
    {
        abort_unless(array_key_exists($queue, self::QUEUES), 404);
        $sent = WorkerWake::notify($queue);

        $request->session()->flash('queue_notice', $sent
            ? 'Wake signal sent to the '.self::QUEUES[$queue].' worker. Watch the task status below.'
            : 'The '.self::QUEUES[$queue].' worker could not be signaled. Queued work remains saved. Check the queue recovery service.');

        return redirect()->route('admin.task-queue.index');
    }

    public function __invoke(Request $request): Response
    {
        $recent = $request->query('show') === 'recent';
        $since = now()->subDays(7);
        $tables = [
            'account_operations' => 'Accounts',
            'domain_operations' => 'Domains',
            'dns_operations' => 'DNS',
            'sql_operations' => 'Databases',
            'mail_operations' => 'Mail',
            'server_settings_operations' => 'Server settings',
        ];

        $operations = DB::table('server_settings_operations')
            ->select('id', 'action', 'status', 'stage', 'created_at', 'updated_at')
            ->selectRaw('? as queue', [$tables['server_settings_operations']])
            ->when($recent, fn ($query) => $query->where('updated_at', '>=', $since),
                fn ($query) => $query->whereIn('status', ['queued', 'running']));
        unset($tables['server_settings_operations']);

        foreach ($tables as $table => $queue) {
            $operations->unionAll(DB::table($table)
                ->select('id', 'action', 'status', 'stage', 'created_at', 'updated_at')
                ->selectRaw('? as queue', [$queue])
                ->when($recent, fn ($query) => $query->where('updated_at', '>=', $since),
                    fn ($query) => $query->whereIn('status', ['queued', 'running'])));
        }

        $operations->unionAll(DB::table('hosting_accounts')
            ->select('id')
            ->selectRaw("'provision_account' as action, status, status as stage")
            ->addSelect('created_at', 'updated_at')
            ->selectRaw('? as queue', ['Accounts'])
            ->when($recent, fn ($query) => $query->where('updated_at', '>=', $since),
                fn ($query) => $query->whereIn('status', ['pending', 'provisioning'])));
        $operations->unionAll(DB::table('hosting_domains')->whereIn('kind', ['addon', 'subdomain', 'alias'])
            ->select('id')
            ->selectRaw("'provision_domain' as action")
            ->addSelect('status', 'stage', 'created_at', 'updated_at')
            ->selectRaw('? as queue', ['Domains'])
            ->when($recent, fn ($query) => $query->where('updated_at', '>=', $since),
                fn ($query) => $query->whereIn('status', ['queued', 'provisioning'])));

        $tasks = DB::query()->fromSub($operations, 'tasks');
        if ($recent) {
            $tasks->orderByDesc('updated_at');
        } else {
            $tasks->orderByRaw("case when status in ('running', 'provisioning') then 0 else 1 end")->orderBy('created_at');
        }

        return response()->view($request->header('X-ASDesk-Queue') === 'results' ? 'task-queue-results' : 'task-queue-monitor', [
            'recent' => $recent,
            'queues' => self::QUEUES,
            'inactiveSince' => now()->subMinutes(5)->toDateTimeString(),
            'tasks' => $tasks->orderBy('queue')->orderBy('id')->orderBy('action')->simplePaginate(25)->withQueryString(),
        ])->header('Cache-Control', 'no-store, private')->header('Vary', 'X-ASDesk-Queue');
    }
}
