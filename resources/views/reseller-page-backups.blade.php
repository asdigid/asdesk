@extends('reseller-layout')
@section('title', 'Backups & Restore')
@section('content')
    <div class="customer-page-heading">
        <h1>Backups & Restore</h1>
        <p>Create, download, and restore backups for assigned hosting accounts.</p>
    </div>
    @if ($reseller->allows('backup'))
        @include('backup-workspace-styles')
        @include('backup-workspace-content')
        @include('client-backup-workspace-script')
    @else
        <p>Ask Admin to enable backups for this reseller.</p>
    @endif
@endsection
