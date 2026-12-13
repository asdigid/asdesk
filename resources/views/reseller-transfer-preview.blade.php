@extends('admin-layout')
@section('title', 'Review Ownership Change')
@section('content')
<section data-ownership-review class="space-y-4 rounded-xl border bg-white p-5">
    <h1 id="ownership-review-title" class="text-2xl font-semibold">Review Ownership Change</h1>
    <p>New owner <strong>{{ $destination?->name ?? 'Administrator' }}</strong></p>
    <p>{{ $ready }} ready · {{ $remaining === null ? 'Unlimited slots' : $remaining.' slots available, including queued reservations' }}</p>
    <div class="overflow-x-auto"><table class="w-full text-left text-sm">
        <thead><tr><th class="p-2">Account</th><th class="p-2">Primary domain</th><th class="p-2">Current owner</th><th class="p-2">Review</th></tr></thead>
        <tbody class="divide-y">@foreach($rows as $row)<tr><td class="p-2">{{ $row['username'] }}</td><td class="p-2">{{ $row['domain'] ?? '—' }}</td><td class="p-2">{{ $row['owner'] ?? '—' }}</td><td class="p-2">{{ $row['state'] }}</td></tr>@endforeach</tbody>
    </table></div>
    @if($blocked || ($remaining !== null && $ready > $remaining))
        <p role="alert" class="text-red-800">Resolve unavailable accounts or select fewer accounts before continuing.</p>
    @elseif($ready)
        <form data-ownership-confirm method="post" action="{{ route('admin.resellers.transfer') }}" class="space-y-3">
            @csrf
            @foreach($rows as $row)<input type="hidden" name="accounts[]" value="{{ $row['selection'] }}">@endforeach
            <input type="hidden" name="reseller_id" value="{{ $destination?->id }}">
            <label class="block"><input type="checkbox" name="confirm" value="1" required> Confirm these accounts and their new owner.</label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Queue Ownership Change</button>
        </form>
    @endif
    <a data-ownership-dismiss href="{{ route('admin.resellers.ownership') }}" class="text-blue-700 underline">Back to account selection</a>
</section>
@endsection
