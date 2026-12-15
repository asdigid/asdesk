@extends('reseller-layout')
@section('title', 'Operation History')
@section('content')
<section id="operations" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">{{ \App\AdminAppearance::text('My account operations') }}</h2>
        @if ($showFailedOperations)
            <p class="mt-2 text-sm">Failed operations from the last 7 days · <a class="underline" href="{{ route('reseller.workspace.show', 'operations', absolute: false) }}">Show all operations</a></p>
        @endif
        <div class="overflow-x-auto"><table class="mt-3 w-full text-left text-sm">
            <thead><tr><th class="p-2">Account</th><th class="p-2">Action</th><th class="p-2">Status</th><th class="p-2">Requested (UTC)</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($operations as $operation)
                    <tr><td class="p-2">{{ $operation->account_username }}</td><td class="p-2">{{ $operation->actionLabel() }}</td><td class="p-2">{{ ucfirst($operation->status) }} @if ($operation->action === 'dedicated_ip' && $operation->message)<p>{{ $operation->message }}</p>@endif</td><td class="p-2">{{ $operation->created_at->utc()->format('Y-m-d H:i') }}</td></tr>
                @empty
                    <tr><td colspan="4" class="p-2">No operations requested.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        {{ $operations->links() }}
    </section>
@endsection
