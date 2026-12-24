@extends('admin-layout')
@section('title', 'Mail Operation')
@section('content')
<section data-mail-operation data-operation-id="{{ $operation->id }}" data-operation-action="{{ $operation->action }}" data-created="{{ $operation->created_at->getTimestamp() }}" data-finished="{{ $operation->finished_at?->getTimestamp() }}" data-now="{{ now()->getTimestamp() }}" data-progress-url="{{ route('admin.email.operations.progress',$operation,absolute:false) }}" data-state="{{ $operation->status }}" class="rounded-xl border border-slate-200 bg-white p-6 sm:p-8">
<h1 class="text-xl font-semibold">{{ (['mailbox_autoresponder' => 'Mailbox autoresponder', 'rdns_check' => 'Check reverse DNS', 'mailbox_delegate_update' => 'Update Shared Access', 'mailbox_delegate_revoke' => 'Remove Shared Access'][$operation->action] ?? ucwords(str_replace('_', ' ', $operation->action))) }}</h1><p data-mail-op-status class="mt-3 font-semibold text-blue-700">{{ ucfirst($operation->status) }}</p><p data-mail-op-message role="status" aria-live="polite" class="mt-3 text-sm text-slate-600">{{ $operation->message }}</p>
@php
$stages=$operation->action==='mailbox_explore'?['queued'=>'Queued','validation'=>'Validation','verification'=>'Search mailbox','complete'=>'Complete']:($operation->action==='rdns_check'?['queued'=>'Queued','validation'=>'Validation','verification'=>'Check public DNS','complete'=>'Complete']:($operation->action==='check'?['queued'=>'Queued','validation'=>'Validation','verification'=>'Check readiness','complete'=>'Complete']:['queued'=>'Queued','validation'=>'Validation','backup'=>'Backup','apply'=>'Apply','verification'=>'Verify','complete'=>'Complete']));
$needsBackup = in_array($operation->action, ['mailbox_delete', 'configuration_update', 'sender_ip_update'], true);
$stageOrder = array_keys($stages);
$currentStage = array_search($operation->stage, $stageOrder, true);
@endphp
<ol class="my-6 grid gap-3 sm:grid-cols-2 {{ count($stages)===4?'xl:grid-cols-4':'xl:grid-cols-6' }}">
@foreach($stages as $key=>$label)
    @php
        $stepStatus = match (true) {
            $key === 'backup' && ! $needsBackup => 'Not required',
            $operation->status === 'completed', $currentStage !== false && $loop->index < $currentStage => 'Completed',
            $operation->status === 'running' && $loop->index === $currentStage => 'In progress',
            $operation->status === 'failed' && ($loop->index === $currentStage || $loop->last) => 'Stopped',
            $operation->status === 'failed' => 'Not confirmed',
            $operation->status === 'queued' && $key === 'queued' => 'Waiting for worker',
            default => 'Waiting',
        };
    @endphp
    <li data-mail-op-step="{{ $key }}" @class(['rounded-lg border border-slate-200 p-4 text-sm', 'bg-blue-50' => $stepStatus === 'Completed'])>
        <span class="font-medium">{{ $label }}</span>
        <span data-step-label class="mt-2 block text-xs text-slate-500">{{ $stepStatus }}</span>
        @if($key === 'complete')
            <span data-mail-total class="mt-3 block border-t border-blue-100 pt-2 text-xs text-slate-600"></span>
        @endif
    </li>
@endforeach
</ol>
<p data-mail-op-error role="alert" hidden class="mt-4 text-sm text-amber-800"></p><button data-mail-op-retry hidden class="mt-3 rounded-lg border border-slate-200 px-4 py-2 text-sm">Check again</button>
<a data-mail-op-close @if(in_array($operation->status,['queued','running'],true)) hidden @endif href="{{ route('admin.email.index', in_array($operation->action, ['sending_limit_default', 'mailbox_sending_limit', 'mailbox_sending_limit_bulk'], true) ? ['tab' => 'sending_limits'] : (match ($operation->action) { 'rdns_check' => ['tab' => 'rdns'], 'mailbox_autoresponder' => ['tab' => 'autoresponders'], 'mailbox_auto_forward' => ['tab' => 'auto_forward'], 'alias_update' => ['tab' => 'aliases'], 'configuration_update' => ['tab' => 'configuration'], 'sender_ip_update' => ['tab' => 'sender_ip'], 'mailbox_explore' => ['tab' => 'explorer'], default => [] }), absolute: false) }}" class="mt-5 inline-block rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">Close / Back to Email</a>
@if($operation->action === 'mailbox_explore' && $operation->status === 'completed')
    <div data-mail-inspection-report>
        @if($operation->finished_at?->isAfter(now()->subMinutes(15)) && isset($operation->payload['messages']))
            <h2 class="mt-6 font-semibold">{{ $operation->payload['mailbox'] }} · {{ $operation->payload['folder'] }}</h2>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr>@foreach(['UID', 'Received', 'Bytes', 'From', 'To', 'Subject'] as $label)<th scope="col" class="p-3">{{ $label }}</th>@endforeach</tr></thead>
                    <tbody>
                        @forelse($operation->payload['messages'] as $message)
                            <tr class="border-t border-slate-200">@foreach($message as $value)<td class="break-all p-3">{{ $value }}</td>@endforeach</tr>
                        @empty
                            <tr><td colspan="6" class="p-3 text-slate-500">No matching messages.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <p class="mt-4 text-sm text-slate-500">This inspection result has expired. Run a new search to view message metadata.</p>
        @endif
    </div>
@endif
<p class="mt-5 text-xs text-slate-500">Operations continue if you leave. Existing resources are never adopted automatically. Mailbox archives and detailed journals remain root-only.</p>
</section><style>[data-mail-operation] [hidden]{display:none!important}</style>
<script src="{{ asset('asdesk-mail-operation.js') }}?v=completed-stages-1" defer></script>
@endsection
