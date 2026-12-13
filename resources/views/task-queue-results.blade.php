<div data-task-queue-results class="rounded-xl border border-slate-200 bg-white">
    @unless($recent)
        <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 p-4">
            @foreach($queues as $queue => $label)
                <form method="POST" action="{{ route('admin.task-queue.wake', ['queue' => $queue], absolute: false) }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Wake {{ $label }} worker</button>
                </form>
            @endforeach
        </div>
    @endunless
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-slate-200 bg-slate-50">
                <tr>
                    @foreach(['Queue', 'Task', 'Status', 'Stage', 'Submitted (UTC)', 'Last updated (UTC)'] as $heading)
                        <th scope="col" class="px-4 py-3">{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200">
                @forelse($tasks as $task)
                    <tr>
                        <td class="px-4 py-3">{{ $task->queue }}</td>
                        <td class="px-4 py-3">#{{ $task->id }} · {{ match($task->action) {
                            'web_redirect_apply', 'client_redirect_apply' => 'Save website redirects',
                            'web_site_read', 'client_redirect_read' => 'Load website settings',
                            default => ucfirst(str_replace('_', ' ', $task->action)),
                        } }}</td>
                        <td class="px-4 py-3 font-medium">{{ match($task->status) {
                            'pending' => 'Queued',
                            'provisioning' => 'Running',
                            default => ucfirst(str_replace('_', ' ', $task->status)),
                        } }}</td>
                        <td class="px-4 py-3">{{ ucfirst(str_replace('_', ' ', $task->stage ?? '—')) }}</td>
                        <td class="px-4 py-3">{{ $task->created_at }}</td>
                        <td class="px-4 py-3">
                            {{ $task->updated_at }}
                            @if(in_array($task->status, ['queued', 'pending', 'running', 'provisioning'], true) && $task->updated_at && $task->updated_at <= $inactiveSince)
                                <span class="block font-medium text-amber-800">No update in 5 minutes</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-5 text-slate-600">{{ $recent ? 'No tasks updated in the last seven days.' : 'No tasks are queued or running.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($tasks->hasPages())
        <div class="border-t border-slate-200 p-4">{{ $tasks->links() }}</div>
    @endif
</div>
