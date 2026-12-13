@extends('admin-layout')
@section('title', 'SQL Operation')
@section('content')
<section data-sql-operation data-operation-id="{{ $operation->id }}" data-operation-action="{{ $operation->action }}" data-created="{{ $operation->created_at->getTimestamp() }}" data-finished="{{ $operation->finished_at?->getTimestamp() }}" data-now="{{ now()->getTimestamp() }}" data-progress-url="{{ route('admin.sql.operations.progress',$operation,absolute:false) }}" data-state="{{ $operation->status }}" class="rounded-xl border border-slate-200 bg-white p-6 sm:p-8">
<h1 class="text-xl font-semibold">{{ ucwords(str_replace('_',' ',$operation->action)) }}</h1><p data-sql-op-status class="mt-3 font-semibold text-blue-700">{{ ucfirst($operation->status) }}</p><p data-sql-op-message role="status" aria-live="polite" class="mt-3 text-sm text-slate-600">{{ $operation->message }}</p>
@php
$stages=$operation->action==='create_database_user'
    ? ['queued'=>'Queued','validation'=>'Validation','database'=>'Create database','user'=>'Create SQL user','grant'=>'Grant access','verification'=>'Verify','complete'=>'Complete']
    : ($operation->action==='create_database_existing_user'
        ? ['queued'=>'Queued','validation'=>'Validation','database'=>'Create database','grant'=>'Grant existing user access','verification'=>'Verify','complete'=>'Complete']
        : ($operation->action==='delete_database'
        ? ['queued'=>'Queued','validation'=>'Validation','backup'=>'Backup','revoke'=>'Revoke access','apply'=>'Delete database','verification'=>'Verify','complete'=>'Complete']
        : ['queued'=>'Queued','validation'=>'Validation','backup'=>'Backup','apply'=>'Apply','verification'=>'Verify','complete'=>'Complete']));
if ($operation->action === 'backup_database') {
    $stages = ['queued' => 'Queued', 'validation' => 'Validation', 'backup' => 'Back up database', 'complete' => 'Complete'];
}
@endphp
<ol class="my-6 grid gap-3 sm:grid-cols-2 {{ count($stages)===7?'xl:grid-cols-7':'xl:grid-cols-6' }}">
@foreach($stages as $key=>$label)
<li data-sql-op-step="{{ $key }}" class="rounded-lg border border-slate-200 p-4 text-sm"><span class="font-medium">{{ $label }}</span><span data-step-label class="mt-2 block text-xs text-slate-500">Waiting</span>@if($key==='complete')<span data-sql-total class="mt-3 block border-t border-blue-100 pt-2 text-xs text-slate-600"></span>@endif</li>@endforeach</ol>
<p data-sql-op-error role="alert" hidden class="mt-4 text-sm text-amber-800"></p><button data-sql-op-retry hidden class="mt-3 rounded-lg border border-slate-200 px-4 py-2 text-sm">Check again</button>
<a data-sql-op-close @if(in_array($operation->status,['queued','running'],true)) hidden @endif href="{{ route('admin.sql.index',absolute:false) }}" class="mt-5 inline-block rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">Close / Back to MySQL Manager</a>
<p class="mt-5 text-xs text-slate-500">Operations continue if you leave. Existing resources are never adopted automatically. Database backups and detailed journals remain root-only.</p>
</section><style>[data-sql-operation] [hidden]{display:none!important}</style>
<script src="{{ asset('asdesk-sql-operation.js') }}?v=backup-1" defer></script>
@endsection
