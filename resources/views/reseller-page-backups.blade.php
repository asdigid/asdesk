@extends('reseller-layout')
@section('title', 'Backups & Restore')
@section('content')
<section id="backups">
        <h2>{{ \App\AdminAppearance::text('Backups & Restore') }}</h2>
        @if ($backups === null)
            <p>Ask Admin to enable backups for this reseller.</p>
        @else
            <p class="mb-3">Run a backup from the account’s Manage page and review its progress here. Contact Admin to request a restore.</p>
            @forelse ($backups as $backup)
                <p>{{ $backup->account_username }} · {{ ucfirst($backup->status) }} · {{ $backup->created_at }} UTC</p>
            @empty
                <p>No backups found.</p>
            @endforelse
            {{ $backups->fragment('backups')->links() }}
        @endif
    </section>
@endsection
